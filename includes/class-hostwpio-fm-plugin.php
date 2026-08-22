<?php
/**
 * Main plugin wiring.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Plugin {

        /**
         * Singleton.
         *
         * @var HostWPIO_FM_Plugin|null
         */
        private static $instance = null;

        /**
         * Get/boot instance.
         *
         * @return HostWPIO_FM_Plugin
         */
        public static function instance() {
                if ( null === self::$instance ) {
                        self::$instance = new self();
                }
                return self::$instance;
        }

        /**
         * Constructor: wire subsystems.
         */
        private function __construct() {
                HostWPIO_FM_Job_Runner::init();
                HostWPIO_FM_Api::init();

                add_action( 'login_message', array( __CLASS__, 'post_migration_login_notice' ) );

                if ( is_admin() ) {
                        HostWPIO_FM_Admin::init();
                }

                add_action( 'hostwpio_fm_janitor', array( __CLASS__, 'janitor' ) );
                // Translation loading + cron scheduling are deferred to 'init' (not
                // here on 'plugins_loaded') so WordPress 6.7+'s
                // _doing_it_wrong notice for early __() calls never fires —
                // wp_schedule_event() triggers the 'cron_schedules' filter, whose
                // callback (hooked in Job_Runner::init() above) also calls __().
                add_action( 'init', array( __CLASS__, 'on_init' ) );
        }

        /**
         * Runs on the 'init' hook. Schedules the daily janitor cron event.
         * Note: Translations are auto-loaded by WordPress 4.6+ for plugins
         * hosted on WordPress.org — no manual load_plugin_textdomain() needed.
         */
        public static function on_init() {
                if ( ! wp_next_scheduled( 'hostwpio_fm_janitor' ) ) {
                        wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'hostwpio_fm_janitor' );
                }
        }

        /**
         * Friendly notice on wp-login after a completed migration: the user must
         * sign in with the SOURCE site's credentials (the user table was cloned).
         * Shows only while the migration awaits confirmation / just finished.
         *
         * @param string $message Existing login message.
         * @return string
         */
        public static function post_migration_login_notice( $message ) {
                $job = HostWPIO_FM_State::get_active_job();
                if ( ! $job || 'dest' !== $job['role'] ) {
                        return $message;
                }
                $state = HostWPIO_FM_State::read( $job['dir'] );
                if ( ! $state || ! in_array( $state['phase'], array( 'finalize', 'awaiting_confirm', 'purge', 'done', 'live' ), true ) ) {
                        return $message;
                }
                $notice = '<div class="message" style="border-left-color:#2fb344;">'
                        . '<strong>' . esc_html__( '✅ Migration complete!', 'fast-migrate-server-to-server' ) . '</strong><br />'
                        . esc_html__( 'Sign in with your SOURCE site’s username and password — all accounts were migrated. You’ll land on your new dashboard.', 'fast-migrate-server-to-server' )
                        . '</div>';
                return $notice . $message;
        }

        /**
         * Activation.
         */
        public static function activate() {
                HostWPIO_FM_Helpers::mkdir_protected( HostWPIO_FM_Helpers::backups_dir() );
                HostWPIO_FM_Helpers::mkdir_protected( HostWPIO_FM_Helpers::incoming_dir() );
        }

        /**
         * Deactivation: clear cron; keep job data (an in-flight migration may
         * deactivate/reactivate the plugin around the swap).
         */
        public static function deactivate() {
                wp_clear_scheduled_hook( HostWPIO_FM_Job_Runner::CRON_HOOK );
                // The delayed one-shot cleanup event (see
                // Job_Runner::kick_delayed()) is scheduled under a different
                // hook name (CRON_HOOK . '_once') and needs its own clear.
                wp_clear_scheduled_hook( HostWPIO_FM_Job_Runner::CRON_HOOK . '_once' );
                wp_clear_scheduled_hook( 'hostwpio_fm_janitor' );
        }

        /**
         * Daily janitor: expired keys, stale finished jobs (> 7 days), stale
         * rollback data (> 48 h after awaiting_confirm).
         */
        public static function janitor() {
                // Expired keys.
                $keys    = get_option( HostWPIO_FM_Keys::OPT_KEYS, array() );
                $changed = false;
                foreach ( $keys as $id => $rec ) {
                        if ( time() > (int) $rec['expires'] ) {
                                unset( $keys[ $id ] );
                                $changed = true;
                        }
                }
                if ( $changed ) {
                        update_option( HostWPIO_FM_Keys::OPT_KEYS, $keys, false );
                }

                // A source job sitting in 'ready' stays there indefinitely so
                // the same key can be re-pasted to re-migrate. But once its key
                // has expired, the backup can no longer be used — clear the
                // active-job pointer and remove its directory.
                $source_job = HostWPIO_FM_State::get_active_job();
                if ( $source_job && 'source' === $source_job['role'] ) {
                        $source_state = HostWPIO_FM_State::read( $source_job['dir'] );
                        if ( $source_state && 'ready' === $source_state['phase'] && ! HostWPIO_FM_Keys::active_record() ) {
                                HostWPIO_FM_Helpers::rm_rf_budgeted( $source_job['dir'] );
                                HostWPIO_FM_State::clear_active_job();
                                delete_transient( 'hostwpio_fm_disk_estimate' );
                                $source_job = null; // Recomputed below via get_active_job() would now be null anyway.
                        }
                }

                // Auto-purge rollback data 48 h after a completed-but-unconfirmed
                // migration, or after an explicit Rollback the user never
                // followed up on.
                $job = HostWPIO_FM_State::get_active_job();
                if ( $job && 'dest' === $job['role'] ) {
                        $state = HostWPIO_FM_State::read( $job['dir'] );
                        if ( $state && ( time() - (int) $state['last_tick'] ) > 2 * DAY_IN_SECONDS ) {
                                if ( 'awaiting_confirm' === $state['phase'] ) {
                                        $state['phase'] = 'purge';
                                        HostWPIO_FM_State::write( $job['dir'], $state );
                                        HostWPIO_FM_Job_Runner::kick( $state );
                                } elseif ( 'rollback_done' === $state['phase'] ) {
                                        HostWPIO_FM_Swapper::purge_rollback_data();
                                }
                        }
                }

                // Orphaned job dirs (no active job pointing at them, older than 7 days).
                foreach ( array( HostWPIO_FM_Helpers::backups_dir(), HostWPIO_FM_Helpers::incoming_dir() ) as $root ) {
                        if ( ! is_dir( $root ) ) {
                                continue;
                        }
                        $active_dir = $job ? $job['dir'] : '';
                        foreach ( glob( trailingslashit( $root ) . '*', GLOB_ONLYDIR ) ?: array() as $dir ) {
                                if ( $dir === $active_dir ) {
                                        continue;
                                }
                                if ( ( time() - filemtime( $dir ) ) > 7 * DAY_IN_SECONDS ) {
                                        HostWPIO_FM_Helpers::rm_rf_budgeted( $dir );
                                }
                        }
                }

                // Safety net: *-hostwpio-fm-trash AND *-hostwpio-fm-old dirs/files
                // are pure leftovers. The wildcard catches nested variants too
                // (e.g. .litespeed_conf.dat-hostwpio-fm-old-hostwpio-fm-old from
                // repeated migrations). If older than 7 days, remove them.
                $content = untrailingslashit( HostWPIO_FM_Helpers::content_dir() );
                $abspath = untrailingslashit( HostWPIO_FM_Helpers::site_root() );
                $leftovers = array_merge(
                        glob( $content . '/*-hostwpio-fm-trash*' ) ?: array(),
                        glob( $content . '/*-hostwpio-fm-old*' ) ?: array(),
                        ( $abspath !== $content ) ? ( glob( $abspath . '/*-hostwpio-fm-trash*' ) ?: array() ) : array(),
                        ( $abspath !== $content ) ? ( glob( $abspath . '/*-hostwpio-fm-old*' ) ?: array() ) : array()
                );
                foreach ( $leftovers as $leftover ) {
                        if ( ( time() - filemtime( $leftover ) ) > 7 * DAY_IN_SECONDS ) {
                                if ( is_dir( $leftover ) ) {
                                        HostWPIO_FM_Helpers::rm_rf_budgeted( $leftover );
                                } else {
                                        wp_delete_file( $leftover ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                                }
                        }
                }

                // Safety net: an orphaned ".new-paths" manifest with no active
                // job pointing at it is leftover bookkeeping from a crashed or
                // abandoned run.
                $new_paths = trailingslashit( HostWPIO_FM_Helpers::incoming_dir() ) . '.new-paths';
                if ( file_exists( $new_paths ) && ! $job && ( time() - filemtime( $new_paths ) ) > 7 * DAY_IN_SECONDS ) {
                        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        wp_delete_file( $new_paths );
                }

        }
}
