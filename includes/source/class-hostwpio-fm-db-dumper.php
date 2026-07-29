<?php
/**
 * Batched, resumable database dumper → gzipped SQL parts.
 *
 * Table names are written with the {{HOSTWPIO_FM_PREFIX}} placeholder so the
 * destination can map prefixes safely.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Db_Dumper {

        const ROWS_PER_PAGE   = 5000;
        const ROWS_PER_INSERT = 250;

        /**
         * List tables to dump (site prefix only), with PK info for keyset paging.
         *
         * @param string[] $excluded_tables Table names (unprefixed or full) to skip.
         * @return array[] { name, rows, pk (string|null) }
         */
        public static function tables( $excluded_tables = array() ) {
                global $wpdb;
                $like = $wpdb->esc_like( $wpdb->prefix ) . '%';
                // BASE TABLE only — views can't be prefix-remapped and would break import.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $names = $wpdb->get_col(
                        $wpdb->prepare(
                                'SELECT TABLE_NAME FROM information_schema.TABLES
                                 WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s AND TABLE_TYPE = %s
                                 ORDER BY TABLE_NAME',
                                $wpdb->dbname ? $wpdb->dbname : DB_NAME,
                                $like,
                                'BASE TABLE'
                        )
                );
                if ( empty( $names ) ) {
                        // information_schema unavailable (rare lockdowns): fallback.
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        $names = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
                }
                $tables = array();

                foreach ( $names as $name ) {
                        $unprefixed = substr( $name, strlen( $wpdb->prefix ) );
                        if ( in_array( $name, $excluded_tables, true ) || in_array( $unprefixed, $excluded_tables, true ) ) {
                                continue;
                        }
                        // Other-site tables in a former-multisite DB (wp_2_posts etc.) match prefix; keep for full clone semantics.
                        // Table name is a real schema identifier (from information_schema /
                        // SHOW TABLES above, never user input), passed as a %i placeholder
                        // argument to wpdb::prepare() (WP 6.2+, this plugin's minimum).
                        $pk = null;
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        $cols = $wpdb->get_results( $wpdb->prepare( "SHOW KEYS FROM %i WHERE Key_name = 'PRIMARY'", $name ), ARRAY_A );
                        if ( $cols && 1 === count( $cols ) ) {
                                $pk = $cols[0]['Column_name']; // Single-column PK → keyset paging.
                        }
                        // Binary columns must be hex-encoded or BLOBs corrupt on import (charset coercion eats invalid-UTF8 bytes).
                        $bin = array();
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        $columns = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $name ), ARRAY_A );
                        foreach ( (array) $columns as $col ) {
                                if ( preg_match( '/binary|blob|bit\b/i', $col['Type'] ) ) {
                                        $bin[] = $col['Field'];
                                }
                        }

                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        $rows     = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $name ) );
                        $tables[] = array(
                                'name' => $name,
                                'rows' => $rows,
                                'pk'   => $pk,
                                'bin'  => $bin,
                        );
                }
                return $tables;
        }

        /**
         * Dump a slice of the database within the time budget.
         *
         * Cursor: {
         *   tables: array (from self::tables(), set on first call),
         *   table_index: int, last_pk: mixed|null, offset: int,
         *   part: int, part_bytes: int, header_done: bool, rows_done: int
         * }
         *
         * @param string $job_dir Job dir.
         * @param array  $cursor  Cursor.
         * @param array  $options { excluded_tables: string[] }.
         * @return array { cursor, complete: bool, warnings: string[] }
         */
        public static function dump_tick( $job_dir, $cursor, $options = array() ) {
                global $wpdb;
                $warnings = array();

                if ( empty( $cursor ) ) {
                        $cursor = array(
                                'tables'      => self::tables( isset( $options['excluded_tables'] ) ? $options['excluded_tables'] : array() ),
                                'table_index' => 0,
                                'last_pk'     => null,
                                'offset'      => 0,
                                'part'        => 1,
                                'part_bytes'  => 0,
                                'header_done' => false,
                                'rows_done'   => 0,
                        );
                        wp_mkdir_p( trailingslashit( $job_dir ) . 'db' );
                }

                $gz = self::open_part( $job_dir, $cursor['part'] );
                if ( ! $gz ) {
                        return array(
                                'cursor'   => $cursor,
                                'complete' => false,
                                'warnings' => array( 'Cannot open SQL dump part for writing.' ),
                        );
                }

                if ( ! $cursor['header_done'] ) {
                        gzwrite( $gz, self::header() );
                        $cursor['header_done'] = true;
                }

                while ( $cursor['table_index'] < count( $cursor['tables'] ) && HostWPIO_FM_Helpers::have_time( 2.0 ) ) {
                        $table = $cursor['tables'][ $cursor['table_index'] ];
                        $tname = $table['name'];
                        $ph    = self::placeholder_name( $tname );

                        // New table → write DROP + CREATE.
                        if ( null === $cursor['last_pk'] && 0 === $cursor['offset'] ) {
                                // Table name is a real schema identifier (never user input),
                                // passed as a %i placeholder argument (WP 6.2+, this
                                // plugin's minimum) rather than manually backtick-escaped.
                                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                                $create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $tname ), ARRAY_N );
                                if ( ! $create || empty( $create[1] ) ) {
                                        $warnings[] = 'Could not read structure of ' . $tname . '; table skipped.';
                                        $cursor['table_index']++;
                                        continue;
                                }
                                $create_sql = preg_replace(
                                        '/^CREATE TABLE `' . preg_quote( $tname, '/' ) . '`/',
                                        'CREATE TABLE `' . $ph . '`',
                                        $create[1]
                                );
                                $create_sql = self::portable_create( $create_sql );
                                gzwrite( $gz, "DROP TABLE IF EXISTS `{$ph}`;\n{$create_sql};\n\n" );
                        }

                        // Dump rows.
                        $pk   = $table['pk'];
                        $done = false;

                        while ( HostWPIO_FM_Helpers::have_time( 2.0 ) ) {
                                // Table/PK names are real schema identifiers (never user
                                // input), passed as %i placeholder arguments to
                                // wpdb::prepare() (WP 6.2+, this plugin's minimum) rather
                                // than manually backtick-escaped and interpolated.
                                if ( $pk ) {
                                        if ( null === $cursor['last_pk'] ) {
                                                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                                                $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY %i LIMIT %d', $tname, $pk, self::ROWS_PER_PAGE ), ARRAY_A );
                                        } else {
                                                // ARRAY_A directly — never round-trip rows through JSON (corrupts binary/non-UTF8 bytes).
                                                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                                                $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i > %s ORDER BY %i LIMIT %d', $tname, $pk, $cursor['last_pk'], $pk, self::ROWS_PER_PAGE ), ARRAY_A );
                                        }
                                } else {
                                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                                        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i LIMIT %d OFFSET %d', $tname, self::ROWS_PER_PAGE, (int) $cursor['offset'] ), ARRAY_A );
                                }

                                if ( empty( $rows ) ) {
                                        $done = true;
                                        break;
                                }

                                $cursor['part_bytes'] += self::write_inserts( $gz, $ph, $rows, isset( $table['bin'] ) ? $table['bin'] : array() );
                                $cursor['rows_done']  += count( $rows );

                                if ( $pk ) {
                                        $last              = end( $rows );
                                        $cursor['last_pk'] = $last[ $pk ];
                                } else {
                                        $cursor['offset'] += count( $rows );
                                }

                                if ( count( $rows ) < self::ROWS_PER_PAGE ) {
                                        $done = true;
                                        break;
                                }

                                // Rotate part if oversized.
                                if ( $cursor['part_bytes'] >= HOSTWPIO_FM_DB_PART_BYTES ) {
                                        gzclose( $gz );
                                        $cursor['part']++;
                                        $cursor['part_bytes'] = 0;
                                        $gz                   = self::open_part( $job_dir, $cursor['part'] );
                                        if ( ! $gz ) {
                                                return array(
                                                        'cursor'   => $cursor,
                                                        'complete' => false,
                                                        'warnings' => array( 'Cannot open next SQL dump part.' ),
                                                );
                                        }
                                }
                        }

                        if ( $done ) {
                                $cursor['table_index']++;
                                $cursor['last_pk'] = null;
                                $cursor['offset']  = 0;
                        } else {
                                break; // Out of time mid-table; resume next tick.
                        }
                }

                $complete = ( $cursor['table_index'] >= count( $cursor['tables'] ) );
                if ( $complete ) {
                        gzwrite( $gz, "\nSET FOREIGN_KEY_CHECKS=1;\n-- HOSTWPIO_FM DUMP COMPLETE\n" );
                }
                gzclose( $gz );

                return array(
                        'cursor'   => $cursor,
                        'complete' => $complete,
                        'warnings' => $warnings,
                );
        }

        /**
         * Open (append) a dump part.
         *
         * @param string $job_dir Job dir.
         * @param int    $part    Part number.
         * @return resource|false
         */
        private static function open_part( $job_dir, $part ) {
                $path = trailingslashit( $job_dir ) . 'db/db-' . str_pad( (string) $part, 4, '0', STR_PAD_LEFT ) . '.sql.gz';
                return gzopen( $path, 'ab1' ); // Low compression: dumps are re-compressed inside transit anyway; speed wins.
        }

        /**
         * Make a CREATE TABLE statement portable across databases.
         *
         * 1) Strip CONSTRAINT names (database-wide unique in MySQL/InnoDB); MySQL auto-generates new ones. FK is preserved.
         * 2) Remap prefixed table names in REFERENCES clauses to the placeholder so they resolve on import.
         *
         * @param string $create_sql CREATE TABLE statement.
         * @return string
         */
        public static function portable_create( $create_sql ) {
                global $wpdb;

                // 1) Drop explicit constraint names: "CONSTRAINT `name` FOREIGN KEY" → "FOREIGN KEY".
                $create_sql = preg_replace( '/CONSTRAINT\s+`[^`]+`\s+FOREIGN KEY/i', 'FOREIGN KEY', $create_sql );

                // 1b) Drop named CHECK constraints: "CONSTRAINT `name` CHECK" → "CHECK".
                $create_sql = preg_replace( '/CONSTRAINT\s+`[^`]+`\s+CHECK/i', 'CHECK', $create_sql );

                // 1c) Strip ZEROFILL — removed in MySQL 8.1+, still in MariaDB.
                $create_sql = preg_replace( '/\s+ZEROFILL\b/i', '', $create_sql );

                // 1d) MariaDB-ism: literal DEFAULTs on TEXT/BLOB/JSON/GEOMETRY columns are illegal on MySQL. DEFAULT NULL is kept.
                $create_sql = preg_replace_callback(
                        '/^(\s*`[^`]+`\s+(?:tiny|medium|long)?(?:text|blob|json|geometry|point|linestring|polygon|multipoint|multilinestring|multipolygon|geometrycollection)[^,\n]*?)\s+DEFAULT\s+(\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"[^"]*"|\d+)/im',
                        function ( $m ) {
                                return $m[1];
                        },
                        $create_sql
                );

                // 2) Remap prefixed table names inside REFERENCES clauses.
                $prefix     = preg_quote( $wpdb->prefix, '/' );
                $create_sql = preg_replace_callback(
                        '/(REFERENCES\s+`)' . $prefix . '([^`]+`)/i',
                        function ( $m ) {
                                return $m[1] . HOSTWPIO_FM_PREFIX_PLACEHOLDER . $m[2];
                        },
                        $create_sql
                );

                return $create_sql;
        }

        /**
         * Replace site prefix with placeholder in a table name.
         *
         * @param string $table Full table name.
         * @return string
         */
        public static function placeholder_name( $table ) {
                global $wpdb;
                if ( 0 === strpos( $table, $wpdb->prefix ) ) {
                        return HOSTWPIO_FM_PREFIX_PLACEHOLDER . substr( $table, strlen( $wpdb->prefix ) );
                }
                return $table;
        }

        /**
         * SQL header.
         *
         * @return string
         */
        private static function header() {
                global $wpdb;
                return "-- FastMigrate dump\n"
                        . '-- Source: ' . untrailingslashit( home_url() ) . "\n"
                        . '-- Prefix: ' . $wpdb->prefix . "\n"
                        . '-- Date: ' . gmdate( 'c' ) . "\n"
                        . "SET NAMES utf8mb4;\n"
                        . "SET FOREIGN_KEY_CHECKS=0;\n"
                        . "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n";
        }

        /**
         * Write extended INSERT statements for a set of rows.
         *
         * @param resource $gz       Gzip handle.
         * @param string   $table    Placeholder table name.
         * @param array[]  $rows     Rows (assoc).
         * @param string[] $bin_cols Binary/blob column names (hex-encoded).
         * @return int Approx bytes written (uncompressed).
         */
        private static function write_inserts( $gz, $table, $rows, $bin_cols = array() ) {
                global $wpdb;
                $bytes   = 0;
                $columns = array_keys( $rows[0] );
                $col_sql = '`' . implode( '`,`', array_map( array( __CLASS__, 'clean_ident' ), $columns ) ) . '`';
                $bin_map = array_flip( $bin_cols );

                foreach ( array_chunk( $rows, self::ROWS_PER_INSERT ) as $chunk ) {
                        $values = array();
                        foreach ( $chunk as $row ) {
                                $vals = array();
                                foreach ( $row as $col => $value ) {
                                        if ( null === $value ) {
                                                $vals[] = 'NULL';
                                        } elseif ( isset( $bin_map[ $col ] ) ) {
                                                $vals[] = '' === $value ? "''" : '0x' . bin2hex( $value );
                                        } else {
                                                $vals[] = "'" . self::escape_sql( (string) $value ) . "'";
                                        }
                                }
                                $values[] = '(' . implode( ',', $vals ) . ')';
                        }
                        $stmt   = "INSERT INTO `{$table}` ({$col_sql}) VALUES\n" . implode( ",\n", $values ) . ";\n";
                        $bytes += strlen( $stmt );
                        gzwrite( $gz, $stmt );
                }
                return $bytes;
        }

        /**
         * Clean a column identifier for safe interpolation inside backticks.
         * Doubles any embedded backticks (standard SQL escaping).
         *
         * @param string $ident Column name.
         * @return string
         */
        private static function clean_ident( $ident ) {
                return str_replace( '`', '``', (string) $ident );
        }

        /**
         * Escape a value for inclusion in single quotes.
         *
         * @param string $value Value.
         * @return string
         */
        private static function escape_sql( $value ) {
                return strtr(
                        $value,
                        array(
                                '\\' => '\\\\',
                                "'"  => "\\'",
                                "\0" => '\\0',
                                "\n" => '\\n',
                                "\r" => '\\r',
                                "\x1a" => '\\Z',
                        )
                );
        }
}
