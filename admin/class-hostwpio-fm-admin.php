<?php
/**
 * Admin UI: Tools → FastMigrate. Source & Destination tabs, progress
 * polling, confirm/abort/rollback actions.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Admin {

        const CAP   = 'manage_options';
        // Kept in sync with the always-loaded HOSTWPIO_FM_ADMIN_SLUG constant
        // (defined in the main plugin file) — this class itself only loads
        // `if ( is_admin() )`, so any code that might run in a non-admin
        // context (watchdog cron, WP-CLI) must reference the constant
        // directly instead of this class constant. See that constant's own
        // comment for why.
        const SLUG  = HOSTWPIO_FM_ADMIN_SLUG;
        const NONCE = 'hostwpio_fm_admin';

        /**
         * Wire hooks.
         */
        public static function init() {
                add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
                add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
                add_filter( 'wp_auth_check_load', array( __CLASS__, 'suppress_core_session_popup' ), 10, 2 );
                add_filter( 'plugin_row_meta', array( __CLASS__, 'plugin_row_meta' ), 10, 2 );
                add_filter( 'plugin_action_links_' . HOSTWPIO_FM_BASENAME, array( __CLASS__, 'plugin_action_links' ) );
                add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_plugins_screen_script' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_start_backup', array( __CLASS__, 'ajax_start_backup' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_start_migration', array( __CLASS__, 'ajax_start_migration' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_status', array( __CLASS__, 'ajax_status' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_job_action', array( __CLASS__, 'ajax_job_action' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_revoke', array( __CLASS__, 'ajax_revoke' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_cancel_prep', array( __CLASS__, 'ajax_cancel_prep' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_reset', array( __CLASS__, 'ajax_reset' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_disk_estimate', array( __CLASS__, 'ajax_disk_estimate' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_integrity_start', array( __CLASS__, 'ajax_integrity_start' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_integrity_status', array( __CLASS__, 'ajax_integrity_status' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_integrity_reset', array( __CLASS__, 'ajax_integrity_reset' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_list_root_items', array( __CLASS__, 'ajax_list_root_items' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_host_profile', array( __CLASS__, 'ajax_host_profile' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_download_log', array( __CLASS__, 'ajax_download_log' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_go_live_preview', array( __CLASS__, 'ajax_go_live_preview' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_go_live_start', array( __CLASS__, 'ajax_go_live_start' ) );
                add_action( 'wp_ajax_hostwpio_fm_admin_go_live_reset', array( __CLASS__, 'ajax_go_live_reset' ) );
        }

        /**
         * Menu entry: own top-level menu.
         */
        public static function menu() {
                add_menu_page(
                        __( 'FastMigrate', 'fast-migrate-server-to-server' ),
                        __( 'FastMigrate', 'fast-migrate-server-to-server' ),
                        self::CAP,
                        self::SLUG,
                        array( __CLASS__, 'render' ),
                        'dashicons-migrate',
                        76
                );
        }

        /**
         * Enqueue assets on our page only.
         *
         * @param string $hook Hook suffix.
         */
        public static function assets( $hook ) {
                if ( 'toplevel_page_' . self::SLUG !== $hook ) {
                        return;
                }

                /*
                 * Cache-bust with each file's own last-modified time instead of
                 * the plugin's static version constant, so a fresh fetch is
                 * guaranteed whenever either file is replaced on disk.
                 */
                $css_path = HOSTWPIO_FM_DIR . 'admin/assets/admin.css';
                $js_path  = HOSTWPIO_FM_DIR . 'admin/assets/admin.js';
                $css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : HOSTWPIO_FM_VERSION;
                $js_ver   = file_exists( $js_path ) ? (string) filemtime( $js_path ) : HOSTWPIO_FM_VERSION;

                wp_enqueue_style( 'hostwpio-fm-admin', HOSTWPIO_FM_URL . 'admin/assets/admin.css', array(), $css_ver );
                wp_enqueue_script( 'hostwpio-fm-admin', HOSTWPIO_FM_URL . 'admin/assets/admin.js', array(), $js_ver, true );

                // Seed the JS with the current active job's role so a page
                // refresh mid-rollback can detect a dead session on its first
                // poll instead of relying on client-side memory a refresh wipes.
                $active_job_role = null;
                $active_job      = HostWPIO_FM_State::get_active_job();
                if ( $active_job ) {
                        $active_job_role = $active_job['role'];
                }

                wp_localize_script(
                        'hostwpio-fm-admin',
                        'HOSTWPIO_FM',
                        array(
                                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                                'nonce'   => wp_create_nonce( self::NONCE ),
                                // Baked at page load so the post-swap flow doesn't depend
                                // on a poll landing in the brief pre-swap window.
                                'loginUrl' => wp_login_url( admin_url( 'admin.php?page=' . self::SLUG ) ),
                                // Seeds admin.js's 'lastRole' (see comment above).
                                'activeJobRole' => $active_job_role,
                                'i18n'    => array(
                                        'confirmMigrate'    => __( "FINAL WARNING\n\nThis will REPLACE everything on this site (database, plugins, themes, uploads) with the source site's content.\n\nYour current logins will stop working — you will sign in with the SOURCE site's credentials afterwards.\n\nProceed?", 'fast-migrate-server-to-server' ),
                                        'confirmAbort'      => __( 'Abort this migration? Your site has not been modified yet.', 'fast-migrate-server-to-server' ),
                                        'confirmRollback'   => __( "Roll back to the pre-migration site?\n\nYou'll be signed out the moment this starts — that's expected, since it restores your ORIGINAL user accounts. Sign back in with your site's original credentials afterwards.\n\nProceed?", 'fast-migrate-server-to-server' ),
                                        'rollingBack'       => __( 'Rolling back…', 'fast-migrate-server-to-server' ),
                                        'rollback'          => __( 'Rollback', 'fast-migrate-server-to-server' ),
                                        'confirmPurge'      => __( 'Site looks good? This deletes the rollback data — you cannot undo the migration afterwards.', 'fast-migrate-server-to-server' ),
                                        // Shown on the button the instant it's clicked — the
                                        // actual deletion runs across background ticks.
                                        'purging'           => __( 'Removing rollback data…', 'fast-migrate-server-to-server' ),
                                        'confirmCancelPrep' => __( 'Cancel preparation? All backup data created so far will be removed and the key will stop working.', 'fast-migrate-server-to-server' ),
                                        'confirmRevoke'     => __( 'Revoke this key and delete the prepared backup?', 'fast-migrate-server-to-server' ),
                                        // Also used by the cancel-prep button.
                                        'deleting'          => __( 'Deleting…', 'fast-migrate-server-to-server' ),
                                        'copied'            => __( 'Copied!', 'fast-migrate-server-to-server' ),
                                        'copyKey'           => __( 'Copy key', 'fast-migrate-server-to-server' ),
                                        'preparing'         => __( 'Preparing…', 'fast-migrate-server-to-server' ),
                                        // .htaccess status notice, shown under the intro
                                        // tagline (two states, never both).
                                        'htaccessExcluded'  => __( 'This migration does not include the source’s .htaccess file (excluded by default to avoid a possible lockout). If the source has custom rules you rely on — redirects, IP restrictions, and similar — add them to this server’s .htaccess manually after migrating.', 'fast-migrate-server-to-server' ),
                                        'htaccessIncluded'  => __( 'This migration includes a custom .htaccess file with its own rules (explicitly enabled on the source — it’s excluded by default). If you get a 403/access-denied error after migrating, that .htaccess is the most likely cause. To fix: connect via File Manager or FTP and rename .htaccess (e.g. to .htaccess-old) to restore access, then in wp-admin go to Settings → Permalinks and click Save to generate a fresh, working .htaccess — then reapply any custom rules you actually need.', 'fast-migrate-server-to-server' ),
                                        // Offered after the WAF pre-flight check blocks a
                                        // migration attempt — lets the user skip the heuristic
                                        // and try the real handshake.
                                        'wafTryAnyway'      => __( 'If you believe this is a false alarm (e.g. you’ve already checked Cloudflare/your firewall and everything looks fine), you can skip this check and try the real migration anyway. Click OK to try anyway, or Cancel to stop here.', 'fast-migrate-server-to-server' ),
                                        'pasteFirst'        => __( 'Paste a migration key first.', 'fast-migrate-server-to-server' ),
                                        'redirecting'       => __( 'Migration complete — taking you to the login screen. Sign in with your SOURCE site’s credentials.', 'fast-migrate-server-to-server' ),
                                        /* translators: %1$s: site type (e.g. "WordPress"), %2$s: time taken */
                                        'trophySource'      => __( '%1$s site prepared & ready in %2$s — paste the key on the destination!', 'fast-migrate-server-to-server' ),
                                        /* translators: %1$s: site type, %2$s: time taken, %3$s: average speed */
                                        'trophyDest'        => __( 'Your entire %1$s site — transferred and restored — in just %2$s (avg %3$s)!', 'fast-migrate-server-to-server' ),
                                        // Note about transfer speed (kept for UI compatibility).
                                        // Note: source must complete backup before destination can pull (sequential, not parallel).
                                        'titleSource'       => __( 'Migration preparation', 'fast-migrate-server-to-server' ),
                                        'titleDest'         => __( 'Migration', 'fast-migrate-server-to-server' ),
                                        'activityNow'       => __( 'Working — last activity just now', 'fast-migrate-server-to-server' ),
                                        /* translators: %s: time duration */
                                        'activityAgo'       => __( 'Working — last activity %s ago', 'fast-migrate-server-to-server' ),
                                        'stallWarning'      => __( 'Server is busy — retrying…', 'fast-migrate-server-to-server' ),
                                        /* translators: %s: time duration */
                                        /* translators: %1$s: site size, %2$s: free disk space */
                                        'diskOk'            => __( 'your site is about %1$s and this server has %2$s free — plenty of room to prepare the migration. Archives are removed automatically after a successful migration.', 'fast-migrate-server-to-server' ),
                                        /* translators: %1$s: site size, %2$s: free disk space */
                                        'diskTight'         => __( 'your site is about %1$s but this server only has %2$s free — it may be enough, but consider freeing some space or excluding large folders before starting.', 'fast-migrate-server-to-server' ),
                                        /* translators: %1$s: site size, %2$s: free disk space */
                                        'diskLow'           => __( 'your site is about %1$s but this server only has %2$s free — NOT enough to prepare the migration. Free up space or exclude large folders first.', 'fast-migrate-server-to-server' ),
                                        /* translators: %1$s: site size */
                                        'diskUnknownFree'   => __( 'your site is about %1$s. Free disk space could not be determined on this server — make sure roughly that much is available.', 'fast-migrate-server-to-server' ),
                                        'diskUnknown'       => __( 'this server needs free disk space roughly equal to your site’s size to prepare the migration archives.', 'fast-migrate-server-to-server' ),
                                        'diskRechecking'    => __( 'rechecking your site size with the updated exclusions…', 'fast-migrate-server-to-server' ),
                                        'rootItemsLoading'  => __( 'Scanning…', 'fast-migrate-server-to-server' ),
                                        'rootItemsError'    => __( 'Could not scan that folder. Try again.', 'fast-migrate-server-to-server' ),
                                        'rootItemsEmpty'    => __( 'Nothing here.', 'fast-migrate-server-to-server' ),
                                        'rootItemNeverMigrated'   => __( 'Protected — always kept as-is on the destination', 'fast-migrate-server-to-server' ),
                                        'rootItemNeverMigratedWhy' => __( 'WordPress core files/folders, wp-config.php, or other sensitive items are never overwritten — the destination keeps its own copy for safety.', 'fast-migrate-server-to-server' ),
                                        'rootItemSkippedByDefault' => __( 'Skipped by default', 'fast-migrate-server-to-server' ),
                                        'rootItemExpand'    => __( 'Expand folder', 'fast-migrate-server-to-server' ),
                                        'rootItemWholeUnit'  => __( 'Excluded/included as one unit', 'fast-migrate-server-to-server' ),
                                        'updateAvailable'   => __( 'New version available', 'fast-migrate-server-to-server' ),
                                        /* translators: %s: version number */
                                        'updateAvailableTo' => __( 'New version: %s', 'fast-migrate-server-to-server' ),
                                        'updateButton'      => __( 'Update →', 'fast-migrate-server-to-server' ),
                                        'updateButtonTitle' => __( 'Opens WordPress’s own built-in update screen for this item, where you can update it with one click.', 'fast-migrate-server-to-server' ),
                                        'integrityStart'    => __( 'Run Security Check', 'fast-migrate-server-to-server' ),
                                        'integrityRunning'  => __( 'Checking…', 'fast-migrate-server-to-server' ),
                                        'integrityStarting' => __( 'Contacting WordPress.org and comparing files…', 'fast-migrate-server-to-server' ),
                                        'integrityError'    => __( 'Could not reach this site’s own admin-ajax endpoint. Please try again in a moment.', 'fast-migrate-server-to-server' ),
                                        'badgeNotOnOrg'     => __( 'Not on WordPress.org', 'fast-migrate-server-to-server' ),
                                        'badgeUnreachable'  => __( 'Could not check', 'fast-migrate-server-to-server' ),
                                        'badgeSkipped'      => __( 'Not checked', 'fast-migrate-server-to-server' ),
                                        'modifiedExplainLead' => __( '“Modified” means these files don’t match the official WordPress.org release.', 'fast-migrate-server-to-server' ),
                                        'modifiedExplainRest' => __( 'There are two common reasons: (1) you or a developer intentionally customized the code, or (2) the files were changed by something else — a bug, a bad update, or in rare cases malware. To restore the official version, reinstall the plugin/theme via WordPress’s built-in updater (Dashboard → Updates).', 'fast-migrate-server-to-server' ),
                                        'coreFixButton'     => __( 'Re-install WordPress core →', 'fast-migrate-server-to-server' ),
                                        'coreFixNote'       => __( 'Opens WordPress\'s own built-in "Re-install Now" tool (Dashboard \u2192 Updates) \u2014 the safest way to restore core files, including on hosts that require FTP credentials for file changes.', 'fast-migrate-server-to-server' ),
                                        // Diagnosis panel (needs_attention phase).
                                        'diagCausePhp'     => __( 'PHP Version Mismatch', 'fast-migrate-server-to-server' ),
                                        'diagCausePlugin'   => __( 'Plugin or Theme Incompatibility', 'fast-migrate-server-to-server' ),
                                        'diagStepsPhp'      => array(
                                                '<strong>' . __( 'Log into your hosting control panel (cPanel, Plesk, etc.)', 'fast-migrate-server-to-server' ) . '</strong>',
                                                '<strong>' . __( 'Find "PHP Selector", "PHP Config", or "PHP Version"', 'fast-migrate-server-to-server' ) . '</strong>',
                                                '<strong>' . __( 'Switch PHP to the version shown above (from the source server)', 'fast-migrate-server-to-server' ) . '</strong>',
                                                __( 'Save changes and wait 1-2 minutes', 'fast-migrate-server-to-server' ),
                                                '<strong>' . __( 'Click "Check Again" below to verify your site works', 'fast-migrate-server-to-server' ) . '</strong>',
                                                __( 'If it still doesn\'t work, use Rollback below.', 'fast-migrate-server-to-server' ),
                                        ),
                                        'diagStepsPlugin'    => array(
                                                '<strong>' . __( 'Check your hosting error log (usually in cPanel \u2192 Error Logs)', 'fast-migrate-server-to-server' ) . '</strong>',
                                                __( 'Look for a specific error message mentioning a plugin or theme name', 'fast-migrate-server-to-server' ),
                                                '<strong>' . __( 'If you see a PHP fatal error about a plugin:', 'fast-migrate-server-to-server' ) . '</strong>',
                                                __( 'Try disabling that plugin via FTP/File Manager (rename its folder)', 'fast-migrate-server-to-server' ),
                                                __( 'If the error mentions PHP version, follow the PHP steps above', 'fast-migrate-server-to-server' ),
                                                '<strong>' . __( 'Click "Check Again" below to verify', 'fast-migrate-server-to-server' ) . '</strong>',
                                                __( 'If nothing works, use Rollback below to restore your previous site.', 'fast-migrate-server-to-server' ),
                                        ),
                                        // "Take this website live" panel.
                                        'goLivePreview'     => __( 'Dry Run First', 'fast-migrate-server-to-server' ),
                                        'goLivePreviewing'  => __( 'Dry run in progress…', 'fast-migrate-server-to-server' ),
                                        'goLiveRun'         => __( 'Replace URLs Now', 'fast-migrate-server-to-server' ),
                                        'goLiveRunningBtn'  => __( 'Replacing…', 'fast-migrate-server-to-server' ),
                                        /* translators: 1: tables checked 2: total tables 3: URLs found so far */
                                        'goLiveDryScan'     => __( 'Scanning… %1$s of %2$s tables checked (%3$s URLs found so far).', 'fast-migrate-server-to-server' ),
                                        /* translators: 1: number of old URLs 2: number of tables */
                                        'goLiveDryFound'    => __( '%1$s old URLs will be replaced in below %2$s tables:', 'fast-migrate-server-to-server' ),
                                        'goLiveDryNone'     => __( 'No changes found — double-check the Find/Replace values (or this site may already use the target URL).', 'fast-migrate-server-to-server' ),
                                        'goLiveConfirm'     => __( "FINAL STEP — take this website live?\n\nThis will replace every URL in the database with your live domain. Once it finishes, this site will only respond on that domain — so the VERY NEXT step is to point your domain's DNS to this server.\n\nProceed?", 'fast-migrate-server-to-server' ),
                                        'goLiveRunning'     => __( 'Replacing URLs… the database updates run in the background. Keep this tab open.', 'fast-migrate-server-to-server' ),
                                        /* translators: %s: live domain */
                                        'goLiveDone'        => __( 'This site is now live at %s. Point your domain’s DNS to this server — when propagation finishes, your domain will serve this site.', 'fast-migrate-server-to-server' ),
                                        /* translators: %s: error message */
                                        'goLiveFailed'      => __( 'Go Live failed: %s. The migration is otherwise intact — you can fix the issue and try again.', 'fast-migrate-server-to-server' ),
                                        'goLiveAgain'       => __( 'Run another search & replace', 'fast-migrate-server-to-server' ),
                                        'goLiveBothRequired' => __( 'Both the "find" and "replace" values are required.', 'fast-migrate-server-to-server' ),
                                        'goLiveNetError'    => __( 'Network error — please try again.', 'fast-migrate-server-to-server' ),
                                        // Pre-swap PHP gate (incompatible migrated plugins/themes).
                                        'phpGateForce'      => __( 'Migrate anyway (disable incompatible plugins)', 'fast-migrate-server-to-server' ),
                                        'phpGateConfirm'    => __( "Continue with the migration?\n\nThe incompatible plugins will be migrated but left DISABLED (and the active theme switched to a compatible one if needed), so the site should load without a fatal error. You'll be able to re-enable them after raising this server's PHP version.\n\nProceed?", 'fast-migrate-server-to-server' ),
                                ),
                        )
                );
        }

        /**
         * Suppress WordPress core's own "Session expired" popup (the
         * Heartbeat-driven wp-auth-check modal) on this plugin's page only,
         * so re-auth goes through this plugin's own redirect logic instead.
         *
         * @param bool      $show   Whether core would show the check.
         * @param WP_Screen $screen Current screen.
         * @return bool
         */
        public static function suppress_core_session_popup( $show, $screen ) {
                if ( $screen instanceof WP_Screen && 'toplevel_page_' . self::SLUG === $screen->id ) {
                        return false;
                }
                return $show;
        }

        /**
         * Add a "Settings" link to this plugin's row on the Plugins screen,
         * right beside Deactivate — the standard WordPress plugin-row pattern
         * users expect. Opens the FastMigrate admin page.
         *
         * @param string[] $links Existing action links (Activate/Deactivate/etc).
         * @return string[]
         */
        public static function plugin_action_links( $links ) {
                $url = admin_url( 'admin.php?page=' . self::SLUG );
                array_unshift(
                        $links,
                        '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'fast-migrate-server-to-server' ) . '</a>'
                );
                return $links;
        }

        /**
         * Open this plugin's own "Visit plugin site" / author links in a new
         * tab on the Plugins screen. Scoped strictly to our own row.
         *
         * @param string[] $links Existing row meta links (HTML).
         * @param string   $file  Plugin basename being rendered.
         * @return string[]
         */
        public static function plugin_row_meta( $links, $file ) {
                if ( HOSTWPIO_FM_BASENAME !== $file ) {
                        return $links;
                }
                foreach ( $links as &$link ) {
                        if ( false !== strpos( $link, 'hostwp.io' ) && false === strpos( $link, 'target=' ) ) {
                                $link = str_replace( '<a ', '<a target="_blank" rel="noopener noreferrer" ', $link );
                        }
                }
                return $links;
        }

        /**
         * Enqueue a small inline script on the Plugins screen that adds
         * target="_blank" to this plugin's own "Author" link.
         */
        public static function enqueue_plugins_screen_script() {
                $screen = get_current_screen();
                if ( ! $screen || 'plugins' !== $screen->base ) {
                        return;
                }
                wp_register_script( 'hostwpio-fm-plugins-screen', '', array(), HOSTWPIO_FM_VERSION, true );
                wp_enqueue_script( 'hostwpio-fm-plugins-screen' );
                wp_add_inline_script(
                        'hostwpio-fm-plugins-screen',
                        '(function(){' .
                        'var row=document.querySelector("tr[data-plugin=\'' . esc_js( HOSTWPIO_FM_BASENAME ) . '\']");' .
                        'if(!row){return;}' .
                        'var link=row.querySelector(".plugin-author-uri a, .plugin-title a[href*="hostwp.io"]");' .
                        'if(link){link.target="_blank";link.rel="noopener noreferrer";}' .
                        '})();'
                );
        }

        /**
         * Render the page shell (JS drives the rest).
         */
        public static function render() {
                if ( ! current_user_can( self::CAP ) ) {
                        return;
                }
                require HOSTWPIO_FM_DIR . 'admin/views/page.php';
        }

        /* ---------------------------------------------------------------------
         * AJAX
         * ------------------------------------------------------------------- */

        /**
         * Capability + nonce gate.
         */
        private static function gate() {
                if ( ! current_user_can( self::CAP ) ) {
                        wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'fast-migrate-server-to-server' ) ), 403 );
                }
                check_ajax_referer( self::NONCE, 'nonce' );
        }

        /**
         * Start a source backup + key generation.
         */
        public static function ajax_start_backup() {
                self::gate(); // phpcs:ignore WordPress.Security.NonceVerification.Missing — verified via self::gate()

                $exclusions = isset( $_POST['exclusions'] ) ? sanitize_textarea_field( wp_unslash( $_POST['exclusions'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
                $tables     = isset( $_POST['excluded_tables'] ) ? sanitize_textarea_field( wp_unslash( $_POST['excluded_tables'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

                $result = HostWPIO_FM_Backup_Job::create(
                        array(
                                'exclusions'      => array_filter( array_map( 'trim', explode( "\n", $exclusions ) ) ),
                                'excluded_tables' => array_filter( array_map( 'trim', explode( "\n", $tables ) ) ),
                        )
                );

                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }
                wp_send_json_success( $result );
        }

        /**
         * Start a destination migration from a key.
         */
        public static function ajax_start_migration() {
                self::gate(); // phpcs:ignore WordPress.Security.NonceVerification.Missing — verified via self::gate()

                $key = isset( $_POST['key'] ) ? sanitize_textarea_field( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

                // TLS verification is always on; dev environments can relax it via
                // the hostwpio_fm_allow_insecure filter (no UI — intentionally).
                $insecure = (bool) apply_filters( 'hostwpio_fm_allow_insecure', false );

                // "Try anyway" — only sent by the JS after the user has already
                // seen the WAF pre-flight error and explicitly chosen to proceed.
                $skip_reachability_check = ! empty( $_POST['skip_reachability_check'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

                $result = HostWPIO_FM_Migrate_Job::create( $key, $insecure, $skip_reachability_check );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error(
                                array(
                                        'message' => $result->get_error_message(),
                                        'code'    => $result->get_error_code(),
                                )
                        );
                }
                wp_send_json_success( $result );
        }

        /**
         * Cancel source backup preparation: delete all created data, revoke key.
         */
        public static function ajax_cancel_prep() {
                self::gate();

                $job = HostWPIO_FM_State::get_active_job();
                if ( ! $job || 'source' !== $job['role'] ) {
                        wp_send_json_error( array( 'message' => __( 'No preparation in progress.', 'fast-migrate-server-to-server' ) ) );
                }
                $state = HostWPIO_FM_State::read( $job['dir'] );
                if ( ! $state || in_array( $state['phase'], array( 'done', 'failed', 'cleanup' ), true ) ) {
                        wp_send_json_error( array( 'message' => __( 'Nothing to cancel.', 'fast-migrate-server-to-server' ) ) );
                }

                // IMMEDIATE cancel: kill child processes, mark phase, then drive
                // cleanup synchronously instead of waiting on background ticks.
                if ( ! empty( $state['zip']['cursor'] ) ) {
                        HostWPIO_FM_Zipper_Native::kill( $state['zip']['cursor'] );
                }
                if ( ! empty( $state['native_db'] ) ) {
                        $pidf = trailingslashit( $job['dir'] ) . 'db/.dump.pid';
                        if ( is_readable( $pidf ) ) {
                                $pid = trim( (string) file_get_contents( $pidf ) ); // phpcs:ignore
                                if ( $pid && ctype_digit( $pid ) ) {
                                        HostWPIO_FM_Prober::run( 'kill ' . escapeshellarg( $pid ) . ' 2>/dev/null', 2 );
                                }
                        }
                }
                $state['phase'] = 'cancel';
                HostWPIO_FM_State::write( $job['dir'], $state );

                HostWPIO_FM_Helpers::tick_start();
                HostWPIO_FM_Helpers::set_tick_budget( 20 );
                $gone = HostWPIO_FM_Helpers::rm_rf_budgeted( $job['dir'] );
                HostWPIO_FM_Keys::revoke();
                HostWPIO_FM_State::clear_active_job();
                delete_option( HostWPIO_FM_State::OPT_LOCK );
                delete_option( 'hostwpio_fm_dest_connected' );
                delete_transient( 'hostwpio_fm_disk_estimate' );
                if ( ! $gone ) {
                        // Huge dir: janitor + reset endpoint can finish; plugin is already reset.
                        HostWPIO_FM_Job_Runner::kick_delayed();
                }
                wp_send_json_success( array( 'reset' => true ) );
        }

        /**
         * Poll job status (also re-kicks stale jobs — the keep-tab-open driver).
         */
        public static function ajax_status() {
                self::gate();

                $job = HostWPIO_FM_State::get_active_job();

                // Standalone search & replace (no migration job): the sidebar
                // tool stays available and its background scan/replace is
                // advanced here, persisted in a short-lived transient.
                if ( ! $job ) {
                        $gl = HostWPIO_FM_Go_Live::standalone_get();
                        if ( $gl ) {
                                if ( ! empty( $gl['dry_run']['status'] ) && 'running' === $gl['dry_run']['status'] ) {
                                        HostWPIO_FM_Go_Live::dry_run_tick( $gl );
                                }
                                if ( ! empty( $gl['status'] ) && in_array( $gl['status'], array( 'queued', 'running' ), true ) ) {
                                        // Bound the slice so a 3s poll never runs a
                                        // full 45s replace in one request.
                                        HostWPIO_FM_Helpers::tick_start();
                                        HostWPIO_FM_Helpers::set_tick_budget( 4 );
                                        HostWPIO_FM_Go_Live::advance( $gl );
                                }
                                HostWPIO_FM_Go_Live::standalone_set( $gl );
                        }
                        wp_send_json_success(
                                array(
                                        'job'              => null,
                                        'go_live'          => $gl,
                                        'go_live_defaults' => self::golive_defaults( null, null ),
                                        'go_live_live'     => HostWPIO_FM_Go_Live::live_record(),
                                )
                        );
                }

                $state = HostWPIO_FM_State::read( $job['dir'] );
                if ( ! $state ) {
                        wp_send_json_success( array( 'job' => null ) );
                }

                // Drive the job from the admin tab on every poll when the
                // background loop stalls (hosts that block loopback and run
                // system-cron at long intervals). The browser tab is the
                // most reliable tick-driver available — if it's open and
                // polling, the server MUST respond with progress, not sit
                // idle until the user manually refreshes. No gate: every
                // poll drives a tick if the job is active.
                $active_phases = ! in_array( $state['phase'], HostWPIO_FM_Job_Runner::parked_phases(), true );
                if ( $active_phases ) {
                        HostWPIO_FM_Helpers::set_tick_budget( 8 );
                        $fresh = HostWPIO_FM_Job_Runner::run_tick();
                        if ( is_array( $fresh ) ) {
                                $state = $fresh;
                        }
                }

                // Advance a running Go Live dry run so a big database's preview
                // always completes instead of dead-ending on a partial scan.
                // Persisted here — the dry-run cursor lives in state.json.
                if ( ! empty( $state['go_live']['dry_run']['status'] ) && 'running' === $state['go_live']['dry_run']['status'] ) {
                        HostWPIO_FM_Go_Live::dry_run_tick( $state['go_live'] );
                        HostWPIO_FM_State::write( $job['dir'], $state );
                }

                                // Source: the key is usable once backup reaches ready phase.
                $key = null;
                if ( 'source' === $job['role'] && ! in_array( $state['phase'], array( 'failed', 'done', 'cleanup', 'cancel' ), true ) ) {
                        $key = HostWPIO_FM_Keys::rebuild_key_string( $state['job_id'] );
                }

                // Real-time transfer rate: mid-download live byte samples written
                // by the transfer loop every ~2s.
                $live_rate = null;
                if ( 'pull' === $state['phase'] ) {
                        $live_path = trailingslashit( $job['dir'] ) . 'live-bytes.json';
                        if ( is_readable( $live_path ) ) {
                                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                                $sample = json_decode( (string) file_get_contents( $live_path ), true );
                                $prev   = get_transient( 'hostwpio_fm_live_prev' );
                                if ( is_array( $sample ) && isset( $sample['bytes'], $sample['t'] ) ) {
                                        if ( is_array( $prev ) && $sample['t'] > $prev['t'] && $sample['bytes'] >= $prev['bytes'] ) {
                                                $live_rate = ( $sample['bytes'] - $prev['bytes'] ) / ( $sample['t'] - $prev['t'] );
                                        }
                                        set_transient( 'hostwpio_fm_live_prev', $sample, 300 );
                                }
                        } else {
                                // live-bytes.json doesn't exist yet — prime the
                                // transient with current bytes_done so the next poll
                                // can compute a rate immediately.
                                $prime_sample = array(
                                        'bytes' => isset( $state['progress']['bytes_done'] ) ? (float) $state['progress']['bytes_done'] : 0,
                                        't'     => microtime( true ),
                                );
                                set_transient( 'hostwpio_fm_live_prev', $prime_sample, 300 );
                        }
                }

                // Transfer strategy info: tells the UI which optimization tier is active
                // and whether any fallbacks have occurred.
                $transfer_strategy = array(
                        'tier'           => 'fast', // Default; updated below.
                        'adaptive_parts' => false,
                        'range_support'  => null, // Unknown until first download.
                        'priority_order' => false,
                        'fallbacks'      => array(),
                );

                // Detect active tier from host capabilities.
                if ( 'destination' === $job['role'] ) {
                        $dest_caps = get_option( 'hostwpio_fm_dest_caps', array() );
                        if ( ! empty( $dest_caps['proc_open'] ) && ! empty( $dest_caps['bin']['curl'] ) ) {
                                $transfer_strategy['tier'] = 'turbo';
                        } elseif ( function_exists( 'curl_init' ) ) {
                                $transfer_strategy['tier'] = 'fast';
                        } else {
                                $transfer_strategy['tier'] = 'compat';
                        }
                        $transfer_strategy['range_support'] = HostWPIO_FM_Remote::is_range_supported();
                } else {
                        // Source side.
                        $caps = isset( $state['caps'] ) ? $state['caps'] : array();
                        if ( ! empty( $caps['proc_open'] ) && ! empty( $caps['bin']['zip'] ) && ! empty( $caps['bin']['mysqldump'] ) ) {
                                $transfer_strategy['tier'] = 'turbo';
                        } elseif ( class_exists( 'ZipArchive' ) ) {
                                $transfer_strategy['tier'] = 'fast';
                        } else {
                                $transfer_strategy['tier'] = 'compat';
                        }
                }

                // Check for adaptive part sizing (source side).
                if ( isset( $state['options']['part_bytes'] ) ) {
                        $transfer_strategy['adaptive_parts'] = ( $state['options']['part_bytes'] !== HOSTWPIO_FM_DEFAULT_PART_BYTES );
                        if ( $transfer_strategy['adaptive_parts'] ) {
                                $transfer_strategy['part_bytes_used'] = $state['options']['part_bytes'];
                                $transfer_strategy['part_bytes_default'] = HOSTWPIO_FM_DEFAULT_PART_BYTES;
                        }
                }

                // Check for priority ordering (destination side).
                if ( isset( $state['pull_cursor']['priority_order'] ) ) {
                        $transfer_strategy['priority_order'] = true;
                }

                // Collect fallback notifications from state.
                if ( ! empty( $state['native_db_failed'] ) ) {
                        $transfer_strategy['fallbacks'][] = 'native_db';
                }
                if ( ! empty( $state['native_zip_failed'] ) ) {
                        $transfer_strategy['fallbacks'][] = 'native_zip';
                }
                if ( ! empty( $state['pull_cursor']['native_failed'] ) ) {
                        $transfer_strategy['fallbacks'][] = 'native_pull';
                }
                if ( ! empty( $state['pull_cursor']['polite'] ) ) {
                        $transfer_strategy['fallbacks'][] = 'polite_mode';
                }

                $payload = array(
                        'job'      => array(
                                'id'             => $state['job_id'],
                                'role'           => $job['role'],
                                'phase'          => $state['phase'],
                                'progress'       => $state['progress'],
                                'errors'         => array_slice( (array) $state['errors'], -5 ),
                                // Compat warnings + root-file notices + wp-config bridge
                                // findings + post-migration checklist can add up.
                                'warnings'       => array_slice( (array) $state['warnings'], -25 ),
                                'rollback'       => ! empty( $state['rollback_available'] ),
                                'last_activity'  => self::last_activity_seconds( $job, $state ),
                                'trophy'         => isset( $state['trophy'] ) ? $state['trophy'] : null,
                                'source_progress' => null,
                                // Seconds since the SOURCE's manifest last changed.
                                'source_last_fresh_seconds' => null,
                                // Structured (not string-matched) so the UI can place this
                                // under the intro tagline. null until the source's manifest
                                // arrives; 'included'/'excluded' afterwards.
                                'htaccess_status' => isset( $state['manifest']['htaccess_included'] )
                                        ? ( $state['manifest']['htaccess_included'] ? 'included' : 'excluded' )
                                        : null,
                                // Full log, not a truncated tail (the Activity Log
                                // panel itself only shows the last 30 lines).
                                'log'            => HostWPIO_FM_Logger::full( $job['dir'] ),
                                'key'            => $key,
                                'live_rate'      => $live_rate,
                                'host_profile'   => self::host_profile_payload( $job, $state ),
                                'login_redirect' => isset( $state['login_redirect'] ) ? $state['login_redirect'] : null,
                                'transfer_strategy' => $transfer_strategy,
                                // Diagnosis data (needs_attention phase only).
                                'diagnosis'       => isset( $state['diagnosis'] ) ? $state['diagnosis'] : null,
                                'diagnosis_url'   => isset( $state['diagnosis'] ) ? trailingslashit( wp_upload_dir()['baseurl'] ) . 'fast-migrate-diagnosis.html' : null,
                                // "Take this website live": current record + defaults
                                // the form pre-fills (this site's current URL vs the
                                // source's original domain — editable by the user).
                                'go_live'         => isset( $state['go_live'] ) ? $state['go_live'] : null,
                                'go_live_defaults' => self::golive_defaults( $job, $state ),
                                'go_live_live'    => HostWPIO_FM_Go_Live::live_record(),
                        ),
                );
                wp_send_json_success( $payload );
        }

        /**
         * Host profile(s) for the UI card: this server always; the remote side
         * too when known (source manifest carries its profile).
         *
         * @param array $job   Active job record.
         * @param array $state Job state.
         * @return array { local: {tier,lines}, remote: {tier,lines}|null }
         */
        private static function host_profile_payload( $job, $state ) {
                if ( 'source' === $job['role'] ) {
                        $caps = isset( $state['caps'] ) ? $state['caps'] : null;
                        return array(
                                'local'  => $caps ? HostWPIO_FM_Prober::summary( $caps ) : null,
                                'remote' => null,
                        );
                }
                $dest_caps = get_option( 'hostwpio_fm_dest_caps' );
                $remote    = null;
                if ( ! empty( $state['manifest']['host_profile'] ) ) {
                        $remote = $state['manifest']['host_profile'];
                }
                return array(
                        'local'  => is_array( $dest_caps ) ? HostWPIO_FM_Prober::summary( $dest_caps ) : null,
                        'remote' => $remote,
                );
        }

        /**
         * Download the CURRENT job's complete, un-truncated Activity Log as a
         * plain-text file.
         *
         * Plain browser navigation (a link, not fetch/XHR) so check_ajax_referer()
         * reading the nonce from $_REQUEST (GET here) works exactly like any
         * other admin-ajax request.
         */
        public static function ajax_download_log() {
                self::gate();

                $job = HostWPIO_FM_State::get_active_job();
                if ( ! $job ) {
                        wp_die( esc_html__( 'No migration job found.', 'fast-migrate-server-to-server' ) );
                }
                $path = HostWPIO_FM_Logger::log_path( $job['dir'] );
                if ( ! $path ) {
                        wp_die( esc_html__( 'No log available for this job yet.', 'fast-migrate-server-to-server' ) );
                }

                nocache_headers();
                header( 'Content-Type: text/plain; charset=utf-8' );
                header( 'Content-Disposition: attachment; filename="fast-migrate-' . sanitize_file_name( isset( $job['id'] ) ? $job['id'] : 'log' ) . '.log"' );
                header( 'Content-Length: ' . filesize( $path ) );
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
                readfile( $path );
                exit;
        }

        /**
         * Resolve which go_live path applies: 'job' (a completed destination
         * migration owns the record) or 'standalone' (sidebar tool with no job).
         * A destination migration in an ACTIVE phase blocks standalone runs —
         * rewriting the database mid-swap would race the migration.
         *
         * @return array { mode: string, job: array|null, state: array|null }
         */
        private static function golive_mode() {
                $job   = HostWPIO_FM_State::get_active_job();
                $state = null;
                if ( $job && 'dest' === $job['role'] ) {
                        $state = HostWPIO_FM_State::read( $job['dir'] );
                        if ( $state && in_array( $state['phase'], array( 'awaiting_confirm', 'done' ), true ) ) {
                                return array( 'mode' => 'job', 'job' => $job, 'state' => $state );
                        }
                        // A Go Live that errored stays on the job path so the
                        // user can fix the strings and retry through the job.
                        if ( $state && 'failed' === $state['phase'] && ! empty( $state['go_live']['status'] ) && 'error' === $state['go_live']['status'] ) {
                                return array( 'mode' => 'job', 'job' => $job, 'state' => $state );
                        }
                        if ( $state && ! in_array( $state['phase'], HostWPIO_FM_Job_Runner::parked_phases(), true ) ) {
                                return array( 'mode' => 'busy', 'job' => $job, 'state' => $state );
                        }
                }
                return array( 'mode' => 'standalone', 'job' => $job, 'state' => $state );
        }

        /**
         * Default Find/Replace values for the sidebar card — protocol-relative
         * "//host" form (catches http and https in one pass). The "replace"
         * side is auto-filled with the source's original domain only after a
         * completed migration; otherwise it is left for the user to type.
         *
         * @param array|null $job   Active job record (or null).
         * @param array|null $state Job state (or null).
         * @return array { search: string, replace: string }
         */
        private static function golive_defaults( $job, $state ) {
                $search_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
                $search      = $search_host ? '//' . $search_host : home_url();
                $replace     = '';
                if ( $job && 'dest' === $job['role'] && $state && in_array( $state['phase'], array( 'awaiting_confirm', 'done' ), true ) ) {
                        $src_home = isset( $state['manifest']['source']['home'] ) ? (string) $state['manifest']['source']['home'] : '';
                        $src_host = $src_home ? (string) wp_parse_url( $src_home, PHP_URL_HOST ) : '';
                        $replace  = $src_host ? '//' . $src_host : $src_home;
                }
                return array(
                        'search'  => $search,
                        'replace' => $replace,
                );
        }

        /**
         * "Take this website live": dry run — find how many rows/tables would
         * change. Read-only; the scan is resumable and is advanced by
         * ajax_status() polls until it completes.
         */
        public static function ajax_go_live_preview() {
                self::gate(); // phpcs:ignore WordPress.Security.NonceVerification.Missing — verified via self::gate()

                $search  = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
                $replace = isset( $_POST['replace'] ) ? sanitize_text_field( wp_unslash( $_POST['replace'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

                $mode = self::golive_mode();
                if ( 'busy' === $mode['mode'] ) {
                        wp_send_json_error( array( 'message' => __( 'A migration is currently running — let it finish (or abort it) before running a search & replace.', 'fast-migrate-server-to-server' ) ) );
                }

                if ( 'job' === $mode['mode'] ) {
                        if ( ! isset( $mode['state']['go_live'] ) || ! is_array( $mode['state']['go_live'] ) ) {
                                $mode['state']['go_live'] = array();
                        }
                        $dry = HostWPIO_FM_Go_Live::start_dry_run( $mode['state']['go_live'], $search, $replace );
                        if ( is_wp_error( $dry ) ) {
                                wp_send_json_error( array( 'message' => $dry->get_error_message() ) );
                        }
                        HostWPIO_FM_State::write( $mode['job']['dir'], $mode['state'] );
                        wp_send_json_success( array( 'dry_run' => $dry ) );
                }

                $gl = HostWPIO_FM_Go_Live::standalone_get();
                if ( ! is_array( $gl ) ) {
                        $gl = array();
                }
                $dry = HostWPIO_FM_Go_Live::start_dry_run( $gl, $search, $replace );
                if ( is_wp_error( $dry ) ) {
                        wp_send_json_error( array( 'message' => $dry->get_error_message() ) );
                }
                HostWPIO_FM_Go_Live::standalone_set( $gl );
                wp_send_json_success( array( 'dry_run' => $dry, 'go_live' => $gl ) );
        }

        /**
         * "Take this website live": kick off the real search & replace.
         */
        public static function ajax_go_live_start() {
                self::gate(); // phpcs:ignore WordPress.Security.NonceVerification.Missing — verified via self::gate()

                $search  = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
                $replace = isset( $_POST['replace'] ) ? sanitize_text_field( wp_unslash( $_POST['replace'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

                $mode = self::golive_mode();
                if ( 'busy' === $mode['mode'] ) {
                        wp_send_json_error( array( 'message' => __( 'A migration is currently running — let it finish (or abort it) before running a search & replace.', 'fast-migrate-server-to-server' ) ) );
                }

                if ( 'job' === $mode['mode'] ) {
                        $result = HostWPIO_FM_Migrate_Job::start_go_live( $search, $replace );
                        if ( is_wp_error( $result ) ) {
                                wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                        }

                        // Drain the go_live ticks synchronously (same pattern as the
                        // Rollback button) so a small/mid-site replace COMPLETES in
                        // this request and the UI gets the final state + redirect
                        // immediately — instead of depending on later polls, which
                        // die the moment the URL flip makes the temporary-URL
                        // admin-ajax redirect to the new domain. Hold the lock so
                        // the watchdog can't tick the same go_live concurrently.
                        $token = HostWPIO_FM_State::acquire_lock();
                        if ( $token ) {
                                HostWPIO_FM_Helpers::tick_start();
                                HostWPIO_FM_Helpers::set_tick_budget( 20 );
                                $state = HostWPIO_FM_State::read( $mode['job']['dir'] );
                                do {
                                        $state = HostWPIO_FM_Migrate_Job::tick( $mode['job']['dir'], $state );
                                        HostWPIO_FM_State::write( $mode['job']['dir'], $state );
                                } while ( 'go_live' === $state['phase'] && HostWPIO_FM_Helpers::have_time( 1.0 ) );
                                HostWPIO_FM_State::release_lock( $token );

                                wp_send_json_success(
                                        array(
                                                'go_live'          => isset( $state['go_live'] ) ? $state['go_live'] : null,
                                                'go_live_live'     => HostWPIO_FM_Go_Live::live_record(),
                                                'go_live_defaults' => self::golive_defaults( $mode['job'], $state ),
                                        )
                                );
                        }
                        wp_send_json_success();
                }

                // Standalone: no job — persist the record and start replacing.
                if ( $search === trim( (string) $replace ) ) {
                        wp_send_json_error( array( 'message' => __( 'The "find" and "replace" values are identical — there is nothing to change.', 'fast-migrate-server-to-server' ) ) );
                }
                if ( '' === trim( (string) $search ) || '' === trim( (string) $replace ) ) {
                        wp_send_json_error( array( 'message' => __( 'Both the "find" and "replace" values are required.', 'fast-migrate-server-to-server' ) ) );
                }

                $gl = array(
                        'search'     => $search,
                        'replace'    => $replace,
                        'status'     => 'queued',
                        'tables'     => array(),
                        'index'      => 0,
                        'replaced'   => 0,
                        'php_cursor' => array(),
                        'error'      => null,
                        'label'      => __( 'Replacing URLs…', 'fast-migrate-server-to-server' ),
                        'started'    => time(),
                        'finished'   => null,
                );
                // Drain to completion (or until the budget runs out) so the final
                // state is returned here, not from a later poll that may fail once
                // the site URL has flipped.
                HostWPIO_FM_Helpers::tick_start();
                HostWPIO_FM_Helpers::set_tick_budget( 20 );
                while ( in_array( $gl['status'], array( 'queued', 'running' ), true ) && HostWPIO_FM_Helpers::have_time( 1.0 ) ) {
                        HostWPIO_FM_Go_Live::advance( $gl );
                }
                HostWPIO_FM_Go_Live::standalone_set( $gl );
                wp_send_json_success(
                        array(
                                'go_live'          => $gl,
                                'go_live_live'     => HostWPIO_FM_Go_Live::live_record(),
                                'go_live_defaults' => self::golive_defaults( null, null ),
                        )
                );
        }

        /**
         * Start a fresh search & replace after a completed standalone run.
         */
        public static function ajax_go_live_reset() {
                self::gate();

                // Only clears the standalone (no-job) record. A migration-job
                // go_live is reset through the existing job reset flow.
                HostWPIO_FM_Go_Live::standalone_clear();
                wp_send_json_success();
        }

        /**
         * Job actions: confirm / abort / rollback.
         */
        public static function ajax_job_action() {
                self::gate(); // phpcs:ignore WordPress.Security.NonceVerification.Missing — verified via self::gate()

                $action = isset( $_POST['job_action'] ) ? sanitize_key( wp_unslash( $_POST['job_action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

                // IMMEDIATE abort: kill child processes and drive cleanup
                // synchronously in this request so the user sees a fresh plugin.
                if ( 'abort' === $action ) {
                        $job = HostWPIO_FM_State::get_active_job();
                        if ( $job && 'dest' === $job['role'] ) {
                                $state = HostWPIO_FM_State::read( $job['dir'] );
                                if ( $state && in_array( $state['phase'], array( 'swap', 'finalize', 'awaiting_confirm', 'purge', 'done', 'live' ), true ) ) {
                                        wp_send_json_error( array( 'message' => __( 'Too late to abort — use Rollback instead.', 'fast-migrate-server-to-server' ) ) );
                                }
                                if ( $state ) {
                                        if ( ! empty( $state['pull_cursor'] ) ) {
                                                HostWPIO_FM_Puller_Native::kill_all( $state['pull_cursor'] );
                                        }
                                        // Best-effort: tell the source we gave up.
                                        if ( ! empty( $state['key']['s'] ) ) {
                                                $remote = new HostWPIO_FM_Remote( $state['key'], isset( $state['transport'] ) ? $state['transport'] : null );
                                                $remote->request( 'POST', 'abort', array(), array() );
                                        }
                                        HostWPIO_FM_Helpers::tick_start();
                                        HostWPIO_FM_Helpers::set_tick_budget( 20 );
                                        HostWPIO_FM_Db_Importer::drop_temp_tables();
                                        $gone = HostWPIO_FM_Helpers::rm_rf_budgeted( $job['dir'] );
                                        HostWPIO_FM_State::clear_active_job();
                                        delete_option( HostWPIO_FM_State::OPT_LOCK );
                                        if ( ! $gone ) {
                                                HostWPIO_FM_Job_Runner::kick_delayed(); // Janitor finishes leftovers.
                                        }
                                        wp_send_json_success( array( 'reset' => true ) );
                                }
                        }
                        wp_send_json_error( array( 'message' => __( 'No migration to abort.', 'fast-migrate-server-to-server' ) ) );
                }

                // IMMEDIATE rollback: the restore is fast local work (renames
                // + one table swap), so it runs synchronously in THIS request.
                // The session dies exactly once when the original user tables
                // are restored, and the frontend already expects that via the
                // same re-auth flow a normal migration's swap step uses.
                if ( 'rollback' === $action ) {
                        $job = HostWPIO_FM_State::get_active_job();
                        if ( ! $job || 'dest' !== $job['role'] ) {
                                wp_send_json_error( array( 'message' => __( 'No migration job found.', 'fast-migrate-server-to-server' ) ) );
                        }
                        $state = HostWPIO_FM_State::read( $job['dir'] );
                        if ( ! $state || empty( $state['rollback_available'] ) ) {
                                wp_send_json_error( array( 'message' => __( 'No rollback data is available.', 'fast-migrate-server-to-server' ) ) );
                        }

                        // Hold the job lock for the whole synchronous rollback so
                        // the watchdog cron (which ticks the 'rollback' phase every
                        // 10s) can never process the SAME rollback steps in
                        // parallel — two concurrent DROP/RENAME passes on the same
                        // tables are exactly what produces a spurious "Rollback
                        // RENAME failed" that halts the restore and leaves the
                        // file cleanup (steps 2-5) unrun.
                        $token = HostWPIO_FM_State::acquire_lock();
                        if ( ! $token ) {
                                // The watchdog is mid-tick — the next status poll
                                // drives the rollback through the normal lock path.
                                wp_send_json_success( array( 'stillWorking' => true ) );
                        }

                        HostWPIO_FM_Helpers::tick_start();
                        HostWPIO_FM_Helpers::set_tick_budget( 20 );

                        $state['phase'] = 'rollback';
                        HostWPIO_FM_State::write( $job['dir'], $state );

                        // Drain the rollback tick loop synchronously — on any
                        // normal host this finishes in well under a second.
                        do {
                                $state = HostWPIO_FM_Migrate_Job::tick( $job['dir'], $state );
                                HostWPIO_FM_State::write( $job['dir'], $state );
                        } while ( 'rollback' === $state['phase'] && HostWPIO_FM_Helpers::have_time( 1.0 ) );

                        HostWPIO_FM_State::release_lock( $token );

                        if ( 'rollback' === $state['phase'] ) {
                                // Extremely large site on a slow host: 20 budgeted
                                // seconds wasn't enough. Not an error — the
                                // watchdog/next poll keeps advancing it.
                                wp_send_json_success( array( 'stillWorking' => true ) );
                        }

                        wp_send_json_success( array( 'phase' => $state['phase'] ) );
                }

                $result = HostWPIO_FM_Migrate_Job::admin_action( $action );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }
                wp_send_json_success();
        }

        /**
         * Factory reset: remove every trace of finished/failed jobs so the plugin
         * state matches a fresh install. Only allowed in terminal phases.
         */
        public static function ajax_reset() {
                self::gate();

                $job             = HostWPIO_FM_State::get_active_job();
                $keep_rollback   = false;
                if ( $job ) {
                        $state = HostWPIO_FM_State::read( $job['dir'] );
                        // 'rollback' is allowed through as a safety-net escape hatch
                        // (see admin.js) only once the actual restore is done
                        // (rollback_cursor step 4). Before that, a mid-restore reset
                        // could leave the site half-old/half-new.
                        $rollback_restore_done = isset( $state['rollback_cursor']['step'] ) && 4 === (int) $state['rollback_cursor']['step'];
                        $safe_phases           = array( 'done', 'failed', 'rollback_done', 'ready', 'needs_attention', 'live', 'php_gate_blocked' );
                        if ( $state && 'rollback' === $state['phase'] && $rollback_restore_done ) {
                                $safe_phases[] = 'rollback';
                        }
                        if ( $state && ! in_array( $state['phase'], $safe_phases, true ) ) {
                                wp_send_json_error( array( 'message' => __( 'A job is still running — abort or cancel it first.', 'fast-migrate-server-to-server' ) ) );
                        }
                        // A failed-after-swap job's rollback data may be the user's only
                        // path back to a working site — never destroy it from Start over.
                        $keep_rollback = ( $state && ! empty( $state['rollback_available'] ) );
                }

                // Job dirs (both roles), keys, registry, lock, stale temp tables.
                foreach ( array( HostWPIO_FM_Helpers::backups_dir(), HostWPIO_FM_Helpers::incoming_dir() ) as $root ) {
                        if ( is_dir( $root ) ) {
                                foreach ( glob( trailingslashit( $root ) . '*', GLOB_ONLYDIR ) ?: array() as $dir ) {
                                        HostWPIO_FM_Helpers::rm_rf_budgeted( $dir );
                                }
                        }
                }
                HostWPIO_FM_Db_Importer::drop_temp_tables();
                // Leftover rollback artifacts from failed/abandoned runs (stale
                // *-hostwpio-fm-old dirs and hfmold_ tables) would block future
                // swaps. Skipped when rollback data is still the user's safety net.
                if ( ! $keep_rollback ) {
                        HostWPIO_FM_Helpers::tick_start();
                        HostWPIO_FM_Helpers::set_tick_budget( 20 );
                        HostWPIO_FM_Swapper::purge_rollback_data();
                }
                HostWPIO_FM_Keys::revoke();
                HostWPIO_FM_State::clear_active_job();
                delete_option( HostWPIO_FM_State::OPT_LOCK );
                delete_transient( 'hostwpio_fm_live_prev' );
                delete_transient( 'hostwpio_fm_disk_estimate' );
                HostWPIO_FM_Go_Live::clear_live_record();

                wp_send_json_success();
        }

        /**
         * Seconds since the job ACTUALLY did something — not just since the
         * last completed tick. The live byte-counter file and growing .part
         * files are the real heartbeat during long single-pass downloads.
         *
         * @param array $job   Active job record.
         * @param array $state Job state.
         * @return int Seconds since last observed activity.
         */
        private static function last_activity_seconds( $job, $state ) {
                $last = (int) $state['last_tick'];

                // Live byte samples (mid-download heartbeat).
                $live = trailingslashit( $job['dir'] ) . 'live-bytes.json';
                if ( is_readable( $live ) ) {
                        $mtime = (int) filemtime( $live );
                        if ( $mtime > $last ) {
                                $last = $mtime;
                        }
                }

                // Growing downloads: freshest .part mtime (covers native curl spawns
                // whose loop writes no samples between our polls).
                if ( 'dest' === $job['role'] ) {
                        foreach ( glob( trailingslashit( $job['dir'] ) . 'archives/*.part*' ) ?: array() as $part ) {
                                $mtime = (int) filemtime( $part );
                                if ( $mtime > $last ) {
                                        $last = $mtime;
                                }
                        }
                } else {
                        // Source: growing zip part or native dump output.
                        foreach ( array( 'files/*.zip', 'db/native-raw.sql', 'db/*.sql.gz' ) as $pattern ) {
                                foreach ( glob( trailingslashit( $job['dir'] ) . $pattern ) ?: array() as $f ) {
                                        $mtime = (int) filemtime( $f );
                                        if ( $mtime > $last ) {
                                                $last = $mtime;
                                        }
                                }
                        }
                }

                return max( 0, time() - $last );
        }

        /**
         * Disk estimate for the source notice: site size (sampled quickly,
         * cached 10 min) vs free space, with a clear verdict. Scans the SAME
         * scope the backup job actually migrates.
         */
        public static function ajax_disk_estimate() {
                self::gate(); // phpcs:ignore WordPress.Security.NonceVerification.Missing — verified via self::gate()

                // Exclusions are applied to the scan and fingerprinted into the
                // cache entry. A stored fingerprint is compared on every read — a
                // mismatch (exclusions changed) is treated as a cache miss.
                $exclusions_raw   = isset( $_POST['exclusions'] ) ? sanitize_textarea_field( wp_unslash( $_POST['exclusions'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
                $exclusions       = array_filter( array_map( 'trim', explode( "\n", $exclusions_raw ) ) );
                $exclusions_fp    = md5( wp_json_encode( $exclusions ) );

                $cached = get_transient( 'hostwpio_fm_disk_estimate' );
                if ( is_array( $cached ) && isset( $cached['exclusions_fp'] ) && $cached['exclusions_fp'] === $exclusions_fp ) {
                        wp_send_json_success( $cached );
                }

                HostWPIO_FM_Helpers::tick_start();
                $content_dir = untrailingslashit( HostWPIO_FM_Helpers::content_dir() );
                $abspath     = untrailingslashit( HostWPIO_FM_Helpers::site_root() );
                $bytes       = 0;
                $partial     = false;

                // wp-content: everything EXCEPT this plugin's own working dirs and
                // the default-excluded noise, plus whatever the user excluded.
                if ( is_dir( $content_dir ) ) {
                        $always_excluded = HostWPIO_FM_Helpers::excluded_content_dirs();
                        $base_len        = strlen( trailingslashit( $content_dir ) );
                        $it              = new RecursiveIteratorIterator(
                                new RecursiveDirectoryIterator( $content_dir, FilesystemIterator::SKIP_DOTS ),
                                RecursiveIteratorIterator::LEAVES_ONLY,
                                RecursiveIteratorIterator::CATCH_GET_CHILD
                        );
                        foreach ( $it as $file ) {
                                $rel = substr( $file->getPathname(), $base_len );
                                $top = strtok( $rel, '/' );
                                if ( in_array( $top, $always_excluded, true ) || in_array( $rel, $always_excluded, true ) ) {
                                        continue;
                                }
                                if ( $exclusions && HostWPIO_FM_Helpers::is_excluded( $rel, $exclusions ) ) {
                                        continue;
                                }
                                if ( $file->isFile() ) {
                                        $bytes += $file->getSize();
                                }
                                if ( ! HostWPIO_FM_Helpers::have_time( 3.0 ) ) {
                                        $partial = true;
                                        break; // Huge site: report what we measured so far as a floor.
                                }
                        }
                }

                // Site root: everything except wp-content, WordPress core, and the
                // permanent safety blocklist — mirrors what
                // HostWPIO_FM_Enumerator::enumerate_root_tick() actually migrates.
                if ( ! $partial && is_dir( $abspath ) ) {
                        $noise    = HostWPIO_FM_Helpers::excluded_root_noise();
                        $base_len = strlen( trailingslashit( $abspath ) );
                        $it       = new RecursiveIteratorIterator(
                                new RecursiveDirectoryIterator( $abspath, FilesystemIterator::SKIP_DOTS ),
                                RecursiveIteratorIterator::LEAVES_ONLY,
                                RecursiveIteratorIterator::CATCH_GET_CHILD
                        );
                        foreach ( $it as $file ) {
                                $path = $file->getPathname();
                                if ( $content_dir === $path || 0 === strpos( $path, $content_dir . '/' ) ) {
                                        continue; // Already counted above.
                                }
                                $rel = substr( $path, $base_len );
                                if ( HostWPIO_FM_Helpers::is_root_file_blocked( $rel ) || HostWPIO_FM_Helpers::is_excluded( $rel, $noise ) ) {
                                        continue;
                                }
                                if ( $exclusions && HostWPIO_FM_Helpers::is_excluded( $rel, $exclusions ) ) {
                                        continue;
                                }
                                if ( $file->isFile() ) {
                                        $bytes += $file->getSize();
                                }
                                if ( ! HostWPIO_FM_Helpers::have_time( 3.0 ) ) {
                                        $partial = true;
                                        break;
                                }
                        }
                }

                $free   = HostWPIO_FM_Helpers::free_space( HostWPIO_FM_Helpers::content_dir() );
                $verdict = 'unknown';
                if ( null !== $free && $bytes > 0 ) {
                        if ( $free > $bytes * 1.2 ) {
                                $verdict = 'ok';
                        } elseif ( $free > $bytes * 0.9 ) {
                                $verdict = 'tight';
                        } else {
                                $verdict = 'low';
                        }
                }

                $payload = array(
                        'site_size'  => HostWPIO_FM_Helpers::human_bytes( $bytes ),
                        'free_space' => null !== $free ? HostWPIO_FM_Helpers::human_bytes( $free ) : null,
                        'partial'    => $partial,
                        'verdict'    => $verdict,
                        // Not read by the client — used on the next request to
                        // tell "same exclusions, safe to reuse" from "changed,
                        // scan again."
                        'exclusions_fp' => $exclusions_fp,
                );
                set_transient( 'hostwpio_fm_disk_estimate', $payload, 10 * MINUTE_IN_SECONDS );
                wp_send_json_success( $payload );
        }

        /**
         * List the items directly inside a given folder, so the "Advanced"
         * panel can show the real WordPress install one level at a time.
         * Purely a transparency view — every item still migrates by default.
         *
         * Lazy/one-level-at-a-time by design: a folder like wp-content/uploads
         * can hold tens of thousands of files. Plugins and themes are shown
         * as single, non-expandable toggle rows — excluding part of a plugin
         * can silently break it, so only a whole-plugin toggle is safe.
         *
         * @param string $rel Relative path from the WordPress installation
         *                    root ('' for the root itself). Untrusted input —
         *                    validated below to stay inside ABSPATH.
         */
        public static function ajax_list_root_items() {
                self::gate(); // phpcs:ignore WordPress.Security.NonceVerification.Missing — verified via self::gate()

                $abspath = untrailingslashit( HostWPIO_FM_Helpers::site_root() );
                $content = untrailingslashit( HostWPIO_FM_Helpers::content_dir() );
                // Normalized ONCE, here, and used everywhere below — every
                // consumer must see the same string for containment checks.
                $rel_in = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
                $rel_in = trim( str_replace( '\\', '/', $rel_in ), '/' );

                $target = self::resolve_browsable_path( $abspath, $rel_in );
                if ( is_wp_error( $target ) ) {
                        wp_send_json_error( array( 'message' => $target->get_error_message() ) );
                }

                // The plugins/themes FOLDERS are browsable one level deep (so
                // each individual plugin/theme gets its own checkbox), but this
                // call must never list files INSIDE an individual plugin/theme
                // folder — a whole-plugin/theme toggle is the only safe version.
                $content_rel = ( 0 === strpos( $content, $abspath . '/' ) ) ? substr( $content, strlen( $abspath ) + 1 ) : '';
                if ( '' !== $content_rel ) {
                        foreach ( array( 'plugins', 'themes' ) as $component ) {
                                $component_prefix   = $content_rel . '/' . $component; // e.g. "wp-content/plugins" — browsable, lists individual plugins.
                                $inside_item_prefix = $component_prefix . '/'; // e.g. "wp-content/plugins/" — anything starting with this IS one level inside a specific plugin/theme, and blocked.
                                if ( $rel_in !== $component_prefix && 0 === strpos( $rel_in . '/', $inside_item_prefix ) ) {
                                        wp_send_json_error( array( 'message' => __( 'Individual plugin/theme files cannot be browsed — exclude the whole plugin/theme instead.', 'fast-migrate-server-to-server' ) ) );
                                }
                        }
                }

                $items = self::scan_browsable_dir( $target, $rel_in, $abspath, $content, $content_rel );
                if ( is_wp_error( $items ) ) {
                        wp_send_json_error( array( 'message' => $items->get_error_message() ) );
                }

                wp_send_json_success( array( 'path' => $rel_in, 'items' => $items ) );
        }

        /**
         * Standalone host-capability probe for the "Hosting Environment"
         * sidebar card — proactive, works BEFORE any migration job exists,
         * so restrictive-host warnings are visible the moment the page loads.
         */
        public static function ajax_host_profile() {
                self::gate();

                // Cached briefly: probe() spawns test processes, which is cheap
                // but not free — host capabilities rarely change between visits.
                $cached = get_transient( 'hostwpio_fm_host_profile' );
                if ( is_array( $cached ) ) {
                        wp_send_json_success( array( 'local' => $cached ) );
                }

                $summary = HostWPIO_FM_Prober::summary( HostWPIO_FM_Prober::probe() );
                set_transient( 'hostwpio_fm_host_profile', $summary, HOUR_IN_SECONDS );
                wp_send_json_success( array( 'local' => $summary ) );
        }

        /**
         * Turn an already-normalized relative path from the browser into a
         * validated absolute directory path, guaranteed to stay inside
         * ABSPATH. This is the one thing in this whole feature that MUST be
         * airtight: an AJAX endpoint that turns "which folder do you want to
         * look inside" into a filesystem read is exactly the shape of a
         * path-traversal bug if it trusts the input even slightly.
         *
         * @param string $abspath Absolute WordPress root (untrailingslashed).
         * @param string $rel     Relative path, already normalized by the caller.
         * @return string|WP_Error Absolute, validated directory path.
         */
        private static function resolve_browsable_path( $abspath, $rel ) {
                // Reject anything with a literal ".." segment before touching
                // the filesystem — a fast first filter (the authoritative check
                // is the realpath() containment check below).
                if ( '' !== $rel && false !== strpos( $rel, '..' ) ) {
                        return new WP_Error( 'hostwpio_fm_browse_invalid', __( 'Invalid path.', 'fast-migrate-server-to-server' ) );
                }

                $candidate = '' === $rel ? $abspath : $abspath . '/' . $rel;

                // realpath() resolves remaining ../ segments AND symlinks — the
                // authoritative check. Anything outside ABSPATH is rejected.
                $real = realpath( $candidate );
                if ( false === $real ) {
                        return new WP_Error( 'hostwpio_fm_browse_missing', __( 'That folder no longer exists.', 'fast-migrate-server-to-server' ) );
                }
                $real_abspath = realpath( $abspath );
                if ( $real !== $real_abspath && 0 !== strpos( $real . '/', rtrim( $real_abspath, '/' ) . '/' ) ) {
                        return new WP_Error( 'hostwpio_fm_browse_outside', __( 'That path is outside the WordPress installation.', 'fast-migrate-server-to-server' ) );
                }
                if ( ! is_dir( $real ) ) {
                        return new WP_Error( 'hostwpio_fm_browse_not_dir', __( 'That is not a folder.', 'fast-migrate-server-to-server' ) );
                }
                return $real;
        }

        /**
         * Scan one directory's immediate contents and shape each entry for
         * the browser UI — blocked/noise/component classification mirrors
         * the REAL migration walk exactly (HostWPIO_FM_Helpers::is_root_file_blocked(),
         * excluded_root_noise(), excluded_content_dirs()) so nothing shown
         * here as "excludable" behaves differently from what actually ships.
         *
         * @param string $abs_dir     Absolute, already-validated directory to scan.
         * @param string $rel_dir     That directory's path relative to ABSPATH ('' for root).
         * @param string $abspath     WordPress root (untrailingslashed).
         * @param string $content     wp-content dir (untrailingslashed).
         * @param string $content_rel wp-content's path relative to ABSPATH, or '' if not nested.
         * @return array[]|WP_Error
         */
        private static function scan_browsable_dir( $abs_dir, $rel_dir, $abspath, $content, $content_rel ) {
                $entries = @scandir( $abs_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                if ( false === $entries ) {
                        return new WP_Error( 'hostwpio_fm_browse_unreadable', __( 'Could not read that folder.', 'fast-migrate-server-to-server' ) );
                }

                $root_noise    = HostWPIO_FM_Helpers::excluded_root_noise();
                $content_noise = HostWPIO_FM_Helpers::excluded_content_dirs();
                $is_root       = ( '' === $rel_dir );
                $is_content    = ( '' !== $content_rel && ( $rel_dir === $content_rel ) );
                $inside_content = ( '' !== $content_rel && ( $rel_dir === $content_rel || 0 === strpos( $rel_dir . '/', $content_rel . '/' ) ) );

                // Are we listing the immediate contents of wp-content/plugins
                // or wp-content/themes? If so, every entry is one individual
                // plugin/theme folder — checkable, but never expandable further.
                $plugin_or_theme_component = null;
                if ( '' !== $content_rel ) {
                        foreach ( array( 'plugins', 'themes' ) as $component_name ) {
                                if ( $rel_dir === $content_rel . '/' . $component_name ) {
                                        $plugin_or_theme_component = $component_name;
                                        break;
                                }
                        }
                }

                $items = array();
                foreach ( $entries as $entry ) {
                        if ( '.' === $entry || '..' === $entry ) {
                                continue;
                        }
                        $abs = $abs_dir . '/' . $entry;
                        $rel = '' === $rel_dir ? $entry : $rel_dir . '/' . $entry;

                        // NOTE: wp-content is listed as a normal checkable folder
                        // row when scanning the root — this function only lists
                        // ONE directory's immediate children per call.
                        $is_dir_entry = is_dir( $abs );

                        // At the wp-content level, plugins/themes are EXPANDABLE
                        // folders (browsing into them lists individual plugins/themes).
                        $is_plugins_or_themes_folder = ( $is_content && $is_dir_entry && in_array( $entry, array( 'plugins', 'themes' ), true ) );

                        // One level INSIDE plugins/themes: this entry IS an
                        // individual plugin/theme — checkable as a whole unit only.
                        $is_individual_plugin_or_theme = ( null !== $plugin_or_theme_component && $is_dir_entry );

                        $blocked = false;
                        $noise   = false;

                        if ( $is_root ) {
                                $blocked = HostWPIO_FM_Helpers::is_root_file_blocked( $rel )
                                        || ( $is_dir_entry && HostWPIO_FM_Helpers::is_root_file_blocked( $rel . '/' ) );
                                $noise   = ! $blocked && HostWPIO_FM_Helpers::is_excluded( $rel, $root_noise );
                        } elseif ( $is_individual_plugin_or_theme && 'plugins' === $plugin_or_theme_component ) {
                                // FastMigrate never migrates itself — the ONE
                                // permanently blocked entry at this level.
                                $blocked = ( 'fast-migrate-server-to-server' === $entry );
                        } elseif ( $inside_content ) {
                                // Universal wp-content exclusions match by TOP-LEVEL name
                                // relative to wp-content itself.
                                $content_rel_path = substr( $rel, strlen( $content_rel ) + 1 );
                                $top              = strtok( $content_rel_path, '/' );
                                $noise            = in_array( $top, $content_noise, true ) || in_array( $content_rel_path, $content_noise, true );
                        } else {
                                // Somewhere at the root level but not wp-content and not
                                // the top of the tree — still subject to the permanent
                                // blocklist for safety.
                                $blocked = HostWPIO_FM_Helpers::is_root_file_blocked( $rel )
                                        || ( $is_dir_entry && HostWPIO_FM_Helpers::is_root_file_blocked( $rel . '/' ) );
                        }

                        // Component rows (plugins/themes) still get a real size —
                        // they're usually the largest thing in wp-content.
                        $bytes     = 0;
                        $truncated = false;
                        if ( ! $blocked ) {
                                if ( $is_dir_entry ) {
                                        $scanned = 0;
                                        try {
                                                $it = new RecursiveIteratorIterator(
                                                        new RecursiveDirectoryIterator( $abs, FilesystemIterator::SKIP_DOTS )
                                                );
                                                foreach ( $it as $file ) {
                                                        if ( $file->isFile() ) {
                                                                $bytes += $file->getSize();
                                                        }
                                                        if ( ++$scanned > 20000 ) {
                                                                $truncated = true;
                                                                break;
                                                        }
                                                }
                                        } catch ( Exception $e ) {
                                                $truncated = true; // Unreadable subfolder somewhere inside; size is a partial floor.
                                        }
                                } elseif ( is_file( $abs ) ) {
                                        $bytes = filesize( $abs );
                                }
                        }

                        // The exclusions textarea matches root-level items relative
                        // to ABSPATH but anything inside wp-content relative to
                        // WP_CONTENT_DIR. "rel" is always ABSPATH-relative;
                        // "exclude_path" is whichever basis the REAL matcher uses
                        // — using the wrong one would silently exclude nothing.
                        $exclude_path = $inside_content ? substr( $rel, strlen( $content_rel ) + 1 ) : $rel;

                        $items[] = array(
                                'name'          => $entry,
                                'rel'           => $rel,
                                'exclude_path'  => $exclude_path,
                                'type'          => $is_dir_entry ? 'folder' : 'file',
                                'size'          => HostWPIO_FM_Helpers::human_bytes( $bytes ),
                                'truncated'     => $truncated,
                                'blocked'       => $blocked,
                                'noise'         => $noise,
                                // 'plugins'|'themes'|null — used only for the folder
                                // icon/badge.
                                'component'          => $is_plugins_or_themes_folder ? $entry : null,
                                'is_plugin_or_theme' => $is_individual_plugin_or_theme,
                                'expandable'         => $is_dir_entry && ! $blocked && ! $is_individual_plugin_or_theme,
                        );
                }

                usort(
                        $items,
                        function ( $a, $b ) {
                                if ( $a['type'] !== $b['type'] ) {
                                        return 'folder' === $a['type'] ? -1 : 1; // Folders first, like a normal file browser.
                                }
                                return strcasecmp( $a['name'], $b['name'] );
                        }
                );

                return $items;
        }

        /**
         * Revoke key + delete source backup.
         */
        public static function ajax_revoke() {
                self::gate();

                HostWPIO_FM_Keys::revoke();
                $job = HostWPIO_FM_State::get_active_job();
                if ( $job && 'source' === $job['role'] ) {
                        HostWPIO_FM_Helpers::rm_rf_budgeted( $job['dir'] );
                        HostWPIO_FM_State::clear_active_job();
                        delete_transient( 'hostwpio_fm_disk_estimate' );
                }
                wp_send_json_success();
        }

        /* ---------------------------------------------------------------------
         * Integrity check (optional, informational — see HostWPIO_FM_Integrity).
         * Independent of the migration job system: never reads or writes
         * HostWPIO_FM_State's active-job slot.
         * ------------------------------------------------------------------- */

        /**
         * Start a fresh integrity check.
         */
        public static function ajax_integrity_start() {
                self::gate();

                $result = HostWPIO_FM_Integrity::start();
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }
                // Drive the first tick synchronously so the UI has something to
                // show immediately instead of a blank "running" state.
                $state = HostWPIO_FM_Integrity::tick();
                wp_send_json_success( self::integrity_payload( $state ) );
        }

        /**
         * Poll (and advance) the running integrity check.
         */
        public static function ajax_integrity_status() {
                self::gate();

                $state = HostWPIO_FM_Integrity::get_state();
                if ( $state && 'running' === $state['status'] ) {
                        $state = HostWPIO_FM_Integrity::tick();
                }
                wp_send_json_success( self::integrity_payload( $state ) );
        }

        /**
         * Discard the last integrity check result.
         */
        public static function ajax_integrity_reset() {
                self::gate();

                HostWPIO_FM_Integrity::reset();
                wp_send_json_success();
        }

        /**
         * Shape the integrity state for the admin UI.
         *
         * @param array|null $state Raw integrity state.
         * @return array
         */
        private static function integrity_payload( $state ) {
                if ( ! $state ) {
                        return array( 'status' => 'idle' );
                }
                $total   = isset( $state['queue'] ) ? count( $state['queue'] ) : 0;
                $results = isset( $state['results'] ) ? $state['results'] : array();
                return array(
                        'status'   => $state['status'],
                        'progress' => array(
                                'done'    => isset( $state['index'] ) ? $state['index'] : 0,
                                'total'   => $total,
                                'percent' => $total > 0 ? (int) round( 100 * ( isset( $state['index'] ) ? $state['index'] : 0 ) / $total ) : 0,
                        ),
                        'results'  => $results,
                        'updated'  => isset( $state['updated'] ) ? $state['updated'] : 0,
                );
        }
}
