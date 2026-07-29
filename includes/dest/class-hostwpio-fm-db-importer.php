<?php
/**
 * Streaming SQL importer: reads gzipped dump parts, imports into temp-prefixed
 * tables ({HOSTWPIO_FM_TMP_PREFIX}{dest_prefix}...). Statement tokenizer respects
 * quotes/escapes. Fully resumable: cursor = (part index, byte offset).
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Db_Importer {

        /**
         * Import a slice within the time budget.
         *
         * Cursor: { part: int, offset: int (uncompressed bytes consumed), stmts: int }
         *
         * @param string   $job_dir  Job dir.
         * @param array    $manifest Manifest.
         * @param array    $cursor   Cursor.
         * @return array { cursor, complete: bool, error: string|null, stmts: int }
         */
        public static function import_tick( $job_dir, $manifest, $cursor ) {
                global $wpdb;

                $conn_before = HostWPIO_FM_Helpers::connection_identity( $wpdb );
                $result      = self::import_tick_inner( $job_dir, $manifest, $cursor );

                // Commit the tick's transaction on EVERY exit path; committing
                // keeps cursor state consistent with what's actually in the DB.
                // If the connection was silently recycled between the last
                // statement checked inside import_tick_inner() and here (a
                // narrow window, but not zero — see connection_identity()'s
                // docblock), this COMMIT would silently no-op on a NEW,
                // transaction-less connection instead of committing anything.
                // The cursor returned in that case is already rewound to
                // tick-entry by import_tick_inner()'s own identity check, so
                // there is nothing to lose here either way — this is just
                // making sure a fresh connection is left in a clean state for
                // the next tick instead of an unknown one.
                // phpcs:disable WordPress.DB.DirectDatabaseQuery
                $wpdb->query( 'COMMIT' );
                $wpdb->query( 'SET autocommit = 1' );
                // phpcs:enable
                if ( null !== $conn_before && HostWPIO_FM_Helpers::connection_identity( $wpdb ) !== $conn_before ) {
                        HostWPIO_FM_Logger::log( $job_dir, 'warn', 'Database connection was recycled right at the end of an import batch — resuming safely next tick.' );
                }

                return $result;
        }

        /**
         * Inner tick body (see import_tick for the transaction wrapper).
         *
         * @param string $job_dir  Job dir.
         * @param array  $manifest Manifest.
         * @param array  $cursor   Cursor.
         * @return array
         */
        private static function import_tick_inner( $job_dir, $manifest, $cursor ) {
                global $wpdb;

                $db_parts = array();
                foreach ( $manifest['archives'] as $archive ) {
                        if ( 'db' === $archive['component'] ) {
                                $db_parts[] = $archive['name'];
                        }
                }
                sort( $db_parts );

                if ( empty( $cursor ) ) {
                        $cursor = array(
                                'part'   => 0,
                                'offset' => 0,
                                'stmts'  => 0,
                                'stall'  => 0,
                        );
                }
                $progress_marker = $cursor['part'] . ':' . $cursor['offset'];

                // Snapshot of the cursor at tick entry: this tick's whole run
                // happens inside ONE transaction (see below), so if the
                // connection drops mid-tick everything since START TRANSACTION
                // is gone regardless of how far the in-memory $cursor advanced.
                // On a detected connection loss we rewind to this snapshot and
                // let the (idempotent — DROP TABLE IF EXISTS / tolerated
                // duplicate-key) statements replay next tick instead of
                // reporting data loss as a fatal SQL error.
                $tick_entry_cursor = $cursor;

                if ( empty( $db_parts ) ) {
                        return array(
                                'cursor'   => $cursor,
                                'complete' => true,
                                'error'    => null,
                                'stmts'    => 0,
                        );
                }

                // Session tuning (best effort) + one transaction per tick: batching
                // commits is one of the biggest import-speed wins available.
                // phpcs:disable WordPress.DB.DirectDatabaseQuery
                $wpdb->query( 'SET SESSION foreign_key_checks = 0' );
                $wpdb->query( 'SET SESSION unique_checks = 0' );
                $wpdb->query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
                $wpdb->query( 'SET autocommit = 0' );
                $wpdb->query( 'START TRANSACTION' );
                // phpcs:enable

                // Fingerprint of the connection THIS transaction lives on. If a
                // later query's connection identity differs from this, core
                // silently reconnected mid-tick — see
                // HostWPIO_FM_Helpers::is_connection_lost_error()'s docblock:
                // that reconnect is invisible (empty last_error, query()
                // reports success) and silently drops every uncommitted
                // statement since START TRANSACTION above.
                $conn_id = HostWPIO_FM_Helpers::connection_identity( $wpdb );

                $tmp_prefix = HOSTWPIO_FM_TMP_PREFIX . $wpdb->prefix;

                while ( $cursor['part'] < count( $db_parts ) && HostWPIO_FM_Helpers::have_time( 2.0 ) ) {
                        $path = HostWPIO_FM_Puller::local_path( $job_dir, $db_parts[ $cursor['part'] ] );
                        $gz   = gzopen( $path, 'rb' );
                        if ( ! $gz ) {
                                return array(
                                        'cursor'   => $cursor,
                                        'complete' => false,
                                        'error'    => 'Cannot open dump part: ' . basename( $path ),
                                        'stmts'    => $cursor['stmts'],
                                );
                        }

                        // Seek to resume offset (uncompressed). gzseek is supported for read mode.
                        if ( $cursor['offset'] > 0 ) {
                                gzseek( $gz, $cursor['offset'] );
                        }

                        // Cross-part bridge: a statement that straddles two parts
                        // is carried over and prepended to this part's stream instead
                        // of stalling the import. carry_len keeps the file-offset
                        // accounting honest (carried bytes are not part of THIS file).
                        $buffer      = isset( $cursor['carry'] ) ? (string) $cursor['carry'] : '';
                        $carry_len   = strlen( $buffer );
                        $carry_input = $buffer; // Kept verbatim for budget-exhausted resume.
                        unset( $cursor['carry'] );
                        $eof  = false;
                        $scan = array(
                                'pos' => 0,
                                'str' => false,
                                'com' => false,
                        );

                        while ( HostWPIO_FM_Helpers::have_time( 2.0 ) ) {
                                $stmt = self::next_statement( $gz, $buffer, $eof, $scan );
                                if ( null === $stmt ) {
                                        break; // EOF or need more data.
                                }

                                $sql = str_replace( HOSTWPIO_FM_PREFIX_PLACEHOLDER, $tmp_prefix, $stmt['sql'] );
                                // Comments may precede a statement (dump header); strip them,
                                // never skip the whole statement.
                                $exec = self::strip_leading_comments( $sql );
                                // Cross-engine collation compatibility (MySQL 8 → MariaDB etc.).
                                $exec = self::fix_collations( $exec );

                                $trimmed = trim( $exec );
                                // Skip empty or semicolon-only statements that some dump tools
                                // emit between real statements — executing them produces a
                                // confusing "near '' at line 1" syntax error.
                                if ( '' === $trimmed || ';' === $trimmed ) {
                                        continue;
                                }

                                // Not a wpdb::prepare() candidate: $exec is a COMPLETE,
                                // self-contained SQL statement parsed out of the source's
                                // own SQL dump file (produced by this same plugin's
                                // HostWPIO_FM_Db_Dumper on the source side, transferred
                                // over the HMAC-authenticated channel, and checksum-
                                // verified against the signed manifest before import ever
                                // starts — see HostWPIO_FM_Puller). It is never built from
                                // request input, admin-entered text, or any other untrusted
                                // source; prepare() has no placeholder to bind here because
                                // there is nothing dynamic being inserted INTO the
                                // statement — the whole statement already exists,
                                // byte-for-byte, in the trusted dump.
                                // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- see comment above: $exec is a complete, pre-verified statement from the trusted dump, not built from any input.
                                $ok = $wpdb->query( $exec );

                                // IDENTITY CHECK FIRST, before looking at $ok/last_error: a
                                // silent mid-tick reconnect (see connection_identity()'s
                                // docblock — proven with a real forced connection kill) makes
                                // $wpdb->query() return a truthy result with an EMPTY
                                // last_error on the retried statement, so the false-branch
                                // below would never even see it. If the connection identity
                                // changed, every statement since this tick's START
                                // TRANSACTION silently vanished regardless of what $ok says.
                                if ( HostWPIO_FM_Helpers::connection_identity( $wpdb ) !== $conn_id ) {
                                        $reconnects = isset( $tick_entry_cursor['reconnects'] ) ? $tick_entry_cursor['reconnects'] : 0;
                                        if ( $reconnects >= 5 ) {
                                                gzclose( $gz );
                                                return array(
                                                        'cursor'   => $tick_entry_cursor,
                                                        'complete' => false,
                                                        'error'    => 'Database connection kept dropping during import — retried ' . $reconnects . ' times. Check the destination host\'s MySQL stability/connection limits, then re-run.',
                                                        'stmts'    => $tick_entry_cursor['stmts'],
                                                );
                                        }
                                        gzclose( $gz );
                                        $tick_entry_cursor['reconnects'] = $reconnects + 1;
                                        HostWPIO_FM_Logger::log( $job_dir, 'warn', 'Database connection was silently recycled mid-import by the host — resuming this batch next tick (nothing was lost; work since the last save point is simply redone).' );
                                        // Core already reconnected on its own to retry the
                                        // statement above; just re-apply our session tuning so
                                        // the NEXT tick starts clean instead of inheriting
                                        // whatever defaults the fresh connection has.
                                        HostWPIO_FM_Helpers::reconnect_db( $wpdb );
                                        return array(
                                                'cursor'   => $tick_entry_cursor,
                                                'complete' => false,
                                                'error'    => null,
                                                'stmts'    => $tick_entry_cursor['stmts'],
                                        );
                                }

                                if ( false === $ok ) {
                                        $err = $wpdb->last_error;

                                        // Connection dropped mid-statement and the RETRY itself
                                        // also failed (errno 2013/broken pipe — see
                                        // is_connection_lost_error()'s docblock for why this is
                                        // separate from the identity check above, which catches
                                        // the far more common case where the retry succeeds
                                        // silently). Bounded by 'reconnects' so a genuinely dead
                                        // DB still fails loudly instead of retrying forever.
                                        if ( HostWPIO_FM_Helpers::is_connection_lost_error( $err ) ) {
                                                $reconnects = isset( $tick_entry_cursor['reconnects'] ) ? $tick_entry_cursor['reconnects'] : 0;
                                                if ( $reconnects >= 5 ) {
                                                        gzclose( $gz );
                                                        return array(
                                                                'cursor'   => $tick_entry_cursor,
                                                                'complete' => false,
                                                                'error'    => 'Database connection kept dropping during import (' . $err . ') — retried ' . $reconnects . ' times. Check the destination host\'s MySQL stability/connection limits, then re-run.',
                                                                'stmts'    => $tick_entry_cursor['stmts'],
                                                        );
                                                }
                                                gzclose( $gz );
                                                $tick_entry_cursor['reconnects'] = $reconnects + 1;
                                                if ( HostWPIO_FM_Helpers::reconnect_db( $wpdb ) ) {
                                                        HostWPIO_FM_Logger::log( $job_dir, 'warn', 'Database connection dropped mid-import (' . $err . ') — reconnected, resuming this batch next tick.' );
                                                } else {
                                                        HostWPIO_FM_Logger::log( $job_dir, 'warn', 'Database connection dropped mid-import (' . $err . ') — reconnect not yet possible, will retry next tick.' );
                                                }
                                                return array(
                                                        'cursor'   => $tick_entry_cursor,
                                                        'complete' => false,
                                                        'error'    => null,
                                                        'stmts'    => $tick_entry_cursor['stmts'],
                                                );
                                        }

                                        // Tolerate idempotency artifacts (duplicate key from a re-run
                                        // statement). Tolerate cross-engine session-variable drift:
                                        // the source's mysqldump may emit SET statements for variables
                                        // the destination engine doesn't recognize. These are
                                        // session-state noise — data INSERTs and CREATE TABLEs are
                                        // unaffected.
                                        if ( false !== stripos( $err, 'Duplicate entry' )
                                                || self::is_session_var_drift_error( $err ) ) {
                                                if ( self::is_session_var_drift_error( $err ) ) {
                                                        if ( ! isset( $cursor['skipped_session_vars'] ) ) {
                                                                $cursor['skipped_session_vars'] = array();
                                                        }
                                                        if ( count( $cursor['skipped_session_vars'] ) < 10 ) {
                                                                $cursor['skipped_session_vars'][] = substr( $err, 0, 200 );
                                                        }
                                                }
                                                // Fall through: increment cursor and continue.
                                        } else {
                                                gzclose( $gz );
                                                return array(
                                                        'cursor'   => $cursor,
                                                        'complete' => false,
                                                        'error'    => 'SQL error: ' . $err . ' — near statement #' . $cursor['stmts'],
                                                        'stmts'    => $cursor['stmts'],
                                                );
                                        }
                                }

                                        // Offset accounting: carried bytes belong to the PREVIOUS
                                        // part's file, not this one.
                                if ( $carry_len > 0 ) {
                                        $from_carry        = min( $carry_len, $stmt['consumed'] );
                                        $carry_len        -= $from_carry;
                                        $cursor['offset'] += $stmt['consumed'] - $from_carry;
                                } else {
                                        $cursor['offset'] += $stmt['consumed'];
                                }
                                $cursor['stmts']++;
                        }

                        // End of part when EOF is reached and only comments/whitespace remain
                        // (e.g. the trailing "-- HOSTWPIO_FM DUMP COMPLETE" marker).
                        $at_eof = $eof && self::only_comments_left( $buffer );
                        gzclose( $gz );

                        if ( $at_eof ) {
                                $cursor['part']++;
                                $cursor['offset'] = 0;
                        } elseif ( $eof && '' !== trim( $buffer ) && $cursor['part'] < count( $db_parts ) - 1 ) {
                                // EOF with an unterminated statement and MORE parts remaining:
                                // the statement straddles the part boundary. Carry the residue
                                // into the next part instead of stalling/losing it.
                                $cursor['carry']  = $buffer;
                                $cursor['part']++;
                                $cursor['offset'] = 0;
                        } else {
                                // Budget exhausted mid-part: if a carried statement is still
                                // unconsumed, re-save it so the resume doesn't lose it.
                                if ( $carry_len > 0 && '' !== $carry_input ) {
                                        $cursor['carry'] = $carry_input;
                                }
                                break;
                        }
                }

                $complete = ( $cursor['part'] >= count( $db_parts ) );

                // Stall guard: a tick that makes zero progress means the parser cannot
                // advance (corrupt dump, truncated part). Fail loudly, never hang.
                if ( ! $complete ) {
                        if ( $progress_marker === $cursor['part'] . ':' . $cursor['offset'] ) {
                                $cursor['stall'] = isset( $cursor['stall'] ) ? $cursor['stall'] + 1 : 1;
                                if ( $cursor['stall'] >= 3 ) {
                                        return array(
                                                'cursor'   => $cursor,
                                                'complete' => false,
                                                'error'    => 'Import stalled in part ' . ( $cursor['part'] + 1 ) . ' at byte ' . $cursor['offset'] . ' — the dump may be corrupted. Re-run the migration.',
                                                'stmts'    => $cursor['stmts'],
                                        );
                                }
                        } else {
                                $cursor['stall'] = 0;
                        }
                }

                return array(
                        'cursor'   => $cursor,
                        'complete' => $complete,
                        'error'    => null,
                        'stmts'    => $cursor['stmts'],
                );
        }

        /**
         * Read the next complete SQL statement from the stream.
         *
         * Tokenizer: tracks single-quote strings with backslash escapes; statements
         * end at ';' outside strings/comments. Scan state persists across reads so
         * the buffer is never re-scanned from position 0 (O(n) total).
         *
         * @param resource $gz     Gzip handle.
         * @param string   $buffer Carry buffer (by ref).
         * @param bool     $eof    EOF flag (by ref).
         * @param array    $scan   Scan state { pos, str, com } (by ref).
         * @return array|null { sql: string, consumed: int } or null when no full statement available.
         */
        private static function next_statement( $gz, &$buffer, &$eof, &$scan ) {
                $read_size = 256 * 1024;

                while ( true ) {
                        $pos = self::find_statement_end( $buffer, $scan );
                        if ( false !== $pos ) {
                                $sql      = substr( $buffer, 0, $pos + 1 );
                                $consumed = $pos + 1;
                                // Eat trailing newline(s) so offsets stay aligned.
                                while ( isset( $buffer[ $consumed ] ) && ( "\n" === $buffer[ $consumed ] || "\r" === $buffer[ $consumed ] ) ) {
                                        $consumed++;
                                }
                                $buffer = substr( $buffer, $consumed );
                                $scan   = array(
                                        'pos' => 0,
                                        'str' => false,
                                        'com' => false,
                                );
                                return array(
                                        'sql'      => $sql,
                                        'consumed' => $consumed,
                                );
                        }

                        if ( $eof ) {
                                return null;
                        }
                        $chunk = gzread( $gz, $read_size );
                        if ( false === $chunk || '' === $chunk ) {
                                $eof = true;
                                return null;
                        }
                        $buffer .= $chunk;

                        // Safety: a single statement larger than 64 MB means something is wrong.
                        if ( strlen( $buffer ) > 64 * 1024 * 1024 ) {
                                $eof = true;
                                return null;
                        }
                }
        }

        /**
         * Find the index of the statement-terminating semicolon, or false.
         *
         * Resumes from $scan and updates it, so growing the buffer never causes
         * a rescan of already-inspected bytes.
         *
         * @param string $sql  Buffer.
         * @param array  $scan Scan state { pos: int, str: bool, com: bool } (by ref).
         * @return int|false
         */
        private static function find_statement_end( $sql, &$scan ) {
                $len        = strlen( $sql );
                $i          = $scan['pos'];
                $in_string  = $scan['str'];
                $in_comment = $scan['com'];

                for ( ; $i < $len; $i++ ) {
                        $ch = $sql[ $i ];

                        if ( $in_comment ) {
                                if ( "\n" === $ch ) {
                                        $in_comment = false;
                                }
                                continue;
                        }

                        if ( $in_string ) {
                                if ( '\\' === $ch ) {
                                        if ( $i + 1 >= $len ) {
                                                break; // Escape spans chunk boundary; need more data.
                                        }
                                        $i++; // Skip escaped char.
                                        continue;
                                }
                                if ( "'" === $ch ) {
                                        if ( $i + 1 >= $len ) {
                                                break; // Possible doubled quote at boundary; need more data.
                                        }
                                        // '' is an escaped quote inside strings in MySQL dumps too.
                                        if ( "'" === $sql[ $i + 1 ] ) {
                                                $i++;
                                                continue;
                                        }
                                        $in_string = false;
                                }
                                continue;
                        }

                        if ( "'" === $ch ) {
                                $in_string = true;
                                continue;
                        }
                        if ( '-' === $ch && ( 0 === $i || "\n" === $sql[ $i - 1 ] ) ) {
                                if ( $i + 1 >= $len ) {
                                        break; // Might be '--' split across chunks; need more data.
                                }
                                if ( '-' === $sql[ $i + 1 ] ) {
                                        $in_comment = true;
                                        continue;
                                }
                        }
                        if ( ';' === $ch ) {
                                $scan = array(
                                        'pos' => $i,
                                        'str' => false,
                                        'com' => false,
                                );
                                return $i;
                        }
                }

                $scan = array(
                        'pos' => $i,
                        'str' => $in_string,
                        'com' => $in_comment,
                );
                return false;
        }

        /**
         * Downgrade collations/charsets the destination server doesn't support.
         *
         * Only applied to CREATE TABLE statements; data is unaffected.
         *
         * @param string $sql Statement.
         * @return string
         */
        private static function fix_collations( $sql ) {
                $stripped = ltrim( $sql );
                if ( 0 !== stripos( $stripped, 'CREATE TABLE' ) && 0 !== stripos( $stripped, 'ALTER TABLE' ) ) {
                        return $sql;
                }
                // Strip named FK constraints — constraint names are database-wide
                // unique and collide with the live tables' constraints (errno 121).
                $sql = preg_replace( '/CONSTRAINT\s+`[^`]+`\s+FOREIGN KEY/i', 'FOREIGN KEY', $sql );

                // Strip named CHECK constraints — MySQL 8.1+ enforces CHECK
                // constraint names as database-wide unique.
                $sql = preg_replace( '/CONSTRAINT\s+`[^`]+`\s+CHECK/i', 'CHECK', $sql );

                // Strip ZEROFILL — removed in MySQL 8.1+, still in MariaDB.
                $sql = preg_replace( '/\s+ZEROFILL\b/i', '', $sql );

                // MariaDB -> MySQL: MariaDB permits literal DEFAULTs on TEXT/BLOB/JSON/
                // GEOMETRY columns; MySQL rejects them at CREATE TABLE. Strip the
                // literal default (DEFAULT NULL stays — it is legal everywhere).
                // Data is unaffected: INSERTs carry values.
                $sql = preg_replace_callback(
                        '/^(\s*`[^`]+`\s+(?:tiny|medium|long)?(?:text|blob|json|geometry|point|linestring|polygon|multipoint|multilinestring|multipolygon|geometrycollection)[^,\n]*?)\s+DEFAULT\s+(\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"[^"]*"|\d+)/im',
                        function ( $m ) {
                                return $m[1];
                        },
                        $sql
                );
                static $supports_0900 = null;
                if ( null === $supports_0900 ) {
                        global $wpdb;
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        $supports_0900 = (bool) $wpdb->get_var( "SHOW COLLATION LIKE 'utf8mb4_0900_ai_ci'" );
                }
                if ( ! $supports_0900 ) {
                        $sql = preg_replace( '/utf8mb4_0900_\w+/i', 'utf8mb4_unicode_ci', $sql );
                }
                return $sql;
        }

        /**
         * Whether a $wpdb->last_error string describes a cross-engine
         * session-variable mismatch — the source's mysqldump emitted a SET
         * for a variable the destination's MySQL/MariaDB engine doesn't
         * recognize (or doesn't accept the value supplied).
         *
         * Both classes are session-state noise with zero impact on actual
         * table data or INSERT contents — skipping the offending SET and
         * continuing the import is always safe.
         *
         * @param string $err Error string from $wpdb->last_error.
         * @return bool
         */
        private static function is_session_var_drift_error( $err ) {
                if ( ! is_string( $err ) || '' === $err ) {
                        return false;
                }
                // MariaDB-style: "Variable 'X' can't be set to the value of 'Y'"
                if ( preg_match( '/Variable\s+\'[^\']+\'\s+can\'t\s+be\s+set\s+to\s+the\s+value\s+of/i', $err ) ) {
                        return true;
                }
                // MySQL-style: "Unknown system variable 'X'"
                if ( false !== stripos( $err, 'Unknown system variable' ) ) {
                        return true;
                }
                // Older MySQL/MariaDB-style: "Unknown variable 'X'"
                if ( false !== stripos( $err, 'Unknown variable' ) ) {
                        return true;
                }
                return false;
        }

        /**
         * Strip leading "--" comment lines from a statement blob.
         *
         * @param string $sql Statement (may start with comment lines).
         * @return string
         */
        private static function strip_leading_comments( $sql ) {
                $lines = explode( "\n", $sql );
                $keep  = array();
                $body  = false;
                foreach ( $lines as $line ) {
                        if ( ! $body && ( '' === trim( $line ) || 0 === strpos( ltrim( $line ), '--' ) ) ) {
                                continue;
                        }
                        $body   = true;
                        $keep[] = $line;
                }
                return implode( "\n", $keep );
        }

        /**
         * Whether a residual buffer contains only comments/whitespace.
         *
         * @param string $buffer Residue at EOF.
         * @return bool
         */
        private static function only_comments_left( $buffer ) {
                foreach ( explode( "\n", $buffer ) as $line ) {
                        $line = trim( $line );
                        if ( '' !== $line && 0 !== strpos( $line, '--' ) ) {
                                return false;
                        }
                }
                return true;
        }

        /**
         * List imported temp tables.
         *
         * @return string[]
         */
        public static function temp_tables() {
                global $wpdb;
                $like = $wpdb->esc_like( HOSTWPIO_FM_TMP_PREFIX . $wpdb->prefix ) . '%';
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                return $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
        }

        /**
         * Drop all temp tables (abort path).
         *
         * @return bool Done within budget.
         */
        public static function drop_temp_tables() {
                global $wpdb;
                $tables = self::temp_tables();
                if ( empty( $tables ) ) {
                        return true;
                }
                // FK checks OFF: imported tables can carry foreign keys
                // referencing each other — drop order must not matter.
                // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
                $wpdb->query( 'SET SESSION foreign_key_checks = 0' );
                // Batch all temp-table drops into ONE query instead of one per
                // table. Individual DROPs caused 2+ minute hangs on shared hosts
                // with hundreds of temp tables (same pattern as purge_rollback_data).
                if ( ! HostWPIO_FM_Helpers::have_time( 5.0 ) ) {
                        $wpdb->query( 'SET SESSION foreign_key_checks = 1' );
                        return false;
                }
                HostWPIO_FM_Helpers::drop_tables( $wpdb, $tables );
                $wpdb->query( 'SET SESSION foreign_key_checks = 1' );
                // phpcs:enable
                return true;
        }
}
