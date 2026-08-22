<?php
/**
 * Uninstall: remove EVERYTHING this plugin ever created — options, cron,
 * job directories, rollback leftovers (files AND database tables) — so
 * deleting the plugin leaves zero trace, regardless of what phase any
 * migration was in when it was deleted.
 *
 * Runs standalone: WordPress does NOT load the main plugin file first, so
 * none of its classes/constants exist here — every value used below is a
 * literal copy of the plugin's own constants (see
 * fast-migrate-server-to-server.php).
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
        exit;
}

// Polyfill for wp_delete_file() (available natively since WordPress 6.2).
if ( ! function_exists( 'wp_delete_file' ) ) {
        function wp_delete_file( $file ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
                $file = apply_filters( 'wp_delete_file', $file ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                if ( ! empty( $file ) ) {
                        @unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
                }
        }
}

delete_option( 'hostwpio_fm_active_keys' );
delete_option( 'hostwpio_fm_active_job' );
delete_option( 'hostwpio_fm_job_lock' );
delete_option( 'hostwpio_fm_dest_caps' );
delete_option( 'hostwpio_fm_dest_connected' );
delete_option( 'hostwpio_fm_integrity_state' );
delete_option( 'hostwpio_fm_live' );
delete_transient( 'hostwpio_fm_live_prev' );
delete_transient( 'hostwpio_fm_disk_estimate' );
delete_transient( 'hostwpio_fm_host_profile' );
delete_transient( 'hostwpio_fm_golive' );
delete_transient( 'hostwpio_fm_wpcli' );

wp_clear_scheduled_hook( 'hostwpio_fm_watchdog' );
wp_clear_scheduled_hook( 'hostwpio_fm_watchdog_once' );
wp_clear_scheduled_hook( 'hostwpio_fm_janitor' );

/**
 * Recursively delete a directory (best effort — uninstall is a one-off,
 * user-initiated action, not a resumable tick).
 *
 * @param string $dir Directory path.
 */
function hostwpio_fm_uninstall_rrmdir( $dir ) {
        if ( ! is_dir( $dir ) ) {
                return;
        }
        $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
                RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ( $it as $file ) {
                if ( $file->isDir() && ! $file->isLink() ) {
                        @rmdir( $file->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
                } else {
                        wp_delete_file( $file->getPathname() );
                }
        }
        @rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
}

/**
 * Allow keeping backup files / rollback data on uninstall via filter —
 * everything below is skipped when set to false.
 */
if ( apply_filters( 'hostwpio_fm_delete_files_on_uninstall', true ) ) {

        // Job working directories (prepared source backups, downloaded
        // destination archives/staging — includes the dot-prefixed
        // .rootfiles-old rollback-backup subfolder).
        // These MUST be in wp-content (not uploads) because the migration
        // swap renames the entire uploads directory — working data inside
        // uploads would be moved aside and become unreachable mid-swap.
        // The WordPress.org guidelines explicitly allow migration plugins
        // to use wp-content for this purpose.
        hostwpio_fm_uninstall_rrmdir( WP_CONTENT_DIR . '/hostwpio-fm-backups' );
        hostwpio_fm_uninstall_rrmdir( WP_CONTENT_DIR . '/hostwpio-fm-incoming' );
        $hostwpio_fm_upload_dir = wp_upload_dir();
        hostwpio_fm_uninstall_rrmdir( $hostwpio_fm_upload_dir['basedir'] . '/hostwpio-fm-integrity' );

        // Rollback leftovers directly in wp-content: pre-migration originals
        // (*-hostwpio-fm-old, kept until a migration is confirmed) and
        // post-rollback parked copies (*-hostwpio-fm-trash). glob() only lists
        // direct children, so this catches "plugins-hostwpio-fm-old",
        // "themes-hostwpio-fm-trash", etc. Also checked directly under ABSPATH
        // (the site root): a destination-only extra uses this same naming
        // convention there too (see HostWPIO_FM_Swapper::remove_root_only_extras()).
        // glob() matches files as well as directories, so a loose leftover FILE
        // (not just a folder) is handled correctly by dispatching on its real
        // type below.
        $hostwpio_fm_abspath = untrailingslashit( ABSPATH );
        $hostwpio_fm_content = untrailingslashit( WP_CONTENT_DIR );
        foreach ( array_merge(
                glob( WP_CONTENT_DIR . '/*-hostwpio-fm-old*' ) ?: array(),
                glob( WP_CONTENT_DIR . '/*-hostwpio-fm-trash*' ) ?: array(),
                ( $hostwpio_fm_abspath !== $hostwpio_fm_content ) ? ( glob( $hostwpio_fm_abspath . '/*-hostwpio-fm-old*' ) ?: array() ) : array(),
                ( $hostwpio_fm_abspath !== $hostwpio_fm_content ) ? ( glob( $hostwpio_fm_abspath . '/*-hostwpio-fm-trash*' ) ?: array() ) : array()
        ) as $hostwpio_fm_leftover_dir ) {
                if ( is_dir( $hostwpio_fm_leftover_dir ) ) {
                        hostwpio_fm_uninstall_rrmdir( $hostwpio_fm_leftover_dir );
                } elseif ( file_exists( $hostwpio_fm_leftover_dir ) ) {
                        wp_delete_file( $hostwpio_fm_leftover_dir );                }
        }

        // Rollback leftovers in the database: temp-import tables (hfmtmp_*)
        // and pre-swap originals (hfmold_*) from a migration that was never
        // confirmed/rolled back. Values are literal copies of
        // HOSTWPIO_FM_TMP_PREFIX / HOSTWPIO_FM_OLD_PREFIX
        // (fast-migrate-server-to-server.php) — this file runs standalone,
        // before those constants would ever be defined.
        global $wpdb;
        if ( isset( $wpdb ) ) {
                foreach ( array( 'hfmtmp_', 'hfmold_' ) as $hostwpio_fm_prefix ) {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        $hostwpio_fm_tables = $wpdb->get_col(
                                $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $hostwpio_fm_prefix ) . '%' )
                        );
                        if ( empty( $hostwpio_fm_tables ) ) {
                                continue;
                        }
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        $wpdb->query( 'SET SESSION foreign_key_checks = 0' );
                        // Table names come from SHOW TABLES (real schema tables), never
                        // user input. $hostwpio_fm_placeholders holds ONLY the literal
                        // string "%i, %i, ..." (built one line up from the table COUNT,
                        // never from any table name); the actual table names are
                        // passed as normal wpdb::prepare() %i placeholder arguments
                        // (WP 6.2+, this plugin's minimum) so wpdb performs the
                        // identifier-quoting itself — never manually backtick-escaped
                        // and interpolated into the SQL string.
                        $hostwpio_fm_placeholders = implode( ', ', array_fill( 0, count( $hostwpio_fm_tables ), '%i' ) );
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the static checker cannot see the %i tokens because they exist only inside the $hostwpio_fm_placeholders variable at runtime, not literally in the query string it scans (see comment above).
                        $wpdb->query( $wpdb->prepare( "DROP TABLE IF EXISTS {$hostwpio_fm_placeholders}", $hostwpio_fm_tables ) );
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        $wpdb->query( 'SET SESSION foreign_key_checks = 1' );
                }
        }
}
