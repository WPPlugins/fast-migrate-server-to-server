<?php
/**
 * Tick engine: lock, dispatch to job handler, loopback ladder, watchdog.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Job_Runner {

        const TICK_ACTION = 'hostwpio_fm_tick';
        const CRON_HOOK   = 'hostwpio_fm_watchdog';

        /**
         * Phases where a job is genuinely finished OR waiting on an external
         * actor (the admin, or the other side of the migration) — no amount
         * of ticking makes progress, so the watchdog/loopback-kick machinery
         * must never drive further ticks while in one of these.
         *
         * CRITICAL: must include every phase that "parks" a job for an
         * unbounded, human-timescale duration, not just the phases where the
         * job is fully done — in particular 'ready' (source: backup
         * complete, waiting for the key to be pasted — up to the 24-hour key
         * TTL) and 'needs_attention' (destination: migration finished but
         * the post-swap health check failed). Every call site that decides
         * whether to keep ticking a job MUST use this single shared list —
         * a shorter/inconsistent list anywhere would let run_tick() keep
         * calling self::kick() while parked, and each loopback request would
         * call run_tick() again and kick again: an unbounded, unthrottled
         * self-request loop hammering the site's own PHP workers and
         * database for phases that need a human action, not more ticks.
         *
         * @return string[]
         */
        public static function parked_phases() {
                return array( 'done', 'failed', 'ready', 'awaiting_confirm', 'needs_attention', 'rollback_done', 'live', 'php_gate_blocked' );
        }

        /**
         * Wire hooks.
         *
         * The cron_schedules filter must be registered BEFORE
         * wp_schedule_event() is called — WP rejects unknown intervals at
         * scheduling time, not at run time. The actual wp_schedule_event()
         * call is deferred to 'init' (see maybe_schedule_watchdog()) because
         * wp_schedule_event() synchronously fires 'cron_schedules', which
         * would call register_schedule()'s __() before 'init' has fired —
         * WordPress 6.7+ logs a _doing_it_wrong notice for that pattern.
         */
        public static function init() {
                add_action( 'wp_ajax_' . self::TICK_ACTION, array( __CLASS__, 'ajax_tick' ) );
                add_action( 'wp_ajax_nopriv_' . self::TICK_ACTION, array( __CLASS__, 'ajax_tick' ) );
                add_action( 'wp_ajax_hostwpio_fm_loopback_probe', array( __CLASS__, 'loopback_pong' ) );
                add_action( 'wp_ajax_nopriv_hostwpio_fm_loopback_probe', array( __CLASS__, 'loopback_pong' ) );
                add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
                add_action( self::CRON_HOOK, array( __CLASS__, 'watchdog' ) );
                add_action( self::CRON_HOOK . '_once', array( __CLASS__, 'watchdog' ) );
                // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 10s watchdog for fast recovery when loopback stalls.
                add_filter( 'cron_schedules', array( __CLASS__, 'register_schedule' ) );

                add_action( 'init', array( __CLASS__, 'maybe_schedule_watchdog' ) );
        }

        /**
         * Schedule the recurring watchdog cron event if not already
         * scheduled. Split out from init() so wp_schedule_event() runs on
         * 'init', not 'plugins_loaded' (see init()'s docblock).
         */
        public static function maybe_schedule_watchdog() {
                if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
                        wp_schedule_event( time() + 10, 'hostwpio_fm_minutely', self::CRON_HOOK );
                }
        }

        /**
         * Register the minutely watchdog interval.
         *
         * @param array $schedules Cron schedules.
         * @return array
         */
        public static function register_schedule( $schedules ) {
                $schedules['hostwpio_fm_minutely'] = array(
                        'interval' => 10,
                        'display'  => __( 'Every 10 seconds (FastMigrate watchdog)', 'fast-migrate-server-to-server' ),
                );
                return $schedules;
        }

        /**
         * Register REST API routes for tick/loopback. These bypass
         * admin-ajax.php so they are not caught by mod_security/WAF rules
         * that specifically target that endpoint (a common cause of
         * multi-minute idle gaps on cPanel/LiteSpeed hosts).
         */
        public static function register_rest_routes() {
                register_rest_route( 'fast-migrate/v1', '/tick', array(
                        'methods'             => 'GET',
                        'callback'            => array( __CLASS__, 'ajax_tick' ),
                        'permission_callback' => '__return_true',
                ) );
                register_rest_route( 'fast-migrate/v1', '/loopback-pong', array(
                        'methods'             => 'GET',
                        'callback'            => array( __CLASS__, 'loopback_pong' ),
                        'permission_callback' => '__return_true',
                ) );
        }

        /**
         * Loopback-token check: ticks are unauthenticated (nopriv) but require a
         * job-bound token so randoms cannot drive or probe the job.
         *
         * @return bool
         */
        private static function valid_tick_token() {
                $job = HostWPIO_FM_State::get_active_job();
                if ( ! $job ) {
                        return false;
                }
                $state = HostWPIO_FM_State::read( $job['dir'] );
                $sent  = isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token-based, nonces don't survive loopback.
                return $state && ! empty( $state['tick_token'] ) && hash_equals( $state['tick_token'], $sent );
        }

        /**
         * AJAX tick entry.
         *
         * Loopback/watchdog ticks get the SAME short budget as browser-poll
         * ticks (8s). Without this, a background tick runs up to the default
         * 45s budget and holds the job lock for that whole time — every other
         * tick attempt (the browser poll, the watchdog, other loopbacks) then
         * fails to acquire the lock and the UI shows a multi-second "Server is
         * busy" gap for every cycle, which users read as a stalled migration.
         */
        public static function ajax_tick() {
                if ( ! self::valid_tick_token() ) {
                        wp_die( '', '', array( 'response' => 403 ) );
                }
                HostWPIO_FM_Helpers::set_tick_budget( 8 );
                self::run_tick();
                wp_die( 'ok' );
        }

        /**
         * Loopback probe target: proves self-requests reach this site.
         */
        public static function loopback_pong() {
                echo 'hostwpio_fm_pong'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                wp_die();
        }

        /**
         * Watchdog: re-kick stale jobs.
         */
        public static function watchdog() {
                $job = HostWPIO_FM_State::get_active_job();
                if ( ! $job ) {
                        return;
                }
                $state = HostWPIO_FM_State::read( $job['dir'] );
                if ( ! $state || in_array( $state['phase'], self::parked_phases(), true ) ) {
                        return;
                }
                if ( ( time() - (int) $state['last_tick'] ) > HOSTWPIO_FM_STALE_TICK ) {
                        // Same 8s cap as loopback ticks (see ajax_tick()): the
                        // watchdog must never hog the job lock for the full default
                        // budget, or the browser poll stalls waiting for it.
                        HostWPIO_FM_Helpers::set_tick_budget( 8 );
                        self::run_tick();
                }
        }

        /**
         * Run one tick: acquire lock, dispatch, schedule next.
         *
         * @return array|null Latest state.
         */
        public static function run_tick() {
                $job = HostWPIO_FM_State::get_active_job();
                if ( ! $job ) {
                        return null;
                }

                HostWPIO_FM_Helpers::tick_start();

                $token = HostWPIO_FM_State::acquire_lock();
                if ( ! $token ) {
                        return HostWPIO_FM_State::read( $job['dir'] ); // Another tick is running.
                }

                $state = HostWPIO_FM_State::read( $job['dir'] );
                if ( ! $state ) {
                        HostWPIO_FM_State::release_lock( $token );
                        return null;
                }

                if ( in_array( $state['phase'], self::parked_phases(), true ) ) {
                        HostWPIO_FM_State::release_lock( $token );
                        return $state;
                }

                // Version fence: refuse to continue a job started by another plugin version.
                if ( isset( $state['plugin_version'] ) && HOSTWPIO_FM_VERSION !== $state['plugin_version'] ) {
                        $state['phase'] = 'failed';
                        $state['errors'][] = __( 'FastMigrate was updated while a job was running, so the job was stopped safely (your site was not modified). Click Start over, then run the migration again with the new version on BOTH sites.', 'fast-migrate-server-to-server' );
                        HostWPIO_FM_State::write( $job['dir'], $state );
                        HostWPIO_FM_State::release_lock( $token );
                        return $state;
                }

                try {
                        if ( 'source' === $job['role'] ) {
                                $state = HostWPIO_FM_Backup_Job::tick( $job['dir'], $state );
                        } else {
                                $state = HostWPIO_FM_Migrate_Job::tick( $job['dir'], $state );
                        }
                } catch ( Throwable $e ) {
                        $state['errors'][] = 'Fatal: ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine();
                        HostWPIO_FM_Logger::log( $job['dir'], 'error', end( $state['errors'] ) );

                        $state['fatal_count'] = isset( $state['fatal_count'] ) ? $state['fatal_count'] + 1 : 1;
                        if ( $state['fatal_count'] >= 3 ) {
                                $state['phase'] = 'failed';
                        }
                }

                HostWPIO_FM_State::write( $job['dir'], $state );
                HostWPIO_FM_State::release_lock( $token );

                if ( ! in_array( $state['phase'], self::parked_phases(), true ) ) {
                        self::kick( $state );
                }

                return $state;
        }

        /**
         * Fire a non-blocking loopback request for the next tick.
         *
         * WP-CLI's own `wp hostwpio-fm ...` commands drive every tick
         * synchronously to completion in ONE foreground process (see
         * HostWPIO_FM_CLI::drive() — a tight loop with no sleep, calling
         * run_tick() directly). That process needs no help continuing itself.
         * Firing an ADDITIONAL async loopback kick after every one of ITS
         * ticks — on top of the synchronous loop already driving forward —
         * spawns a second, independent, self-perpetuating tick driver with
         * zero coordination between the two: each one's own tick triggers its
         * own kick, so the number of concurrent PHP-FPM workers racing for
         * the single-row job lock (see HostWPIO_FM_State::acquire_lock())
         * grows without bound for as long as anything keeps ticking. On a
         * small worker pool this starves normal admin/front-end traffic and
         * turns what should be a handful of ticks into a multi-minute lock
         * contention storm before the job happens to win the lock often
         * enough in a row to finish. Skipping the kick entirely under WP-CLI
         * is safe: the CLI command's own loop is already the only driver
         * needed, and it does not depend on the loopback kick.
         */
        public static function kick( $state = null ) {
                if ( defined( 'WP_CLI' ) && WP_CLI ) {
                        return;
                }
                if ( null === $state ) {
                        $job   = HostWPIO_FM_State::get_active_job();
                        $state = $job ? HostWPIO_FM_State::read( $job['dir'] ) : null;
                }
                if ( ! $state || empty( $state['tick_token'] ) ) {
                        return;
                }
                $rest_url = add_query_arg(
                        array( 't' => $state['tick_token'] ),
                        rest_url( 'fast-migrate/v1/tick' )
                );
                $url = add_query_arg(
                        array(
                                'action' => self::TICK_ACTION,
                                't'      => $state['tick_token'],
                        ),
                        admin_url( 'admin-ajax.php' )
                );

                // BELT AND SUSPENDERS: the loopback kick is "fire and forget"
                // by design (blocking=>false with a realistic timeout, so it
                // never slows down the tick that just finished) — but on real
                // hosting, especially anything behind LiteSpeed's own proxy
                // layer, mod_security, or a WAF/CDN edge, even a 1s timeout
                // can fail to complete the TCP/TLS handshake before PHP gives
                // up on it. When that happens the request is silently
                // dropped and NOTHING else picks up the job until either the
                // browser tab's own poll happens to notice (never, if the tab
                // is backgrounded/minimized — browsers throttle setInterval
                // hard in that state) or the recurring WP-Cron watchdog fires
                // AND its 10s staleness threshold has elapsed. Stacked
                // together that is exactly where multi-minute "idle" gaps
                // come from — not network speed.
                //
                // Three independent, cheap mitigations, all best-effort:
                //   1. REST API loopback attempt (bypasses admin-ajax.php
                //      throttling on hosts that specifically target that
                //      endpoint).
                //   2. A SECOND loopback attempt with a more patient timeout
                //      (still non-blocking; still cannot slow this
                //      tick down). Two independent attempts landing is far
                //      less likely than one.
                //   3. A single-shot WP-Cron fallback a few seconds out. If
                //      cron runs on this site (default WP behavior — fires
                //      opportunistically on the next incoming request) this
                //      guarantees the job gets re-driven soon even if BOTH
                //      loopback attempts above are dropped, without waiting
                //      for the slower recurring watchdog's stale check.
                wp_remote_get(
                        $rest_url,
                        array(
                                'timeout'   => 1.0,
                                'blocking'  => false,
                                'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                        )
                );
                wp_remote_post(
                        $url,
                        array(
                                'timeout'   => 1.0,
                                'blocking'  => false,
                                'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                        )
                );
                wp_remote_post(
                        $url,
                        array(
                                'timeout'   => 3.0,
                                'blocking'  => false,
                                'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                        )
                );
                self::kick_delayed();
        }

        /**
         * Schedule a single delayed re-kick via cron (waiting states).
         *
         * Uses a dedicated hook so the guard actually matches what is scheduled
         * (the recurring watchdog would otherwise mask / duplicate it).
         */
        public static function kick_delayed() {
                if ( ! wp_next_scheduled( self::CRON_HOOK . '_once' ) ) {
                        // 3s: fast enough to close most of the gap left by a
                        // dropped loopback kick (see kick()'s docblock),
                        // while still leaving room for the loopback attempts
                        // to land first on hosts where they work fine —
                        // avoids scheduling redundant cron work for the
                        // common case.
                        wp_schedule_single_event( time() + 3, self::CRON_HOOK . '_once' );
                }
        }

        /**
         * Initialize a fresh state skeleton.
         *
         * @param string $job_id Job ID.
         * @param string $phase  Initial phase.
         * @param array  $extra  Extra fields.
         * @return array
         */
        public static function new_state( $job_id, $phase, $extra = array() ) {
                return array_merge(
                        array(
                                'job_id'         => $job_id,
                                'plugin_version' => HOSTWPIO_FM_VERSION,
                                'phase'          => $phase,
                                'cursor'         => array(),
                                'progress'       => array(
                                        'bytes_total' => 0,
                                        'bytes_done'  => 0,
                                        'label'       => '',
                                ),
                                'errors'         => array(),
                                'warnings'       => array(),
                                'fatal_count'    => 0,
                                'started'        => time(),
                                'last_tick'      => time(),
                                'tick_token'     => HostWPIO_FM_Helpers::random_id( 16 ),
                        ),
                        $extra
                );
        }
}
