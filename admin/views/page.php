<?php
/**
 * Admin page shell.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}
?>
<div class="wrap hostwpio-fm-wrap">
        <div class="hostwpio-fm-header">
                <h1><?php esc_html_e( 'FastMigrate', 'fast-migrate-server-to-server' ); ?></h1>
                <span class="hostwpio-fm-credit">
                        <?php
                        /*
                         * The heart is its own placeholder (not baked into the
                         * translatable string) so it can carry a color class —
                         * wrapping it in a span with explicit color makes it
                         * consistently red everywhere.
                         */
                        echo wp_kses_post(
                                sprintf(
                                        /* translators: 1: red heart icon (HTML), 2: HostWP.io link (HTML) */
                                        __( 'Built with %1$s by the team at %2$s', 'fast-migrate-server-to-server' ),
                                        '<span class="hostwpio-fm-heart" aria-hidden="true">❤</span>',
                                        '<a href="https://hostwp.io" target="_blank" rel="noopener">HostWP.io</a>'
                                )
                        );
                        ?>
                </span>
        </div>

        <p class="hostwpio-fm-tagline">
                <strong><?php esc_html_e( 'Direct site-to-site', 'fast-migrate-server-to-server' ); ?></strong>
                <?php esc_html_e( 'WordPress migrations. Generate a key on the source site, paste it on the destination — done.', 'fast-migrate-server-to-server' ); ?>
        </p>

        <div id="hostwpio-fm-htaccess-status" class="hostwpio-fm-htaccess-status" style="display:none">
                <span class="dashicons"></span>
                <span id="hostwpio-fm-htaccess-status-text"></span>
        </div>

        <div id="hostwpio-fm-php-gate-notice" class="hostwpio-fm-htaccess-status hostwpio-fm-htaccess-status-danger" style="display:none">
                <span class="dashicons dashicons-warning"></span>
                <span id="hostwpio-fm-php-gate-notice-text"></span>
        </div>

        <div id="hostwpio-fm-sticky-alert" class="hostwpio-fm-sticky-alert" style="display:none">
                <span class="dashicons dashicons-warning"></span>
                <span id="hostwpio-fm-sticky-alert-text"></span>
        </div>

        <?php
        /*
         * WordPress core moves every admin_notices/all_admin_notices output
         * to right after the first element carrying the "wp-header-end" class.
         * Placing the marker here keeps notices in their own row below the header.
         */
        ?>
        <hr class="wp-header-end" />

        <div class="hostwpio-fm-columns">
                <div class="hostwpio-fm-main">

                        <div id="hostwpio-fm-job-panel" class="hostwpio-fm-card" style="display:none">
                                <div id="hostwpio-fm-trophy" class="hostwpio-fm-trophy" style="display:none">
                                        <div class="hostwpio-fm-trophy-main">
                                                <span class="hostwpio-fm-trophy-icon">🏆</span>
                                                <span id="hostwpio-fm-trophy-text"></span>
                                        </div>
                                </div>
                                <h2 id="hostwpio-fm-job-title"></h2>
                                <div class="hostwpio-fm-progress-track">
                                        <div id="hostwpio-fm-progress-bar" class="hostwpio-fm-progress-bar"></div>
                                        <span id="hostwpio-fm-progress-pct" class="hostwpio-fm-progress-pct"></span>
                                </div>
                                <p id="hostwpio-fm-progress-label" class="hostwpio-fm-label"></p>
                                <p id="hostwpio-fm-activity" class="hostwpio-fm-activity" style="display:none">
                                        <span class="hostwpio-fm-activity-dot"></span>
                                        <span id="hostwpio-fm-activity-text"></span>
                                </p>

                                <div id="hostwpio-fm-speed" class="hostwpio-fm-speed" style="display:none">
                                        <span class="hostwpio-fm-speed-node">
                                                <span class="dashicons dashicons-database-export"></span>
                                                <span><?php esc_html_e( 'Source server', 'fast-migrate-server-to-server' ); ?></span>
                                        </span>
                                        <span class="hostwpio-fm-speed-arrow">→</span>
                                        <span class="hostwpio-fm-speed-rate">
                                                <?php esc_html_e( 'Transfer speed:', 'fast-migrate-server-to-server' ); ?>
                                                <strong id="hostwpio-fm-speed-rate">—</strong>
                                        </span>
                                        <span class="hostwpio-fm-speed-arrow">→</span>
                                        <span class="hostwpio-fm-speed-node">
                                                <span class="dashicons dashicons-database-import"></span>
                                                <span><?php esc_html_e( 'This server', 'fast-migrate-server-to-server' ); ?></span>
                                        </span>
                                        <span id="hostwpio-fm-live-strip" class="hostwpio-fm-live-strip"></span>
                                        <span class="hostwpio-fm-speed-note">
                                                <?php esc_html_e( 'This speed is set by whichever is the slower of the two hosts (or the network between them) — not by the plugin. A slow number here can mean the SOURCE is throttled just as often as the destination.', 'fast-migrate-server-to-server' ); ?>
                                        </span>
                                </div>

                                
                                <div id="hostwpio-fm-job-errors" class="hostwpio-fm-errors"></div>
                                <div id="hostwpio-fm-job-warnings" class="hostwpio-fm-warnings"></div>

                                <!-- Recovery Guidance Panel: shown when an error has actionable fix steps -->
                                <div id="hostwpio-fm-recovery" class="hostwpio-fm-recovery" style="display:none">
                                	<div class="hostwpio-fm-recovery-header">
                                		<span class="dashicons dashicons-info"></span>
                                		<h3 id="hostwpio-fm-recovery-title"></h3>
                                	</div>
                                	<div class="hostwpio-fm-recovery-body">
                                		<p><?php esc_html_e( 'Here\'s how to fix this:', 'fast-migrate-server-to-server' ); ?></p>
                                		<ol id="hostwpio-fm-recovery-steps" class="hostwpio-fm-recovery-steps"></ol>
                                	</div>
                                </div>

                                <!-- Diagnosis Panel: shown when site is broken after migration (needs_attention phase) -->
                                <div id="hostwpio-fm-diagnosis" class="hostwpio-fm-diagnosis" style="display:none">
                                        <div class="hostwpio-fm-diagnosis-header">
                                                <span class="dashicons dashicons-warning"></span>
                                                <h3><?php esc_html_e( 'Site Needs Attention After Migration', 'fast-migrate-server-to-server' ); ?></h3>
                                        </div>
                                        <div class="hostwpio-fm-diagnosis-body">
                                                <p class="hostwpio-fm-diagnosis-intro"><?php esc_html_e( 'Your migration completed successfully (all files transferred and verified), but your site is returning an error when we try to load it. This is usually easy to fix — see below.', 'fast-migrate-server-to-server' ); ?></p>

                                                <div class="hostwpio-fm-diagnosis-cause">
                                                        <strong><?php esc_html_e( 'Most Likely Cause:', 'fast-migrate-server-to-server' ); ?></strong>
                                                        <span id="hostwpio-fm-diagnosis-cause-text"></span>
                                                </div>

                                                <div id="hostwpio-fm-diagnosis-php" class="hostwpio-fm-diagnosis-php" style="display:none">
                                                        <table class="hostwpio-fm-diagnosis-table">
                                                                <tr>
                                                                        <td><strong>Source Server PHP:</strong></td>
                                                                        <td id="hostwpio-fm-diagnosis-src-php"></td>
                                                                </tr>
                                                                <tr>
                                                                        <td><strong>This Server PHP:</strong></td>
                                                                        <td id="hostwpio-fm-diagnosis-dst-php"></td>
                                                                </tr>
                                                        </table>
                                                </div>

                                                <h4><?php esc_html_e( 'How to Fix:', 'fast-migrate-server-to-server' ); ?></h4>
                                                <ol id="hostwpio-fm-diagnosis-steps" class="hostwpio-fm-diagnosis-steps"></ol>

                                                <div class="hostwpio-fm-diagnosis-actions">
                                                        <a href="#" id="hostwpio-fm-diagnosis-link" target="_blank" class="button button-primary">
                                                                <?php esc_html_e( 'View Full Diagnosis Page', 'fast-migrate-server-to-server' ); ?>
                                                        </a>
                                                        <button type="button" class="button" id="hostwpio-fm-btn-retry-health">
                                                                <?php esc_html_e( 'Check Again', 'fast-migrate-server-to-server' ); ?>
                                                        </button>
                                                </div>

                                                <p class="hostwpio-fm-diagnosis-note">
                                                        <span class="dashicons dashicons-info"></span>
                                                        <?php esc_html_e( 'Your previous site is safe — you can use Rollback below if you can\'t fix this quickly.', 'fast-migrate-server-to-server' ); ?>
                                                </p>
                                        </div>
                                </div>

                                <div id="hostwpio-fm-key-result" style="display:none">
                                        <p><strong><?php esc_html_e( 'Migration key — paste this on the destination site:', 'fast-migrate-server-to-server' ); ?></strong></p>
                                        <div class="hostwpio-fm-key-row">
                                                <textarea id="hostwpio-fm-key-output" readonly rows="4" placeholder="<?php esc_attr_e( 'Generating your key…', 'fast-migrate-server-to-server' ); ?>"></textarea>
                                                <button type="button" class="button button-primary" id="hostwpio-fm-copy-key" disabled><?php esc_html_e( 'Preparing…', 'fast-migrate-server-to-server' ); ?></button>
                                        </div>
                                        <p class="description hostwpio-fm-key-tip">
                                                <span class="dashicons dashicons-superhero"></span>
                                                <strong><?php esc_html_e( 'Wait for preparation to complete first!', 'fast-migrate-server-to-server' ); ?></strong>
                                                <?php esc_html_e( 'Once preparation finishes and you see the key, copy it and paste it on the destination site. The key stays valid for 24 hours and can be reused — paste it again anytime in that window to re-migrate without repacking everything.', 'fast-migrate-server-to-server' ); ?>
                                        </p>
                                </div>

                                <p class="hostwpio-fm-actions">
                                        <button type="button" class="button button-primary hostwpio-fm-btn-highlight-ok" id="hostwpio-fm-btn-confirm" style="display:none"><?php esc_html_e( 'Site looks good — remove rollback data', 'fast-migrate-server-to-server' ); ?></button>
                                        <button type="button" class="button hostwpio-fm-btn-highlight-warn" id="hostwpio-fm-btn-rollback" style="display:none"><?php esc_html_e( 'Rollback', 'fast-migrate-server-to-server' ); ?></button>
                                        <button type="button" class="button button-primary hostwpio-fm-btn-highlight-warn" id="hostwpio-fm-btn-force-gate" style="display:none"><?php esc_html_e( 'Migrate anyway (disable incompatible plugins)', 'fast-migrate-server-to-server' ); ?></button>
                                        <button type="button" class="button" id="hostwpio-fm-btn-abort" style="display:none"><?php esc_html_e( 'Abort migration', 'fast-migrate-server-to-server' ); ?></button>
                                        <button type="button" class="button" id="hostwpio-fm-btn-cancel-prep" style="display:none"><?php esc_html_e( 'Cancel preparation', 'fast-migrate-server-to-server' ); ?></button>
                                        <button type="button" class="button" id="hostwpio-fm-btn-revoke" style="display:none"><?php esc_html_e( 'Revoke key & delete backup', 'fast-migrate-server-to-server' ); ?></button>
                                        <button type="button" class="button hostwpio-fm-btn-highlight-neutral" id="hostwpio-fm-btn-reset" style="display:none"><?php esc_html_e( 'Start over', 'fast-migrate-server-to-server' ); ?></button>
                                </p>

                                <details class="hostwpio-fm-log-details" open>
                                        <summary><?php esc_html_e( 'Activity log', 'fast-migrate-server-to-server' ); ?></summary>
                                        <p class="description">
                                                <?php esc_html_e( 'The full log for this migration, updated live.', 'fast-migrate-server-to-server' ); ?>
                                                <a href="#" id="hostwpio-fm-download-log" style="display:none"><?php esc_html_e( 'Download as a text file', 'fast-migrate-server-to-server' ); ?></a>
                                        </p>
                                        <pre id="hostwpio-fm-log"></pre>
                                </details>
                        </div>

                        <div id="hostwpio-fm-tabs" class="hostwpio-fm-tabs">
                                <nav class="nav-tab-wrapper">
                                        <a href="#" class="nav-tab nav-tab-active" data-tab="integrity"><span class="dashicons dashicons-shield"></span> <?php esc_html_e( 'Pre-Migration Security Check', 'fast-migrate-server-to-server' ); ?></a>
                                        <a href="#" class="nav-tab" data-tab="source"><span class="dashicons dashicons-database-export"></span> <?php esc_html_e( 'This site is the SOURCE', 'fast-migrate-server-to-server' ); ?></a>
                                        <a href="#" class="nav-tab" data-tab="dest"><span class="dashicons dashicons-database-import"></span> <?php esc_html_e( 'This site is the DESTINATION', 'fast-migrate-server-to-server' ); ?></a>
                                </nav>

                                <div id="hostwpio-fm-tab-integrity" class="hostwpio-fm-tab hostwpio-fm-card">
                                        <h2><span class="dashicons dashicons-shield"></span> <?php esc_html_e( 'Pre-Migration Security Check (optional)', 'fast-migrate-server-to-server' ); ?></h2>
                                        <p class="description">
                                                <?php esc_html_e( 'Compares this site’s WordPress core, plugin, and theme files against the official versions published on WordPress.org — a quick way to spot unexpected changes.', 'fast-migrate-server-to-server' ); ?>
                                        </p>
                                        <p class="description">
                                                <?php esc_html_e( 'Also flags any core, plugin, or theme with a newer version available, so you can update to a clean setup before migrating.', 'fast-migrate-server-to-server' ); ?>
                                        </p>
                                        <p class="description">
                                                <strong><?php esc_html_e( 'Purely informational', 'fast-migrate-server-to-server' ); ?></strong>
                                                <?php esc_html_e( ': it never blocks or changes anything on its own, and premium/custom items simply show as “not checked” since WordPress.org has nothing to compare them against.', 'fast-migrate-server-to-server' ); ?>
                                        </p>
                                        <p class="description hostwpio-fm-scope-note hostwpio-fm-scope-note-ok">
                                                <span class="dashicons dashicons-yes-alt"></span>
                                                <strong><?php esc_html_e( 'Best practice: run this on the SOURCE site before you migrate.', 'fast-migrate-server-to-server' ); ?></strong>
                                                <?php esc_html_e( 'Migrating a clean, verified site means you’re never carrying over a hidden problem to the new server.', 'fast-migrate-server-to-server' ); ?>
                                        </p>
                                        <p>
                                                <button type="button" class="button button-primary button-hero" id="hostwpio-fm-integrity-start"><?php esc_html_e( 'Run Security Check', 'fast-migrate-server-to-server' ); ?></button>
                                                <button type="button" class="button" id="hostwpio-fm-integrity-reset" style="display:none"><?php esc_html_e( 'Clear results', 'fast-migrate-server-to-server' ); ?></button>
                                        </p>
                                        <div id="hostwpio-fm-integrity-progress" style="display:none">
                                                <div class="hostwpio-fm-progress-track">
                                                        <div id="hostwpio-fm-integrity-bar" class="hostwpio-fm-progress-bar" style="width:2%"></div>
                                                        <span id="hostwpio-fm-integrity-pct" class="hostwpio-fm-progress-pct"></span>
                                                </div>
                                                <p id="hostwpio-fm-integrity-label" class="hostwpio-fm-label"></p>
                                        </div>
                                        <div id="hostwpio-fm-integrity-modified-banner" class="notice notice-warning inline hostwpio-fm-integrity-modified-banner" style="display:none"><p></p></div>
                                        <div id="hostwpio-fm-integrity-results"></div>
                                </div>

                                <div id="hostwpio-fm-tab-source" class="hostwpio-fm-tab hostwpio-fm-card" style="display:none">
                                        <h2><?php esc_html_e( 'Send this site somewhere else', 'fast-migrate-server-to-server' ); ?></h2>
                                        <p><?php esc_html_e( 'Prepares a full copy of this site (database, plugins, themes, uploads) and gives you a migration key. Paste the key on the destination site and it pulls everything directly, site-to-site — no manual downloads or uploads.', 'fast-migrate-server-to-server' ); ?></p>

                                        <?php
                                        /*
                                         * Two "please temporarily disable X" heads-up notices, shown
                                         * on the SOURCE tab only — both are about the DESTINATION
                                         * being able to reach and read from THIS (source) site during
                                         * the pull, so they only make sense where the source-side
                                         * settings actually live.
                                         */
                                        ?>
                                        <p class="description hostwpio-fm-caching-tip">
                                                <span class="dashicons dashicons-warning"></span>
                                                <strong><?php esc_html_e( 'On a strict caching setup, consider pausing caching during the migration.', 'fast-migrate-server-to-server' ); ?></strong>
                                                <?php esc_html_e( 'This plugin already tells caching layers never to store its own responses, but a small number of caching plugins or CDNs ignore that request. If a migration ever looks stuck or the Activity Log repeats the exact same line for a long time, temporarily disable any caching plugin and/or server-side cache (e.g. LiteSpeed Cache, Cloudflare) on this site and try again.', 'fast-migrate-server-to-server' ); ?>
                                        </p>

                                        <p class="description hostwpio-fm-caching-tip">
                                                <span class="dashicons dashicons-shield-alt"></span>
                                                <strong><?php esc_html_e( 'Security plugins and CDN/firewall protection can block the destination from reaching this site.', 'fast-migrate-server-to-server' ); ?></strong>
                                                <?php esc_html_e( 'This is a direct server-to-server migration, so the destination server needs to connect to this site to pull the backup. Security plugins (e.g. Wordfence, iThemes Security) or CDN/firewall protection (e.g. Cloudflare) can block that connection. Please temporarily disable any security solution on this site during the migration, then re-enable it once done.', 'fast-migrate-server-to-server' ); ?>
                                        </p>

                                        <div class="notice notice-info inline" id="hostwpio-fm-disk-notice"><p>
                                                <strong><?php esc_html_e( 'Before you start:', 'fast-migrate-server-to-server' ); ?></strong>
                                                <span id="hostwpio-fm-disk-text"><?php esc_html_e( 'checking your site size and free disk space…', 'fast-migrate-server-to-server' ); ?></span>
                                        </p></div>

                                        <p class="description hostwpio-fm-scope-note">
                                                <span class="dashicons dashicons-yes-alt"></span>
                                                <?php esc_html_e( 'By default this migrates the', 'fast-migrate-server-to-server' ); ?>
                                                <strong><?php esc_html_e( 'ENTIRE WordPress installation', 'fast-migrate-server-to-server' ); ?></strong>
                                                <?php esc_html_e( '— database, plugins, themes, uploads, and every other file/folder at the site root (like robots.txt or custom files) — except', 'fast-migrate-server-to-server' ); ?>
                                                <strong><?php esc_html_e( 'wp-config.php, WordPress core files, .git, and vendor/node_modules', 'fast-migrate-server-to-server' ); ?></strong>
                                                <?php esc_html_e( ', which are never touched.', 'fast-migrate-server-to-server' ); ?>
                                        </p>
                                        <p class="description">
                                                <strong><?php esc_html_e( '.htaccess', 'fast-migrate-server-to-server' ); ?></strong>
                                                <?php esc_html_e( 'is excluded by default to avoid lockouts. Check it in the Advanced panel only if you specifically need it copied.', 'fast-migrate-server-to-server' ); ?>
                                        </p>

                                        <details class="hostwpio-fm-advanced">
                                                <summary><span class="dashicons dashicons-admin-generic"></span> <?php esc_html_e( 'Advanced: exclusions', 'fast-migrate-server-to-server' ); ?> <span class="hostwpio-fm-advanced-hint"><?php esc_html_e( '(skip large folders, plugins, themes, or files)', 'fast-migrate-server-to-server' ); ?></span></summary>

                                                <p class="description"><?php esc_html_e( 'What’s actually sitting in your site root:', 'fast-migrate-server-to-server' ); ?></p>
                                                <div id="hostwpio-fm-root-items" class="hostwpio-fm-root-items">
                                                        <p class="hostwpio-fm-root-items-loading description"><?php esc_html_e( 'Loading…', 'fast-migrate-server-to-server' ); ?></p>
                                                </div>

                                                <p>
                                                        <label for="hostwpio-fm-exclusions"><?php esc_html_e( 'Exclude paths (one per line, relative to the WordPress installation folder — matches anything, inside wp-content or at the site root: e.g. uploads/huge-videos, uploads/*.zip, or a custom-folder you don’t want migrated). Unchecking an item above does the same thing automatically.', 'fast-migrate-server-to-server' ); ?></label>
                                                        <textarea id="hostwpio-fm-exclusions" rows="3" class="large-text" placeholder="uploads/backups&#10;uploads/*.mp4&#10;my-custom-folder">.htaccess</textarea>
                                                        <span class="description hostwpio-fm-htaccess-default-note">
                                                                <?php esc_html_e( '.htaccess is excluded by default — a custom .htaccess with server-specific rules is a common cause of a locked-out destination after migrating. Remove it from this box (or check it above) only if you specifically need it copied over, and add any custom rules manually on the destination afterwards.', 'fast-migrate-server-to-server' ); ?>
                                                        </span>
                                                </p>
                                                <p>
                                                        <label for="hostwpio-fm-excluded-tables"><?php esc_html_e( 'Exclude database tables (one per line, with or without prefix):', 'fast-migrate-server-to-server' ); ?></label>
                                                        <textarea id="hostwpio-fm-excluded-tables" rows="2" class="large-text" placeholder="wp_actionscheduler_logs"></textarea>
                                                </p>
                                        </details>

                                        <p><button type="button" class="button button-primary button-hero" id="hostwpio-fm-generate"><?php esc_html_e( 'Prepare Migration & Generate Key', 'fast-migrate-server-to-server' ); ?></button></p>
                                </div>

                                <div id="hostwpio-fm-tab-dest" class="hostwpio-fm-tab hostwpio-fm-card" style="display:none">
                                        <h2><?php esc_html_e( 'Bring a site here', 'fast-migrate-server-to-server' ); ?></h2>
                                        <div class="notice notice-warning inline"><p>
                                                <strong><?php esc_html_e( 'Everything on this site will be replaced', 'fast-migrate-server-to-server' ); ?></strong> —
                                                <?php esc_html_e( 'database, plugins, themes and uploads become an exact clone of the source. When it finishes you’ll be taken to the login screen — sign in with the SOURCE site’s credentials to reach your new dashboard. A rollback option is kept until you confirm the result.', 'fast-migrate-server-to-server' ); ?>
                                        </p></div>

                                        <?php
                                        /*
                                         * The caching/security heads-up notices deliberately live on
                                         * the SOURCE tab only — both are about settings on the SOURCE
                                         * site, so they'd be confusing to repeat here.
                                         */
                                        ?>

                                        <p>
                                                <label for="hostwpio-fm-key-input"><strong><?php esc_html_e( 'Paste the migration key from the source site:', 'fast-migrate-server-to-server' ); ?></strong></label>
                                                <textarea id="hostwpio-fm-key-input" rows="4" class="large-text code" placeholder="FWM1.…"></textarea>
                                        </p>

                                        <p><button type="button" class="button button-primary button-hero" id="hostwpio-fm-migrate"><?php esc_html_e( 'Start Migration', 'fast-migrate-server-to-server' ); ?></button></p>
                                </div>
                        </div>

                        <div class="hostwpio-fm-duo">
                                <div class="hostwpio-fm-card hostwpio-fm-info-card">
                                        <h3><span class="dashicons dashicons-performance"></span> <?php esc_html_e( 'Why it’s fast', 'fast-migrate-server-to-server' ); ?></h3>
                                        <p>
                                                <strong><?php esc_html_e( 'Your site transfers directly between the two servers at full data-center speed', 'fast-migrate-server-to-server' ); ?></strong>
                                                <?php esc_html_e( '— your browser is never the bottleneck. The plugin probes each host and uses native acceleration (parallel streams, native database export) wherever the environment allows, with safe fallbacks everywhere else.', 'fast-migrate-server-to-server' ); ?>
                                        </p>
                                </div>

                                <div class="hostwpio-fm-card hostwpio-fm-info-card">
                                        <h3><span class="dashicons dashicons-info-outline"></span> <?php esc_html_e( 'Good to know', 'fast-migrate-server-to-server' ); ?></h3>
                                        <p><?php esc_html_e( 'Closing this tab is safe — the job continues in the background. On restricted hosts, keeping it open speeds things up.', 'fast-migrate-server-to-server' ); ?></p>
                                        <p><?php esc_html_e( 'Refreshing is safe too: your key reappears once preparation is ready.', 'fast-migrate-server-to-server' ); ?></p>
                                </div>
                        </div>
                </div>

                <aside class="hostwpio-fm-sidebar">
                        <div id="hostwpio-fm-go-live" class="hostwpio-fm-card hostwpio-fm-info-card hostwpio-fm-go-live" style="display:none">
                                <h3><span class="dashicons dashicons-migrate"></span> <?php esc_html_e( 'Search & Replace', 'fast-migrate-server-to-server' ); ?></h3>

                                <div id="hostwpio-fm-golive-form">
                                        <p>
                                                <label for="hostwpio-fm-golive-search"><?php esc_html_e( 'Find', 'fast-migrate-server-to-server' ); ?></label>
                                                <input type="text" id="hostwpio-fm-golive-search" class="widefat code" autocomplete="off" placeholder="//old.com" />
                                        </p>
                                        <p>
                                                <label for="hostwpio-fm-golive-replace"><?php esc_html_e( 'Replace with', 'fast-migrate-server-to-server' ); ?></label>
                                                <input type="text" id="hostwpio-fm-golive-replace" class="widefat code" autocomplete="off" placeholder="//new.com" />
                                        </p>
                                        <p class="description"><?php esc_html_e( 'Tip: "//old.com" → "//new.com" covers http & https.', 'fast-migrate-server-to-server' ); ?></p>
                                        <p><button type="button" class="button" id="hostwpio-fm-golive-preview"><?php esc_html_e( 'Dry Run First', 'fast-migrate-server-to-server' ); ?></button></p>
                                        <p class="description hostwpio-fm-golive-builder-tip">
                                                <?php esc_html_e( 'Note: some page builders (e.g. Elementor) keep their own copy of URLs and have a built-in search & replace tool — run that too for builder data.', 'fast-migrate-server-to-server' ); ?>
                                        </p>
                                        <div id="hostwpio-fm-golive-preview-box" class="hostwpio-fm-golive-preview" style="display:none"></div>
                                        <p id="hostwpio-fm-golive-run-wrap" style="display:none">
                                                <button type="button" class="button button-primary hostwpio-fm-btn-highlight-warn" id="hostwpio-fm-golive-run"><?php esc_html_e( 'Replace URLs Now', 'fast-migrate-server-to-server' ); ?></button>
                                        </p>
                                </div>

                                <div id="hostwpio-fm-golive-running" style="display:none">
                                        <p class="description"><span class="hostwpio-fm-activity-dot"></span> <span id="hostwpio-fm-golive-running-label"></span></p>
                                </div>

                                <div id="hostwpio-fm-golive-done" style="display:none">
                                        <p class="hostwpio-fm-golive-done-text" id="hostwpio-fm-golive-done-text"></p>
                                        <p id="hostwpio-fm-golive-again-wrap" style="display:none">
                                                <button type="button" class="button" id="hostwpio-fm-golive-again"><?php esc_html_e( 'Run another search & replace', 'fast-migrate-server-to-server' ); ?></button>
                                        </p>
                                </div>
                        </div>

                        <div id="hostwpio-fm-host-profile" class="hostwpio-fm-card hostwpio-fm-info-card" style="display:none">
                                <h3><span class="dashicons dashicons-admin-site-alt3"></span> <?php esc_html_e( 'Hosting Environment', 'fast-migrate-server-to-server' ); ?></h3>
                                <div id="hostwpio-fm-host-profile-body"></div>
                        </div>

                        <div class="hostwpio-fm-card hostwpio-fm-info-card">
                                <h3><span class="dashicons dashicons-controls-repeat"></span> <?php esc_html_e( 'How it works', 'fast-migrate-server-to-server' ); ?></h3>
                                <ol>
                                        <li>
                                                <strong><?php esc_html_e( 'Install', 'fast-migrate-server-to-server' ); ?></strong>
                                                <?php esc_html_e( 'FastMigrate on both sites.', 'fast-migrate-server-to-server' ); ?>
                                        </li>
                                        <li>
                                                <strong><?php esc_html_e( 'Source:', 'fast-migrate-server-to-server' ); ?></strong>
                                                <?php esc_html_e( 'Click "Prepare" to generate your key.', 'fast-migrate-server-to-server' ); ?>
                                        </li>
                                        <li>
                                                <strong><?php esc_html_e( 'Destination:', 'fast-migrate-server-to-server' ); ?></strong>
                                                <?php esc_html_e( 'Paste the key to begin immediately.', 'fast-migrate-server-to-server' ); ?>
                                        </li>
                                </ol>
                                <p class="hostwpio-fm-usp">
                                        <span class="dashicons dashicons-update-alt"></span>
                                        <?php esc_html_e( 'Fast sequential migration: the source prepares everything first, then the destination pulls and imports — reliable and predictable.', 'fast-migrate-server-to-server' ); ?>
                                </p>
                        </div>
                </aside>
        </div>
</div>
