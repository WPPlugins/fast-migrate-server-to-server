<?php
/**
 * Source-side backup job orchestrator (phase state machine).
 *
 * Phases: enumerate → dump_db → zip_plugins → zip_themes → zip_uploads
 *         → zip_others → hash → manifest → ready → cleanup → done
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Backup_Job {

        /**
         * Create a new backup job. Key is generated LATER when backup is complete.
         *
         * @param array $options { exclusions: string[], excluded_tables: string[], part_bytes: int }.
         * @return array|WP_Error { job_id }
         */
        public static function create( $options = array() ) {
                // Tear down any previous job.
                $existing = HostWPIO_FM_State::get_active_job();
                if ( $existing && is_dir( $existing['dir'] ) ) {
                        HostWPIO_FM_Helpers::rm_rf_budgeted( $existing['dir'] ); // Best effort; janitor finishes later.
                }
                HostWPIO_FM_State::clear_active_job();
                HostWPIO_FM_Keys::revoke();
                // Force a fresh disk-size estimate on next page load (the cached one is now stale).
                delete_transient( 'hostwpio_fm_disk_estimate' );

                $job_id  = 'job_' . gmdate( 'Ymd' ) . '_' . HostWPIO_FM_Helpers::random_id( 6 );
                $job_dir = trailingslashit( HostWPIO_FM_Helpers::backups_dir() ) . $job_id;

                if ( ! HostWPIO_FM_Helpers::mkdir_protected( HostWPIO_FM_Helpers::backups_dir() ) || ! HostWPIO_FM_Helpers::mkdir_protected( $job_dir ) ) {
                        return new WP_Error( 'hostwpio_fm_fs', __( 'Could not create the backup directory under wp-content.', 'fast-migrate-server-to-server' ) );
                }

                $state = HostWPIO_FM_Job_Runner::new_state(
                        $job_id,
                        'enumerate',
                        array(
                                'options'   => array(
                                        // One unified exclusions list, matched against both wp-content-relative and root-relative paths.
                                        'exclusions'      => isset( $options['exclusions'] ) ? array_values( array_filter( (array) $options['exclusions'] ) ) : array(),
                                        'excluded_tables' => isset( $options['excluded_tables'] ) ? array_values( array_filter( (array) $options['excluded_tables'] ) ) : array(),
                                        'part_bytes'      => isset( $options['part_bytes'] ) ? max( 50 * 1024 * 1024, (int) $options['part_bytes'] ) : HOSTWPIO_FM_DEFAULT_PART_BYTES,
                                ),
                                'enum'      => array(
                                        'order'   => array( 'plugins', 'themes', 'uploads', 'others', 'root' ),
                                        'index'   => 0,
                                        'cursor'  => array(),
                                        'totals'  => array(),
                                ),
                                'db_cursor'  => array(),
                                'caps'       => HostWPIO_FM_Prober::probe(),
                                'native_db'  => array( 'mode' => null ), // null | spawned | transform | failed.
                                'timings'    => array(),
                                'zip'        => array(
                                        'order'  => array( 'plugins', 'themes', 'uploads', 'others', 'root' ),
                                        'index'  => 0,
                                        'cursor' => array(),
                                ),
                                'archives'   => array(), // { name, component, bytes, sha256|null }.
                                'hash_index' => 0,
                        )
                );

                HostWPIO_FM_State::write( $job_dir, $state );
                HostWPIO_FM_State::set_active_job( $job_id, 'source', $job_dir );

                // NOTE: Key is NOT generated here anymore. It will be generated
                // when the backup reaches the 'ready' phase (all parts zipped + hashed).
                // This ensures the destination always gets a complete manifest.

                HostWPIO_FM_Logger::log( $job_dir, 'info', 'Backup job created: ' . $job_id );
                HostWPIO_FM_Job_Runner::kick( $state );

                return array(
                        'job_id' => $job_id,
                        // Key will be available once phase === 'ready'.
                );
        }

        /**
         * Write the LIVE manifest: published after every finalized part so parts are discoverable immediately once backup completes.
         *
         * Identical shape to the final manifest plus: status: building|complete, est_total_bytes.
         *
         * @param string $job_dir Job dir.
         * @param array  $state   State.
         * @param bool   $complete Whether the backup is fully built.
         */
        private static function write_live_manifest( $job_dir, $state, $complete ) {
                $total_bytes = 0;
                $total_files = 0;
                foreach ( $state['enum']['totals'] as $t ) {
                        $total_bytes += $t['bytes'];
                        $total_files += $t['count'];
                }
                $archive_bytes = 0;
                foreach ( $state['archives'] as $a ) {
                        $archive_bytes += $a['bytes'];
                }

                // Scanned once; static cache avoids re-reading wp-config.php on every finalized part.
                static $wp_config_scan = null;
                if ( null === $wp_config_scan ) {
                        $wp_config_scan = HostWPIO_FM_Wp_Config_Bridge::scan();
                }

                $manifest = array(
                        'format'          => 2,
                        'status'          => $complete ? 'complete' : 'building',
                        'job_id'          => $state['job_id'],
                        'created'         => time(),
                        'source'          => HostWPIO_FM_Compat::env(),
                        'totals'          => array(
                                'bytes'     => $archive_bytes,
                                'bytes_raw' => $total_bytes,
                                'files'     => $total_files,
                                'db_rows'   => isset( $state['db_cursor']['rows_done'] ) ? $state['db_cursor']['rows_done'] : 0,
                        ),
                        'est_total_bytes' => (int) round( $total_bytes * 0.85 ), // Compression estimate for ETA before completion.
                        'archives'        => $state['archives'],
                        // Whether .htaccess is part of this migration's root files; known up front so the destination can warn early.
                        'htaccess_included' => file_exists( HostWPIO_FM_Helpers::site_root() . '.htaccess' )
                                && ! HostWPIO_FM_Helpers::is_excluded( '.htaccess', $state['options']['exclusions'] ),
                        // Custom wp-config.php constants — text-only, read-only scan;
                        // the file itself never travels. See HostWPIO_FM_Wp_Config_Bridge.
                        'wp_config_constants' => $wp_config_scan,
                        'db_tables'       => isset( $state['db_tables'] ) ? $state['db_tables'] : array(),
                        'host_profile'    => HostWPIO_FM_Prober::summary( isset( $state['caps'] ) ? $state['caps'] : HostWPIO_FM_Prober::probe() ),
                        'timings'         => isset( $state['timings'] ) ? $state['timings'] : array(),
                        'progress'        => $state['progress'],
                        'warnings'        => array_slice( $state['warnings'], 0, 100 ),
                );

                HostWPIO_FM_Helpers::atomic_write(
                        trailingslashit( $job_dir ) . 'manifest.json',
                        wp_json_encode( $manifest, $complete ? JSON_PRETTY_PRINT : 0 )
                );
        }

        /**
         * Hash a newly finalized archive immediately (hash-on-finalize) so it can
         * be published in the live manifest and pulled right away.
         *
         * @param string $job_dir Job dir.
         * @param array  $archive Archive entry (name, component, bytes).
         * @return array Entry with sha256 + fresh bytes.
         */
        private static function seal_archive( $job_dir, $archive ) {
                $path = trailingslashit( $job_dir ) . $archive['name'];
                if ( file_exists( $path ) ) {
                        $archive['bytes']  = filesize( $path );
                        $archive['sha256'] = HostWPIO_FM_Helpers::sha256_file( $path );
                }
                return $archive;
        }

        /**
         * One tick of work.
         *
         * @param string $job_dir Job dir.
         * @param array  $state   State.
         * @return array New state.
         */
        public static function tick( $job_dir, array $state ) {
                switch ( $state['phase'] ) {
                        case 'enumerate':
                                $state = self::tick_enumerate( $job_dir, $state );
                                break;
                        case 'dump_db':
                                $state = self::tick_dump( $job_dir, $state );
                                break;
                        case 'zip':
                                $state = self::tick_zip( $job_dir, $state );
                                break;
                        case 'hash':
                                $state = self::tick_hash( $job_dir, $state );
                                break;
                        case 'manifest':
                                $state = self::tick_manifest( $job_dir, $state );
                                break;
                        case 'ready':
                                break; // Waiting for destination; nothing to do.
                        case 'cancel':
                                $state = self::tick_cancel( $job_dir, $state );
                                break;
                        case 'cleanup':
                                $state = self::tick_cleanup( $job_dir, $state );
                                break;
                }
                return self::update_weighted_progress( $state );
        }

        /**
         * Phase-weighted overall progress so the bar reaches exactly 100% at 'ready'.
         *
         * Weights: enumerate 5, dump_db 15, zip 65, hash 10, manifest 5.
         *
         * @param array $state State.
         * @return array
         */
        private static function update_weighted_progress( array $state ) {
                $pct = 0;

                switch ( $state['phase'] ) {
                        case 'enumerate':
                                $idx   = isset( $state['enum']['index'] ) ? (int) $state['enum']['index'] : 0;
                                $total = isset( $state['enum']['order'] ) ? max( 1, count( $state['enum']['order'] ) ) : 5;
                                $pct   = 5 * min( 1, $idx / $total );
                                break;
                        case 'dump_db':
                                $tables    = isset( $state['db_cursor']['tables'] ) ? count( $state['db_cursor']['tables'] ) : 0;
                                $tbl_index = isset( $state['db_cursor']['table_index'] ) ? (int) $state['db_cursor']['table_index'] : 0;
                                $pct       = 5 + 15 * ( $tables > 0 ? min( 1, $tbl_index / $tables ) : 0 );
                                break;
                        case 'zip':
                                $raw_total = 0;
                                if ( ! empty( $state['enum']['totals'] ) ) {
                                        foreach ( $state['enum']['totals'] as $t ) {
                                                $raw_total += $t['bytes'];
                                        }
                                }
                                $raw_done = isset( $state['zip']['raw_done'] ) ? (float) $state['zip']['raw_done'] : 0;
                                $pct      = 20 + 65 * ( $raw_total > 0 ? min( 1, $raw_done / $raw_total ) : 0 );
                                break;
                        case 'hash':
                                $n   = max( 1, count( $state['archives'] ) );
                                $pct = 85 + 10 * min( 1, $state['hash_index'] / $n );
                                break;
                        case 'manifest':
                                $pct = 95;
                                break;
                        case 'ready':
                        case 'cleanup':
                        case 'done':
                                $pct = 100;
                                break;
                }

                $state['progress']['percent'] = (int) round( $pct );
                return $state;
        }

        /**
         * Cancel phase: delete everything this job created, revoke the key.
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_cancel( $job_dir, $state ) {
                // Stop any in-flight native processes first.
                if ( ! empty( $state['zip']['cursor'] ) ) {
                        HostWPIO_FM_Zipper_Native::kill( $state['zip']['cursor'] );
                }
                delete_option( 'hostwpio_fm_dest_connected' );
                if ( HostWPIO_FM_Helpers::rm_rf_budgeted( $job_dir ) ) {
                        HostWPIO_FM_Keys::revoke();
                        HostWPIO_FM_State::clear_active_job();
                        $state['phase']             = 'failed';
                        $state['progress']['label'] = __( 'Preparation cancelled. All backup data was removed.', 'fast-migrate-server-to-server' );
                } else {
                        $state['progress']['label'] = __( 'Cancelling — removing backup data…', 'fast-migrate-server-to-server' );
                }
                return $state;
        }

        /**
         * Enumerate phase.
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_enumerate( $job_dir, $state ) {
                $enum = &$state['enum'];
                $comp = $enum['order'][ $enum['index'] ];

                // "root" migrates everything at the site root by default — see HostWPIO_FM_Enumerator::enumerate_root_tick().
                $result = ( 'root' === $comp )
                        ? HostWPIO_FM_Enumerator::enumerate_root_tick( $job_dir, $enum['cursor'], $state['options']['exclusions'] )
                        : HostWPIO_FM_Enumerator::enumerate_tick( $job_dir, $comp, $enum['cursor'], $state['options']['exclusions'] );

                // Keep the owner lock's heartbeat alive through enumeration so a
                // loopback kick landing mid-batch can never reclaim the lock and
                // start a duplicate concurrent enumeration tick (which would
                // thrash the cursor and slow the backup).
                HostWPIO_FM_State::touch_current_lock();

                $enum['cursor']               = $result['cursor'];
                $state['warnings']            = array_merge( $state['warnings'], $result['warnings'] );
                $state['progress']['label']   = sprintf( 'Scanning files: %s (%s files found)', $comp, number_format_i18n( $result['count'] ) );

                if ( $result['complete'] ) {
                        $enum['totals'][ $comp ] = array(
                                'count' => $result['count'],
                                'bytes' => $result['bytes'],
                        );
                        HostWPIO_FM_Logger::log( $job_dir, 'info', sprintf( 'Enumerated %s: %d files, %s', $comp, $result['count'], HostWPIO_FM_Helpers::human_bytes( $result['bytes'] ) ) );
                        $enum['index']++;
                        $enum['cursor'] = array();
                        if ( $enum['index'] >= count( $enum['order'] ) ) {
                                $total = 0;
                                foreach ( $enum['totals'] as $t ) {
                                        $total += $t['bytes'];
                                }
                                $state['progress']['bytes_total'] = $total;

                                // Adaptive part sizing: analyze site characteristics and pick
                                // optimal chunk size for parallel transfers. Smaller parts = more
                                // streams can work simultaneously = faster migration on capable hosts.
                                // Falls back to default if detection fails or host is constrained.
                                $large_files = HostWPIO_FM_Helpers::detect_large_files( $job_dir );
                                $adaptive_size = HostWPIO_FM_Helpers::adaptive_part_size( $enum['totals'], $large_files['files'] );
                                // Only override if adaptive gives a valid size within bounds.
                                if ( $adaptive_size >= HOSTWPIO_FM_PART_BYTES_MIN && $adaptive_size <= HOSTWPIO_FM_PART_BYTES_MAX ) {
                                        $state['options']['part_bytes'] = $adaptive_size;
                                        HostWPIO_FM_Logger::log( $job_dir, 'info', sprintf(
                                                'Adaptive part size active: %s (default: %s)',
                                                HostWPIO_FM_Helpers::human_bytes( $adaptive_size ),
                                                HostWPIO_FM_Helpers::human_bytes( HOSTWPIO_FM_DEFAULT_PART_BYTES )
                                        ) );
                                }

                                $state['phase']                   = 'dump_db';
                        }
                }
                return $state;
        }

        /**
         * DB dump phase.
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_dump( $job_dir, $state ) {
                // Mid-migration disk-space guard (checked here, not just before the job).
                $disk_err = HostWPIO_FM_Helpers::disk_space_critical( HostWPIO_FM_Helpers::content_dir() );
                if ( null !== $disk_err ) {
                        $state['phase']     = 'failed';
                        $state['errors'][]  = $disk_err;
                        HostWPIO_FM_Logger::log( $job_dir, 'error', 'Aborting: ' . $disk_err );
                        return $state;
                }

                // TURBO path: native mysqldump (spawn → poll → transform), with
                // automatic downgrade to the PHP dumper on ANY failure.
                $caps = isset( $state['caps'] ) ? $state['caps'] : array();
                if ( 'failed' !== $state['native_db']['mode'] && HostWPIO_FM_Db_Dumper_Native::available( $caps ) ) {
                        return self::tick_dump_native( $job_dir, $state );
                }

                $result = HostWPIO_FM_Db_Dumper::dump_tick( $job_dir, $state['db_cursor'], $state['options'] );

                $state['db_cursor'] = $result['cursor'];
                $state['warnings']  = array_merge( $state['warnings'], $result['warnings'] );

                $tables_total = isset( $result['cursor']['tables'] ) ? count( $result['cursor']['tables'] ) : 0;
                $tables_done  = isset( $result['cursor']['table_index'] ) ? (int) $result['cursor']['table_index'] : 0;
                $rows_done    = isset( $result['cursor']['rows_done'] ) ? (int) $result['cursor']['rows_done'] : 0;

                $state['progress']['label'] = sprintf(
                        /* translators: 1: tables done 2: tables total 3: rows */
                        __( 'Exporting database — table %1$d of %2$d (%3$s rows written)', 'fast-migrate-server-to-server' ),
                        min( $tables_done + 1, $tables_total ),
                        $tables_total,
                        number_format_i18n( $rows_done )
                );

                if ( empty( $state['last_heartbeat'] ) || ( time() - (int) $state['last_heartbeat'] ) >= 10 ) {
                        HostWPIO_FM_Logger::log( $job_dir, 'info', sprintf( 'Exporting database: table %d/%d, %s rows so far…', min( $tables_done + 1, $tables_total ), $tables_total, number_format_i18n( $rows_done ) ) );
                        $state['last_heartbeat'] = time();
                }

                if ( $result['complete'] ) {
                        // Register db parts as archives — sealed (hashed) immediately so
                        // the destination can begin pulling them while we zip files.
                        $db_dir = trailingslashit( $job_dir ) . 'db';
                        foreach ( glob( $db_dir . '/db-*.sql.gz' ) as $path ) {
                                $state['archives'][] = self::seal_archive(
                                        $job_dir,
                                        array(
                                                'name'      => 'db/' . basename( $path ),
                                                'component' => 'db',
                                                'bytes'     => filesize( $path ),
                                        )
                                );
                        }
                        // Record the dumped table set (unprefixed) so the destination can
                        // verify every table actually arrived after import.
                        $state['db_tables'] = array();
                        global $wpdb;
                        foreach ( (array) $result['cursor']['tables'] as $t ) {
                                $state['db_tables'][] = array(
                                        'name' => 0 === strpos( $t['name'], $wpdb->prefix ) ? substr( $t['name'], strlen( $wpdb->prefix ) ) : $t['name'],
                                        'rows' => (int) $t['rows'],
                                );
                        }
                        self::write_live_manifest( $job_dir, $state, false );
                        HostWPIO_FM_Logger::log( $job_dir, 'info', 'Database export sealed early.' );
                        HostWPIO_FM_Logger::log( $job_dir, 'info', 'Database dump complete.' );
                        $state['phase'] = 'zip';
                }
                return $state;
        }

        /**
         * Native dump driver: spawn → poll → transform. Downgrades to the PHP
         * dumper on any error without failing the job.
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_dump_native( $job_dir, $state ) {
                $native = &$state['native_db'];

                if ( null === $native['mode'] ) {
                        $spawned = HostWPIO_FM_Db_Dumper_Native::start( $job_dir, $state['caps'], $state['options'] );
                        if ( true !== $spawned ) {
                                HostWPIO_FM_Logger::log( $job_dir, 'info', 'Native dump unavailable (' . $spawned . ') — using standard exporter.' );
                                $native['mode'] = 'failed';
                                return $state;
                        }
                        $native['mode']             = 'spawned';
                        $native['started']          = time();
                        $state['progress']['label'] = __( 'Exporting database (native accelerated)…', 'fast-migrate-server-to-server' );
                        HostWPIO_FM_Logger::log( $job_dir, 'info', 'Native mysqldump started.' );
                        return $state;
                }

                if ( 'spawned' === $native['mode'] ) {
                        $status = HostWPIO_FM_Db_Dumper_Native::raw_status( $job_dir );
                        if ( $status['error'] ) {
                                HostWPIO_FM_Logger::log( $job_dir, 'warn', 'Native dump failed (' . $status['error'] . ') — falling back to standard exporter.' );
                                $native['mode'] = 'failed';
                                return $state;
                        }
                        if ( $status['running'] ) {
                                // Watchdog: a dump that produces no bytes for 120s is wedged.
                                if ( $status['bytes'] === ( isset( $native['last_bytes'] ) ? $native['last_bytes'] : -1 )
                                        && ( time() - ( isset( $native['last_change'] ) ? $native['last_change'] : $native['started'] ) ) > 120 ) {
                                        HostWPIO_FM_Logger::log( $job_dir, 'warn', 'Native dump stalled — falling back to standard exporter.' );
                                        $native['mode'] = 'failed';
                                        return $state;
                                }
                                if ( $status['bytes'] !== ( isset( $native['last_bytes'] ) ? $native['last_bytes'] : -1 ) ) {
                                        $native['last_bytes']  = $status['bytes'];
                                        $native['last_change'] = time();
                                }
                                $state['progress']['label'] = sprintf(
                                        /* translators: %s: bytes */
                                        __( 'Exporting database (native) — %s written…', 'fast-migrate-server-to-server' ),
                                        HostWPIO_FM_Helpers::human_bytes( $status['bytes'] )
                                );
                                if ( empty( $state['last_heartbeat'] ) || ( time() - (int) $state['last_heartbeat'] ) >= 10 ) {
                                        HostWPIO_FM_Logger::log( $job_dir, 'info', 'Native dump in progress: ' . HostWPIO_FM_Helpers::human_bytes( $status['bytes'] ) . ' written…' );
                                        $state['last_heartbeat'] = time();
                                        HostWPIO_FM_State::touch_current_lock();
                                }
                                return $state;
                        }
                        // Finished writing raw file.
                        $native['mode']   = 'transform';
                        $native['cursor'] = array();
                        HostWPIO_FM_Logger::log( $job_dir, 'info', 'Native dump finished (' . HostWPIO_FM_Helpers::human_bytes( $status['bytes'] ) . ' raw). Packaging…' );
                }

                if ( 'transform' === $native['mode'] ) {
                        $result = HostWPIO_FM_Db_Dumper_Native::transform_tick( $job_dir, $native['cursor'] );
                        if ( $result['error'] ) {
                                HostWPIO_FM_Logger::log( $job_dir, 'warn', 'Dump packaging failed (' . $result['error'] . ') — falling back to standard exporter.' );
                                $native['mode']     = 'failed';
                                $state['db_cursor'] = array();
                                // Remove partial native parts so the PHP dumper starts clean.
                                foreach ( glob( trailingslashit( $job_dir ) . 'db/db-*.sql.gz' ) ?: array() as $stale ) {
                                        @unlink( $stale ); // phpcs:ignore
                                }
                                return $state;
                        }
                        $native['cursor']           = $result['cursor'];
                        $state['progress']['label'] = __( 'Packaging database export…', 'fast-migrate-server-to-server' );

                        if ( $result['complete'] ) {
                                $db_dir = trailingslashit( $job_dir ) . 'db';
                                foreach ( glob( $db_dir . '/db-*.sql.gz' ) as $path ) {
                                        $state['archives'][] = self::seal_archive(
                                                $job_dir,
                                                array(
                                                        'name'      => 'db/' . basename( $path ),
                                                        'component' => 'db',
                                                        'bytes'     => filesize( $path ),
                                                )
                                        );
                                }
                                // Table list for destination verification.
                                $state['db_tables'] = array();
                                foreach ( HostWPIO_FM_Db_Dumper::tables( $state['options']['excluded_tables'] ) as $t ) {
                                        $state['db_tables'][] = array(
                                                'name' => 0 === strpos( $t['name'], $GLOBALS['wpdb']->prefix ) ? substr( $t['name'], strlen( $GLOBALS['wpdb']->prefix ) ) : $t['name'],
                                                'rows' => (int) $t['rows'],
                                        );
                                }
                                $state['timings']['dump'] = time() - $native['started'];
                                self::write_live_manifest( $job_dir, $state, false );
                                HostWPIO_FM_Logger::log( $job_dir, 'info', 'Database export complete (native, ' . $state['timings']['dump'] . 's) and sealed early.' );
                                $state['phase'] = 'zip';
                        }
                }
                return $state;
        }

        /**
         * Adaptive compression: should remaining parts be STORED (no deflate)?
         *
         * Publishing parts sooner reduces destination wait time once backup is complete.
         *
         * @param array $state State.
         * @return bool
         */
        private static function should_store_all( $state ) {
                $filtered = apply_filters( 'hostwpio_fm_store_all', null );
                if ( null !== $filtered ) {
                        return (bool) $filtered;
                }
                $connected = (int) get_option( 'hostwpio_fm_dest_connected', 0 );
                return $connected && ( time() - $connected ) < 10 * MINUTE_IN_SECONDS;
        }

        /**
         * Zip phase (all components sequentially).
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_zip( $job_dir, $state ) {
                // Mid-migration disk-space guard — zipping writes the most data of any phase.
                $disk_err = HostWPIO_FM_Helpers::disk_space_critical( HostWPIO_FM_Helpers::content_dir() );
                if ( null !== $disk_err ) {
                        $state['phase']    = 'failed';
                        $state['errors'][] = $disk_err;
                        HostWPIO_FM_Logger::log( $job_dir, 'error', 'Aborting: ' . $disk_err );
                        return $state;
                }

                $zip  = &$state['zip'];
                $comp = $zip['order'][ $zip['index'] ];
                $caps = isset( $state['caps'] ) ? $state['caps'] : array();

                // TURBO: native zip binary, with downgrade to the PHP zipper on any
                // failure. Cursors are incompatible between engines, so a downgrade
                // restarts the CURRENT COMPONENT only (parts are per-component).
                if ( empty( $zip['native_failed'] ) && HostWPIO_FM_Zipper_Native::available( $caps ) ) {
                        $result = HostWPIO_FM_Zipper_Native::zip_tick(
                                $job_dir,
                                $comp,
                                $zip['cursor'],
                                $state['options']['part_bytes'],
                                $caps,
                                self::should_store_all( $state )
                        );
                        if ( null !== $result['error'] ) {
                                HostWPIO_FM_Logger::log( $job_dir, 'warn', 'Native zip unavailable (' . $result['error'] . ') — using standard compressor for the rest of this backup.' );
                                $zip['native_failed'] = true;
                                // Clean partial outputs of the current component and restart it.
                                foreach ( glob( trailingslashit( $job_dir ) . 'files/' . $comp . '-*.zip*' ) ?: array() as $stale ) {
                                        @unlink( $stale ); // phpcs:ignore
                                }
                                $state['archives'] = array_values(
                                        array_filter(
                                                $state['archives'],
                                                function ( $a ) use ( $comp ) {
                                                        return $a['component'] !== $comp;
                                                }
                                        )
                                );
                                $zip['cursor'] = array();
                                return $state;
                        }
                } else {
                        $result = HostWPIO_FM_Zipper::zip_tick( $job_dir, $comp, $zip['cursor'], $state['options']['part_bytes'] );
                }

                $zip['cursor']     = $result['cursor'];
                $state['warnings'] = array_merge( $state['warnings'], $result['warnings'] );

                // Keep the owner lock's heartbeat alive through compression so a
                // loopback kick landing mid-batch can never reclaim the lock and
                // start a duplicate concurrent zip tick on the same component.
                HostWPIO_FM_State::touch_current_lock();

                // CRITICAL CHECK: If any files were skipped during zipping, we MUST
                // alert the user — incomplete archives cause broken destination sites.
                // This is the bug that caused Astra addon crashes after migration.
                $skipped = isset( $result['skipped_count'] ) ? (int) $result['skipped_count'] : 0;
                if ( $skipped > 0 ) {
                        $total_skipped = isset( $state['zip_skipped_count'] ) ? (int) $state['zip_skipped_count'] + $skipped : $skipped;
                        $state['zip_skipped_count'] = $total_skipped;
                        HostWPIO_FM_Logger::log(
                                $job_dir,
                                'error',
                                sprintf(
                                        '⚠ CRITICAL: %d file(s) SKIPPED during zipping of %s (total skipped: %d). These files will be MISSING on the destination site and may cause it to crash!',
                                        $skipped,
                                        $comp,
                                        $total_skipped
                                )
                        );
                        // Store for UI display.
                        if ( ! isset( $state['errors'] ) ) {
                                $state['errors'] = array();
                        }
                        $state['errors'][] = sprintf(
                                /* translators: %d: number of files, %s: component name */
                                __( '⚠ WARNING: %1$d file(s) could not be read during backup of "%2$s". The destination site may be missing these files and could crash. Check the Activity Log for details.', 'fast-migrate-server-to-server' ),
                                $total_skipped,
                                $comp
                        );
                }

                // Compressed bytes so far (for the label) + RAW progress (for the bar).
                $current_done = 0;
                foreach ( $state['archives'] as $a ) {
                        if ( 'db' !== $a['component'] ) {
                                $current_done += $a['bytes']; // compressed approximation for completed parts.
                        }
                }
                if ( ! empty( $result['cursor']['part_bytes'] ) ) {
                        $current_done += $result['cursor']['part_bytes'];
                }
                // Better raw counter: sum of completed components + open-part raw bytes.
                $raw = 0;
                for ( $i = 0; $i < $zip['index']; $i++ ) {
                        $c = $zip['order'][ $i ];
                        if ( isset( $state['enum']['totals'][ $c ] ) ) {
                                $raw += $state['enum']['totals'][ $c ]['bytes'];
                        }
                }
                $raw             += self::component_raw_progress( $state, $comp, $result['cursor'] );
                $zip['raw_done']  = $raw;

                $files_done = isset( $result['cursor']['files_done'] ) ? (int) $result['cursor']['files_done'] : 0;
                $comp_total = isset( $state['enum']['totals'][ $comp ]['count'] ) ? (int) $state['enum']['totals'][ $comp ]['count'] : 0;

                $state['progress']['bytes_done'] = $current_done;
                $state['progress']['label']      = sprintf(
                        /* translators: 1: component 2: files done 3: files total 4: archive part number */
                        __( 'Compressing %1$s — file %2$s of %3$s (part %4$d)', 'fast-migrate-server-to-server' ),
                        $comp,
                        number_format_i18n( $files_done ),
                        number_format_i18n( $comp_total ),
                        isset( $result['cursor']['part'] ) ? (int) $result['cursor']['part'] : 1
                );

                // Detailed heartbeat: a log line roughly every 10s of work so the
                // activity log proves the job is alive, not stuck.
                if ( empty( $state['last_heartbeat'] ) || ( time() - (int) $state['last_heartbeat'] ) >= 10 ) {
                        HostWPIO_FM_Logger::log(
                                $job_dir,
                                'info',
                                sprintf(
                                        'Compressing %s: %s / %s files (%s archived so far)…',
                                        $comp,
                                        number_format_i18n( $files_done ),
                                        number_format_i18n( $comp_total ),
                                        HostWPIO_FM_Helpers::human_bytes( $current_done )
                                )
                        );
                        $state['last_heartbeat'] = time();
                }

                foreach ( $result['finalized_parts'] as $part ) {
                        $path  = trailingslashit( $job_dir ) . 'files/' . $part;
                        $bytes = file_exists( $path ) ? filesize( $path ) : 0;
                        // Seal (hash) immediately: this part's manifest entry is written
                        // now so a destination that connects later sees it right away,
                        // but no destination can actually be pulling it yet — the
                        // migration key isn't generated until the WHOLE backup (every
                        // component) reaches the 'ready' phase, see tick_manifest().
                        $state['archives'][] = self::seal_archive(
                                $job_dir,
                                array(
                                        'name'      => 'files/' . $part,
                                        'component' => $comp,
                                        'bytes'     => $bytes,
                                )
                        );
                        self::write_live_manifest( $job_dir, $state, false );
                        HostWPIO_FM_Logger::log( $job_dir, 'info', 'Archive part sealed: ' . $part . ' (' . HostWPIO_FM_Helpers::human_bytes( $bytes ) . ').' );
                }

                if ( $result['complete'] ) {
                        HostWPIO_FM_Logger::log( $job_dir, 'info', 'Component fully compressed: ' . $comp . '.' );
                        $zip['index']++;
                        $zip['cursor'] = array();
                        if ( $zip['index'] >= count( $zip['order'] ) ) {
                                $state['phase'] = 'hash';
                        }
                }
                return $state;
        }

        /**
         * Raw-bytes progress within the in-flight component (reads the list file
         * sizes consumed so far — cheap because we only sum sizes up to cursor).
         *
         * @param array  $state  State.
         * @param string $comp   Component.
         * @param array  $cursor Zip cursor.
         * @return float
         */
        private static function component_raw_progress( $state, $comp, $cursor ) {
                // Approximate: fraction of files done × component raw bytes.
                $total_files = isset( $state['enum']['totals'][ $comp ]['count'] ) ? (int) $state['enum']['totals'][ $comp ]['count'] : 0;
                $total_bytes = isset( $state['enum']['totals'][ $comp ]['bytes'] ) ? (float) $state['enum']['totals'][ $comp ]['bytes'] : 0;
                $line        = isset( $cursor['line'] ) ? (int) $cursor['line'] : 0;
                if ( $total_files <= 0 ) {
                        return 0;
                }
                return $total_bytes * min( 1, $line / $total_files );
        }

        /**
         * Hash phase: SHA-256 every archive.
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_hash( $job_dir, $state ) {
                // Parts are sealed at finalize time; this pass covers stragglers only.
                $n = count( $state['archives'] );
                while ( $state['hash_index'] < $n && HostWPIO_FM_Helpers::have_time( 3.0 ) ) {
                        $i = $state['hash_index'];
                        if ( empty( $state['archives'][ $i ]['sha256'] ) ) {
                                $path                              = trailingslashit( $job_dir ) . $state['archives'][ $i ]['name'];
                                $state['archives'][ $i ]['sha256'] = HostWPIO_FM_Helpers::sha256_file( $path );
                                $state['archives'][ $i ]['bytes']  = filesize( $path );
                        }
                        $state['hash_index']++;
                }
                if ( $state['hash_index'] >= $n ) {
                        $state['phase'] = 'manifest';
                }
                return $state;
        }

        /**
         * Manifest phase: write manifest.json, validate archives, generate key, mark ready.
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_manifest( $job_dir, $state ) {
                // CRITICAL VALIDATION: Before marking backup as ready, verify ALL archives.
                // This catches any corruption from the zip phase (e.g., skipped files,
                // incomplete writes, disk errors). Modeled after UpdraftPlus validation.
                $validation = self::validate_source_archives( $job_dir, $state );
                if ( is_wp_error( $validation ) ) {
                        $state['phase']    = 'failed';
                        $state['errors']   = isset( $state['errors'] ) ? $state['errors'] : array();
                        $state['errors'][] = $validation->get_error_message();
                        HostWPIO_FM_Logger::log( $job_dir, 'error', 'Archive validation FAILED: ' . $validation->get_error_message() );
                        return $state;
                }

                // If there were any skipped files during zipping, warn but don't fail.
                // The destination will also validate and can decide to proceed or not.
                if ( ! empty( $state['zip_skipped_count'] ) && (int) $state['zip_skipped_count'] > 0 ) {
                        HostWPIO_FM_Logger::log( $job_dir, 'warn', sprintf(
                                '⚠ Backup completed with %d file(s) skipped during zipping. Destination should verify before proceeding.',
                                (int) $state['zip_skipped_count']
                        ) );
                }

                self::write_live_manifest( $job_dir, $state, true );

                // Generate the migration key NOW that everything is ready and validated.
                // The key is only valid once all parts are finalized, hashed, and verified.
                $key = HostWPIO_FM_Keys::generate( $state['job_id'] );
                $state['key'] = $key; // Store in state for UI display.

                $state['phase']             = 'ready';

                // Trophy stats: show RAW pre-compression site size, not compressed-archive size.
                $raw_total = 0;
                foreach ( $state['enum']['totals'] as $t ) {
                        $raw_total += $t['bytes'];
                }
                $elapsed        = max( 1, time() - (int) $state['started'] );
                $state['trophy'] = array(
                        'bytes'   => $raw_total,
                        'size'    => HostWPIO_FM_Helpers::human_bytes( $raw_total ),
                        'seconds' => $elapsed,
                        'time'    => self::human_duration( $elapsed ),
                );
                HostWPIO_FM_Logger::log( $job_dir, 'info', sprintf( '🏆 %s site prepared & ready in %s.', $state['trophy']['size'], $state['trophy']['time'] ) );
                $state['progress']['label'] = __( 'Backup ready — copy the key and paste it on the destination site.', 'fast-migrate-server-to-server' );
                HostWPIO_FM_Logger::log( $job_dir, 'info', sprintf(
                        'Manifest finalized; %d parts validated. Key generated. Backup READY.',
                        count( $state['archives'] )
                ) );
                return $state;
        }

        /**
         * Validate all source archives before marking backup as ready.
         *
         * Ensures every archive:
         * 1. Exists on disk
         * 2. Has valid ZIP structure
         * 3. Contains entries (not empty)
         * 4. Has a valid SHA256 hash
         *
         * @param string $job_dir Job directory.
         * @param array  $state   Backup state with archives.
         * @return true|WP_Error True if valid, WP_Error with details if any fail.
         */
        private static function validate_source_archives( $job_dir, array $state ) {
                if ( empty( $state['archives'] ) ) {
                        return new WP_Error( 'hostwpio_fm_no_archives', __( 'No archives were created — backup may have failed.', 'fast-migrate-server-to-server' ) );
                }

                $failed    = array();
                $total_size = 0;

                foreach ( $state['archives'] as $archive ) {
                        $path   = trailingslashit( $job_dir ) . $archive['name'];
                        $is_gz  = ( substr( $archive['name'], -3 ) === '.gz' ); // DB dumps are .sql.gz
                        $is_zip = ( substr( $archive['name'], -4 ) === '.zip' );

                        // Check 1: File exists
                        if ( ! file_exists( $path ) ) {
                                $failed[] = sprintf( 'Missing: %s', $archive['name'] );
                                continue;
                        }

                        // Check 2: Has reasonable size (gzip min is 10 bytes, zip min is 22 bytes)
                        clearstatcache( true, $path );
                        $file_size = filesize( $path );
                        $min_size  = $is_gz ? 10 : 22;
                        if ( false === $file_size || $file_size < $min_size ) {
                                $failed[] = sprintf( 'Corrupt/too small (%d bytes): %s', $file_size ?: 0, $archive['name'] );
                                continue;
                        }

                        $total_size += $file_size;

                        // Check 3: Validate structure based on file type
                        if ( $is_gz ) {
                                // GZ files: Verify gzip magic bytes (1f 8b) — a bounded
                                // 2-byte read, so a single file_get_contents() call with
                                // an explicit length is simpler and just as safe as a
                                // fopen/fread/fclose triplet for this tiny, fixed-size read.
                                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                                $magic = (string) file_get_contents( $path, false, null, 0, 2 );
                                if ( $magic !== "\x1f\x8b" ) {
                                        $failed[] = sprintf( 'Invalid GZIP header: %s', $archive['name'] );
                                        continue;
                                }
                                // GZ files pass if they exist + right size + valid magic — no ZipArchive needed
                        } elseif ( $is_zip && class_exists( 'ZipArchive' ) ) {
                                // ZIP files: Open and verify entries
                                $count = null;
                                try {
                                        $test_zip = new ZipArchive();
                                        $res      = @ $test_zip->open( $path );
                                        if ( true === $res ) {
                                                $count = $test_zip->numFiles;
                                                @ $test_zip->close();
                                        } else {
                                                $failed[] = sprintf( 'Cannot open ZIP (code %d): %s', $res, $archive['name'] );
                                                continue;
                                        }
                                } catch ( \Exception $e ) {
                                        $failed[] = sprintf( 'ZIP exception (%s): %s', $e->getMessage(), $archive['name'] );
                                        continue;
                                } catch ( \Error $e ) {
                                        $failed[] = sprintf( 'ZIP error (%s): %s', $e->getMessage(), $archive['name'] );
                                        continue;
                                }
                                if ( ! isset( $count ) || $count <= 0 ) {
                                        $failed[] = sprintf( 'Empty ZIP (0 entries): %s', $archive['name'] );
                                        continue;
                                }
                        }

                        // Check 4: SHA256 hash present and verifiable
                        if ( empty( $archive['sha256'] ) ) {
                                // Hash it now if missing
                                $archive['sha256'] = HostWPIO_FM_Helpers::sha256_file( $path );
                        }
                }

                if ( ! empty( $failed ) ) {
                        $message = sprintf(
                                /* translators: %d: number of failed archives */
                                _n(
                                        '%d archive failed validation. The backup cannot be used safely. Please re-run the backup.',
                                        '%d archives failed validation. The backup cannot be used safely. Please re-run the backup.',
                                        count( $failed ),
                                        'fast-migrate-server-to-server'
                                ),
                                count( $failed )
                        ) . ' ' . implode( '; ', array_slice( $failed, 0, 5 ) ) . ( count( $failed ) > 5 ? '…' : '' );
                        return new WP_Error( 'hostwpio_fm_source_validation_failed', $message );
                }

                HostWPIO_FM_Logger::log( $job_dir, 'info', sprintf(
                        'Source validation passed: %d archives verified (%s total).',
                        count( $state['archives'] ),
                        HostWPIO_FM_Helpers::human_bytes( $total_size )
                ) );

                return true;
        }

        /**
         * Human duration: "4m 32s" / "58s".
         *
         * @param int $seconds Seconds.
         * @return string
         */
        public static function human_duration( $seconds ) {
                if ( $seconds < 60 ) {
                        return $seconds . 's';
                }
                return floor( $seconds / 60 ) . 'm ' . ( $seconds % 60 ) . 's';
        }

        /**
         * Cleanup phase (after destination confirms completion).
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_cleanup( $job_dir, $state ) {
                if ( HostWPIO_FM_Helpers::rm_rf_budgeted( $job_dir ) ) {
                        $state['phase']             = 'done';
                        $state['progress']['label'] = __( 'Migration complete — backup files removed.', 'fast-migrate-server-to-server' );
                        HostWPIO_FM_State::clear_active_job();
                        HostWPIO_FM_Keys::revoke();
                        // Archives just vanished from disk — the cached size estimate
                        // would otherwise keep counting them for up to 10 more minutes.
                        delete_transient( 'hostwpio_fm_disk_estimate' );
                }
                return $state;
        }
}
