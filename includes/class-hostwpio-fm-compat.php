<?php
/**
 * Compatibility checks for handshake (both sides).
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Compat {

        /**
         * Environment descriptor for this site.
         *
         * @return array
         */
        public static function env() {
                global $wpdb;
                return array(
                        'plugin'    => HOSTWPIO_FM_VERSION,
                        'protocol'  => 1,
                        'wp'        => get_bloginfo( 'version' ),
                        'php'       => PHP_VERSION,
                        'mysql'     => $wpdb->db_version(),
                        'multisite' => is_multisite(),
                        'prefix'    => $wpdb->prefix,
                        'siteurl'   => untrailingslashit( site_url() ),
                        'home'      => untrailingslashit( home_url() ),
                        'ziparchive' => class_exists( 'ZipArchive' ),
                        'curl'      => function_exists( 'curl_init' ), // Capability info — WP HTTP API uses cURL under the hood.
                        'abspath'   => HostWPIO_FM_Helpers::site_root(),
                        'content'   => HostWPIO_FM_Helpers::content_dir(),
                );
        }

        /**
         * Evaluate destination-side compatibility against a source manifest+env.
         *
         * @param array $source_env Source 'source' block from manifest.
         * @param array $totals     Manifest totals.
         * @param array $archives   Manifest 'archives' block (optional; used
         *                          to detect whether root-level files are
         *                          part of this migration).
         * @return array { blockers: string[], warnings: string[] }
         */
        public static function check_destination( $source_env, $totals, $archives = array() ) {
                global $wpdb;
                $blockers = array();
                $warnings = array();

                // Root-level files/folders are replaced, not merged. wp-config.php
                // and WordPress core files are never touched.
                foreach ( (array) $archives as $archive ) {
                        if ( isset( $archive['component'] ) && 'root' === $archive['component'] ) {
                                $warnings[] = __( 'This migration includes files at the source’s site root (e.g. robots.txt, or other custom root files). Any existing files on this server with the same names will be replaced — the previous ones are backed up and restored automatically if you roll back. wp-config.php, WordPress core files, .git, and vendor/node_modules folders are never touched. Note: .htaccess is excluded by default to prevent lockouts — include it only if you need its rules copied.', 'fast-migrate-server-to-server' );
                                break;
                        }
                }

                if ( ! empty( $source_env['multisite'] ) || is_multisite() ) {
                        $blockers[] = __( 'Multisite is not supported in this version of FastMigrate.', 'fast-migrate-server-to-server' );
                }

                // Non-MySQL destinations (SQLite drop-in installs, Playground)
                // cannot run our import/RENAME pipeline — refuse politely.
                if ( ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE )
                        || ( isset( $wpdb->is_mysql ) && false === $wpdb->is_mysql ) ) {
                        $blockers[] = __( 'This site does not run on MySQL/MariaDB (SQLite or another engine detected). FastMigrate requires a MySQL-compatible database on the destination.', 'fast-migrate-server-to-server' );
                }

                // Subdirectory↔root path change: supported (URLs are rewritten), but
                // flag it so the user double-checks permalinks after migrating.
                $src_path = isset( $source_env['home'] ) ? (string) wp_parse_url( $source_env['home'], PHP_URL_PATH ) : '';
                $dst_path = (string) wp_parse_url( home_url(), PHP_URL_PATH );
                if ( untrailingslashit( $src_path ) !== untrailingslashit( $dst_path ) ) {
                        $warnings[] = sprintf(
                                /* translators: 1: source path 2: destination path */
                                __( 'The site path changes in this migration (“%1$s” → “%2$s”). URLs are rewritten automatically; verify permalinks and re-save Settings → Permalinks afterwards.', 'fast-migrate-server-to-server' ),
                                '' === $src_path ? '/' : $src_path,
                                '' === $dst_path ? '/' : $dst_path
                        );
                }

                // Same-server migration (dev→staging on one box): supported, but the
                // two sites share workers/disk/DB so expect reduced transfer speed.
                if ( isset( $source_env['abspath'] ) && untrailingslashit( $source_env['abspath'] ) === untrailingslashit( HostWPIO_FM_Helpers::site_root() ) ) {
                        $blockers[] = __( 'Source and destination resolve to the SAME WordPress directory — migrating a site onto itself would destroy it.', 'fast-migrate-server-to-server' );
                } elseif ( ! empty( $_SERVER['SERVER_ADDR'] ) ) {
                        $src_host = (string) wp_parse_url( isset( $source_env['home'] ) ? $source_env['home'] : '', PHP_URL_HOST );
                        $src_ip   = $src_host ? gethostbyname( $src_host ) : '';
                        $self_ip  = sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) );
                        if ( $src_ip && $self_ip && $src_ip === $self_ip ) {
                                $warnings[] = __( 'Source and destination appear to be on the same server. This works fine, but they share resources — expect a slower transfer and avoid running it at peak traffic.', 'fast-migrate-server-to-server' );
                        }
                }

                // Inode headroom: staging temporarily doubles the file count.
                $caps = get_option( 'hostwpio_fm_dest_caps', array() );
                if ( ! empty( $caps['inodes_free'] ) && ! empty( $totals['files'] ) ) {
                        $needed_inodes = (int) ( $totals['files'] * 2.3 );
                        if ( $caps['inodes_free'] < $needed_inodes ) {
                                $warnings[] = sprintf(
                                        /* translators: 1: needed 2: free */
                                        __( 'This server may run out of file slots (inodes): the migration needs roughly %1$s free entries but only %2$s are available. If extraction fails near the end, remove unused files/backups and re-run.', 'fast-migrate-server-to-server' ),
                                        number_format_i18n( $needed_inodes ),
                                        number_format_i18n( $caps['inodes_free'] )
                                );
                        }
                }

                if ( isset( $source_env['protocol'] ) && 1 !== (int) $source_env['protocol'] ) {
                        $blockers[] = __( 'Source and destination run incompatible FastMigrate versions. Update both sites.', 'fast-migrate-server-to-server' );
                }

                if ( ! class_exists( 'ZipArchive' ) && ! class_exists( 'PclZip' ) ) {
                        $blockers[] = __( 'This server has neither ZipArchive nor PclZip; archives cannot be extracted.', 'fast-migrate-server-to-server' );
                } elseif ( ! class_exists( 'ZipArchive' ) ) {
                        // PclZip-only: no Zip64 support — single files over 4 GB inside
                        // a zip can silently corrupt rather than failing cleanly.
                        //
                        // Checks each ARCHIVE PART's own size (not the whole site's
                        // total) — a part only rotates before adding a file that would
                        // exceed the cap, so an oversized file always gets its own part.
                        $caps_d       = get_option( 'hostwpio_fm_dest_caps', array() );
                        $has_unzip_bin = ! empty( $caps_d['bin']['unzip'] );
                        if ( ! $has_unzip_bin ) {
                                foreach ( (array) $archives as $archive ) {
                                        if ( isset( $archive['bytes'] ) && $archive['bytes'] > 4 * 1024 * 1024 * 1024 ) {
                                                $warnings[] = sprintf(
                                                        /* translators: %s: archive part filename */
                                                        __( 'This server only has the legacy PclZip extractor (no ZipArchive, no unzip binary), and one of the migration’s archive parts (%s) is larger than 4 GB — PclZip cannot reliably extract it and may silently produce a corrupted file. Ask your host to enable the PHP zip extension (ZipArchive) or the unzip command, then re-run the migration.', 'fast-migrate-server-to-server' ),
                                                        $archive['name']
                                                );
                                                break;
                                        }
                                }
                        }
                }

                // Disk space: need archives + extraction headroom.
                $needed = isset( $totals['bytes'] ) ? (float) $totals['bytes'] : 0;
                $free   = HostWPIO_FM_Helpers::free_space( HostWPIO_FM_Helpers::content_dir() );
                if ( null !== $free && $needed > 0 ) {
                        if ( $free < $needed * 1.3 ) {
                                $blockers[] = sprintf(
                                        /* translators: 1: needed space 2: free space */
                                        __( 'Not enough disk space: migration needs roughly %1$s but only %2$s is free.', 'fast-migrate-server-to-server' ),
                                        HostWPIO_FM_Helpers::human_bytes( $needed * 2.0 ),
                                        HostWPIO_FM_Helpers::human_bytes( $free )
                                );
                        } elseif ( $free < $needed * 2.0 ) {
                                $warnings[] = sprintf(
                                        /* translators: 1: recommended space 2: free space */
                                        __( 'Disk space is tight (recommended %1$s free, found %2$s). The migration may fail during extraction.', 'fast-migrate-server-to-server' ),
                                        HostWPIO_FM_Helpers::human_bytes( $needed * 2.0 ),
                                        HostWPIO_FM_Helpers::human_bytes( $free )
                                );
                        }
                }

                // PHP drift — both directions matter. Older dest: migrated code may
                // require newer PHP. NEWER dest: outdated plugins that ran fine on
                // the source can fatal on modern PHP.
                if ( isset( $source_env['php'] ) ) {
                        $src_minor = implode( '.', array_slice( explode( '.', $source_env['php'] ), 0, 2 ) );
                        $dst_minor = implode( '.', array_slice( explode( '.', PHP_VERSION ), 0, 2 ) );
                        if ( version_compare( $dst_minor, $src_minor, '<' ) ) {
                                $warnings[] = sprintf(
                                        /* translators: 1: source PHP 2: destination PHP */
                                        __( 'This server runs PHP %2$s but the source runs PHP %1$s — migrated plugins/themes may require the newer PHP.', 'fast-migrate-server-to-server' ),
                                        $src_minor,
                                        $dst_minor
                                );
                        } elseif ( version_compare( $dst_minor, $src_minor, '>' ) ) {
                                $warnings[] = sprintf(
                                        /* translators: 1: source PHP 2: destination PHP */
                                        __( 'This server runs PHP %2$s, newer than the source\'s PHP %1$s. Outdated plugins that worked on the source may throw errors here — update all plugins on the source before migrating, or match PHP versions.', 'fast-migrate-server-to-server' ),
                                        $src_minor,
                                        $dst_minor
                                );
                        }
                }

                // WP core drift: the imported DB schema follows the source's WP version.
                if ( isset( $source_env['wp'] ) ) {
                        global $wp_version;
                        if ( version_compare( $wp_version, $source_env['wp'], '<' ) ) {
                                $warnings[] = sprintf(
                                        /* translators: 1: source WP 2: destination WP */
                                        __( 'The source runs WordPress %1$s but this site runs %2$s. Update this site\'s WordPress core first — importing a newer database into older core can misbehave.', 'fast-migrate-server-to-server' ),
                                        $source_env['wp'],
                                        $wp_version
                                );
                        }
                }

                if ( ! function_exists( 'curl_init' ) ) {
                        $warnings[] = __( 'cURL is unavailable; downloads will use a slower fallback transport.', 'fast-migrate-server-to-server' );
                }

		return array(
			'blockers' => $blockers,
			'warnings' => $warnings,
		);
	}

	/**
	 * Check for known problematic plugins that may interfere with migration.
	 *
	 * @return array List of warning messages for active conflicting plugins.
	 */
	public static function check_plugin_conflicts() {
		if ( ! function_exists( 'get_option' ) ) {
			return array();
		}

		$known_problematic = array(
			'wordfence/wordfence.php'              => __( 'Wordfence Security — may block migration requests. Temporarily disable during migration.', 'fast-migrate-server-to-server' ),
			'ithemes-security-pro/ithemes-security-pro.php' => __( 'iThemes Security — may interfere with migration. Temporarily disable.', 'fast-migrate-server-to-server' ),
			'sucuri-scanner/sucuri.php'             => __( 'Sucuri Security — may block requests. Temporarily disable.', 'fast-migrate-server-to-server' ),
			'wp-rocket/wp-rocket.php'               => __( 'WP Rocket — caching may interfere. Clear and disable cache during migration.', 'fast-migrate-server-to-server' ),
			'w3-total-cache/w3-total-cache.php'     => __( 'W3 Total Cache — clear cache before migration.', 'fast-migrate-server-to-server' ),
			'litespeed-cache/litespeed-cache.php'   => __( 'LiteSpeed Cache — clear cache before migration.', 'fast-migrate-server-to-server' ),
			'autoptimize/autoptimize.php'           => __( 'Autoptimize — may cause issues. Temporarily disable.', 'fast-migrate-server-to-server' ),
			'wp-fastest-cache/wpFastestCache.php'   => __( 'WP Fastest Cache — clear cache before migration.', 'fast-migrate-server-to-server' ),
			'wp-super-cache/wp-cache.php'           => __( 'WP Super Cache — clear cache before migration.', 'fast-migrate-server-to-server' ),
			'comet-cache/comet-cache.php'           => __( 'Comet Cache — clear cache before migration.', 'fast-migrate-server-to-server' ),
			'all-in-one-wp-security/wp-security.php' => __( 'All In One WP Security — may block requests. Temporarily disable.', 'fast-migrate-server-to-server' ),
			'better-wp-security/better-wp-security.php' => __( 'Better WP Security — may block requests. Temporarily disable.', 'fast-migrate-server-to-server' ),
		);

		$active_plugins = get_option( 'active_plugins', array() );
		$conflicts      = array();

		foreach ( (array) $active_plugins as $plugin ) {
			if ( isset( $known_problematic[ $plugin ] ) ) {
				$conflicts[] = $known_problematic[ $plugin ];
			}
		}

		return $conflicts;
	}
}
