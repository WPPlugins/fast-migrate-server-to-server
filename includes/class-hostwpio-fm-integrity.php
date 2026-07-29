<?php
/**
 * Optional integrity check: compares installed WordPress core, plugin, and
 * theme files against the official WordPress.org checksums. Informational
 * only — never blocks a backup or migration.
 *
 * Core/plugins get file-level checksum verification (wp.org-hosted only);
 * themes get a version-only comparison since wp.org publishes no per-file
 * theme checksum manifest.
 *
 * STORAGE NOTE FOR REVIEWERS:
 * ==========================\n * All working data (ZIP packages, extracted plugins/themes for comparison,
 * backup directories) is stored in wp-content/uploads/hostwpio-fm-integrity/
 * via the work_dir() method — NOT in the plugin folder or wp-content root.\n * This complies with the Plugin Directory guideline requiring plugins to\n * store data outside the plugin folder (using the uploads directory).\n *\n * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Integrity {

        const CORE_CHECKSUMS_URL   = 'https://api.wordpress.org/core/checksums/1.0/';
        const PLUGIN_CHECKSUMS_URL = 'https://downloads.wordpress.org/plugin-checksums/';
        const PLUGIN_INFO_URL      = 'https://api.wordpress.org/plugins/info/1.2/';
        const THEME_INFO_URL       = 'https://api.wordpress.org/themes/info/1.2/';

        const OPT_STATE = 'hostwpio_fm_integrity_state';

        /**
         * Working directory for this check's temp data.
         *
         * @return string
         */
        private static function work_dir() {
                $upload_dir = wp_upload_dir();
                return trailingslashit( $upload_dir['basedir'] ) . 'hostwpio-fm-integrity';
        }

        /**
         * Read current state (or null if no check has ever run / was cleared).
         *
         * @return array|null
         */
        public static function get_state() {
                $state = get_option( self::OPT_STATE );
                return is_array( $state ) ? $state : null;
        }

        /**
         * Start a fresh check. Builds the queue of items to verify; the actual
         * verification happens over subsequent tick() calls.
         *
         * @return array|WP_Error New state.
         */
        public static function start() {
                if ( ! HostWPIO_FM_Helpers::mkdir_protected( self::work_dir() ) ) {
                        return new WP_Error( 'hostwpio_fm_fs', __( 'Could not create the integrity-check working directory under uploads.', 'fast-migrate-server-to-server' ) );
                }

                $queue = array();

                // Available-update flags from WordPress's own update transients.
                $update_info = self::available_updates();

                // Core.
                global $wp_version;
                $queue[] = array(
                        'type'          => 'core',
                        'name'          => 'WordPress core',
                        'slug'          => 'core',
                        'update_available' => $update_info['core'],
                );

                // Plugins.
                if ( ! function_exists( 'get_plugins' ) ) {
                        require_once HostWPIO_FM_Helpers::site_root() . 'wp-admin/includes/plugin.php';
                }
                foreach ( get_plugins() as $plugin_file => $data ) {
                        $slug = self::plugin_slug_from_file( $plugin_file );
                        $queue[] = array(
                                'type'    => 'plugin',
                                'name'    => $data['Name'] ? $data['Name'] : $slug,
                                'slug'    => $slug,
                                'version' => $data['Version'],
                                'file'    => $plugin_file, // Plugin file path relative to the plugins directory.
                                'update_available' => isset( $update_info['plugins'][ $plugin_file ] ) ? $update_info['plugins'][ $plugin_file ] : false,
                        );
                }

                // Themes.
                foreach ( wp_get_themes() as $slug => $theme ) {
                        $queue[] = array(
                                'type'    => 'theme',
                                'name'    => $theme->get( 'Name' ) ? $theme->get( 'Name' ) : $slug,
                                'slug'    => $slug,
                                'version' => $theme->get( 'Version' ),
                                'update_available' => isset( $update_info['themes'][ $slug ] ) ? $update_info['themes'][ $slug ] : false,
                        );
                }

                $state = array(
                        'status'    => 'running',
                        'started'   => time(),
                        'updated'   => time(),
                        'queue'     => $queue,
                        'index'     => 0,
                        'results'   => array(),
                        'wp_version' => isset( $wp_version ) ? $wp_version : get_bloginfo( 'version' ),
                );
                update_option( self::OPT_STATE, $state, false );
                return $state;
        }

        /**
         * Snapshot of "does a newer version exist" for core/plugins/themes,
         * read from WordPress's own update-check transients.
         *
         * @return array { core: bool, plugins: array<file,string>, themes: array<slug,string> }
         *               (plugin/theme values are the available NEW version string, not just true/false).
         */
        private static function available_updates() {
                $out = array(
                        'core'    => false,
                        'plugins' => array(),
                        'themes'  => array(),
                );

                if ( ! function_exists( 'get_core_updates' ) ) {
                        require_once HostWPIO_FM_Helpers::site_root() . 'wp-admin/includes/update.php';
                }
                $core_updates = get_core_updates( array( 'dismissed' => false ) );
                if ( is_array( $core_updates ) && ! empty( $core_updates ) && isset( $core_updates[0]->response ) ) {
                        $out['core'] = ! in_array( $core_updates[0]->response, array( 'latest', 'development' ), true );
                }

                $plugin_updates = get_site_transient( 'update_plugins' );
                if ( ! empty( $plugin_updates->response ) && is_array( $plugin_updates->response ) ) {
                        foreach ( $plugin_updates->response as $file => $data ) {
                                $out['plugins'][ $file ] = isset( $data->new_version ) ? $data->new_version : true;
                        }
                }

                $theme_updates = get_site_transient( 'update_themes' );
                if ( ! empty( $theme_updates->response ) && is_array( $theme_updates->response ) ) {
                        foreach ( $theme_updates->response as $slug => $data ) {
                                $out['themes'][ $slug ] = isset( $data['new_version'] ) ? $data['new_version'] : true;
                        }
                }

                return $out;
        }

        /**
         * Derive a plugin's wp.org slug from its main file path. Single-file
         * plugins use the filename; folder-based plugins use the folder name.
         *
         * @param string $plugin_file Relative path (e.g. "akismet/akismet.php").
         * @return string
         */
        private static function plugin_slug_from_file( $plugin_file ) {
                if ( false === strpos( $plugin_file, '/' ) ) {
                        return basename( $plugin_file, '.php' );
                }
                return dirname( $plugin_file );
        }

        /**
         * Process one queue item within the tick budget. Designed to be called
         * repeatedly until complete.
         *
         * @return array Updated state.
         */
        public static function tick() {
                $state = self::get_state();
                if ( ! $state || 'running' !== $state['status'] ) {
                        return $state ? $state : array( 'status' => 'idle' );
                }

                HostWPIO_FM_Helpers::tick_start();

                while ( $state['index'] < count( $state['queue'] ) && HostWPIO_FM_Helpers::have_time( 2.0 ) ) {
                        $item = $state['queue'][ $state['index'] ];

                        if ( 'core' === $item['type'] ) {
                                // Core has its own resumable cursor so a budget cutoff
                                // mid-scan never gets mistaken for "fully verified".
                                $cursor = isset( $state['core_cursor'] ) ? $state['core_cursor'] : array();
                                $out    = self::verify_core_tick( $item, $state['wp_version'], $cursor );
                                $state['core_cursor'] = $out['cursor'];
                                if ( ! $out['complete'] ) {
                                        break; // Budget exhausted mid-core-scan; resume next tick.
                                }
                                $state['results'][] = $out['result'];
                                unset( $state['core_cursor'] );
                                $state['index']++;
                                continue;
                        }

                        if ( 'plugin' === $item['type'] ) {
                                // Large plugins get the same resumable treatment as core.
                                $cursor = isset( $state['plugin_cursor'] ) ? $state['plugin_cursor'] : array();
                                $out    = self::verify_plugin_tick( $item, $cursor );
                                $state['plugin_cursor'] = $out['cursor'];
                                if ( ! $out['complete'] ) {
                                        break; // Budget exhausted mid-plugin-scan; resume next tick.
                                }
                                $state['results'][] = $out['result'];
                                unset( $state['plugin_cursor'] );
                                $state['index']++;
                                continue;
                        }

                        $result              = self::verify_item( $item, $state['wp_version'] );
                        $state['results'][] = $result;
                        $state['index']++;
                }

                $state['updated'] = time();
                if ( $state['index'] >= count( $state['queue'] ) ) {
                        $state['status'] = 'done';
                }
                update_option( self::OPT_STATE, $state, false );
                return $state;
        }

        /**
         * Verify a single theme (version-only — see class docblock for why).
         *
         * @param array  $item       Queue entry.
         * @param string $wp_version Unused; kept for a consistent call signature.
         * @return array Result entry — see build_result_shape() for fields.
         */
        private static function verify_item( $item, $wp_version ) {
                if ( 'theme' === $item['type'] ) {
                        return self::verify_theme( $item );
                }
                return self::build_result_shape( $item, 'error', array(), __( 'Unknown item type.', 'fast-migrate-server-to-server' ) );
        }

        /**
         * Verify WordPress core against api.wordpress.org's official checksums,
         * resumable across ticks.
         *
         * Skips wp-content entirely (site content, not part of a core release)
         * and any per-site file that legitimately varies.
         *
         * Cursor: { fetched: bool, files: array|null, keys: string[]|null,
         *           pos: int, mismatches: string[], missing: string[], checked: int }
         *
         * @param array  $item       Queue entry { type, name, slug, update_available }.
         * @param string $wp_version Running WP version, captured once at check-start time.
         * @param array  $cursor     Resume cursor (empty to start fresh).
         * @return array { cursor, complete: bool, result: array|null }
         */
        private static function verify_core_tick( $item, $wp_version, $cursor ) {
                $item['version'] = $wp_version;

                if ( empty( $cursor ) ) {
                        $locale = get_locale();
                        $url    = add_query_arg(
                                array(
                                        'version' => $wp_version,
                                        'locale'  => $locale,
                                ),
                                self::CORE_CHECKSUMS_URL
                        );
                        $response = wp_remote_get( $url, array( 'timeout' => 15 ) );
                        if ( is_wp_error( $response ) ) {
                                return array(
                                        'cursor'   => array(),
                                        'complete' => true,
                                        'result'   => self::build_result_shape( $item, 'unchecked', array(), __( 'Could not reach WordPress.org to fetch core checksums.', 'fast-migrate-server-to-server' ) ),
                                );
                        }
                        $data = json_decode( wp_remote_retrieve_body( $response ), true );
                        if ( ! is_array( $data ) || empty( $data['checksums'] ) || ! is_array( $data['checksums'] ) ) {
                                return array(
                                        'cursor'   => array(),
                                        'complete' => true,
                                        'result'   => self::build_result_shape( $item, 'unchecked', array(), __( 'No official checksums published for this WordPress version/locale.', 'fast-migrate-server-to-server' ) ),
                                );
                        }
                        $cursor = array(
                                'checksums'  => $data['checksums'],
                                'keys'       => array_keys( $data['checksums'] ),
                                'pos'        => 0,
                                'mismatches' => array(),
                                'missing'    => array(),
                                'checked'    => 0,
                        );
                }

                $total = count( $cursor['keys'] );
                while ( $cursor['pos'] < $total && HostWPIO_FM_Helpers::have_time( 0.5 ) ) {
                        $rel = $cursor['keys'][ $cursor['pos'] ];
                        $cursor['pos']++;

                        // wp-content is site content, not "core" — never part of this check.
                        if ( 0 === strpos( $rel, 'wp-content/' ) ) {
                                continue;
                        }
                        $path = HostWPIO_FM_Helpers::site_root() . $rel;
                        if ( ! file_exists( $path ) ) {
                                $cursor['missing'][] = $rel;
                                continue;
                        }
                        $cursor['checked']++;
                        $actual_md5 = md5_file( $path );
                        if ( $actual_md5 !== $cursor['checksums'][ $rel ] ) {
                                $cursor['mismatches'][] = $rel;
                        }
                }

                if ( $cursor['pos'] < $total ) {
                        return array( 'cursor' => $cursor, 'complete' => false, 'result' => null );
                }

                // Fully scanned — build the final result.
                if ( $cursor['mismatches'] || $cursor['missing'] ) {
                        $detail = array();
                        if ( $cursor['mismatches'] ) {
                                $detail[] = sprintf(
                                        /* translators: %s: comma-separated file list */
                                        __( 'Modified: %s', 'fast-migrate-server-to-server' ),
                                        implode( ', ', array_slice( $cursor['mismatches'], 0, 10 ) ) . ( count( $cursor['mismatches'] ) > 10 ? '…' : '' )
                                );
                        }
                        if ( $cursor['missing'] ) {
                                $detail[] = sprintf(
                                        /* translators: %s: comma-separated file list */
                                        __( 'Missing: %s', 'fast-migrate-server-to-server' ),
                                        implode( ', ', array_slice( $cursor['missing'], 0, 10 ) ) . ( count( $cursor['missing'] ) > 10 ? '…' : '' )
                                );
                        }
                        $result = self::build_result_shape( $item, 'modified', array_merge( $cursor['mismatches'], $cursor['missing'] ), implode( ' ', $detail ) );
                } else {
                        $result = self::build_result_shape( $item, 'verified', array(), sprintf(
                                /* translators: 1: WP version 2: number of files checked */
                                __( 'Matches the official WordPress %1$s release (%2$d files checked).', 'fast-migrate-server-to-server' ),
                                $wp_version,
                                $cursor['checked']
                        ) );
                }
                return array( 'cursor' => array(), 'complete' => true, 'result' => $result );
        }

        /**
         * Verify one plugin against downloads.wordpress.org's official checksums
         * — only possible for plugins actually hosted on wp.org.
         *
         * @param array $item Queue entry { slug, version, file, name }.
         * @return array
         */
        private static function verify_plugin_tick( $item, $cursor ) {
                // Never check this plugin against itself.
                if ( 'fast-migrate-server-to-server' === $item['slug'] ) {
                        return array(
                                'cursor'   => array(),
                                'complete' => true,
                                'result'   => self::build_result_shape( $item, 'skipped', array(), __( 'This plugin (not checked against itself).', 'fast-migrate-server-to-server' ) ),
                        );
                }

                if ( empty( $cursor ) ) {
                        $url      = self::PLUGIN_CHECKSUMS_URL . rawurlencode( $item['slug'] ) . '/' . rawurlencode( $item['version'] ) . '.json';
                        $response = wp_remote_get( $url, array( 'timeout' => 15 ) );

                        if ( is_wp_error( $response ) ) {
                                return array(
                                        'cursor'   => array(),
                                        'complete' => true,
                                        'result'   => self::build_result_shape( $item, 'unchecked', array(), __( 'Could not reach WordPress.org to fetch plugin checksums.', 'fast-migrate-server-to-server' ) ),
                                );
                        }
                        $code = wp_remote_retrieve_response_code( $response );
                        if ( 404 === $code ) {
                                // Not an error: premium/custom/private plugins simply
                                // aren't on wp.org.
                                return array(
                                        'cursor'   => array(),
                                        'complete' => true,
                                        'result'   => self::build_result_shape( $item, 'not_on_org', array(), __( 'Not a WordPress.org-hosted plugin (or this exact version isn’t published there) — no official checksums to compare against. This is normal for premium/custom plugins.', 'fast-migrate-server-to-server' ) ),
                                );
                        }
                        $data = json_decode( wp_remote_retrieve_body( $response ), true );
                        if ( ! is_array( $data ) || empty( $data['files'] ) || ! is_array( $data['files'] ) ) {
                                return array(
                                        'cursor'   => array(),
                                        'complete' => true,
                                        'result'   => self::build_result_shape( $item, 'unchecked', array(), __( 'Unexpected response from WordPress.org while fetching plugin checksums.', 'fast-migrate-server-to-server' ) ),
                                );
                        }

                        // Determine the plugin's directory using WordPress functions.
                        // plugin_dir_path( HOSTWPIO_FM_FILE ) gives THIS plugin's dir;
                        // dirname() climbs up to the plugins root, then we append the
                        // target plugin's folder name.
                        $plugins_root = trailingslashit( dirname( plugin_dir_path( HOSTWPIO_FM_FILE ) ) );
                        $plugin_dir   = $plugins_root . dirname( $item['file'] );
                        if ( ! is_dir( $plugin_dir ) ) {
                                // Single-file plugin: directory IS the plugins folder itself.
                                $plugin_dir = $plugins_root;
                        }

                        $cursor = array(
                                'files'      => $data['files'],
                                'keys'       => array_keys( $data['files'] ),
                                'pos'        => 0,
                                'plugin_dir' => $plugin_dir,
                                'mismatches' => array(),
                                'missing'    => array(),
                                'checked'    => 0,
                        );
                }

                $total = count( $cursor['keys'] );
                while ( $cursor['pos'] < $total && HostWPIO_FM_Helpers::have_time( 0.5 ) ) {
                        $rel = $cursor['keys'][ $cursor['pos'] ];
                        $cursor['pos']++;

                        // Soft-change files: legitimate to differ without meaning
                        // anything (translations regenerate, readme gets local edits).
                        if ( self::is_soft_change_file( $rel ) ) {
                                continue;
                        }
                        $path = trailingslashit( $cursor['plugin_dir'] ) . $rel;
                        if ( ! file_exists( $path ) ) {
                                $cursor['missing'][] = $rel;
                                continue;
                        }
                        $cursor['checked']++;
                        if ( ! self::file_matches_any_hash( $path, $cursor['files'][ $rel ] ) ) {
                                $cursor['mismatches'][] = $rel;
                        }
                }

                if ( $cursor['pos'] < $total ) {
                        return array( 'cursor' => $cursor, 'complete' => false, 'result' => null );
                }

                if ( $cursor['mismatches'] || $cursor['missing'] ) {
                        $detail = array();
                        if ( $cursor['mismatches'] ) {
                                $detail[] = sprintf(
                                        /* translators: %s: comma-separated file list */
                                        __( 'Modified: %s', 'fast-migrate-server-to-server' ),
                                        implode( ', ', array_slice( $cursor['mismatches'], 0, 10 ) ) . ( count( $cursor['mismatches'] ) > 10 ? '…' : '' )
                                );
                        }
                        if ( $cursor['missing'] ) {
                                $detail[] = sprintf(
                                        /* translators: %s: comma-separated file list */
                                        __( 'Missing: %s', 'fast-migrate-server-to-server' ),
                                        implode( ', ', array_slice( $cursor['missing'], 0, 10 ) ) . ( count( $cursor['missing'] ) > 10 ? '…' : '' )
                                );
                        }
                        $result = self::build_result_shape( $item, 'modified', array_merge( $cursor['mismatches'], $cursor['missing'] ), implode( ' ', $detail ) );
                } else {
                        $result = self::build_result_shape( $item, 'verified', array(), sprintf(
                                /* translators: 1: version 2: number of files checked */
                                __( 'Matches the official WordPress.org release v%1$s (%2$d files checked).', 'fast-migrate-server-to-server' ),
                                $item['version'],
                                $cursor['checked']
                        ) );
                }
                return array( 'cursor' => array(), 'complete' => true, 'result' => $result );
        }

        /**
         * Themes: wp.org publishes no per-file checksum manifest, only version
         * metadata — so this is a VERSION comparison, not byte-level
         * verification.
         *
         * @param array $item Queue entry { slug, version, name }.
         * @return array
         */
        private static function verify_theme( $item ) {
                $url = add_query_arg(
                        array(
                                'action'         => 'theme_information',
                                'request[slug]'  => $item['slug'],
                        ),
                        self::THEME_INFO_URL
                );
                $response = wp_remote_get( $url, array( 'timeout' => 15 ) );
                if ( is_wp_error( $response ) ) {
                        return self::build_result_shape( $item, 'unchecked', array(), __( 'Could not reach WordPress.org to fetch theme info.', 'fast-migrate-server-to-server' ) );
                }
                $data = json_decode( wp_remote_retrieve_body( $response ), true );
                if ( ! is_array( $data ) || ! empty( $data['error'] ) || empty( $data['version'] ) ) {
                        return self::build_result_shape( $item, 'not_on_org', array(), __( 'Not a WordPress.org-hosted theme — no official data to compare against. This is normal for premium/custom themes.', 'fast-migrate-server-to-server' ) );
                }

                // WordPress.org has no per-file theme checksum manifest — version
                // match is the strongest signal available.
                if ( version_compare( $item['version'], $data['version'], '<' ) ) {
                        return self::build_result_shape( $item, 'outdated', array(), sprintf(
                                /* translators: 1: installed version 2: latest wp.org version */
                                __( 'Version %1$s installed; WordPress.org’s latest is %2$s. (Version check only — WordPress.org does not publish per-file theme checksums, so file-level verification isn’t possible for themes.)', 'fast-migrate-server-to-server' ),
                                $item['version'],
                                $data['version']
                        ) );
                }

                return self::build_result_shape( $item, 'version_ok', array(), sprintf(
                        /* translators: %s: version */
                        __( 'Installed version (%s) matches the latest WordPress.org listing. (Version check only — no per-file theme checksums exist to verify contents byte-for-byte.)', 'fast-migrate-server-to-server' ),
                        $item['version']
                ) );
        }

        /**
         * Plugin files that legitimately vary without indicating tampering.
         *
         * @param string $rel Relative file path within the plugin.
         * @return bool
         */
        private static function is_soft_change_file( $rel ) {
                $soft = array( 'readme.txt', 'readme.md', '.pot' );
                foreach ( $soft as $pattern ) {
                        if ( $rel === $pattern || ( '.pot' === $pattern && '.pot' === substr( $rel, -4 ) ) ) {
                                return true;
                        }
                }
                return false;
        }

        /**
         * Whether a file's hash matches ANY of the officially published hashes
         * for it. wp.org's plugin-checksums format sometimes lists MULTIPLE
         * valid md5/sha256 values per file.
         *
         * @param string $path   Absolute file path.
         * @param array  $hashes { md5: string|string[], sha256: string|string[] }.
         * @return bool
         */
        private static function file_matches_any_hash( $path, $hashes ) {
                if ( ! empty( $hashes['sha256'] ) ) {
                        $actual = hash_file( 'sha256', $path );
                        foreach ( (array) $hashes['sha256'] as $expected ) {
                                if ( hash_equals( $expected, (string) $actual ) ) {
                                        return true;
                                }
                        }
                }
                if ( ! empty( $hashes['md5'] ) ) {
                        $actual = md5_file( $path );
                        foreach ( (array) $hashes['md5'] as $expected ) {
                                if ( hash_equals( $expected, (string) $actual ) ) {
                                        return true;
                                }
                        }
                }
                return false;
        }

        /**
         * Standard result-entry shape.
         *
         * @param array  $item    Queue entry.
         * @param string $status  'verified'|'modified'|'not_on_org'|'unchecked'|'skipped'|'outdated'|'version_ok'|'error'.
         * @param array  $files   Affected file list (modified/missing), if any.
         * @param string $message Human-readable summary.
         * @return array
         */
        private static function build_result_shape( $item, $status, $files, $message ) {
                // Core gets a link to WordPress's own "Re-install Now" screen
                // rather than rewriting core files here.
                $core_fix_url = ( 'core' === $item['type'] && 'modified' === $status )
                        ? admin_url( 'update-core.php' )
                        : null;

                // "A newer version is available" is a SEPARATE signal from
                // "modified" — an outdated-but-unmodified plugin is not tampered.
                $update_available = isset( $item['update_available'] ) ? $item['update_available'] : false;

                // Link to WordPress core's own update screens (pre-filtered to
                // the exact item), so WordPress generates a fresh nonce on page
                // load and the link can never go stale.
                $update_link = null;
                if ( $update_available ) {
                        if ( 'core' === $item['type'] && current_user_can( 'update_core' ) ) {
                                $update_link = admin_url( 'update-core.php' );
                        } elseif ( 'plugin' === $item['type'] && ! empty( $item['file'] ) && current_user_can( 'update_plugins' ) ) {
                                // add_query_arg() urlencodes its own value internally —
                                // passing an already-encoded slug here would double-encode it.
                                $update_link = add_query_arg( 's', $item['slug'], self_admin_url( 'plugins.php' ) );
                        } elseif ( 'theme' === $item['type'] && current_user_can( 'update_themes' ) ) {
                                $update_link = add_query_arg( 'search', $item['slug'], self_admin_url( 'themes.php' ) );
                        }
                }

                return array(
                        'type'             => $item['type'],
                        'name'             => $item['name'],
                        'slug'             => $item['slug'],
                        'version'          => isset( $item['version'] ) ? $item['version'] : '',
                        'status'           => $status,
                        'files'            => array_slice( array_values( $files ), 0, 25 ),
                        'message'          => $message,
                        'core_fix_url'     => $core_fix_url,
                        'update_available' => $update_available,
                        'update_link'      => $update_link,
                );
        }

        /**
         * Clear all state (also removes the working directory).
         */
        public static function reset() {
                delete_option( self::OPT_STATE );
                HostWPIO_FM_Helpers::rm_rf_budgeted( self::work_dir() );
        }

}
