<?php
/**
 * "Take this website live" — URL search & replace across the database.
 *
 * Rewrites every URL in the database from the temporary URL to the live
 * domain, then flushes caches and permalinks. Also usable standalone (no
 * migration job) as a plain find & replace tool, e.g. "//old.com" → "//new.com".
 *
 * Two entry points:
 *   - job-based: a destination migration finished and the replace runs as a
 *     normal background phase ('go_live' -> 'live'), driven by the tick loop.
 *   - standalone: no migration job involved; state lives in a short-lived
 *     transient and is advanced by the admin status poll. This is what keeps
 *     the tool "always available" in the sidebar.
 *
 * Both use the same serialization-safe batched replacer
 * (HostWPIO_FM_Replacer::replace_tick()) over the LIVE tables. The wp_options
 * table is processed LAST and its siteurl/home values are (re)asserted only
 * at the very end, so background processing keeps working on the temporary
 * URL for the whole run. Protected columns (passwords, hashes, tokens,
 * license keys) are never touched.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Go_Live {

        /**
         * Transient that holds the standalone (no-job) go_live record.
         */
        const STANDALONE_TRANSIENT = 'hostwpio_fm_golive';

        /**
         * All live, prefix-bearing tables (the options table LAST — its
         * siteurl/home values must flip only after everything else).
         *
         * @return string[]
         */
        public static function live_tables() {
                global $wpdb;
                $tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $tables = array_values( array_filter( (array) $tables, 'is_string' ) );
                $key    = array_search( $wpdb->options, $tables, true );
                if ( false !== $key ) {
                        unset( $tables[ $key ] );
                        $tables[] = $wpdb->options;
                }
                return array_values( $tables );
        }

        /**
         * Replacement map for the user-supplied strings.
         *
         * Deliberately LITERAL (one pair): the UI tips the user towards the
         * "//old.com" → "//new.com" form, which catches every http(s) variant
         * in a single pass. No invented scheme/www variants.
         *
         * @param string $search  Text to find.
         * @param string $replace Text to replace with.
         * @return array Map (empty when nothing to do).
         */
        public static function build_map( $search, $replace ) {
                $search  = trim( (string) $search );
                $replace = trim( (string) $replace );
                if ( '' === $search || '' === $replace || $search === $replace ) {
                        return array();
                }
                return array( $search => $replace );
        }

        /* ---------------------------------------------------------------------
         * Dry run — resumable so a large database always completes its preview.
         * ------------------------------------------------------------------- */

        /**
         * Kick off (or re-run) a dry run for the given strings.
         *
         * Stores a resumable scan cursor in the go_live record, scans one
         * time-budgeted slice immediately, and is advanced by dry_run_tick()
         * on subsequent status polls until it completes. Read-only.
         *
         * @param array  $gl      Go Live record (by reference).
         * @param string $search  Find text.
         * @param string $replace Replace text.
         * @return array|WP_Error The dry_run record.
         */
        public static function start_dry_run( &$gl, $search, $replace ) {
                $search  = trim( (string) $search );
                $replace = trim( (string) $replace );
                if ( '' === $search || '' === $replace ) {
                        return new WP_Error(
                                'hostwpio_fm_golive_empty',
                                __( 'Both the "find" and "replace" values are required.', 'fast-migrate-server-to-server' )
                        );
                }
                $gl['search']  = $search;
                $gl['replace'] = $replace;
                // A fresh dry run resets any previous run state (a stale
                // 'done'/'error' from an earlier run would otherwise keep the
                // sidebar form hidden and make the results "disappear").
                unset( $gl['status'], $gl['error'], $gl['label'], $gl['tables'], $gl['index'], $gl['replaced'], $gl['php_cursor'], $gl['started'], $gl['finished'] );

                $dry = array(
                        'status'   => 'running',
                        'search'   => $search,
                        'replace'  => $replace,
                        'tables'   => array(),
                        'total'    => 0,
                        'note'     => '',
                        'cursor'   => array(),
                        'started'  => time(),
                        'finished' => null,
                );

                if ( $search === $replace ) {
                        $dry['status']   = 'done';
                        $dry['finished'] = time();
                        $dry['note']     = __( 'The "find" and "replace" values are identical — nothing would change.', 'fast-migrate-server-to-server' );
                } else {
                        $dry['cursor'] = array( 'tables' => self::live_tables(), 'index' => 0 );
                        self::advance_php_scan( $dry, 3.0 );
                        if ( (int) $dry['cursor']['index'] >= count( $dry['cursor']['tables'] ) ) {
                                $dry['status']   = 'done';
                                $dry['finished'] = time();
                        }
                }

                $gl['dry_run'] = $dry;
                return $dry;
        }

        /**
         * Advance a running dry run by one time-budgeted slice.
         *
         * @param array $gl Go Live record (by reference).
         */
        public static function dry_run_tick( array &$gl ) {
                if ( empty( $gl['dry_run']['status'] ) || 'running' !== $gl['dry_run']['status'] ) {
                        return;
                }
                $dry = &$gl['dry_run'];
                self::advance_php_scan( $dry, 3.0 );
                if ( (int) $dry['cursor']['index'] >= count( $dry['cursor']['tables'] ) ) {
                        $dry['status']   = 'done';
                        $dry['finished'] = time();
                }
        }

        /**
         * Scan up to $budget seconds of tables, appending hits to the dry run.
         *
         * @param array $dry    Dry run record (by reference).
         * @param float $budget Seconds to spend.
         */
        private static function advance_php_scan( &$dry, $budget ) {
                $tables = isset( $dry['cursor']['tables'] ) ? $dry['cursor']['tables'] : array();
                $index  = isset( $dry['cursor']['index'] ) ? (int) $dry['cursor']['index'] : 0;
                $start  = microtime( true );
                $needle = (string) $dry['search'];

                while ( isset( $tables[ $index ] ) && ( microtime( true ) - $start ) < (float) $budget ) {
                        $count = self::count_table_hits( $tables[ $index ], $needle );
                        if ( $count > 0 ) {
                                $dry['tables'][] = array( 'name' => $tables[ $index ], 'changed' => $count );
                                $dry['total']    = (int) $dry['total'] + $count;
                        }
                        $index++;
                }
                $dry['cursor']['index'] = $index;
        }

        /**
         * Rows in one table whose text columns contain the needle (read-only).
         *
         * @param string $table  Table name (from SHOW TABLES — never user input).
         * @param string $needle Search text.
         * @return int
         */
        private static function count_table_hits( $table, $needle ) {
                global $wpdb;
                $columns = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $text    = array();
                foreach ( (array) $columns as $col ) {
                        if ( preg_match( '/char|text|blob|json/i', (string) $col['Type'] ) ) {
                                $text[] = $col['Field'];
                        }
                }
                if ( empty( $text ) ) {
                        return 0;
                }
                $like_parts = array();
                $like_args  = array();
                foreach ( $text as $col ) {
                        $like_parts[] = '%i LIKE %s';
                        $like_args[]  = $col;
                        $like_args[]  = '%' . $wpdb->esc_like( $needle ) . '%';
                }
                $sql  = 'SELECT COUNT(*) FROM %i WHERE ' . implode( ' OR ', $like_parts );
                $args = array_merge( array( $table ), $like_args );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- every identifier/value is a wpdb::prepare() placeholder above; the OR chain is built from the column COUNT only.
                return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
        }

        /* ---------------------------------------------------------------------
         * Run — one budgeted slice per call, shared by job ticks and standalone.
         * ------------------------------------------------------------------- */

        /**
         * Advance a running go_live record by one slice of tables.
         *
         * @param array $gl Go Live record (by reference). On completion the
         *                  record is finalized (status 'done') by finish().
         */
        public static function advance( array &$gl ) {
                if ( empty( $gl ) || ! in_array( $gl['status'], array( 'queued', 'running' ), true ) ) {
                        return;
                }
                if ( empty( $gl['tables'] ) ) {
                        $gl['tables']     = self::live_tables();
                        $gl['index']      = 0;
                        $gl['replaced']   = 0;
                        $gl['php_cursor'] = array();
                        $gl['started']    = time();
                        $gl['status']     = 'running';
                }

                $map = self::build_map( (string) $gl['search'], (string) $gl['replace'] );
                if ( empty( $map ) ) {
                        self::finish( $gl );
                        return;
                }

                $result = self::php_replace_tick( $gl, $map );
                if ( ! empty( $result['error'] ) ) {
                        $gl['status'] = 'error';
                        $gl['error']  = $result['error'];
                        return;
                }

                $total = max( 1, count( $gl['tables'] ) );
                $done  = min( $total, (int) $gl['index'] );
                $gl['label'] = sprintf(
                        /* translators: 1: current table 2: total tables 3: values updated */
                        __( 'Replacing URLs — table %1$d of %2$d (%3$s values updated)', 'fast-migrate-server-to-server' ),
                        min( $done + 1, $total ),
                        $total,
                        number_format_i18n( (int) $gl['replaced'] )
                );

                if ( ! empty( $result['complete'] ) ) {
                        self::finish( $gl );
                }
        }

        /**
         * PHP engine: budgeted, serialization-safe replace over the live tables.
         *
         * siteurl/home rows are skipped here (they flip last, in finish()); the
         * protected-column list (passwords/hashes/tokens) is inherited from
         * HostWPIO_FM_Replacer.
         *
         * @param array $gl  Go Live record (by reference).
         * @param array $map Replacement map.
         * @return array { replaced: int, complete: bool, error: string|null }
         */
        private static function php_replace_tick( &$gl, $map ) {
                global $wpdb;
                $skip = function ( $table, $row ) use ( $wpdb ) {
                        if ( $table === $wpdb->options && isset( $row['option_name'] ) ) {
                                return in_array( (string) $row['option_name'], array( 'siteurl', 'home' ), true );
                        }
                        return false;
                };
                $result = HostWPIO_FM_Replacer::replace_tick(
                        isset( $gl['php_cursor'] ) && is_array( $gl['php_cursor'] ) ? $gl['php_cursor'] : array(),
                        $map,
                        $gl['tables'],
                        $skip
                );
                $gl['php_cursor'] = $result['cursor'];
                $gl['index']      = isset( $result['cursor']['table_index'] ) ? (int) $result['cursor']['table_index'] : 0;
                return array(
                        'replaced' => (int) $result['replaced'],
                        'complete' => ! empty( $result['complete'] ),
                        'error'    => ! empty( $result['error'] ) ? (string) $result['error'] : null,
                );
        }

        /**
         * Finalize a completed go_live: flip siteurl/home, flush caches,
         * record the live domain, and mark the record done.
         *
         * @param array $gl Go Live record (by reference).
         */
        public static function finish( array &$gl ) {
                $gl['status']   = 'done';
                $gl['finished'] = time();

                $url_changed = self::ensure_siteurl_home( (string) $gl['search'], (string) $gl['replace'] );
                self::flush_cache();

                $domain = trim( (string) $gl['replace'] );
                update_option(
                        HOSTWPIO_FM_GO_LIVE_OPT_LIVE,
                        array(
                                'domain' => $domain,
                                'at'     => time(),
                        ),
                        false
                );

                // The site's URL changed: hand the browser to the NEW siteurl's
                // login (computed after the update + cache flush), so the user
                // lands on the live domain instead of a stale temporary-URL login.
                $gl['url_changed'] = (bool) $url_changed;
                $gl['login_url']   = $url_changed ? wp_login_url( admin_url( 'admin.php?page=' . HOSTWPIO_FM_ADMIN_SLUG ) ) : null;

                $gl['label'] = sprintf(
                        /* translators: %s: live domain */
                        __( 'This site is now live at %s. Point your domain’s DNS to this server — once propagation finishes, your domain will serve this site.', 'fast-migrate-server-to-server' ),
                        $domain
                );
        }

        /**
         * Re-point siteurl/home to the live value, but ONLY if their current
         * database value still contains the search string. Idempotent.
         *
         * @param string $search  Find text.
         * @param string $replace Replace text.
         * @return bool True if either value actually changed.
         */
        private static function ensure_siteurl_home( $search, $replace ) {
                if ( '' === $search || '' === $replace ) {
                        return false;
                }
                $changed = false;
                global $wpdb;
                foreach ( array( 'siteurl', 'home' ) as $opt ) {
                        // Read FRESH from the database — a bulk replace above can
                        // leave the object-cache copy stale.
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        $row = $wpdb->get_row( $wpdb->prepare( "SELECT option_id, option_value FROM {$wpdb->options} WHERE option_name = %s", $opt ) );
                        if ( ! $row ) {
                                continue;
                        }
                        $val = (string) $row->option_value;
                        if ( '' === $val || false === strpos( $val, $search ) ) {
                                continue;
                        }
                        update_option( $opt, str_replace( $search, $replace, $val ) );
                        $changed = true;
                }
                return $changed;
        }

        /**
         * Flush the object cache and regenerate permalinks for the new domain.
         */
        private static function flush_cache() {
                wp_cache_flush();
                global $wp_rewrite;
                if ( $wp_rewrite instanceof WP_Rewrite ) {
                        $wp_rewrite->init();
                }
                flush_rewrite_rules();
        }

        /* ---------------------------------------------------------------------
         * "Live" record
         * ------------------------------------------------------------------- */

        /**
         * The recorded live record, or null when the site is not marked live.
         *
         * @return array|null { domain: string, at: int }
         */
        public static function live_record() {
                $rec = get_option( HOSTWPIO_FM_GO_LIVE_OPT_LIVE );
                return is_array( $rec ) ? $rec : null;
        }

        /**
         * Remove the live record (rollback, reset, or a fresh migration).
         */
        public static function clear_live_record() {
                delete_option( HOSTWPIO_FM_GO_LIVE_OPT_LIVE );
        }

        /* ---------------------------------------------------------------------
         * Standalone persistence (no migration job — the sidebar tool)
         * ------------------------------------------------------------------- */

        /**
         * Read the standalone go_live record (transient), or null.
         *
         * @return array|null
         */
        public static function standalone_get() {
                $gl = get_transient( self::STANDALONE_TRANSIENT );
                return is_array( $gl ) ? $gl : null;
        }

        /**
         * Persist the standalone go_live record. TTL is refreshed on every
         * write, so an active scan/replace keeps itself alive across polls.
         *
         * @param array $gl Go Live record.
         */
        public static function standalone_set( array $gl ) {
                set_transient( self::STANDALONE_TRANSIENT, $gl, 2 * HOUR_IN_SECONDS );
        }

        /**
         * Drop the standalone record (start-over / fresh run).
         */
        public static function standalone_clear() {
                delete_transient( self::STANDALONE_TRANSIENT );
        }
}
