<?php
/**
 * Plugin Name:       FastMigrate – Direct Server-to-Server Site Transfer
 * Plugin URI:        https://hostwp.io/fast-migrate-wordpress-server-to-server/
 * Description:       Move a WordPress site in minutes, not hours. Generate a key on the source, paste it on the destination, and your whole site transfers server-to-server — no zip files, no FTP, no manual downloads or uploads.
 * Version:           1.0.3
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            HostWP.io
 * Author URI:        https://hostwp.io
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       fast-migrate-server-to-server
 *
 * Built by HostWP.io — https://hostwp.io
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

define( 'HOSTWPIO_FM_VERSION', '1.0.3' );
define( 'HOSTWPIO_FM_FILE', __FILE__ );
define( 'HOSTWPIO_FM_DIR', plugin_dir_path( __FILE__ ) );
define( 'HOSTWPIO_FM_URL', plugin_dir_url( __FILE__ ) );
define( 'HOSTWPIO_FM_BASENAME', plugin_basename( __FILE__ ) );
define( 'HOSTWPIO_FM_PREFIX_PLACEHOLDER', '{{HOSTWPIO_FM_PREFIX}}' );
define( 'HOSTWPIO_FM_TMP_PREFIX', 'hfmtmp_' );
define( 'HOSTWPIO_FM_OLD_PREFIX', 'hfmold_' );
// The admin page slug. Defined here (always loaded) rather than only as
// HostWPIO_FM_Admin::SLUG, because HostWPIO_FM_Admin is only required
// `if ( is_admin() )` (see below) — but code that needs this slug runs in
// non-admin contexts too: the watchdog cron (wp-cron.php does NOT define
// WP_ADMIN, so is_admin() is false there) and WP-CLI. A tick that runs via
// the watchdog while the browser tab is closed — the exact scenario this
// plugin advertises as safe — would otherwise hit a fatal "Class
// HostWPIO_FM_Admin not found" the moment it tried to build the
// post-swap login-redirect URL.
define( 'HOSTWPIO_FM_ADMIN_SLUG', 'fast-migrate-server-to-server' );

define( 'HOSTWPIO_FM_KEY_TTL', 24 * HOUR_IN_SECONDS );
define( 'HOSTWPIO_FM_TICK_BUDGET', 12 );          // seconds of work per tick.
// Lock TTL. Healthy ticks refresh it via touch_current_lock(), so this only
// matters for genuinely CRASHED ticks — and a crashed tick should be reclaimed
// within ~30s (not ~60s) so a stall never reads as a multi-minute freeze. Safe
// because loopback/watchdog ticks now share the browser poll's 8s budget (see
// HostWPIO_FM_Job_Runner::ajax_tick()), so a healthy tick never holds the lock
// anywhere near this long.
define( 'HOSTWPIO_FM_LOCK_TTL', 30 );             // seconds before a lock is stale. Healthy ticks touch the lock, so this is only a crash-recovery fallback.
define( 'HOSTWPIO_FM_LOCK_GRACE', 60 );           // legacy alias retained for compatibility.
// Watchdog re-kick threshold. Aggressive: loopback kicks now carry realistic
// timeouts (1s / 3s) plus a 3s cron fallback, so a stalled tick is declared
// much sooner without risking duplicate re-kicks on healthy hosts.
define( 'HOSTWPIO_FM_STALE_TICK', 5 );
define( 'HOSTWPIO_FM_DEFAULT_PART_BYTES', 100 * 1024 * 1024 ); // 100 MB zip parts (was 200 — smaller = more parallel transfers, faster migration).
define( 'HOSTWPIO_FM_PART_BYTES_MIN', 50 * 1024 * 1024 );        // 50 MB floor — below this, part management overhead outweighs parallelism gains.
define( 'HOSTWPIO_FM_PART_BYTES_MAX', 200 * 1024 * 1024 );       // 200 MB ceiling — above this, large files serialize transfer.
define( 'HOSTWPIO_FM_LARGE_FILE_THRESHOLD', 80 * 1024 * 1024 );  // Files > 80MB get logged; triggers adaptive downsizing if many exist.
define( 'HOSTWPIO_FM_DB_PART_BYTES', 50 * 1024 * 1024 );         // 50 MB raw SQL per part.
// Max bytes requested per single HTTP download request, regardless of the
// archive's total size. Requesting every archive in bounded chunks keeps any
// single HTTP response well under per-request caps some source hosts enforce.
define( 'HOSTWPIO_FM_MAX_DOWNLOAD_CHUNK_BYTES', 128 * 1024 * 1024 ); // 128 MB per request.
// How many bounded chunks to request through ONE reused curl connection per
// spawned process, instead of a brand-new connection (and TLS handshake) per
// chunk. Each chunk still lands in its own small sidecar file and is verified
// byte-exact independently. Kept modest so a stuck/throttled connection is
// discovered and replaced within a bounded number of chunks.
define( 'HOSTWPIO_FM_CHUNKS_PER_CONNECTION', 6 );         // chunks per curl connection (was 4 — fewer TLS handovers).

/*
 * "Take this website live" (search & replace) tuning.
 */
// Below this transfer rate (bytes/sec) the UI surfaces a slow-host warning
// once it has stayed slow for SLOW_WARN_AFTER seconds. ~512 KB/s sustained is
// genuinely painful for a full-site transfer and almost always a host-side
// CPU/bandwidth throttle — on either end, or the network path between them.
define( 'HOSTWPIO_FM_SLOW_RATE_BPS', 512 * 1024 );
define( 'HOSTWPIO_FM_SLOW_WARN_AFTER', 60 );      // seconds below the threshold before warning.
define( 'HOSTWPIO_FM_SLOW_RECOVER_BPS', 1024 * 1024 ); // above this the "slow" timer resets.
define( 'HOSTWPIO_FM_GO_LIVE_OPT_LIVE', 'hostwpio_fm_live' ); // option name storing the "site is live at <domain>" record.

/**
 * Minimum requirements gate.
 *
 * WordPress itself already refuses to activate this plugin on a core older
 * than the "Requires at least" header (enforced since WP 5.2), but that only
 * covers the ordinary single-site activation flow. This runtime check is a
 * defensive second layer for edge cases WordPress's own header check does
 * not fully cover (e.g. multisite network-activate paths, or a site whose
 * core files were manually downgraded after activation) — every SQL query
 * in this plugin that touches a dynamic table/column name relies on
 * wpdb::prepare()'s %i identifier placeholder, added in WordPress 6.2.
 */
function hostwpio_fm_requirements_met() {
        global $wp_version;
        return version_compare( PHP_VERSION, '7.4', '>=' )
                && version_compare( $wp_version, '6.2', '>=' );
}

if ( ! hostwpio_fm_requirements_met() ) {
        add_action(
                'admin_notices',
                function () {
                        ?>
                        <div class="notice notice-error"><p>
                        <?php esc_html_e( 'FastMigrate requires PHP 7.4+ and WordPress 6.2 or newer.', 'fast-migrate-server-to-server' ); ?>
                        </p></div>
                        <?php
                }
        );
        return;
}

require_once HOSTWPIO_FM_DIR . 'includes/class-hostwpio-fm-helpers.php';
require_once HOSTWPIO_FM_DIR . 'includes/class-hostwpio-fm-prober.php';
require_once HOSTWPIO_FM_DIR . 'includes/class-hostwpio-fm-logger.php';
require_once HOSTWPIO_FM_DIR . 'includes/class-hostwpio-fm-state.php';
require_once HOSTWPIO_FM_DIR . 'includes/class-hostwpio-fm-keys.php';
require_once HOSTWPIO_FM_DIR . 'includes/class-hostwpio-fm-remote.php';
require_once HOSTWPIO_FM_DIR . 'includes/class-hostwpio-fm-compat.php';
require_once HOSTWPIO_FM_DIR . 'includes/class-hostwpio-fm-notifications.php';
require_once HOSTWPIO_FM_DIR . 'includes/class-hostwpio-fm-wpconfig-bridge.php';
require_once HOSTWPIO_FM_DIR . 'includes/class-hostwpio-fm-integrity.php';
require_once HOSTWPIO_FM_DIR . 'includes/class-hostwpio-fm-job-runner.php';
require_once HOSTWPIO_FM_DIR . 'includes/source/class-hostwpio-fm-enumerator.php';
require_once HOSTWPIO_FM_DIR . 'includes/source/class-hostwpio-fm-db-dumper.php';
require_once HOSTWPIO_FM_DIR . 'includes/source/class-hostwpio-fm-db-dumper-native.php';
require_once HOSTWPIO_FM_DIR . 'includes/source/class-hostwpio-fm-zipper.php';
require_once HOSTWPIO_FM_DIR . 'includes/source/class-hostwpio-fm-zipper-native.php';
require_once HOSTWPIO_FM_DIR . 'includes/source/class-hostwpio-fm-backup-job.php';
require_once HOSTWPIO_FM_DIR . 'includes/source/class-hostwpio-fm-api.php';
require_once HOSTWPIO_FM_DIR . 'includes/dest/class-hostwpio-fm-puller.php';
require_once HOSTWPIO_FM_DIR . 'includes/dest/class-hostwpio-fm-puller-native.php';
require_once HOSTWPIO_FM_DIR . 'includes/dest/class-hostwpio-fm-db-importer.php';
require_once HOSTWPIO_FM_DIR . 'includes/dest/class-hostwpio-fm-replacer.php';
require_once HOSTWPIO_FM_DIR . 'includes/dest/class-hostwpio-fm-unzipper.php';
require_once HOSTWPIO_FM_DIR . 'includes/dest/class-hostwpio-fm-asset-rewriter.php';
require_once HOSTWPIO_FM_DIR . 'includes/dest/class-hostwpio-fm-swapper.php';
require_once HOSTWPIO_FM_DIR . 'includes/dest/class-hostwpio-fm-golive.php';
require_once HOSTWPIO_FM_DIR . 'includes/dest/class-hostwpio-fm-migrate-job.php';
require_once HOSTWPIO_FM_DIR . 'includes/class-hostwpio-fm-plugin.php';

if ( is_admin() ) {
        require_once HOSTWPIO_FM_DIR . 'admin/class-hostwpio-fm-admin.php';
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
        require_once HOSTWPIO_FM_DIR . 'cli/class-hostwpio-fm-cli.php';
}

// Polyfill for wp_delete_file() (available natively since WordPress 6.2).
// This migration plugin needs it on sites running WP 5.8+ (our minimum).
if ( ! function_exists( 'wp_delete_file' ) ) {
        /**
         * Delete a file.
         *
         * @param string $file File path.
         */
        function wp_delete_file( $file ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
                /** This filter is documented in wp-includes/functions.php */
                $file = apply_filters( 'wp_delete_file', $file ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                if ( ! empty( $file ) ) {
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
                        @unlink( $file );
                }
        }
}

register_activation_hook( __FILE__, array( 'HostWPIO_FM_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'HostWPIO_FM_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'HostWPIO_FM_Plugin', 'instance' ) );
