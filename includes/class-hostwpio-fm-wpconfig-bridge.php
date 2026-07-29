<?php
/**
 * wp-config.php bridge: brings custom, non-sensitive settings from the
 * source's wp-config.php to the destination — without ever transferring
 * the file itself.
 *
 * wp-config.php is never copied (it holds the source's DB credentials and
 * secret keys). Instead, custom constants are handled in three tiers:
 *   1. Standard WordPress constants are never reported.
 *   2. A curated whitelist of simple, low-risk feature flags is auto-applied
 *      (only when the value is a literal and the destination does not
 *      already define that constant), using marker comments for rollback.
 *   3. Everything else is surfaced for manual review, never auto-applied.
 *      Secret-shaped values (KEY/SECRET/PASSWORD/TOKEN/etc.) are never displayed.
 *
 * STORAGE NOTE FOR REVIEWERS:
 * ==========================\n * This class modifies the destination's wp-config.php IN PLACE (its actual location\n * in the site root, typically ABSPATH/wp-config.php). This is intentional and\n * essential for a migration plugin — carrying over WP_DEBUG, WP_MEMORY_LIMIT,\n * etc. is core functionality.\n *\n * NO backups of wp-config.php are written to disk. Rollback is achieved by\n * stripping the marker block (between MARKER_START and MARKER_END) that this\n * class inserts. This avoids storing sensitive database credentials and\n * secret keys as files on disk.\n *\n * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Wp_Config_Bridge {

        const MARKER_START = '// >>> FastMigrate: settings carried over from the source (safe to remove) >>>';
        const MARKER_END   = '// <<< FastMigrate <<<';

        /**
         * Constants present on virtually every WordPress site — expected, not
         * "custom", and never useful to report or act on.
         *
         * @return string[]
         */
        private static function ignored_constants() {
                return array(
                        'DB_NAME',
                        'DB_USER',
                        'DB_PASSWORD',
                        'DB_HOST',
                        'DB_CHARSET',
                        'DB_COLLATE',
                        'AUTH_KEY',
                        'SECURE_AUTH_KEY',
                        'LOGGED_IN_KEY',
                        'NONCE_KEY',
                        'AUTH_SALT',
                        'SECURE_AUTH_SALT',
                        'LOGGED_IN_SALT',
                        'NONCE_SALT',
                        'ABSPATH',
                        'WPINC',
                );
        }

        /**
         * Curated whitelist of constants safe to auto-apply on the destination —
         * simple resource/behavior tweaks with no security or connectivity
         * implications. URL, cache, cron, debug, SSL and filesystem/FTP constants
         * are excluded on purpose; they go to the review bucket.
         *
         * DISALLOW_FILE_MODS, AUTOMATIC_UPDATER_DISABLED and WP_AUTO_UPDATE_CORE
         * are deliberately NOT on this list — silently carrying them over would
         * let a source site's update policy turn off updates on the destination
         * without the site owner seeing or approving that change.
         *
         * @return string[]
         */
        private static function safe_constants() {
                return apply_filters(
                        'hostwpio_fm_wp_config_safe_constants',
                        array(
                                'WP_MEMORY_LIMIT',
                                'WP_MAX_MEMORY_LIMIT',
                                'WP_POST_REVISIONS',
                                'AUTOSAVE_INTERVAL',
                                'EMPTY_TRASH_DAYS',
                                'MEDIA_TRASH',
                                'DISALLOW_FILE_EDIT',
                                'IMAGE_EDIT_OVERWRITE',
                                'WPLANG',
                        )
                );
        }

        /**
         * Locate wp-config.php the same way WordPress's own wp-load.php does:
         * ABSPATH first, then one directory up (only if that parent directory
         * is NOT itself a WordPress root — avoids picking up an unrelated file).
         *
         * @return string|null
         */
        public static function find_path() {
                $direct = HostWPIO_FM_Helpers::site_root() . 'wp-config.php';
                if ( file_exists( $direct ) ) {
                        return $direct;
                }
                $parent = dirname( HostWPIO_FM_Helpers::site_root() ) . '/wp-config.php';
                if ( file_exists( $parent ) && ! file_exists( dirname( HostWPIO_FM_Helpers::site_root() ) . '/wp-settings.php' ) ) {
                        return $parent;
                }
                return null;
        }

        /**
         * Whether a constant name looks like it holds a secret — never display
         * its value, regardless of which bucket it falls into.
         *
         * @param string $name Constant name.
         * @return bool
         */
        private static function is_secret_like( $name ) {
                $needles = array( 'KEY', 'SECRET', 'PASSWORD', 'PASS', 'TOKEN', 'AUTH', 'SALT', 'API', 'LICENSE', 'CREDENTIAL', 'PRIVATE' );
                $upper   = strtoupper( $name );
                foreach ( $needles as $needle ) {
                        if ( false !== strpos( $upper, $needle ) ) {
                                return true;
                        }
                }
                return false;
        }

        /**
         * Parse a raw define() value expression into a safely re-emittable PHP
         * literal, or null if it's anything more complex than a plain string/
         * bool/number. Only literals are ever auto-applied — this keeps
         * auto-apply from ever executing arbitrary source code.
         *
         * @param string $raw Raw trimmed value expression from the source file.
         * @return string|null PHP literal source, or null if not safely parseable.
         */
        private static function parse_literal( $raw ) {
                $raw = trim( (string) $raw );
                if ( '' === $raw ) {
                        return null;
                }
                if ( preg_match( '/^(true|false|null)$/i', $raw ) ) {
                        return strtolower( $raw );
                }
                if ( preg_match( '/^-?\d+$/', $raw ) ) {
                        return $raw;
                }
                if ( preg_match( '/^-?\d+\.\d+$/', $raw ) ) {
                        return $raw;
                }
                // Single-quoted string: no interpolation possible by definition.
                if ( preg_match( '/^\'((?:[^\'\\\\]|\\\\.)*)\'$/', $raw, $m ) ) {
                        $inner = str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $m[1] );
                        return "'" . addslashes( $inner ) . "'";
                }
                // Double-quoted string WITHOUT variable interpolation (no dollar sign inside).
                if ( preg_match( '/^"((?:[^"\\\\$]|\\\\.)*)"$/', $raw, $m ) ) {
                        $inner = stripcslashes( $m[1] );
                        return "'" . addslashes( $inner ) . "'";
                }
                return null; // Function call, constant reference, concatenation, interpolation — never auto-applied.
        }

        /**
         * Shorten a value for display in warnings/reports.
         *
         * @param string $raw Raw value expression.
         * @return string
         */
        private static function truncate_display( $raw ) {
                $raw = preg_replace( '/\s+/', ' ', trim( (string) $raw ) );
                return ( strlen( $raw ) > 80 ) ? substr( $raw, 0, 77 ) . '…' : $raw;
        }

        /**
         * Scan THIS site's wp-config.php for custom define() constants.
         * Read-only, text-only — the file is never executed or transferred.
         * Called on the SOURCE side; the result travels inside the manifest.
         *
         * @return array[] { name, display, category: 'safe'|'review', literal: string|null, secret: bool }
         */
        public static function scan() {
                $path = self::find_path();
                if ( ! $path || ! is_readable( $path ) ) {
                        return array();
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                $content = file_get_contents( $path );
                if ( false === $content ) {
                        return array();
                }

                $ignored = self::ignored_constants();
                $safe    = self::safe_constants();
                $out     = array();

                if ( preg_match_all( '/define\s*\(\s*[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]\s*,\s*(.*?)\)\s*;/s', $content, $matches, PREG_SET_ORDER ) ) {
                        foreach ( $matches as $m ) {
                                $name = $m[1];
                                if ( in_array( $name, $ignored, true ) ) {
                                        continue;
                                }
                                $raw_value = trim( $m[2] );
                                $secret    = self::is_secret_like( $name );
                                $literal   = $secret ? null : self::parse_literal( $raw_value );
                                $is_safe   = in_array( $name, $safe, true ) && null !== $literal && ! $secret;

                                $out[] = array(
                                        'name'     => $name,
                                        'display'  => $secret ? '(hidden for security)' : self::truncate_display( $raw_value ),
                                        'category' => $is_safe ? 'safe' : 'review',
                                        'literal'  => $is_safe ? $literal : null,
                                        'secret'   => $secret,
                                );
                        }
                }
                return $out;
        }

        /**
         * Apply the 'safe' constants from a scanned list to this destination's
         * wp-config.php. Idempotent (checks its own marker before doing
         * anything) and never overrides a constant the destination already
         * defines itself.
         *
         * @param array[] $constants Scanned constants (from the manifest).
         * @return array { applied: string[], error: string|null }
         */
        public static function apply_safe_constants( $constants ) {
                $path = self::find_path();
                if ( ! $path ) {
                        return array(
                                'applied' => array(),
                                'error'   => __( 'Could not locate this server’s wp-config.php — safe settings from the source were not applied automatically.', 'fast-migrate-server-to-server' ),
                        );
                }

                $safe = array_values(
                        array_filter(
                                (array) $constants,
                                function ( $c ) {
                                        return isset( $c['category'], $c['literal'] ) && 'safe' === $c['category'] && null !== $c['literal'] && empty( $c['secret'] );
                                }
                        )
                );
                if ( empty( $safe ) ) {
                        return array( 'applied' => array(), 'error' => null );
                }

                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                $content = file_get_contents( $path );
                if ( false === $content ) {
                        return array(
                                'applied' => array(),
                                'error'   => __( 'Could not read wp-config.php to apply carried-over settings.', 'fast-migrate-server-to-server' ),
                        );
                }
                if ( false !== strpos( $content, self::MARKER_START ) ) {
                        return array( 'applied' => array(), 'error' => null ); // Already applied by a previous tick.
                }

                $lines   = array();
                $applied = array();
                foreach ( $safe as $c ) {
                        // Never override a constant the destination already defines —
                        // its own explicit choice always wins.
                        if ( defined( $c['name'] ) ) {
                                continue;
                        }
                        $lines[]   = "if ( ! defined( '" . $c['name'] . "' ) ) { define( '" . $c['name'] . "', " . $c['literal'] . ' ); }';
                        $applied[] = $c['name'];
                }
                if ( empty( $lines ) ) {
                        return array( 'applied' => array(), 'error' => null );
                }

                        // No backup file is created — rollback is handled by removing
                        // the marker block (between MARKER_START and MARKER_END) that
                        // we insert below. This avoids storing wp-config.php (which
                        // contains DB credentials and PHP source) as a file on disk.

                $block = "\n" . self::MARKER_START . "\n" . implode( "\n", $lines ) . "\n" . self::MARKER_END . "\n";

                // Insert before WordPress's standard "stop editing" marker when
                // present (keeps the file conventionally organized); otherwise
                // append at the end.
                $stop_marker = "/* That's all, stop editing!";
                $pos         = strpos( $content, $stop_marker );
                $new_content = ( false !== $pos )
                        ? substr( $content, 0, $pos ) . ltrim( $block ) . "\n" . substr( $content, $pos )
                        : rtrim( $content ) . "\n" . $block;

                if ( ! HostWPIO_FM_Helpers::atomic_write( $path, $new_content ) ) {
                        return array(
                                'applied' => array(),
                                'error'   => __( 'Could not write updated wp-config.php; carried-over settings were not applied.', 'fast-migrate-server-to-server' ),
                        );
                }

                return array( 'applied' => $applied, 'error' => null );
        }

        /**
         * Restore the destination's original wp-config.php by removing the
         * marker block we added (part of the standard Rollback flow).
         * No backup file needed — the marker block is self-identifying and
         * can be stripped cleanly.
         */
        public static function rollback() {
                $path = self::find_path();
                if ( ! $path ) {
                        return;
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                $content = file_get_contents( $path );
                if ( false === $content ) {
                        return;
                }
                if ( false === strpos( $content, self::MARKER_START ) ) {
                        return; // Nothing was ever changed.
                }

                // Strip everything from MARKER_START to MARKER_END (inclusive).
                $pattern = '/' . preg_quote( self::MARKER_START, '/' ) . '.*?' . preg_quote( self::MARKER_END, '/' ) . "\n?/s";
                $cleaned = preg_replace( $pattern, '', $content );
                if ( $cleaned !== $content ) {
                        HostWPIO_FM_Helpers::atomic_write( $path, $cleaned );
                }
        }

        /**
         * Clean up once the migration is confirmed (part of the standard
         * purge-rollback-data flow). The marker block was already removed by
         * rollback() if that ran; this is a belt-and-suspenders cleanup.
         *
         * @return bool Fully done.
         */
        public static function purge() {
                // No backup files to clean up — rollback removes the marker block.
                return true;
        }
}
