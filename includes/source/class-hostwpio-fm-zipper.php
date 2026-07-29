<?php
/**
 * Chunked zipper: builds capped split archives from enumerated file lists.
 *
 * Parts are capped (default 400 MB) so ZipArchive::close() stays cheap and
 * archives can be re-opened across ticks safely.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Zipper {

        const TICK_MAX_BYTES = 192 * 1024 * 1024; // Per-tick add cap.

        /**
         * Extensions stored without recompression: already-compressed formats gain ~0% from deflate but cost CPU.
         *
         * @return array<string,bool>
         */
        public static function store_only_extensions() {
                static $map = null;
                if ( null === $map ) {
                        $exts = apply_filters(
                                'hostwpio_fm_store_only_extensions',
                                array(
                                        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'ico',
                                        'mp4', 'm4v', 'mov', 'webm', 'avi', 'mkv',
                                        'mp3', 'm4a', 'ogg', 'oga', 'flac', 'aac', 'wav',
                                        'zip', 'gz', 'bz2', 'xz', '7z', 'rar',
                                        'woff', 'woff2', 'ttf', 'eot', 'otf',
                                        'pdf', 'docx', 'xlsx', 'pptx', 'odt',
                                )
                        );
                        $map = array_fill_keys( $exts, true );
                }
                return $map;
        }

        /**
         * Zip a slice of a component within the time budget.
         *
         * Cursor: { line: int, part: int, part_bytes: int }
         *
         * @param string $job_dir    Job dir.
         * @param string $component  Component.
         * @param array  $cursor     Cursor.
         * @param int    $part_cap   Max bytes (source size) per part.
         * @return array { cursor, complete: bool, finalized_parts: string[], warnings: string[], skipped_count: int }
         */
        public static function zip_tick( $job_dir, $component, $cursor, $part_cap ) {
                $warnings     = array();
                $finalized    = array();
                $skipped_count = isset( $cursor['skipped_count'] ) ? (int) $cursor['skipped_count'] : 0;
                // "root" entries are relative to ABSPATH (site root), NOT
                // wp-content — see HostWPIO_FM_Enumerator::enumerate_root_tick().
                $base      = ( 'root' === $component ) ? untrailingslashit( HostWPIO_FM_Helpers::site_root() ) : untrailingslashit( HostWPIO_FM_Helpers::content_dir() );

                if ( empty( $cursor ) ) {
                        $cursor = array(
                                'line'       => 0,
                                'part'       => 1,
                                'part_bytes' => 0,
                        );
                        wp_mkdir_p( trailingslashit( $job_dir ) . 'files' );
                }

                $tick_bytes = 0;
                $batch_size = 500;
                $store_map  = self::store_only_extensions();
                $can_store  = method_exists( 'ZipArchive', 'setCompressionName' );
                $complete   = false;
                $zip        = null;

                // One open per part per tick: archive stays open across batches, closing once at tick end or part rotation.
                while ( HostWPIO_FM_Helpers::have_time( 2.0 ) && $tick_bytes < self::TICK_MAX_BYTES ) {
                        $entries = HostWPIO_FM_Enumerator::read_list( $job_dir, $component, $cursor['line'], $batch_size );
                        if ( empty( $entries ) ) {
                                // Done: finalize current part if it has content.
                                if ( $cursor['part_bytes'] > 0 ) {
                                        $finalized[] = self::part_name( $component, $cursor['part'] );
                                }
                                $complete = true;
                                break;
                        }

                        if ( null === $zip ) {
                                $zip = self::open_zip( trailingslashit( $job_dir ) . 'files/' . self::part_name( $component, $cursor['part'] ) );
                                if ( is_string( $zip ) ) {
                                        return array(
                                                'cursor'          => $cursor,
                                                'complete'        => false,
                                                'finalized_parts' => $finalized,
                                                'warnings'        => array( $zip ),
                                        );
                                }
                        }

                        foreach ( $entries as $entry ) {
                                if ( ! HostWPIO_FM_Helpers::have_time( 2.0 ) || $tick_bytes >= self::TICK_MAX_BYTES ) {
                                        break 2;
                                }

                                // Part rotation BEFORE adding if cap reached (unless part empty: oversize single file gets its own part).
                                if ( $cursor['part_bytes'] > 0 && ( $cursor['part_bytes'] + $entry['size'] ) > $part_cap ) {
                                        $zip->close();
                                        $finalized[] = self::part_name( $component, $cursor['part'] );
                                        $cursor['part']++;
                                        $cursor['part_bytes'] = 0;
                                        $zip                  = self::open_zip( trailingslashit( $job_dir ) . 'files/' . self::part_name( $component, $cursor['part'] ) );
                                        if ( is_string( $zip ) ) {
                                                return array(
                                                        'cursor'          => $cursor,
                                                        'complete'        => false,
                                                        'finalized_parts' => $finalized,
                                                        'warnings'        => array( $zip ),
                                                );
                                        }
                                }

                                $abs = $base . '/' . $entry['rel'];
                                // RETRY LOGIC: Files may be temporarily unreadable due to:
                                // - Antivirus scanning
                                // - Another backup plugin running concurrently
                                // - Heavy disk I/O from hot extraction pipeline
                                // - PHP opcache clearing
                                // - Temporary permission change by security plugin
                                //
                                // Updraft handles this by retrying; we must do the same.
                                // A single is_readable() failure is NOT grounds to skip!
                                $added = false;
                                for ( $attempt = 0; $attempt < 3; $attempt++ ) {
                                        if ( ! is_readable( $abs ) ) {
                                                if ( $attempt < 2 ) {
                                                        usleep( 100000 ); // Wait 100ms before retry
                                                        clearstatcache( true, $abs ); // Refresh file status
                                                }
                                                continue;
                                        }

                                        if ( $zip->addFile( $abs, $entry['rel'] ) ) {
                                                $added = true;
                                        }
                                        break;
                                }

                                if ( ! $added ) {
                                        // CRITICAL: All 3 attempts failed — log with full diagnostics.
                                        $perms = @fileperms( $abs ); // phpcs:ignore
                                        $exists = @file_exists( $abs ); // phpcs:ignore
                                        $error = error_get_last();
                                        $err_msg = $error ? $error['message'] : 'unknown';
                                        $warnings[] = sprintf(
                                                'CRITICAL: Failed after 3 attempts — SKIPPED: %s (exists:%s perms:%s php_error:%s)',
                                                $entry['rel'],
                                                $exists ? 'YES' : 'NO',
                                                $perms ? decoct( $perms ) : 'N/A',
                                                substr( $err_msg, 0, 100 )
                                        );
                                        $skipped_count++;
                                } else {
                                        // Already-compressed formats are stored, not deflated.
                                        if ( $can_store ) {
                                                $ext = strtolower( pathinfo( $entry['rel'], PATHINFO_EXTENSION ) );
                                                if ( isset( $store_map[ $ext ] ) ) {
                                                        $zip->setCompressionName( $entry['rel'], ZipArchive::CM_STORE );
                                                }
                                        }
                                        $cursor['part_bytes'] += $entry['size'];
                                        $tick_bytes           += $entry['size'];
                                        $cursor['files_done']  = isset( $cursor['files_done'] ) ? $cursor['files_done'] + 1 : 1;
                                }
                                $cursor['line']++;
                        }
                }

                if ( null !== $zip && ! is_string( $zip ) ) {
                        $zip->close(); // Cheap: part ≤ cap, and close commits added entries.
                }

                // Persist skipped count in cursor so it accumulates across ticks.
                $cursor['skipped_count'] = $skipped_count;

                return array(
                        'cursor'          => $cursor,
                        'complete'        => $complete,
                        'finalized_parts' => $finalized,
                        'warnings'        => $warnings,
                        'skipped_count'   => $skipped_count,
                );
        }

        /**
         * Part filename.
         *
         * @param string $component Component.
         * @param int    $part      Part number.
         * @return string
         */
        public static function part_name( $component, $part ) {
                return $component . '-' . str_pad( (string) $part, 4, '0', STR_PAD_LEFT ) . '.zip';
        }

        /**
         * Open or create a zip archive for appending.
         *
         * @param string $path Zip path.
         * @return ZipArchive|string ZipArchive or error string.
         */
        private static function open_zip( $path ) {
                if ( ! class_exists( 'ZipArchive' ) ) {
                        return __( 'ZipArchive is not available on the source server. FastMigrate requires the PHP zip extension to create backups.', 'fast-migrate-server-to-server' );
                }
                $zip = new ZipArchive();
                $res = $zip->open( $path, ZipArchive::CREATE );
                if ( true !== $res ) {
                        return 'ZipArchive open failed (code ' . $res . ') for ' . basename( $path );
                }
                return $zip;
        }
}
