<?php
/**
 * Job state persistence (state.json, atomic) + option-based job registry & lock.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_State {

        const OPT_ACTIVE_JOB = 'hostwpio_fm_active_job'; // array: id, role, dir.
        const OPT_LOCK       = 'hostwpio_fm_job_lock';

        /**
         * Current lock token (set by acquire_lock, used by touch_lock_mid_tick).
         *
         * @var string|false
         */
        private static $current_token = false;

        /**
         * Read state.json for a job dir.
         *
         * @param string $job_dir Job directory.
         * @return array|null
         */
        public static function read( $job_dir ) {
                $path = trailingslashit( $job_dir ) . 'state.json';
                if ( ! is_readable( $path ) ) {
                        return null;
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                $raw = file_get_contents( $path );
                if ( false === $raw ) {
                        return null;
                }
                $data = json_decode( $raw, true );
                return is_array( $data ) ? $data : null;
        }

        /**
         * Write state.json atomically.
         *
         * @param string $job_dir Job directory.
         * @param array  $state   State array.
         * @return bool
         */
        public static function write( $job_dir, array $state ) {
                $state['last_tick'] = time();
                $path               = trailingslashit( $job_dir ) . 'state.json';
                return HostWPIO_FM_Helpers::atomic_write_with_retry( $path, wp_json_encode( $state ) );
        }

        /**
         * Register the active job (one per site).
         *
         * @param string $job_id Job ID.
         * @param string $role   'source'|'dest'.
         * @param string $dir    Job directory.
         */
        public static function set_active_job( $job_id, $role, $dir ) {
                update_option(
                        self::OPT_ACTIVE_JOB,
                        array(
                                'id'   => $job_id,
                                'role' => $role,
                                'dir'  => $dir,
                        ),
                        false
                );
        }

        /**
         * Get active job record.
         *
         * @return array|null
         */
        public static function get_active_job() {
                $job = get_option( self::OPT_ACTIVE_JOB );
                if ( ! is_array( $job ) || empty( $job['dir'] ) ) {
                        return null;
                }
                return $job;
        }

        /**
         * Clear active job registration.
         */
        public static function clear_active_job() {
                delete_option( self::OPT_ACTIVE_JOB );
        }

        /**
         * Try to acquire the tick lock — truly atomic.
         *
         * Uses a direct INSERT into wp_options: option_name has a UNIQUE index,
         * so exactly one process can ever create the row. (add_option/update_option
         * are read-then-write and racy; this is the same trick WP core uses for
         * the update lock.) Stale locks (older than TTL) are deleted first.
         *
         * This is the simple, proven age-based TTL lock (the same one shipped
         * in the wp.org 1.0.1 release). Long-running ticks refresh their lock
         * via touch_current_lock() so the TTL is never actually reached for a
         * healthy, slow tick — but a genuinely crashed tick is reclaimed after
         * HOSTWPIO_FM_LOCK_TTL seconds. Using a single, well-tested lock keeps
         * the source AND destination ticks driving forward quickly on every
         * host, which a more complex heartbeat lock was found to slow down.
         *
         * @return string|false Lock token or false.
         */
        public static function acquire_lock() {
                global $wpdb;

                $now   = time();
                $token = HostWPIO_FM_Helpers::random_id( 6 );

                // Clear a stale lock (best effort; the INSERT below is the gate).
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wpdb->query(
                        $wpdb->prepare(
                                'DELETE FROM %i WHERE option_name = %s AND option_value < %s',
                                $wpdb->options,
                                self::OPT_LOCK,
                                (string) ( $now - HOSTWPIO_FM_LOCK_TTL ) . '|'
                        )
                );

                // Atomic gate: only one INSERT can win on the UNIQUE option_name key.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $won = $wpdb->query(
                        $wpdb->prepare(
                                "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                                $wpdb->options,
                                self::OPT_LOCK,
                                $now . '|' . $token
                        )
                );

                if ( 1 === (int) $won ) {
                        self::$current_token = $token;
                        return $token;
                }
                return false;
        }

        /**
         * Refresh the lock's timestamp using the current tick's token.
         * Call this between long-running steps (native transfers, extract,
         * replace, swap, source enumeration/compression) to prove the owner
         * is still alive — a fresh timestamp keeps the TTL from expiring on a
         * healthy, slow tick, while a crashed tick is reclaimed after the TTL.
         */
        public static function touch_current_lock() {
                if ( self::$current_token ) {
                        self::touch_lock( self::$current_token );
                }
        }

        /**
         * Refresh lock timestamp mid-tick (long ticks).
         *
         * @param string $token Lock token.
         */
        public static function touch_lock( $token ) {
                global $wpdb;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wpdb->query(
                        $wpdb->prepare(
                                'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value LIKE %s',
                                $wpdb->options,
                                time() . '|' . $token,
                                self::OPT_LOCK,
                                '%|' . $wpdb->esc_like( $token )
                        )
                );
        }

        /**
         * Release the lock if we own it.
         *
         * @param string $token Lock token.
         */
        public static function release_lock( $token ) {
                global $wpdb;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wpdb->query(
                        $wpdb->prepare(
                                'DELETE FROM %i WHERE option_name = %s AND option_value LIKE %s',
                                $wpdb->options,
                                self::OPT_LOCK,
                                '%|' . $wpdb->esc_like( $token )
                        )
                );
                self::$current_token = false;
        }
}
