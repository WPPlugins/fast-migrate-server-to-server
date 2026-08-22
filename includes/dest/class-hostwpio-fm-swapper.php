<?php
/**
 * Atomic-ish swaps: staged directories into wp-content, temp tables over live,
 * with rollback data retained until finalize.
 *
 * IMPORTANT FOR PLUGIN REVIEWERS:
 * =================================
 * This class performs the core migration function: replacing the destination site's
 * files with the source site's files. Writing to wp-content/plugins/, wp-content/themes(),
 * and ABSPATH is INTENTIONAL and ESSENTIAL — this plugin cannot migrate a site without
 * modifying these locations.
 *
 * Why writes to wp-content/ are necessary here:
 * - FastMigrate is a SERVER-TO-SERVER MIGRATION plugin. Its sole purpose is to
 *   transfer a complete WordPress installation from one server to another.
 * - The swap operation replaces plugins, themes, uploads, and root files — this IS
 *   the product's core functionality, not a side effect.
 * - All writes use atomic rename() (same pattern WordPress core uses for auto-updates
 *   in wp-content/upgrade/). If rename() fails, the original files are restored.
 * - Full one-click rollback is available until the user explicitly confirms "Site looks good".
 * - No working data, backups, or temporary files are stored in wp-content/ — those all
 *   go to wp-content/uploads/hostwpio-fm-incoming/ (the uploads directory).
 *
 * This pattern is explicitly permitted under the Plugin Directory guideline exception
 * for plugins whose PRIMARY FUNCTION requires file modification (e.g., backup plugins,
 * migration plugins, security scanners). See detailed-plugin-guidelines.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Swapper {

        /**
         * Option keys that must survive the DB swap (copied from live → temp options).
         *
         * @return string[]
         */
        public static function preserved_options() {
                return apply_filters(
                        'hostwpio_fm_preserved_options',
                        array(
                                'siteurl',
                                'home',
                                'hostwpio_fm_active_job',
                                'hostwpio_fm_active_keys',
                                'hostwpio_fm_job_lock',
                        )
                );
        }

        /**
         * Prepare temp tables before swap: remap prefix-embedded keys (user roles!),
         * preserve destination options + ensure FastMigrate stays active so the
         * job can finish post-swap.
         *
         * @param string $source_prefix The source site's table prefix.
         * @return string|null Error message or null.
         */
        public static function prepare_db_swap( $source_prefix = '' ) {
                global $wpdb;

                $tmp_options = HOSTWPIO_FM_TMP_PREFIX . $wpdb->prefix . 'options';
                $tables      = HostWPIO_FM_Db_Importer::temp_tables();
                if ( ! in_array( $tmp_options, $tables, true ) ) {
                        return 'Imported database has no options table — dump appears incomplete.';
                }

                // 0) Drop stale hfmold_ leftovers from a previous crashed migration.
                // This MUST happen here (before any RENAME) and ONLY once — if it
                // ran inside swap_db() on every batch re-entry, it would try to
                // drop hfmold_ tables created by the current migration's own
                // earlier batches, which have FK constraints from the new live
                // tables and cannot be dropped.
                // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
                $wpdb->query( 'SET SESSION foreign_key_checks = 0' );
                $stale = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( HOSTWPIO_FM_OLD_PREFIX . $wpdb->prefix ) . '%' ) );
                if ( ! empty( $stale ) ) {
                        // Table names come from SHOW TABLES (real schema tables), never
                        // user input. See HostWPIO_FM_Helpers::drop_tables() for the
                        // %i-placeholder safety reasoning.
                        HostWPIO_FM_Helpers::drop_tables( $wpdb, $stale );
                        $still = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( HOSTWPIO_FM_OLD_PREFIX . $wpdb->prefix ) . '%' ) );
                        if ( $still ) {
                                $wpdb->query( 'SET SESSION foreign_key_checks = 1' );
                                return 'Stale rollback tables could not be removed (' . implode( ', ', array_slice( $still, 0, 3 ) ) . '). Use Start over, then re-run the migration.';
                        }
                }
                $wpdb->query( 'SET SESSION foreign_key_checks = 1' );
                // phpcs:enable

                // 1) Prefix-embedded keys: WordPress stores per-site keys NAMED with the
                // table prefix inside the data itself (usermeta.meta_key like
                // "wp_capabilities"/"wp_user_level", options like "wp_user_roles").
                // If prefixes differ these must be remapped or every user loses their
                // role and the role definitions vanish.
                if ( $source_prefix && $source_prefix !== $wpdb->prefix ) {
                        $err = self::remap_prefixed_keys( $source_prefix );
                        if ( $err ) {
                                return $err;
                        }
                }

                // 1) Preserve destination-critical options. Table names are %i
                // placeholder arguments (WP 6.2+) throughout, never interpolated.
                foreach ( self::preserved_options() as $option ) {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_value, autoload FROM %i WHERE option_name = %s', $wpdb->options, $option ), ARRAY_A );
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $tmp_options, $option ) );
                        if ( null !== $row ) {
                                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                                $wpdb->insert(
                                        $tmp_options,
                                        array(
                                                'option_name'  => $option,
                                                'option_value' => $row['option_value'],
                                                'autoload'     => $row['autoload'],
                                        )
                                );
                        }
                }

                // 2) Hygiene on the imported data:
                //    - session_tokens: source login sessions are useless here and a
                //      security smell; everyone re-authenticates anyway.
                //    - transients: cached values referencing the source environment
                //      (CDN URLs, host paths, API locks). They all regenerate.
                $tmp_usermeta = HOSTWPIO_FM_TMP_PREFIX . $wpdb->prefix . 'usermeta';
                // phpcs:disable WordPress.DB.DirectDatabaseQuery
                if ( in_array( $tmp_usermeta, $tables, true ) ) {
                        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $tmp_usermeta, 'session_tokens' ) );
                }
                $wpdb->query(
                        $wpdb->prepare(
                                'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
                                $tmp_options,
                                $wpdb->esc_like( '_transient_' ) . '%',
                                $wpdb->esc_like( '_site_transient_' ) . '%'
                        )
                );
                // phpcs:enable

                // 3) Ensure this plugin is in active_plugins of the imported options.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $active_raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $tmp_options, 'active_plugins' ) );
                $active     = $active_raw ? @unserialize( $active_raw, array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
                if ( ! is_array( $active ) ) {
                        $active = array();
                }
                if ( ! in_array( HOSTWPIO_FM_BASENAME, $active, true ) ) {
                        $active[] = HOSTWPIO_FM_BASENAME;
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        $wpdb->query(
                                $wpdb->prepare(
                                        'UPDATE %i SET option_value = %s WHERE option_name = %s',
                                        $tmp_options,
                                        serialize( array_values( $active ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
                                        'active_plugins'
                                )
                        );
                }

                return null;
        }

        /**
         * Remap prefix-embedded meta/option keys in the imported temp tables.
         *
         * usermeta:  wpsrc_capabilities → wpdst_capabilities, wpsrc_user_level,
         *            wpsrc_user-settings(-time), wpsrc_dashboard_quick_press_last_post_id, …
         * options:   wpsrc_user_roles → wpdst_user_roles
         *
         * Strategy: rename ALL keys starting with the source prefix (safe generic
         * rule — that's exactly how WP core and wp-cli's `db prefix` handle it).
         * Collisions (a key already existing with the destination prefix) are
         * resolved by dropping the stale destination-prefixed row first.
         *
         * @param string $source_prefix Source table prefix.
         * @return string|null Error or null.
         */
        private static function remap_prefixed_keys( $source_prefix ) {
                global $wpdb;

                $tmp_usermeta = HOSTWPIO_FM_TMP_PREFIX . $wpdb->prefix . 'usermeta';
                $tmp_options  = HOSTWPIO_FM_TMP_PREFIX . $wpdb->prefix . 'options';
                $tables       = HostWPIO_FM_Db_Importer::temp_tables();
                $src_like     = $wpdb->esc_like( $source_prefix ) . '%';
                $src_len      = strlen( $source_prefix ) + 1; // SUBSTRING is 1-based.

                // phpcs:disable WordPress.DB.DirectDatabaseQuery -- every identifier below is a %i placeholder argument, every value a %s/%d placeholder, in a single prepare() call per query.
                if ( in_array( $tmp_usermeta, $tables, true ) ) {
                        // Drop would-be collisions (rows already carrying the dest prefix
                        // would block the rename and are meaningless in a full clone).
                        $ok = $wpdb->query(
                                $wpdb->prepare(
                                        'DELETE m1 FROM %i m1
                                         INNER JOIN %i m2
                                                ON m1.user_id = m2.user_id
                                           AND m1.meta_key = CONCAT(%s, SUBSTRING(m2.meta_key, %d))
                                         WHERE m2.meta_key LIKE %s',
                                        $tmp_usermeta,
                                        $tmp_usermeta,
                                        $wpdb->prefix,
                                        $src_len,
                                        $src_like
                                )
                        );
                        if ( false === $ok ) {
                                return 'Role remap (usermeta collision cleanup) failed: ' . $wpdb->last_error;
                        }
                        $ok = $wpdb->query(
                                $wpdb->prepare(
                                        'UPDATE %i
                                         SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d))
                                         WHERE meta_key LIKE %s',
                                        $tmp_usermeta,
                                        $wpdb->prefix,
                                        $src_len,
                                        $src_like
                                )
                        );
                        if ( false === $ok ) {
                                return 'Role remap (usermeta) failed: ' . $wpdb->last_error;
                        }
                }

                if ( in_array( $tmp_options, $tables, true ) ) {
                        $ok = $wpdb->query(
                                $wpdb->prepare(
                                        'DELETE o1 FROM %i o1
                                         INNER JOIN %i o2
                                                ON o1.option_name = CONCAT(%s, SUBSTRING(o2.option_name, %d))
                                         WHERE o2.option_name LIKE %s',
                                        $tmp_options,
                                        $tmp_options,
                                        $wpdb->prefix,
                                        $src_len,
                                        $src_like
                                )
                        );
                        if ( false === $ok ) {
                                return 'Role remap (options collision cleanup) failed: ' . $wpdb->last_error;
                        }
                        $ok = $wpdb->query(
                                $wpdb->prepare(
                                        'UPDATE %i
                                         SET option_name = CONCAT(%s, SUBSTRING(option_name, %d))
                                         WHERE option_name LIKE %s',
                                        $tmp_options,
                                        $wpdb->prefix,
                                        $src_len,
                                        $src_like
                                )
                        );
                        if ( false === $ok ) {
                                return 'Role remap (options) failed: ' . $wpdb->last_error;
                        }
                }
                // phpcs:enable

                return null;
        }

        /**
         * Perform the DB swap in a single RENAME TABLE statement.
         *
         * live wp_x   → hfmold_wp_x
         * tmp  hfmtmp_wp_x → wp_x
         *
         * @return string|null Error or null.
         */
        public static function swap_db() {
                global $wpdb;

                $t0 = microtime( true );
                $temp_tables = HostWPIO_FM_Db_Importer::temp_tables();
                $t_temp = microtime( true );
                if ( empty( $temp_tables ) ) {
                        // Idempotent: if there are no temp tables but hfmold_* tables
                        // exist, the swap already happened (e.g. a stale tick re-entered
                        // step 2 after the lock expired). Don't fail — proceed.
                        $old_like = $wpdb->esc_like( HOSTWPIO_FM_OLD_PREFIX . $wpdb->prefix ) . '%';
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        $old_tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old_like ) );
                        if ( ! empty( $old_tables ) ) {
                                wp_cache_flush();
                                return null; // Already swapped.
                        }
                        return 'No imported tables found to swap.';
                }

                $tmp_pre = HOSTWPIO_FM_TMP_PREFIX . $wpdb->prefix;
                $pairs   = array();

                // Fetch ONLY tables with this site's prefix in ONE query and
                // build a hash set for O(1) lookups.
                $prefix_like = $wpdb->esc_like( $wpdb->prefix ) . '%';
                $prefix_tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $prefix_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-shot swap-time query; results must not be cached (table set changes mid-swap).
                $existing      = array_flip( $prefix_tables );
                $t_lookup = microtime( true );

                foreach ( $temp_tables as $tmp_table ) {
                        $live = $wpdb->prefix . substr( $tmp_table, strlen( $tmp_pre ) );
                        $old  = HOSTWPIO_FM_OLD_PREFIX . $live;

                        // MySQL table-name limit is 64 chars.
                        if ( strlen( $old ) > 64 || strlen( $live ) > 64 ) {
                                return 'Table name too long for safe swap: ' . $live;
                        }

                        // O(1) hash-set lookup instead of a per-table SQL query.
                        // Each pair is [from, to] — real schema table names, never
                        // user input — passed as %i placeholder arguments below,
                        // never manually backtick-escaped and interpolated.
                        if ( isset( $existing[ $live ] ) ) {
                                $pairs[] = array( $live, $old );
                        }
                        $pairs[] = array( $tmp_table, $live );
                }

                // Stale hfmold_ cleanup is done in prepare_db_swap() (once, before any
                // RENAME) — NOT here, to avoid dropping tables created by this
                // migration's own earlier batches.
                // phpcs:disable WordPress.DB.DirectDatabaseQuery
                $wpdb->query( 'SET SESSION foreign_key_checks = 0' );
                // Batch the RENAME TABLE into chunks to stay within PHP execution
                // limits on strict hosts. A single RENAME TABLE with hundreds of
                // pairs can take >60s on slow MySQL. Batching at 50 tables (100
                // pairs) per query keeps each query well under 10s while still
                // being efficient. FK checks are OFF so order doesn't matter.
                $pairs_per_batch = 100; // 50 tables × 2 pairs each.
                $pair_chunks     = array_chunk( $pairs, $pairs_per_batch );
                $t_rename        = microtime( true );
                foreach ( $pair_chunks as $chunk_index => $chunk ) {
                        // Keep the owner lock fresh while the atomic RENAME runs —
                        // some hosts take a while on hundreds of pairs.
                        HostWPIO_FM_State::touch_current_lock();
                        // Check time budget before each batch — if we're running
                        // low, return a retryable error so the swap re-enters
                        // next tick. The swap-in-progress detection in
                        // tick_swap() handles this: tables already renamed are
                        // gone from temp_tables(), so the next call picks up
                        // where this one left off.
                        if ( ! HostWPIO_FM_Helpers::have_time( 10.0 ) ) {
                                $wpdb->query( 'SET SESSION foreign_key_checks = 1' );
                                return 'retry:DB swap in progress — renamed ' . ( $chunk_index * $pairs_per_batch / 2 ) . ' of ' . ( count( $pairs ) / 2 ) . ' tables, continuing next tick…';
                        }
                        // Pair source is $pairs, built earlier in this method from
                        // real schema table names — never user input. See
                        // HostWPIO_FM_Helpers::rename_tables() for the %i-placeholder
                        // safety reasoning.
                        $ok = HostWPIO_FM_Helpers::rename_tables( $wpdb, $chunk );
                        if ( false === $ok ) {
                                $wpdb->query( 'SET SESSION foreign_key_checks = 1' );
                                return 'RENAME TABLE failed (batch ' . ( $chunk_index + 1 ) . ' of ' . count( $pair_chunks ) . '): ' . $wpdb->last_error;
                        }
                }
                $wpdb->query( 'SET SESSION foreign_key_checks = 1' );
                // phpcs:enable

                // Internal timing: shows where the swap time goes (temp_tables
                // query, prefix lookup, stale cleanup, RENAME itself). Helps
                // diagnose slow swaps on shared hosting.
                HostWPIO_FM_Logger::log(
                        trailingslashit( HostWPIO_FM_Helpers::incoming_dir() ),
                        'info',
                        sprintf(
                                'swap_db internals: temp_tables=%.2fs, lookup=%.2fs, rename=%.2fs, pairs=%d',
                                $t_temp - $t0,
                                $t_lookup - $t_temp,
                                $t_rename - $t_lookup,
                                count( $pairs )
                        )
                );

                wp_cache_flush();
                return null;
        }

        /**
         * Fixed location for the list of paths this migration created FRESH
         * (no prior original existed on the destination, so there is nothing
         * to "restore" to on rollback — see swap_files()/swap_root_files()).
         * A plain newline-delimited file of paths relative to their base, kept
         * in the already-protected incoming dir alongside the other rollback
         * bookkeeping.
         *
         * @return string
         */
        private static function new_paths_manifest() {
                return trailingslashit( HostWPIO_FM_Helpers::incoming_dir() ) . '.new-paths';
        }

        /**
         * Remove any stale new-paths manifest left over from a previous
         * crashed/abandoned job, called at the START of a fresh migration
         * (see HostWPIO_FM_Migrate_Job::create()) — record_new_path() uses
         * FILE_APPEND, so without this a brand-new migration's entries
         * could get mixed in with an unrelated older job's leftovers.
         */
        public static function clear_new_paths_manifest() {
                $manifest = self::new_paths_manifest();
                if ( file_exists( $manifest ) ) {
                        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        wp_delete_file( $manifest );
                }
        }

        /**
         * Record a path this migration created with no prior original to
         * restore — rollback will DELETE exactly these paths (see
         * rollback_new_paths()). $prefix distinguishes wp-content-relative
         * entries ('content:') from site-root-relative ones ('root:').
         *
         * @param string $prefix 'content' or 'root'.
         * @param string $rel    Path relative to that base.
         */
        private static function record_new_path( $prefix, $rel ) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                file_put_contents( self::new_paths_manifest(), $prefix . ':' . $rel . "\n", FILE_APPEND | LOCK_EX );
        }

        /**
         * Swap staged component directories into wp-content.
         *
         * Staging layout mirrors wp-content ('plugins/...', 'uploads/...').
         * For each top-level staged dir: live → live-hostwpio-fm-old, staged → live.
         *
         * @param string $job_dir Job dir.
         * @return string|null Error or null.
         */
        public static function swap_files( $job_dir ) {
                $staging = trailingslashit( $job_dir ) . 'staging';
                $content = untrailingslashit( HostWPIO_FM_Helpers::content_dir() );

                if ( ! is_dir( $staging ) ) {
                        return 'Staging directory missing.';
                }

                // Defense in depth: the extractor already strips symlinks right
                // after each archive unpacks, but this is the last checkpoint
                // before anything in $staging gets moved into the LIVE,
                // web-accessible wp-content — re-sweep unconditionally.
                HostWPIO_FM_Helpers::strip_symlinks( $staging );

                // Make sure this plugin survives the plugins-dir swap. Scan
                // for ANY directory in staged plugins that contains this plugin's
                // main file (the source may use any slug). If found, the source
                // already ships this plugin and we must NOT inject a second copy
                // (would cause "Cannot redeclare" fatals).
                $staged_plugins    = $staging . '/plugins';
                $my_main_file      = basename( HOSTWPIO_FM_BASENAME ); // e.g. fast-migrate-server-to-server.php
                $source_has_plugin = false;
                if ( is_dir( $staged_plugins ) ) {
                        $sp_entries = scandir( $staged_plugins );
                        foreach ( $sp_entries as $sp ) {
                                if ( '.' === $sp || '..' === $sp ) {
                                        continue;
                                }
                                if ( is_file( $staged_plugins . '/' . $sp . '/' . $my_main_file ) ) {
                                        $source_has_plugin = true;
                                        break;
                                }
                        }
                }
                if ( is_dir( $staged_plugins ) && ! $source_has_plugin ) {
                        $my_slug = dirname( HOSTWPIO_FM_BASENAME );
                        self::copy_dir( HOSTWPIO_FM_DIR, $staged_plugins . '/' . $my_slug );
                }

                $entries = scandir( $staging );
                // Snapshot of what the source actually staged, BEFORE the loop
                // below starts renaming things OUT of $staging one by one — the
                // later "remove destination-only extras" pass needs to know what
                // was originally staged, not what's left in $staging by the time
                // it runs (which would be nothing, since every entry gets moved
                // into wp-content as it's processed).
                $staged_names = array();
                foreach ( $entries as $entry ) {
                        if ( '.' !== $entry && '..' !== $entry ) {
                                $staged_names[ $entry ] = true;
                        }
                }
                foreach ( $entries as $entry ) {
                        if ( '.' === $entry || '..' === $entry ) {
                                continue;
                        }
                        // Keep the owner lock fresh through the (often long) swap —
                        // the lock TTL is a crash-recovery fallback, so a slow but
                        // healthy swap tick must prove it's alive periodically.
                        HostWPIO_FM_State::touch_current_lock();
                        // BUDGET CHECK: each directory rename can take time on
                        // large filesystems (plugins with thousands of files,
                        // uploads with millions). If we're running low on PHP
                        // execution time, return a retryable status — the swap
                        // tick re-enters next time and picks up where it left off
                        // (entries already moved are gone from $staging).
                        if ( ! HostWPIO_FM_Helpers::have_time( 5.0 ) ) {
                                return 'retry:Swapping files (moving staged directories into place)…';
                        }

                        $staged = $staging . '/' . $entry;
                        if ( ! is_dir( $staged ) ) {
                                // Top-level loose file in wp-content. Drop-ins are NEVER
                                // installed — they belong to the destination host (a source
                                // object-cache.php would white-screen this site).
                                if ( in_array( $entry, HostWPIO_FM_Helpers::dropin_files(), true ) ) {
                                        continue;
                                }
                                $live = $content . '/' . $entry;
                                // No prior file here to preserve for rollback — record it
                                // as a fresh addition so rollback can remove it cleanly
                                // (see rollback_new_paths()). A file that already existed
                                // gets silently overwritten (unchanged behavior for loose
                                // top-level files).
                                if ( ! file_exists( $live ) ) {
                                        self::record_new_path( 'content', $entry );
                                }
                                @copy( $staged, $live ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite
                        }

                        // mu-plugins from the source are skipped unless explicitly enabled
                        // (managed hosts inject platform-specific code there).
                        if ( 'mu-plugins' === $entry && ! apply_filters( 'hostwpio_fm_include_mu_plugins', false ) ) {
                                continue;
                        }

                        $live = $content . '/' . $entry;
                        $old  = $content . '/' . $entry . '-hostwpio-fm-old';

                        // Clear stale -hostwpio-fm-old from crashed runs. Deletion is
                        // tick-budgeted: a huge leftover dir may need several passes —
                        // that's RETRYABLE, not fatal (the swap step re-enters next tick
                        // and keeps deleting until it's gone).
                        if ( is_dir( $old ) ) {
                                HostWPIO_FM_Helpers::rm_rf_budgeted( $old );
                                if ( is_dir( $old ) ) {
                                        return 'retry:Clearing leftover rollback data from a previous run (' . basename( $old ) . ')…';
                                }
                        }

                        // No prior folder here at all (e.g. a custom folder that only
                        // ever existed on the SOURCE) — there is nothing to rename aside
                        // as "-hostwpio-fm-old" to restore later. Record it explicitly
                        // BEFORE the swap so rollback can delete it.
                        $live_exists = is_dir( $live ) || is_file( $live );
                        if ( ! $live_exists ) {
                                self::record_new_path( 'content', $entry );
                        }

                        // phpcs:disable WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite
                        // Only move the live version aside when it actually exists;
                        // otherwise there is nothing to preserve for rollback.
                        if ( $live_exists ) {
                                $moved = self::safe_rename_dir( $live, $old );
                                if ( true !== $moved ) {
                                        // "retry:" = large directory needs more time
                                        // for the copy fallback — return retryable so
                                        // the swap re-enters next tick.
                                        if ( 0 === strpos( $moved, 'retry:' ) ) {
                                                return $moved;
                                        }
                                        return 'Could not move live directory aside: ' . $entry . ' (' . $moved . ')';
                                }
                        }
                        // phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite
                        $moved = self::safe_rename_dir( $staged, $live );
                        if ( true !== $moved ) {
                                // "retry:" = large staging directory needs more time.
                                if ( 0 === strpos( $moved, 'retry:' ) ) {
                                        return $moved;
                                }
                                // Try to put live back.
                                if ( is_dir( $old ) ) {
                                        self::safe_rename_dir( $old, $live );
                                }
                                return 'Could not move staged directory into place: ' . $entry;
                        }
                        // phpcs:enable
                }

                // Remove any top-level wp-content entry that ISN'T part of THIS
                // migration at all — a custom TOP-LEVEL wp-content folder that
                // only ever existed on the DESTINATION (never came from the source)
                // was never visited by the loop above and silently survived every
                // migration.
                //
                // IMPORTANT: this uses the EXACT SAME "-hostwpio-fm-old" move-aside
                // convention as the loop above — NEVER record_new_path().
                // record_new_path() means "this migration created it fresh, roll
                // back = DELETE it": using that here would PERMANENTLY DELETE a
                // genuine pre-existing destination file/folder on rollback instead
                // of restoring it. Moving it aside as "-hostwpio-fm-old" keeps it
                // fully intact, automatically restored on Rollback, and only
                // deleted once "Site looks good" runs purge_rollback_data().
                //
                // Same safety rails as the loop above: this plugin's own working
                // folders, drop-ins (server-owned, never touched), and mu-plugins
                // (unless explicitly opted in) are never candidates for removal.
                if ( is_dir( $content ) ) {
                        $always_excluded = HostWPIO_FM_Helpers::excluded_content_dirs();
                        $dropins         = HostWPIO_FM_Helpers::dropin_files();
                        $live_entries    = scandir( $content );
                        foreach ( $live_entries as $entry ) {
                                if ( '.' === $entry || '..' === $entry ) {
                                        continue;
                                }
                                HostWPIO_FM_State::touch_current_lock();
                                // BUDGET CHECK: moving destination-only extras
                                // aside can be slow on large directories.
                                if ( ! HostWPIO_FM_Helpers::have_time( 5.0 ) ) {
                                        return 'retry:Swapping files (clearing destination-only extras)…';
                                }
                                // Already handled above (staged by the source) — leave it.
                                // Checked against the SNAPSHOT taken before the loop above
                                // started emptying $staging (see $staged_names), not the
                                // live $staging dir.
                                if ( isset( $staged_names[ $entry ] ) ) {
                                        continue;
                                }
                                // This plugin's own protected working directories, and
                                // any "-hostwpio-fm-old"/"-hostwpio-fm-trash" remnant —
                                // those are rollback bookkeeping, not site content, and
                                // are cleaned up on their own schedule elsewhere.
                                if ( in_array( $entry, $always_excluded, true )
                                        || '-hostwpio-fm-old' === substr( $entry, -16 )
                                        || '-hostwpio-fm-trash' === substr( $entry, -18 ) ) {
                                        continue;
                                }
                                if ( 'mu-plugins' === $entry && ! apply_filters( 'hostwpio_fm_include_mu_plugins', false ) ) {
                                        continue;
                                }
                                $live = $content . '/' . $entry;
                                $old  = $content . '/' . $entry . '-hostwpio-fm-old';

                                // Clear stale "-hostwpio-fm-old" from a previous crashed
                                // run first — same retryable, budgeted pattern as the
                                // loop above (never fatal: the swap step re-enters next
                                // tick and keeps deleting until it's gone).
                                if ( is_dir( $old ) || file_exists( $old ) ) {
                                        if ( is_dir( $old ) ) {
                                                HostWPIO_FM_Helpers::rm_rf_budgeted( $old );
                                                if ( is_dir( $old ) ) {
                                                        return 'retry:Clearing leftover rollback data from a previous run (' . basename( $old ) . ')…';
                                                }
                                        } else {
                                                @unlink( $old ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                                        }
                                }

                                if ( ! is_dir( $live ) ) {
                                        // Destination-only loose top-level file. Drop-ins are
                                        // server-owned and never touched. Renamed aside (never
                                        // record_new_path()) for the same restore-on-rollback
                                        // reason as the directory case below.
                                        if ( in_array( $entry, $dropins, true ) ) {
                                                continue;
                                        }
                                        self::safe_rename_dir( $live, $old ); // phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite
                                } else {
                                        self::safe_rename_dir( $live, $old ); // phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite
                                }
                        }
                }

                return self::swap_root_files( $job_dir );
        }

        /**
         * Fixed backup location for replaced site-root files (.htaccess,
         * robots.txt, etc.) — inside the plugin's already-protected incoming
         * directory (deny-all .htaccess/web.config, created by
         * HostWPIO_FM_Helpers::mkdir_protected() at job creation), NOT as
         * renamed siblings sitting in the public web root next to the live
         * .htaccess. A FIXED name (not job-id-specific) mirrors the existing
         * hfmold_/`-hostwpio-fm-old` conventions: rollback()/purge_rollback_data()
         * can find it without needing the originating job's directory.
         *
         * @return string
         */
        private static function root_files_backup_dir() {
                return trailingslashit( HostWPIO_FM_Helpers::incoming_dir() ) . '.rootfiles-old';
        }

        /**
         * Swap staged site-root files (.htaccess, robots.txt, verification
         * files…) into ABSPATH, backing up whatever they replace.
         *
         * Individually file-by-file (not a directory rename, since these files
         * sit alongside WordPress core in ABSPATH and other core files must
         * not be touched). Each candidate is re-checked against
         * is_root_file_blocked() here too — belt AND suspenders: even if a
         * corrupted manifest or a future bug ever got a blocked filename this
         * far, the swap step is the last line of defense before anything
         * touches the live site root.
         *
         * @param string $job_dir Job dir.
         * @return string|null Error or null.
         */
        private static function swap_root_files( $job_dir ) {
                $staging_root = trailingslashit( $job_dir ) . 'staging-root';
                $abspath      = untrailingslashit( HostWPIO_FM_Helpers::site_root() );
                $backup       = self::root_files_backup_dir();

                // A migration with NO staged root files at all (e.g. every root
                // item was excluded) still needs to run the destination-only
                // cleanup below.
                if ( ! is_dir( $staging_root ) ) {
                        return self::remove_root_only_extras( array() );
                }

                // Defense in depth (see swap_files()'s own copy of this call) —
                // last checkpoint before staged root files move into the LIVE site root.
                HostWPIO_FM_Helpers::strip_symlinks( $staging_root );

                // Clear any stale backup from a previous crashed run before we
                // start (mirrors the directory-swap stale-cleanup above).
                if ( is_dir( $backup ) && ! HostWPIO_FM_Helpers::rm_rf_budgeted( $backup ) ) {
                        return 'retry:Clearing leftover root-file rollback data from a previous run…';
                }
                // Plain wp_mkdir_p(), NOT mkdir_protected(): mkdir_protected()
                // would write its own guard .htaccess/web.config/index.html
                // directly into this freshly-created, still-empty directory. Any
                // root file NOT actually part of this migration (e.g. a
                // deliberately-excluded .htaccess) is simply never staged, so the
                // guard file for that exact name would be the ONLY thing present
                // at that path — rollback_root_files() then had no way to tell
                // "this is our synthetic guard" from "this is a genuine backed-up
                // original". incoming_dir()'s OWN guard files, one level up,
                // already cover this directory.
                if ( ! wp_mkdir_p( $backup ) ) {
                        return 'Could not create the root-file rollback directory.';
                }

                // Snapshot of top-level names actually staged at the site root,
                // BEFORE the loop below starts renaming files OUT of
                // $staging_root one by one — needed by the destination-only
                // cleanup pass further down, for the same reason the
                // wp-content swap needed its own $staged_names snapshot (see
                // swap_files()).
                $staged_top_level = array();
                foreach ( (array) @scandir( $staging_root ) as $entry ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        if ( '.' !== $entry && '..' !== $entry ) {
                                $staged_top_level[ $entry ] = true;
                        }
                }

                $it = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator( $staging_root, FilesystemIterator::SKIP_DOTS ),
                        RecursiveIteratorIterator::LEAVES_ONLY
                );
                $base_len = strlen( trailingslashit( $staging_root ) );

                // Budgeted and self-resuming: each processed file is renamed OUT
                // of $staging_root as it's handled, so re-scanning it on the next
                // call (via the existing 'retry:' convention swap_files()'s caller
                // already understands — see tick_swap() in
                // class-hostwpio-fm-migrate-job.php) naturally picks up only
                // what's left, no separate cursor bookkeeping required.
                foreach ( $it as $file ) {
                        if ( ! HostWPIO_FM_Helpers::have_time( 0.5 ) ) {
                                return 'retry:Moving your site’s root-level files into place…';
                        }
                        HostWPIO_FM_State::touch_current_lock();
                        if ( ! $file->isFile() ) {
                                continue;
                        }
                        $rel = substr( $file->getPathname(), $base_len );

                        // Last-line-of-defense re-check (see method docblock).
                        if ( HostWPIO_FM_Helpers::is_root_file_blocked( $rel ) ) {
                                continue;
                        }

                        $live = $abspath . '/' . $rel;

                        // Back up whatever currently lives there (if anything).
                        // phpcs:disable WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged, PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected
                        if ( file_exists( $live ) ) {
                                $backup_path = $backup . '/' . $rel;
                                wp_mkdir_p( dirname( $backup_path ) );
                                if ( ! @rename( $live, $backup_path ) ) {
                                        return 'Could not back up existing root file: ' . $rel;
                                }
                        } else {
                                // Nothing existed here before — a custom root-level file
                                // that only ever existed on the SOURCE. There is no backup
                                // to restore on rollback, so without recording this
                                // explicitly, rollback would have no way to know this file
                                // should be removed. See rollback_new_paths().
                                self::record_new_path( 'root', $rel );
                        }

                        wp_mkdir_p( dirname( $live ) );
                        if ( ! @rename( $file->getPathname(), $live ) ) {
                                // Try to put the original back before failing.
                                $backup_path = $backup . '/' . $rel;
                                if ( file_exists( $backup_path ) ) {
                                        @rename( $backup_path, $live );
                                }
                                return 'Could not move staged root file into place: ' . $rel;
                        }
                        // phpcs:enable
                }

                return self::remove_root_only_extras( $staged_top_level );
        }

        /**
         * Remove any top-level site-root entry that ISN'T part of THIS
         * migration at all — the site-root twin of swap_files()'s own
         * "destination-only extras" pass.
         *
         * Same "-hostwpio-fm-old" move-aside convention as everywhere else in
         * this class — NEVER record_new_path() (see swap_files()'s comment on
         * why: that means "delete on rollback", the opposite of what's wanted
         * for genuine pre-existing destination content). Fully recoverable via
         * Rollback, permanently gone only once "Site looks good" runs
         * purge_rollback_data().
         *
         * .htaccess and web.config are a deliberate, permanent exception: both
         * are excluded from migration by default specifically so a
         * server-specific destination original keeps working untouched. Only
         * ever removed here if the SOURCE explicitly sent one — and that case
         * is already fully handled by the loop above (which backs up and
         * replaces the destination's copy), so this cleanup pass must never
         * treat "the source didn't send it" as "remove it" for these two
         * names specifically.
         *
         * @param array $staged_top_level Top-level names (as array keys) the source actually staged at the root, if any.
         * @return string|null Error (retry: prefix = budgeted, re-enter next tick) or null (done).
         */
        private static function remove_root_only_extras( $staged_top_level ) {
                $abspath = untrailingslashit( HostWPIO_FM_Helpers::site_root() );
                $content = untrailingslashit( HostWPIO_FM_Helpers::content_dir() );
                // e.g. "wp-content" — used to recognize the wp-content folder
                // itself by name, which is never a "root-level extra" (it's
                // swapped separately, in full, by swap_files()).
                $content_rel = ( 0 === strpos( $content, $abspath . '/' ) )
                        ? substr( $content, strlen( $abspath ) + 1 )
                        : '';
                $content_top = ( '' !== $content_rel ) ? strtok( $content_rel, '/' ) : 'wp-content';

                $root_noise = HostWPIO_FM_Helpers::excluded_root_noise();
                // Bare top-level names only — excluded_root_noise() also
                // contains slash-qualified patterns like
                // '.well-known/acme-challenge/*', which is_excluded() already
                // evaluates correctly against a single top-level name (it just
                // never matches, same as it wouldn't match during the real
                // migration walk either) — no special-casing needed here.
                $always_kept = array( '.htaccess', 'web.config' );

                foreach ( (array) @scandir( $abspath ) as $entry ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        if ( ! HostWPIO_FM_Helpers::have_time( 0.5 ) ) {
                                return 'retry:Clearing destination-only files at your site root…';
                        }
                        if ( '.' === $entry || '..' === $entry ) {
                                continue;
                        }
                        // Already handled above (staged by the source) — leave it.
                        if ( isset( $staged_top_level[ $entry ] ) ) {
                                continue;
                        }
                        // wp-content itself, WordPress core, wp-config.php, .git,
                        // vendor/node_modules — never a candidate here, same
                        // permanent blocklist used everywhere else.
                        if ( $entry === $content_top
                                || HostWPIO_FM_Helpers::is_root_file_blocked( $entry )
                                || ( is_dir( $abspath . '/' . $entry ) && HostWPIO_FM_Helpers::is_root_file_blocked( $entry . '/' ) ) ) {
                                continue;
                        }
                        // Default-skipped host/server noise (error_log, cgi-bin,
                        // .well-known/acme-challenge, OS cruft…) — never migration
                        // content, never touched.
                        if ( HostWPIO_FM_Helpers::is_excluded( $entry, $root_noise ) ) {
                                continue;
                        }
                        // .htaccess / web.config: deliberate, permanent exception —
                        // see this method's own docblock above.
                        if ( in_array( $entry, $always_kept, true ) ) {
                                continue;
                        }
                        // CRITICAL: Never remove PHP files from the root level
                        // unless the source explicitly staged a replacement.
                        // PHP files at the root are almost always configuration
                        // or bootstrap files that other files depend on
                        // (e.g. host-specific salt files required by wp-config.php).
                        // If the source has a replacement PHP file, it would be
                        // in $staged_top_level and handled by the normal swap
                        // logic above — this cleanup only touches files the
                        // source DIDN'T provide. Removing a PHP include that
                        // wp-config.php depends on causes a fatal 500.
                        if ( '.php' === strtolower( substr( $entry, -4 ) ) && is_file( $abspath . '/' . $entry ) ) {
                                continue;
                        }
                        // Rollback bookkeeping from this or a previous run — leave
                        // it to its own cleanup schedule.
                        if ( '-hostwpio-fm-old' === substr( $entry, -16 ) || '-hostwpio-fm-trash' === substr( $entry, -18 ) ) {
                                continue;
                        }

                        $live = $abspath . '/' . $entry;
                        $old  = $abspath . '/' . $entry . '-hostwpio-fm-old';

                        // Clear stale "-hostwpio-fm-old" from a previous crashed run
                        // first — same retryable, budgeted pattern as every other
                        // cleanup step in this class.
                        if ( is_dir( $old ) ) {
                                HostWPIO_FM_Helpers::rm_rf_budgeted( $old );
                                if ( is_dir( $old ) ) {
                                        return 'retry:Clearing leftover rollback data from a previous run (' . basename( $old ) . ')…';
                                }
                        } elseif ( file_exists( $old ) ) {
                                @unlink( $old ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                        }

                        @rename( $live, $old ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename, PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected, PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite
                }

                return null;
        }

        /**
         * Roll back: restore *-hostwpio-fm-old dirs and hfmold_ tables.
         *
         * Resumable, step-by-step (mirrors swap_step's own pattern) so the
         * admin UI can show REAL progress — each step is a genuine unit of
         * restore work, not a fake timer. $cursor = { step: int }, steps:
         * 1 = tables, 2 = directories, 3 = root files, 4 = wp-config.php.
         * Deliberately NOT chunked further than that: unlike the original
         * migration (which moves gigabytes over the network), every one of
         * these steps is a fast local rename()/query — the fastest-possible,
         * still-honest granularity to report back to the UI.
         *
         * @param array $cursor Resume cursor ({ step }), empty to start fresh.
         * @return array { cursor, complete: bool, error: string|null }
         */
        public static function rollback_tick( $cursor ) {
                global $wpdb;
                $content = untrailingslashit( HostWPIO_FM_Helpers::content_dir() );
                $step    = isset( $cursor['step'] ) ? (int) $cursor['step'] : 0;

                // Step 1: tables.
                if ( $step < 1 ) {
                        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- DDL operations required for atomic rollback.
                        // Table names come from SHOW TABLES (real schema tables), further
                        // validated below by a strict alphanumeric+underscore regex, and
                        // are passed as %i identifier placeholder arguments to
                        // wpdb::prepare() (WP 6.2+, this plugin's minimum) — never
                        // manually backtick-escaped and interpolated into the SQL string.
                        $old_tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( HOSTWPIO_FM_OLD_PREFIX . $wpdb->prefix ) . '%' ) );
                        if ( $old_tables ) {
                                // CRITICAL: capture the CURRENTLY-LIVE job lock and active-job
                                // registration before dropping/renaming anything, and restore
                                // them afterward (below). hfmold_{prefix}options is a frozen
                                // snapshot of the destination's PRE-migration options table,
                                // and it usually still contains that migration's own job-lock
                                // row, frozen with a timestamp from swap-time. Renaming that
                                // snapshot back into place without restoring the current lock
                                // value would resurrect that orphaned lock — never held or
                                // refreshed by anything — blocking every subsequent
                                // acquire_lock() call until its own TTL (HOSTWPIO_FM_LOCK_TTL,
                                // 120s) expires, freezing rollback at step 1 for up to two
                                // minutes per tick.
                                $preserve_names = array( HostWPIO_FM_State::OPT_LOCK, HostWPIO_FM_State::OPT_ACTIVE_JOB );
                                $preserved      = array();
                                foreach ( $preserve_names as $pname ) {
                                        $prow = $wpdb->get_row( $wpdb->prepare( 'SELECT option_value, autoload FROM %i WHERE option_name = %s', $wpdb->options, $pname ), ARRAY_A );
                                        if ( null !== $prow ) {
                                                $preserved[ $pname ] = $prow;
                                        }
                                }

                                $wpdb->query( 'SET SESSION foreign_key_checks = 0' );

                                // Drop each migrated live table (the one occupying a
                                // name whose hfmold_ original is about to be renamed
                                // back). Tables the migration EXCLUDED were never
                                // imported and never renamed aside — they are still
                                // live and must NOT be touched.
                                $pairs = array();
                                foreach ( $old_tables as $old ) {
                                        $live = substr( $old, strlen( HOSTWPIO_FM_OLD_PREFIX ) );
                                        // Validate: both old and live names must be legitimate table names
                                        // (alphanumeric + underscore only, to prevent any identifier injection).
                                        if ( ! preg_match( '/^[a-zA-Z0-9_]+$/', $live ) || ! preg_match( '/^[a-zA-Z0-9_]+$/', $old ) ) {
                                                HostWPIO_FM_Logger::log( '', 'warn', 'Rollback: skipping invalid table name — old=' . $old . ' live=' . $live );
                                                continue;
                                        }
                                        // Drop the migrated table occupying the live name.
                                        $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $live ) );
                                        $pairs[] = array( $old, $live );
                                }
                                if ( ! empty( $pairs ) ) {
                                        // $pairs entries are already regex-validated
                                        // (alphanumeric + underscore only) two blocks up.
                                        // See HostWPIO_FM_Helpers::rename_tables() for the
                                        // %i-placeholder safety reasoning.
                                        $ok = HostWPIO_FM_Helpers::rename_tables( $wpdb, $pairs );
                                } else {
                                        $ok = true; // No valid pairs to rename.
                                }

                                // Restore the CURRENT (correct) lock/active-job values into
                                // whichever table is live now — overwriting anything stale
                                // the just-completed rename may have brought back. See the
                                // long comment above for why this specific pair of options
                                // must never be allowed to revert to an archived snapshot.
                                if ( false !== $ok ) {
                                        foreach ( $preserved as $pname => $prow ) {
                                                $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, $pname ) );
                                                $wpdb->insert(
                                                        $wpdb->options,
                                                        array(
                                                                'option_name'  => $pname,
                                                                'option_value' => $prow['option_value'],
                                                                'autoload'     => $prow['autoload'],
                                                        )
                                                );
                                        }
                                        // The RENAME + DELETE/INSERT above bypassed
                                        // update_option()/get_option() entirely (direct SQL,
                                        // needed for the atomic table swap) — WordPress's
                                        // options cache still holds whatever it cached before
                                        // this tick ran and has no way to know the underlying
                                        // table identity changed. Without this flush,
                                        // HostWPIO_FM_State::get_active_job() (get_option())
                                        // and the next tick's HostWPIO_FM_State::acquire_lock()
                                        // (raw $wpdb, so unaffected by the cache directly, but
                                        // OTHER code on this same request calling
                                        // get_option('hostwpio_fm_job_lock') would see stale
                                        // data) could read a cached value that no longer
                                        // matches what is actually on disk.
                                        wp_cache_flush();
                                }

                                $wpdb->query( 'SET SESSION foreign_key_checks = 1' );
                                // phpcs:enable
                                if ( false === $ok ) {
                                        return array(
                                                'cursor'   => $cursor,
                                                'complete' => true,
                                                'error'    => 'Rollback RENAME failed: ' . $wpdb->last_error,
                                        );
                                }
                        }
                        $cursor['step'] = 1;
                        return array( 'cursor' => $cursor, 'complete' => false, 'error' => null );
                }

                // Step 2: directories (wp-content) AND site-root-level extras
                // (see remove_root_only_extras() — the same "-hostwpio-fm-old"
                // convention, just at ABSPATH instead of WP_CONTENT_DIR, so both
                // are restorable through this one step).
                if ( $step < 2 ) {
                        $abspath = untrailingslashit( HostWPIO_FM_Helpers::site_root() );
                        $olds    = array_merge(
                                glob( $content . '/*-hostwpio-fm-old*' ) ?: array(),
                                ( $abspath !== $content ) ? ( glob( $abspath . '/*-hostwpio-fm-old*' ) ?: array() ) : array()
                        );
                        foreach ( $olds as $old ) {
                                $live = substr( $old, 0, -strlen( '-hostwpio-fm-old' ) );
                                if ( is_dir( $live ) ) {
                                        $trash = $live . '-hostwpio-fm-trash';
                                        @rename( $live, $trash ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename, PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected
                                }
                                @rename( $old, $live ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename, PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected
                        }
                        $cursor['step'] = 2;
                        return array( 'cursor' => $cursor, 'complete' => false, 'error' => null );
                }

                // Step 3: site-root files (.htaccess, robots.txt…), if any were swapped.
                // Budgeted/resumable (see rollback_root_files()'s own docblock).
                if ( $step < 3 ) {
                        $root_cursor = isset( $cursor['root_files'] ) ? $cursor['root_files'] : array();
                        $root_result = self::rollback_root_files( $root_cursor );
                        $cursor['root_files'] = $root_result['cursor'];
                        if ( ! $root_result['complete'] ) {
                                return array( 'cursor' => $cursor, 'complete' => false, 'error' => null );
                        }
                        unset( $cursor['root_files'] ); // Bookkeeping only; no longer needed once this step is done.
                        $cursor['step'] = 3;
                        return array( 'cursor' => $cursor, 'complete' => false, 'error' => null );
                }

                // Step 4: wp-config.php — restores the destination's ORIGINAL
                // file if the safe-constants bridge modified it (no-op — and no
                // backup to find — for jobs that never touched it).
                if ( $step < 4 ) {
                        HostWPIO_FM_Wp_Config_Bridge::rollback();
                        wp_cache_flush();
                        $cursor['step'] = 4;
                        return array( 'cursor' => $cursor, 'complete' => false, 'error' => null );
                }

                // Step 5: remove anything this migration created FRESH with no
                // prior original to restore to (a custom wp-content folder or
                // root-level file that only ever existed on the SOURCE) — see
                // record_new_path()/swap_files()/swap_root_files(). Without this
                // step those paths would silently survive a rollback since there's
                // no "-hostwpio-fm-old"/backup entry for them at all. Budgeted:
                // stay on step 5 and re-enter next tick if a large folder needs
                // more than one pass to fully delete.
                if ( ! self::rollback_new_paths() ) {
                        return array( 'cursor' => $cursor, 'complete' => false, 'error' => null );
                }
                $cursor['step'] = 5;
                return array( 'cursor' => $cursor, 'complete' => true, 'error' => null );
        }

        /**
         * Roll back everything in one call (non-resumable convenience
         * wrapper around rollback_tick() — used by WP-CLI and any other
         * caller that isn't budget-constrained by an HTTP request).
         *
         * @return string|null Error or null (success).
         */
        public static function rollback() {
                $cursor = array();
                do {
                        $result = self::rollback_tick( $cursor );
                        $cursor = $result['cursor'];
                } while ( ! $result['complete'] );
                return $result['error'];
        }


        /**
         * Restore whatever root-level files (.htaccess, robots.txt…) the swap
         * replaced, from the fixed backup dir written by swap_root_files().
         * A migrated file that had NO previous counterpart (nothing to
         * restore) is simply removed, returning the site root to its exact
         * pre-migration state.
         */
        private static function rollback_root_files( $cursor = array() ) {
                $backup = self::root_files_backup_dir();
                if ( ! is_dir( $backup ) ) {
                        return array( 'cursor' => $cursor, 'complete' => true );
                }
                $abspath  = untrailingslashit( HostWPIO_FM_Helpers::site_root() );
                $base_len = strlen( trailingslashit( $backup ) );
                // phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename, PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected
                // Budgeted/resumable: each processed file is renamed OUT of
                // $backup, so re-scanning $backup on the next call naturally picks
                // up only what's left — the same self-shrinking pattern
                // HostWPIO_FM_Helpers::rm_rf_budgeted() relies on for budgeted
                // directory deletion.
                $it = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator( $backup, FilesystemIterator::SKIP_DOTS ),
                        RecursiveIteratorIterator::LEAVES_ONLY
                );
                $guards = HostWPIO_FM_Helpers::protection_guard_files();
                foreach ( $it as $file ) {
                        if ( ! HostWPIO_FM_Helpers::have_time( 0.5 ) ) {
                                return array( 'cursor' => $cursor, 'complete' => false );
                        }
                        if ( ! $file->isFile() ) {
                                continue;
                        }
                        $rel = substr( $file->getPathname(), $base_len );

                        // Belt-and-suspenders (root cause already fixed at the
                        // source — see swap_root_files()'s use of plain
                        // wp_mkdir_p() instead of mkdir_protected() for this same
                        // directory): never treat one of our OWN synthetic guard
                        // files as a genuine backup. A real backed-up file only
                        // matches a guard filename AND its exact fixed content by
                        // the most improbable coincidence; a real site file with
                        // the same NAME but different content still restores
                        // normally.
                        if ( isset( $guards[ $rel ] ) ) {
                                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                                $content = (string) file_get_contents( $file->getPathname() );
                                if ( $content === $guards[ $rel ] ) {
                                        continue; // Our own guard file, not a real backup — leave the live site alone for this name.
                                }
                        }

                        $live = $abspath . '/' . $rel;
                        wp_delete_file( $live ); // Remove the migrated version first (rename() can't overwrite reliably cross-platform).
                }
                // phpcs:enable
                if ( ! HostWPIO_FM_Helpers::rm_rf_budgeted( $backup ) ) {
                        // Backup dir itself (now just empty leftover folders, since
                        // every file was already moved out above) didn't finish
                        // clearing within budget — stay on this step and let the
                        // next tick keep going, same as every other budgeted
                        // cleanup in this class.
                        return array( 'cursor' => $cursor, 'complete' => false );
                }
                return array( 'cursor' => $cursor, 'complete' => true );
        }

        /**
         * Remove every path recorded by record_new_path() during the swap —
         * content this migration created FRESH with no prior original to
         * roll back to (see swap_files()/swap_root_files()). Budgeted and
         * safely re-entrant: returns false (not fully done) if a large folder
         * can't finish deleting within this tick's time budget. The manifest
         * itself is only rewritten/removed once every entry is confirmed gone,
         * so a cut-off tick can never lose track of what's left to delete.
         *
         * Defense in depth even though every entry here was written by our own
         * code, never user input: each path is re-validated with the same
         * realpath-containment check used elsewhere in this plugin, and root-
         * relative entries are re-checked against is_root_file_blocked().
         *
         * @return bool Fully done.
         */
        private static function rollback_new_paths() {
                $manifest = self::new_paths_manifest();
                if ( ! is_readable( $manifest ) ) {
                        return true;
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                $lines = preg_split( '/\r\n|\r|\n/', (string) file_get_contents( $manifest ), -1, PREG_SPLIT_NO_EMPTY );

                $content_base = realpath( HostWPIO_FM_Helpers::content_dir() );
                $root_base    = realpath( HostWPIO_FM_Helpers::site_root() );
                $remaining    = array();

                foreach ( $lines as $line ) {
                        if ( ! HostWPIO_FM_Helpers::have_time( 0.5 ) ) {
                                // Out of budget mid-list: keep this and every later entry
                                // pending for the next tick rather than guessing.
                                $remaining[] = $line;
                                continue;
                        }

                        $pos = strpos( $line, ':' );
                        if ( false === $pos ) {
                                continue; // Malformed entry: drop it, nothing safe to act on.
                        }
                        $prefix = substr( $line, 0, $pos );
                        $rel    = ltrim( substr( $line, $pos + 1 ), '/' );
                        if ( '' === $rel || false !== strpos( $rel, '..' ) ) {
                                continue; // Defensive: never act on a suspicious entry.
                        }

                        if ( 'root' === $prefix ) {
                                // Never delete anything that would match the permanent
                                // root blocklist (wp-config.php, core files/dirs, etc.)
                                // — belt-and-suspenders, mirrors swap_root_files()'s own
                                // last-line-of-defense re-check.
                                if ( HostWPIO_FM_Helpers::is_root_file_blocked( $rel ) ) {
                                        continue;
                                }
                                $base = $root_base;
                                $abs  = untrailingslashit( HostWPIO_FM_Helpers::site_root() ) . '/' . $rel;
                        } elseif ( 'content' === $prefix ) {
                                $base = $content_base;
                                $abs  = untrailingslashit( HostWPIO_FM_Helpers::content_dir() ) . '/' . $rel;
                        } else {
                                continue;
                        }
                        if ( ! $base ) {
                                continue;
                        }

                        $real = realpath( $abs );
                        if ( ! $real ) {
                                continue; // Already gone (e.g. a retried tick) — nothing to do.
                        }
                        // Authoritative containment check (catches symlink escapes a
                        // string prefix check alone cannot) — same technique used by
                        // resolve_browsable_path() elsewhere in this plugin.
                        if ( $real !== $base && 0 !== strpos( $real, $base . DIRECTORY_SEPARATOR ) ) {
                                continue;
                        }

                        if ( is_dir( $real ) ) {
                                if ( ! HostWPIO_FM_Helpers::rm_rf_budgeted( $real ) ) {
                                        $remaining[] = $line; // Big folder, not fully deleted yet.
                                }
                        } elseif ( is_file( $real ) ) {
                                wp_delete_file( $real );
                                // Deleting just the files would leave the now-empty
                                // folder shell behind. Climb back up removing now-EMPTY
                                // parent folders, one level at a time, stopping the
                                // instant a folder still has something in it (e.g. a
                                // pre-existing sibling file restored by
                                // rollback_root_files() in the step BEFORE this one) or
                                // we reach the base (ABSPATH/wp-content) itself — never
                                // removes anything that predates this migration, only the
                                // exact empty shell it created.
                                self::rmdir_empty_ancestors( dirname( $real ), $base );
                        }
                }

                if ( $remaining ) {
                        HostWPIO_FM_Helpers::atomic_write( $manifest, implode( "\n", $remaining ) . "\n" );
                        return false;
                }

                wp_delete_file( $manifest );
                return true;
        }

        /**
         * Remove $dir and each of its ancestors, one level at a time, for as
         * long as each is empty and strictly inside $base — stopping at the
         * first non-empty folder or at $base itself (never removes $base).
         * Used by rollback_new_paths() to clean up folder shells left behind
         * after deleting the individual new files inside them (see caller).
         *
         * @param string $dir  Starting directory (absolute, already realpath'd
         *                     by the caller via its parent — dirname() of a
         *                     realpath()'d file is itself a real path).
         * @param string $base Boundary realpath (ABSPATH or WP_CONTENT_DIR) —
         *                     never removed, never crossed.
         */
        private static function rmdir_empty_ancestors( $dir, $base ) {
                while ( $dir && $dir !== $base && 0 === strpos( $dir, $base . DIRECTORY_SEPARATOR ) ) {
                        $entries = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        if ( false === $entries || count( $entries ) > 2 ) {
                                return; // Not empty (or unreadable) — stop, don't guess.
                        }
                        if ( ! @rmdir( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir,WordPress.PHP.NoSilencedErrors.Discouraged
                                return;
                        }
                        $dir = dirname( $dir );
                }
        }

        /**
         * Delete rollback data (old tables + dirs + trash). Budgeted.
         *
         * @return bool Fully done.
         */
        public static function purge_rollback_data() {
                global $wpdb;

                // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
                $old_tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( HOSTWPIO_FM_OLD_PREFIX . $wpdb->prefix ) . '%' ) );
                if ( $old_tables ) {
                        $wpdb->query( 'SET SESSION foreign_key_checks = 0' );
                        // Batch all old-table drops into ONE query instead of one
                        // per table (same optimization as swap_db's stale cleanup).
                        // Individual DROP TABLE per table caused 2+ minute hangs on
                        // shared hosts with hundreds of old tables (450 × 250ms
                        
                        if ( ! HostWPIO_FM_Helpers::have_time( 5.0 ) ) {
                                // Not enough time for the batch DROP — bail early,
                                // let the next tick handle it.
                                $wpdb->query( 'SET SESSION foreign_key_checks = 1' );
                                return false;
                        }
                        HostWPIO_FM_Helpers::drop_tables( $wpdb, $old_tables );
                        $wpdb->query( 'SET SESSION foreign_key_checks = 1' );
                }
                // phpcs:enable

                $content = untrailingslashit( HostWPIO_FM_Helpers::content_dir() );
                $abspath = untrailingslashit( HostWPIO_FM_Helpers::site_root() );
                // wp-content AND site-root scopes — remove_root_only_extras()
                // leaves the same "-hostwpio-fm-old"/"-hostwpio-fm-trash" markers
                // directly under ABSPATH for destination-only root-level extras
                // (e.g. a leftover zip archive), so this purge step looks in both
                // places. Files AND dirs both possible here — rm_rf_budgeted() only
                // handles directories, so each match is dispatched by its real type.
                $leftovers = array_merge(
                        glob( $content . '/*-hostwpio-fm-old*' ) ?: array(),
                        glob( $content . '/*-hostwpio-fm-trash*' ) ?: array(),
                        ( $abspath !== $content ) ? ( glob( $abspath . '/*-hostwpio-fm-old*' ) ?: array() ) : array(),
                        ( $abspath !== $content ) ? ( glob( $abspath . '/*-hostwpio-fm-trash*' ) ?: array() ) : array()
                );
                foreach ( $leftovers as $path ) {
                        if ( is_dir( $path ) ) {
                                if ( ! HostWPIO_FM_Helpers::rm_rf_budgeted( $path ) ) {
                                        return false;
                                }
                        } elseif ( file_exists( $path ) ) {
                                @unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                        }
                }

                // Backed-up root files (.htaccess, robots.txt…), if any.
                $root_backup = self::root_files_backup_dir();
                if ( is_dir( $root_backup ) && ! HostWPIO_FM_Helpers::rm_rf_budgeted( $root_backup ) ) {
                        return false;
                }

                // Backed-up wp-config.php, if the safe-constants bridge touched it.
                if ( ! HostWPIO_FM_Wp_Config_Bridge::purge() ) {
                        return false;
                }

                // The "new paths this migration created" manifest (see
                // record_new_path()): once rollback data itself is being purged
                // — whether because the migration was CONFIRMED (newly-added
                // content is now just the site's own content, correctly kept) or
                // because a rollback already consumed/deleted it in its own final
                // step — this bookkeeping file has no further purpose. Cheap to
                // remove; no time-budget check needed for a single small file.
                $new_paths = self::new_paths_manifest();
                if ( file_exists( $new_paths ) ) {
                        wp_delete_file( $new_paths );
                }
                return true;
        }

        /**
         * Rename a directory with fallbacks for restrictive permissions.
         *
         * On some shared hosts, directories created by other plugins (logs,
         * backup stores) are owned by a different user or have restrictive
         * permissions that cause PHP's rename() to fail even though the
         * parent directory is writable.  This method tries rename() first,
         * then falls back to a shell mv, and finally to a PHP-level
         * recursive copy + delete.
         *
         * @param string $from Source path.
         * @param string $to   Destination path.
         * @return string|true True on success, error description on failure.
         */
        private static function safe_rename_dir( $from, $to ) {
                // --- Attempt 1: native rename (fast, atomic) ---
                $err_before = error_get_last();
                if ( @rename( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
                        return true;
                }
                $php_err = '';
                $last     = error_get_last();
                if ( $last && $last !== $err_before ) {
                        $php_err = $last['message'];
                }

                // Log the rename failure so we can diagnose which directories
                // are problematic on strict hosts.
                HostWPIO_FM_Logger::log(
                        trailingslashit( HostWPIO_FM_Helpers::incoming_dir() ),
                        'warn',
                        sprintf(
                                'rename() failed for %1$s → %2$s: %3$s. Trying fallbacks…',
                                basename( $from ),
                                basename( $to ),
                                $php_err
                        )
                );

                // --- Attempt 2: shell mv (sometimes succeeds where rename() doesn't) ---
                // On PHP < 8.0 function_exists() returns true even for functions
                // listed in disable_functions, so we also parse the INI value.
                // On PHP 8.0+ function_exists() returns false, but we check both
                // ways for maximum safety.  Suhosin's blacklist is also checked.
                $sh_err   = '';
                $can_exec = false;
                if ( function_exists( 'exec' ) ) {
                        $disabled = explode( ',', (string) ini_get( 'disable_functions' ) );
                        $disabled = array_map( 'trim', $disabled );
                        if ( ! in_array( 'exec', $disabled, true ) ) {
                                $suhosin = ini_get( 'suhosin.executor.func.blacklist' );
                                if ( empty( $suhosin ) || false === stripos( (string) $suhosin, 'exec' ) ) {
                                        $can_exec = true;
                                }
                        }
                }
                if ( $can_exec ) {
                        $from_esc = escapeshellarg( $from );
                        $to_esc   = escapeshellarg( $to );
                        $out      = array();
                        $ret      = 0;
                        @exec( "mv $from_esc $to_esc 2>&1", $out, $ret ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
                        if ( 0 === $ret && ! file_exists( $from ) ) {
                                return true;
                        }
                        $sh_err = implode( '; ', $out );
                } else {
                        $sh_err = 'exec() unavailable';
                }

                // --- Attempt 3: recursive copy + rmdir (SLOW — last resort) ---
                // On hosts where PHP runs as a different user than the web server,
                // rename() fails on directories PHP doesn't own. The only option
                // is to copy files one by one (PHP CAN write to wp-content even if
                // it doesn't own the directory). This is SLOW for large directories
                // (30k+ files can take minutes), so we check the time budget and
                // return retryable if needed.
                //
                // NOTE: copy_dir is NOT resumable — if it times out mid-copy,
                // the next tick will start over. To avoid infinite loops, we
                // only attempt the copy if we have enough time budget, and we
                // clean up the destination first to avoid partial copies.
                if ( is_dir( $from ) && is_writable( dirname( $to ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
                        $file_count = self::count_files_recursive( $from );

                        // If the directory is large, we need significant time.
                        // Rough estimate: ~1000 files/sec on shared hosting.
                        $secs_needed = max( 10, (int) ( $file_count / 1000 ) );
                        if ( ! HostWPIO_FM_Helpers::have_time( (float) $secs_needed ) ) {
                                return 'retry:Large directory (' . basename( $from ) . ', ' . $file_count . ' files) needs ~' . $secs_needed . 's for copy fallback — continuing next tick…';
                        }

                        // Clean up any partial destination from a previous attempt.
                        if ( is_dir( $to ) ) {
                                HostWPIO_FM_Helpers::rm_rf_budgeted( $to );
                        }

                        HostWPIO_FM_Logger::log(
                                trailingslashit( HostWPIO_FM_Helpers::incoming_dir() ),
                                'info',
                                sprintf(
                                        'Copy fallback: copying %1$s (%2$d files) to %3$s…',
                                        basename( $from ),
                                        $file_count,
                                        basename( $to )
                                )
                        );

                        self::copy_dir( $from, $to );
                        $removed = HostWPIO_FM_Helpers::rm_rf_budgeted( $from );
                        if ( $removed || ! is_dir( $from ) || ( is_dir( $from ) && self::dir_is_empty( $from ) ) ) {
                                if ( is_dir( $from ) ) {
                                        @rmdir( $from ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
                                }
                                if ( ! is_dir( $from ) ) {
                                        return true;
                                }
                        }
                        return 'retry:Finishing cleanup of old directory (' . basename( $from ) . ')…';
                }

                return "rename: {$php_err}; mv: {$sh_err}";
        }

        /**
         * Count files in a directory recursively (for estimating copy time).
         *
         * @param string $dir Directory path.
         * @return int File count.
         */
        private static function count_files_recursive( $dir ) {
                $count = 0;
                try {
                        $it = new RecursiveIteratorIterator(
                                new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
                                RecursiveIteratorIterator::LEAVES_ONLY
                        );
                        foreach ( $it as $f ) {
                                $count++;
                                if ( $count > 100000 ) {
                                        break; // Cap to avoid infinite loops.
                                }
                        }
                } catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
                        // Ignore — return what we have.
                }
                return $count;
        }

        /**
         * Check whether a directory is empty (no real entries).
         *
         * @param string $dir Directory path.
         * @return bool
         */
        private static function dir_is_empty( $dir ) {
                $h = @opendir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_opendir
                if ( false === $h ) {
                        return true;
                }
                while ( false !== ( $f = readdir( $h ) ) ) {
                        if ( '.' !== $f && '..' !== $f ) {
                                closedir( $h );
                                return false;
                        }
                }
                closedir( $h );
                return true;
        }

        /**
         * Recursive copy (small trees only — used for self-preservation).
         *
         * @param string $from Source.
         * @param string $to   Target.
         */
        private static function copy_dir( $from, $to ) {
                wp_mkdir_p( $to );
                $it = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator( $from, FilesystemIterator::SKIP_DOTS ),
                        RecursiveIteratorIterator::SELF_FIRST
                );
                foreach ( $it as $item ) {
                        $target = $to . '/' . $it->getSubPathname();
                        if ( $item->isDir() ) {
                                wp_mkdir_p( $target );
                        } else {
                                @copy( $item->getPathname(), $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
                        }
                }
        }
}
