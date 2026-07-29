<?php
/**
 * TURBO database dumper: native mysqldump.
 *
 * Streaming post-pass applies the {{HOSTWPIO_FM_PREFIX}} placeholder and strips FK constraint names, producing the same format as the PHP dumper.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Db_Dumper_Native {

        /**
         * Can this environment run the native dump?
         *
         * @param array $caps Capability map.
         * @return bool
         */
        public static function available( $caps ) {
                return ! empty( $caps['proc_open'] ) && ! empty( $caps['bin']['mysqldump'] )
                        && apply_filters( 'hostwpio_fm_native_mysqldump', true );
        }

        /**
         * Phase 1: spawn mysqldump writing to a raw file (runs between ticks).
         *
         * Returns immediately; poll with raw_status(). Credentials pass via a
         * temporary defaults file (0600, deleted after) — never on the command line.
         *
         * @param string $job_dir Job dir.
         * @param array  $caps    Capability map.
         * @param array  $options { excluded_tables: string[] }.
         * @return true|string True if spawned, error string otherwise.
         */
        public static function start( $job_dir, $caps, $options = array() ) {
                global $wpdb;

                $raw  = trailingslashit( $job_dir ) . 'db/native-raw.sql';
                $cnf  = trailingslashit( $job_dir ) . 'db/.dump.cnf';
                $pidf = trailingslashit( $job_dir ) . 'db/.dump.pid';
                wp_mkdir_p( dirname( $raw ) );

                // Temp credentials file.
                $host    = DB_HOST;
                $port    = '';
                $socket  = '';
                if ( false !== strpos( $host, ':' ) ) {
                        list( $host, $extra ) = explode( ':', DB_HOST, 2 );
                        if ( is_numeric( $extra ) ) {
                                $port = $extra;
                        } else {
                                $socket = $extra;
                        }
                }
                $cnf_body = "[client]\nuser=" . DB_USER . "\npassword=\"" . str_replace( '"', '\"', DB_PASSWORD ) . "\"\nhost=" . $host . "\n";
                if ( $port ) {
                        $cnf_body .= 'port=' . $port . "\n";
                }
                if ( $socket ) {
                        $cnf_body .= 'socket=' . $socket . "\n";
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                if ( false === file_put_contents( $cnf, $cnf_body ) ) {
                        return 'Cannot write dump credentials file.';
                }
                @chmod( $cnf, 0600 ); // phpcs:ignore

                // Table list (BASE TABLE only, prefix-filtered, exclusions applied).
                $tables = array();
                foreach ( HostWPIO_FM_Db_Dumper::tables( isset( $options['excluded_tables'] ) ? $options['excluded_tables'] : array() ) as $t ) {
                        $tables[] = $t['name'];
                }
                if ( empty( $tables ) ) {
                        return 'No tables to dump.';
                }

                $cmd = escapeshellarg( $caps['bin']['mysqldump'] )
                        . ' --defaults-extra-file=' . escapeshellarg( $cnf )
                        . ' --single-transaction --quick --no-tablespaces'
                        . ' --default-character-set=utf8mb4'
                        . ' --skip-comments --skip-lock-tables --hex-blob'
                        . ' --add-drop-table --skip-triggers'
                        . ' ' . escapeshellarg( DB_NAME );
                foreach ( $tables as $table ) {
                        $cmd .= ' ' . escapeshellarg( $table );
                }
                $cmd .= ' > ' . escapeshellarg( $raw ) . ' 2>' . escapeshellarg( $raw . '.err' )
                        . ' & echo $!';

                $pid = trim( (string) HostWPIO_FM_Prober::run( $cmd, 5 ) );
                if ( ! $pid || ! ctype_digit( $pid ) ) {
                        @unlink( $cnf ); // phpcs:ignore
                        return 'Could not spawn mysqldump.';
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                file_put_contents( $pidf, $pid );
                return true;
        }

        /**
         * Phase 1 poll: is the raw dump still being written?
         *
         * @param string $job_dir Job dir.
         * @return array { running: bool, bytes: int, error: string|null }
         */
        public static function raw_status( $job_dir ) {
                $raw  = trailingslashit( $job_dir ) . 'db/native-raw.sql';
                $pidf = trailingslashit( $job_dir ) . 'db/.dump.pid';
                $err  = $raw . '.err';

                $pid     = is_readable( $pidf ) ? trim( (string) file_get_contents( $pidf ) ) : ''; // phpcs:ignore
                $running = false;
                if ( $pid && ctype_digit( $pid ) ) {
                        // Signal 0 = existence check, portable on POSIX.
                        $running = (bool) trim( (string) HostWPIO_FM_Prober::run( 'kill -0 ' . escapeshellarg( $pid ) . ' 2>/dev/null && echo yes', 3 ) );
                }

                clearstatcache();
                $bytes = file_exists( $raw ) ? filesize( $raw ) : 0;

                $error = null;
                if ( ! $running ) {
                        $err_txt = is_readable( $err ) ? trim( (string) file_get_contents( $err ) ) : ''; // phpcs:ignore
                        // mysqldump writes warnings to stderr too; only treat as fatal when
                        // the dump produced nothing or the message smells fatal.
                        if ( $err_txt && ( 0 === $bytes || preg_match( '/error|denied|failed/i', $err_txt ) ) ) {
                                $error = 'mysqldump: ' . substr( $err_txt, 0, 300 );
                        }
                        // Cleanup credentials as soon as the process is gone.
                        @unlink( trailingslashit( $job_dir ) . 'db/.dump.cnf' ); // phpcs:ignore
                }

                return array(
                        'running' => $running,
                        'bytes'   => $bytes,
                        'error'   => $error,
                );
        }

        /**
         * Phase 2 (tick-budgeted, resumable): stream the raw dump through the placeholder/portability transform into gzipped parts.
         *
         * Cursor: { offset: int, part: int, part_bytes: int, header_done: bool }
         *
         * @param string $job_dir Job dir.
         * @param array  $cursor  Cursor.
         * @return array { cursor, complete: bool, error: string|null }
         */
        public static function transform_tick( $job_dir, $cursor ) {
                global $wpdb;
                $raw = trailingslashit( $job_dir ) . 'db/native-raw.sql';

                if ( empty( $cursor ) ) {
                        $cursor = array(
                                'offset'      => 0,
                                'part'        => 1,
                                'part_bytes'  => 0,
                                'header_done' => false,
                        );
                }

                $in = fopen( $raw, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
                if ( ! $in ) {
                        return array(
                                'cursor'   => $cursor,
                                'complete' => false,
                                'error'    => 'Cannot open raw dump.',
                        );
                }
                fseek( $in, $cursor['offset'] );

                $gz = gzopen( trailingslashit( $job_dir ) . 'db/db-' . str_pad( (string) $cursor['part'], 4, '0', STR_PAD_LEFT ) . '.sql.gz', 'ab1' );
                if ( ! $gz ) {
                        fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions
                        return array(
                                'cursor'   => $cursor,
                                'complete' => false,
                                'error'    => 'Cannot open dump part.',
                        );
                }

                if ( ! $cursor['header_done'] ) {
                        gzwrite( $gz, "-- FastMigrate dump (native)\n-- Source: " . untrailingslashit( home_url() ) . "\n-- Prefix: " . $wpdb->prefix . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n" );
                        $cursor['header_done'] = true;
                }

                $prefix = $wpdb->prefix;
                // Table-name class: letters/digits/underscore PLUS hyphen and dollar (plugins create names like `wp_litespeed-cache`).
                // Conservative (no [^`]+) so INSERT data containing backticked text can't be touched.
                $pattern = '/`' . preg_quote( $prefix, '/' ) . '([A-Za-z0-9_$\-]+)`/';

                while ( ! feof( $in ) && HostWPIO_FM_Helpers::have_time( 2.0 ) ) {
                        $line = fgets( $in, 4 * 1024 * 1024 );
                        if ( false === $line ) {
                                break;
                        }
                        $cursor['offset'] += strlen( $line );

                        // Skip mysqldump session noise we re-issue ourselves.
                        if ( 0 === strpos( $line, '/*!' ) || 0 === strpos( $line, '--' ) ) {
                                continue;
                        }

                        // Prefix → placeholder ONLY in structural statements (data lines start with '(' and are values inside INSERT).
                        if ( preg_match( '/^(DROP TABLE|CREATE TABLE|INSERT INTO|LOCK TABLES|ALTER TABLE|\/\*)/', $line )
                                || preg_match( '/^\s+(CONSTRAINT|FOREIGN KEY|REFERENCES|CHECK)/', $line ) ) {
                                $line = preg_replace( $pattern, '`' . HOSTWPIO_FM_PREFIX_PLACEHOLDER . '$1`', $line );
                                $line = preg_replace( '/CONSTRAINT\s+`[^`]+`\s+FOREIGN KEY/i', 'FOREIGN KEY', $line );
                                $line = preg_replace( '/CONSTRAINT\s+`[^`]+`\s+CHECK/i', 'CHECK', $line );
                                // Strip ZEROFILL — removed in MySQL 8.1+, still in MariaDB.
                                $line = preg_replace( '/\s+ZEROFILL\b/i', '', $line );
                        }
                        // MariaDB-ism: literal DEFAULTs on TEXT/BLOB/JSON/GEOMETRY columns
                        // (illegal on MySQL). Column definition lines start with a backtick.
                        if ( preg_match( '/^\s+`[^`]+`\s+(?:tiny|medium|long)?(?:text|blob|json|geometry|point|linestring|polygon|multipoint|multilinestring|multipolygon|geometrycollection)/i', $line ) ) {
                                $line = preg_replace( '/(\s)DEFAULT\s+(\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"[^"]*"|\d+)/i', '$1', $line, 1 );
                        }
                        if ( 0 === strpos( $line, 'LOCK TABLES' ) || 0 === strpos( $line, 'UNLOCK TABLES' ) ) {
                                continue; // Importer runs FK-checks-off; locks are noise.
                        }
                        // Strip mysqldump transaction noise — the importer manages its own.
                        if ( preg_match( '/^(SET\s+autocommit\s*=|COMMIT\s*;|START TRANSACTION\b)/i', $line ) ) {
                                continue;
                        }
                        // MySQL 8 session directives (GTID/binlog) break other servers.
                        if ( 0 === strpos( $line, 'SET @@' ) ) {
                                continue;
                        }
                        // MariaDB 11.x session variables.
                        if ( preg_match(
                                '/^(\/\*!\d+\s+)?SET\s+(?:SESSION\s+)?(?:NOTE_VERBOSITY|SESSION_TRACK_GTIDS|SESSION_TRACK_SCHEMA|SESSION_TRACK_STATE_CHANGE|SESSION_TRACK_SYSTEM_VARIABLES|ORIGINAL_COMMIT_TIMESTAMP|GTID_PURGED)\b/i',
                                $line
                        ) ) {
                                continue;
                        }

                        gzwrite( $gz, $line );
                        $cursor['part_bytes'] += strlen( $line );

                        // Rotate ONLY at a statement boundary: a multi-line statement split across two parts would be lost (importer parses parts independently).
                        // Boundary = a complete line whose last character is ";" (fgets can chunk >4MB INSERT lines).
                        $line_complete = ( "\n" === substr( $line, -1 ) );
                        $at_boundary   = $line_complete && ';' === substr( rtrim( $line ), -1 );

                        if ( $cursor['part_bytes'] >= HOSTWPIO_FM_DB_PART_BYTES && $at_boundary ) {
                                gzclose( $gz );
                                $cursor['part']++;
                                $cursor['part_bytes'] = 0;
                                $gz = gzopen( trailingslashit( $job_dir ) . 'db/db-' . str_pad( (string) $cursor['part'], 4, '0', STR_PAD_LEFT ) . '.sql.gz', 'ab1' );
                                if ( ! $gz ) {
                                        fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions
                                        return array(
                                                'cursor'   => $cursor,
                                                'complete' => false,
                                                'error'    => 'Cannot open next dump part.',
                                        );
                                }
                        }
                }

                $complete = feof( $in );
                if ( $complete ) {
                        gzwrite( $gz, "\nSET FOREIGN_KEY_CHECKS=1;\n-- HOSTWPIO_FM DUMP COMPLETE\n" );
                        @unlink( $raw ); // phpcs:ignore
                        @unlink( $raw . '.err' ); // phpcs:ignore
                        @unlink( trailingslashit( $job_dir ) . 'db/.dump.pid' ); // phpcs:ignore
                }
                gzclose( $gz );
                fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions

                return array(
                        'cursor'   => $cursor,
                        'complete' => $complete,
                        'error'    => null,
                );
        }
}
