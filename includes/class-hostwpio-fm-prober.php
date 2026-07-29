<?php
/**
 * Environment capability prober.
 *
 * Detects, at job start, what acceleration this host supports so every
 * engine can pick its fastest safe strategy — and the UI can show the user
 * an honest host profile. All results cached in the job state.
 *
 * Speed tiers:
 *   turbo  — proc_open + native binaries usable
 *   fast   — curl_multi + healthy loopback (pure-PHP engines, parallel I/O)
 *   compat — locked-down host: PHP everything, tab-driven ticks
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Prober {

        /**
         * Run the full probe. Cheap (<~2s), safe on locked-down hosts.
         *
         * @return array Capability map.
         */
        public static function probe() {
                $caps = array(
                        'proc_open'    => self::proc_open_usable(),
                        // These detect whether the WP HTTP API's cURL transport
                        // is available (capability info only — no direct calls).
                        'curl_multi'   => function_exists( 'curl_multi_init' ),
                        'curl_php'     => function_exists( 'curl_init' ),
                        'ziparchive'   => class_exists( 'ZipArchive' ),
                        'max_exec'     => (int) ini_get( 'max_execution_time' ),
                        'memory'       => (string) ini_get( 'memory_limit' ),
                        'disk_free'    => HostWPIO_FM_Helpers::free_space( HostWPIO_FM_Helpers::content_dir() ),
                        'loopback'     => null, // Filled below.
                        'bin'          => array(),
                        'sendfile'     => self::sendfile_header(),
                );

                // Binary fast paths are POSIX-only (kill -0 polling, sh spawning).
                // On Windows servers degrade gracefully to the pure-PHP FAST/COMPAT
                // tiers rather than risking broken process management.
                $caps['posix'] = ( defined( 'PHP_OS_FAMILY' ) && in_array( PHP_OS_FAMILY, array( 'Linux', 'Darwin', 'BSD', 'Solaris' ), true ) );
                if ( ! $caps['posix'] ) {
                        $caps['proc_open'] = false;
                }

                // Inodes: shared hosts often cap file COUNT, not just bytes.
                // POSIX df -i when possible.
                $caps['inodes_free'] = null;
                if ( $caps['proc_open'] ) {
                        $df = (string) self::run( 'df -i ' . escapeshellarg( HostWPIO_FM_Helpers::content_dir() ) . " 2>/dev/null | awk 'NR==2 {print $4}'", 5 );
                        if ( ctype_digit( trim( $df ) ) ) {
                                $caps['inodes_free'] = (int) trim( $df );
                        }
                }

                // Binaries only matter if we can spawn them.
                if ( $caps['proc_open'] ) {
                        foreach ( array( 'mysqldump', 'zip', 'unzip', 'tar', 'curl', 'wget', 'sha256sum' ) as $bin ) {
                                $path = self::find_binary( $bin );
                                if ( $path ) {
                                        $caps['bin'][ $bin ] = $path;
                                }
                        }
                }

                $caps['loopback'] = self::loopback_alive();
                $caps['tier']     = self::tier( $caps );

                return apply_filters( 'hostwpio_fm_capabilities', $caps );
        }

        /**
         * Assign the speed tier.
         *
         * @param array $caps Capability map.
         * @return string turbo|fast|compat.
         */
        private static function tier( $caps ) {
                if ( apply_filters( 'hostwpio_fm_force_compat', false ) ) {
                        return 'compat';
                }
                if ( $caps['proc_open'] && ! empty( $caps['bin'] ) ) {
                        return 'turbo';
                }
                if ( $caps['curl_multi'] && $caps['loopback'] ) {
                        return 'fast';
                }
                return 'compat';
        }

        /**
         * Is proc_open genuinely usable? (exists + not disabled + test spawn).
         *
         * @return bool
         */
        public static function proc_open_usable() {
                if ( ! function_exists( 'proc_open' ) || ! function_exists( 'proc_close' ) ) {
                        return false;
                }
                $disabled = explode( ',', (string) ini_get( 'disable_functions' ) );
                $disabled = array_map( 'trim', $disabled );
                if ( in_array( 'proc_open', $disabled, true ) ) {
                        return false;
                }
                // Actually spawn something tiny: config lies sometimes (suhosin, SELinux).
                $spec = array(
                        0 => array( 'pipe', 'r' ),
                        1 => array( 'pipe', 'w' ),
                        2 => array( 'pipe', 'w' ),
                );
                $proc = @proc_open( 'echo hostwpio_fm_probe', $spec, $pipes ); // phpcs:ignore
                if ( ! is_resource( $proc ) ) {
                        return false;
                }
                $out = stream_get_contents( $pipes[1] );
                foreach ( $pipes as $pipe ) {
                        fclose( $pipe ); // phpcs:ignore WordPress.WP.AlternativeFunctions
                }
                proc_close( $proc );
                return false !== strpos( (string) $out, 'hostwpio_fm_probe' );
        }

        /**
         * Locate a binary via `command -v` (POSIX) with common-path fallback.
         *
         * @param string $name Binary name.
         * @return string|null Absolute path or null.
         */
        public static function find_binary( $name ) {
                $out = self::run( 'command -v ' . escapeshellarg( $name ) . ' 2>/dev/null' );
                $out = trim( (string) $out );
                if ( $out && '/' === $out[0] && @is_executable( $out ) ) { // phpcs:ignore
                        return $out;
                }
                foreach ( array( '/usr/bin/', '/usr/local/bin/', '/bin/', '/opt/bin/' ) as $dir ) {
                        if ( @is_executable( $dir . $name ) ) { // phpcs:ignore
                                return $dir . $name;
                        }
                }
                return null;
        }

        /**
         * Run a short shell command, return stdout (used ONLY for probing).
         *
         * @param string $cmd Command (already escaped by caller).
         * @param int    $timeout Seconds.
         * @return string|null
         */
        public static function run( $cmd, $timeout = 5 ) {
                $spec = array(
                        0 => array( 'pipe', 'r' ),
                        1 => array( 'pipe', 'w' ),
                        2 => array( 'pipe', 'w' ),
                );
                $proc = @proc_open( $cmd, $spec, $pipes ); // phpcs:ignore
                if ( ! is_resource( $proc ) ) {
                        return null;
                }
                stream_set_blocking( $pipes[1], false );
                $out      = '';
                $deadline = microtime( true ) + $timeout;
                while ( microtime( true ) < $deadline ) {
                        $status = proc_get_status( $proc );
                        $out   .= (string) stream_get_contents( $pipes[1] );
                        if ( ! $status['running'] ) {
                                break;
                        }
                        usleep( 50000 );
                }
                foreach ( $pipes as $pipe ) {
                        fclose( $pipe ); // phpcs:ignore WordPress.WP.AlternativeFunctions
                }
                proc_close( $proc );
                return $out;
        }

        /**
         * Is the self-loopback (background tick driver) alive?
         *
         * @return bool
         */
        private static function loopback_alive() {
                $response = wp_remote_get(
                        admin_url( 'admin-ajax.php' ) . '?action=hostwpio_fm_loopback_probe',
                        array(
                                'timeout'   => 5,
                                'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                        )
                );
                if ( is_wp_error( $response ) ) {
                        return false;
                }
                return 'hostwpio_fm_pong' === wp_remote_retrieve_body( $response );
        }

        /**
         * Which acceleration header can offload downloads to the web server?
         *
         * @return string|null 'x-accel-redirect' (nginx) | 'x-sendfile' (apache mod_xsendfile) | null.
         */
        private static function sendfile_header() {
                $server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
                // Nginx: X-Accel-Redirect needs an internal location block — cannot be
                // auto-detected reliably; only enable via explicit opt-in filter.
                if ( false !== strpos( $server, 'nginx' ) && apply_filters( 'hostwpio_fm_nginx_accel_prefix', '' ) ) {
                        return 'x-accel-redirect';
                }
                if ( function_exists( 'apache_get_modules' ) && in_array( 'mod_xsendfile', (array) apache_get_modules(), true ) ) {
                        return 'x-sendfile';
                }
                return null;
        }

        /**
         * Human summary lines for the UI host-profile card.
         *
         * @param array $caps Capability map.
         * @return array { tier: string, lines: string[] }
         */
        public static function summary( $caps ) {
                $lines = array();

                $lines[] = ! empty( $caps['bin']['mysqldump'] )
                        ? __( '✓ Native database export', 'fast-migrate-server-to-server' )
                        : __( '· Standard database export', 'fast-migrate-server-to-server' );
                $lines[] = ! empty( $caps['bin']['zip'] )
                        ? __( '✓ Native compression', 'fast-migrate-server-to-server' )
                        : __( '· Standard compression', 'fast-migrate-server-to-server' );
                $lines[] = ( ! empty( $caps['bin']['curl'] ) || ! empty( $caps['curl_multi'] ) )
                        ? __( '✓ Parallel transfers', 'fast-migrate-server-to-server' )
                        : __( '· Single-stream transfers', 'fast-migrate-server-to-server' );
                $lines[] = ! empty( $caps['loopback'] )
                        ? __( '✓ Background processing', 'fast-migrate-server-to-server' )
                        : __( '⚠ Background limited — keep this tab open', 'fast-migrate-server-to-server' );

                // Explicit warnings for restrictive hosting environments (some managed
                // hosts disable proc_open, ship without zip/mysqldump binaries, or cap
                // PHP memory/execution time tightly). The lines above already degrade
                // gracefully to slower fallbacks in every one of these cases, so
                // nothing BREAKS — but a user watching a migration crawl deserves
                // to know WHY.
                if ( empty( $caps['proc_open'] ) ) {
                        $lines[] = __( '⚠ This host disables proc_open — the plugin falls back to pure-PHP processing for everything, which is slower but fully supported.', 'fast-migrate-server-to-server' );
                }
                if ( empty( $caps['ziparchive'] ) ) {
                        $lines[] = __( '⚠ PHP’s ZipArchive extension is not available — archive creation/extraction will be slower and may fail on very large sites. Ask your host to enable the php-zip extension if possible.', 'fast-migrate-server-to-server' );
                }
                if ( ! empty( $caps['max_exec'] ) && $caps['max_exec'] > 0 && $caps['max_exec'] < 30 ) {
                        $lines[] = sprintf(
                                /* translators: %d: seconds */
                                __( '⚠ This host limits each PHP request to %d seconds — migrations still complete, just in smaller, more frequent steps.', 'fast-migrate-server-to-server' ),
                                $caps['max_exec']
                        );
                }
                if ( ! empty( $caps['memory'] ) && '-1' !== trim( (string) $caps['memory'] ) ) {
                        $memory_bytes = wp_convert_hr_to_bytes( $caps['memory'] );
                        if ( $memory_bytes > 0 && $memory_bytes < 128 * 1024 * 1024 ) {
                                $lines[] = sprintf(
                                        /* translators: %s: memory limit, e.g. "64M" */
                                        __( '⚠ This host caps PHP memory at %s — large individual files (big database tables, big media files) are more likely to need extra passes.', 'fast-migrate-server-to-server' ),
                                        $caps['memory']
                                );
                        }
                }
                if ( isset( $caps['disk_free'] ) && null !== $caps['disk_free'] && $caps['disk_free'] > 0 && $caps['disk_free'] < 500 * 1024 * 1024 ) {
                        $lines[] = sprintf(
                                /* translators: %s: free space, e.g. "320 MB" */
                                __( '⚠ Only %s of free disk space detected on this server — this may not be enough room to prepare or receive a migration.', 'fast-migrate-server-to-server' ),
                                HostWPIO_FM_Helpers::human_bytes( $caps['disk_free'] )
                        );
                }

                return array(
                        'tier'  => $caps['tier'],
                        'lines' => $lines,
                );
        }
}
