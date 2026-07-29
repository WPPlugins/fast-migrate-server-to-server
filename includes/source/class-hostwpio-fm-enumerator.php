<?php
/**
 * Filesystem enumerator: walks components, writes file lists, resumable.
 *
 * File list format (one per component): files-{component}.list
 * Each line: <size>\t<relative/path>
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Enumerator {

        /**
         * Component roots: name => array( base_dir, rel_prefix ).
         *
         * Paths inside archives are relative to wp-content.
         *
         * @return array
         */
        public static function components() {
                $content = untrailingslashit( HostWPIO_FM_Helpers::content_dir() );
                return array(
                        'plugins' => $content . '/plugins',
                        'themes'  => $content . '/themes',
                        'uploads' => $content . '/uploads',
                        'others'  => $content, // special-cased: top-level minus the above.
                        'root'    => untrailingslashit( HostWPIO_FM_Helpers::site_root() ), // special-cased: whitelist only, see enumerate_root_tick().
                );
        }

        /**
         * Enumerate the "root" component: files/folders at ABSPATH, outside wp-content.
         *
         * Migrates everything at the site root by default except wp-content (covered by other components),
         * the permanent safety blocklist (wp-config.php, core, .git, vendor — not overridable),
         * default-excluded noise (filterable), and user exclusions.
         *
         * Resumable, symlink-safe stack-walk — same strategy as enumerate_tick().
         *
         * @param string $job_dir    Job dir.
         * @param array  $cursor     { stack: string[], count: int, bytes: int, seen: array } or empty.
         * @param array  $exclusions User exclusion patterns (root-relative, same syntax as wp-content exclusions).
         * @return array { cursor, complete: bool, count, bytes, warnings: string[] }
         */
        public static function enumerate_root_tick( $job_dir, $cursor = array(), $exclusions = array() ) {
                $abspath = untrailingslashit( HostWPIO_FM_Helpers::site_root() );
                $content = untrailingslashit( HostWPIO_FM_Helpers::content_dir() );
                // e.g. "wp-content". Empty when WP_CONTENT_DIR isn't nested under ABSPATH (non-standard setups); the exclusion check then becomes a no-op.
                $content_rel = ( 0 === strpos( $content, $abspath . '/' ) )
                        ? substr( $content, strlen( $abspath ) + 1 )
                        : '';
                $noise    = HostWPIO_FM_Helpers::excluded_root_noise();
                $list     = trailingslashit( $job_dir ) . 'files-root.list';
                $warnings = array();

                if ( empty( $cursor ) ) {
                        $cursor = array(
                                'stack' => array( $abspath ),
                                'count' => 0,
                                'bytes' => 0,
                                'seen'  => array(),
                        );
                        HostWPIO_FM_Helpers::atomic_write( $list, '' );
                }

                $fh = fopen( $list, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
                if ( ! $fh ) {
                        return array(
                                'cursor'   => $cursor,
                                'complete' => false,
                                'count'    => $cursor['count'],
                                'bytes'    => $cursor['bytes'],
                                'warnings' => array( 'Cannot write root file list.' ),
                        );
                }

                while ( ! empty( $cursor['stack'] ) && HostWPIO_FM_Helpers::have_time( 1.5 ) ) {
                        $dir = array_pop( $cursor['stack'] );

                        $dh = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        if ( ! $dh ) {
                                $warnings[] = 'Unreadable dir skipped: ' . $dir;
                                continue;
                        }

                        // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
                        while ( false !== ( $entry = readdir( $dh ) ) ) {
                                if ( '.' === $entry || '..' === $entry ) {
                                        continue;
                                }
                                $path = $dir . '/' . $entry;
                                $rel  = ltrim( substr( $path, strlen( $abspath ) ), '/' );
                                $rel  = str_replace( '\\', '/', $rel );

                                // wp-content is walked separately by its own components —
                                // never descend into it here (would double-transfer it).
                                if ( '' !== $content_rel && ( $rel === $content_rel || 0 === strpos( $rel, $content_rel . '/' ) ) ) {
                                        continue;
                                }
                                // Non-negotiable safety blocklist: wp-config.php, core
                                // files/folders, .git, vendor, node_modules, etc. Checked
                                // BEFORE user exclusions/noise so it can never be bypassed.
                                if ( HostWPIO_FM_Helpers::is_root_file_blocked( $rel ) ) {
                                        continue;
                                }
                                // This plugin's own working dirs (defense in depth; they normally live in wp-content which is already skipped).
                                if ( in_array( $rel, array( 'hostwpio-fm-backups', 'hostwpio-fm-incoming' ), true ) ) {
                                        continue;
                                }
                                // Default-excluded noise (filterable) + user exclusions
                                // (same box used for wp-content paths) — both optional,
                                // both bypassable, unlike the blocklist above.
                                if ( HostWPIO_FM_Helpers::is_excluded( $rel, $noise ) ) {
                                        continue;
                                }
                                if ( $exclusions && HostWPIO_FM_Helpers::is_excluded( $rel, $exclusions ) ) {
                                        continue;
                                }

                                if ( is_link( $path ) ) {
                                        $real = realpath( $path );
                                        if ( false === $real ) {
                                                $warnings[] = 'Broken symlink skipped: ' . $rel;
                                                continue;
                                        }
                                        if ( is_dir( $real ) ) {
                                                $stat = @stat( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                                                $id   = $stat ? $stat['dev'] . ':' . $stat['ino'] : $real;
                                                if ( isset( $cursor['seen'][ $id ] ) ) {
                                                        $warnings[] = 'Symlink cycle skipped: ' . $rel;
                                                        continue;
                                                }
                                                $cursor['seen'][ $id ] = 1;
                                                $cursor['stack'][]     = $path;
                                                continue;
                                        }
                                }

                                if ( is_dir( $path ) ) {
                                        $cursor['stack'][] = $path;
                                } elseif ( is_file( $path ) ) {
                                        $size = @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                                        if ( false === $size ) {
                                                $warnings[] = 'Unreadable file skipped: ' . $rel;
                                                continue;
                                        }
                                        fwrite( $fh, $size . "\t" . $rel . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
                                        $cursor['count']++;
                                        $cursor['bytes'] += $size;
                                }
                        }
                        closedir( $dh );
                }

                fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions

                return array(
                        'cursor'   => $cursor,
                        'complete' => empty( $cursor['stack'] ),
                        'count'    => $cursor['count'],
                        'bytes'    => $cursor['bytes'],
                        'warnings' => $warnings,
                );
        }

        /**
         * Enumerate a slice of a component within the time budget.
         *
         * Strategy: stack-based iterative walk; the stack (array of dirs pending)
         * is JSON-persisted in the cursor, so it can resume across requests.
         *
         * @param string $job_dir   Job directory.
         * @param string $component Component name.
         * @param array  $cursor    { stack: string[], count: int, bytes: int } or empty.
         * @param array  $exclusions User exclusion patterns (relative to wp-content).
         * @return array { cursor, complete: bool, count, bytes, warnings: string[] }
         */
        public static function enumerate_tick( $job_dir, $component, $cursor, $exclusions ) {
                $roots    = self::components();
                $base     = untrailingslashit( HostWPIO_FM_Helpers::content_dir() );
                $root     = $roots[ $component ];
                $list     = trailingslashit( $job_dir ) . 'files-' . $component . '.list';
                $warnings = array();

                // A whole-wp-content exclusion is entered at the ROOT level, but these walks are rooted INSIDE wp-content
                // (paths are relative, e.g. "uploads/x"). Check for it explicitly here so unchecking wp-content skips these components too.
                if ( $exclusions && HostWPIO_FM_Helpers::is_excluded( 'wp-content', $exclusions ) ) {
                        HostWPIO_FM_Helpers::atomic_write( $list, '' );
                        return array(
                                'cursor'   => array(),
                                'complete' => true,
                                'count'    => 0,
                                'bytes'    => 0,
                                'warnings' => array(),
                        );
                }

                if ( empty( $cursor ) ) {
                        $cursor = array(
                                'stack' => array( $root ),
                                'count' => 0,
                                'bytes' => 0,
                                'seen'  => array(), // dev:inode pairs of followed symlink dirs.
                        );
                        // Fresh list file.
                        HostWPIO_FM_Helpers::atomic_write( $list, '' );
                }

                if ( ! is_dir( $root ) ) {
                        return array(
                                'cursor'   => $cursor,
                                'complete' => true,
                                'count'    => $cursor['count'],
                                'bytes'    => $cursor['bytes'],
                                'warnings' => array( sprintf( '%s: directory missing, skipped.', $component ) ),
                        );
                }

                $always_excluded = HostWPIO_FM_Helpers::excluded_content_dirs();
                // Deep (any-nesting-depth) match is restricted to this plugin's
                // OWN uniquely-named working dirs only — see
                // HostWPIO_FM_Helpers::own_working_dirs()'s docblock for why
                // applying it to the full $always_excluded list (as a previous
                // version of this method did) silently dropped files from
                // completely unrelated plugins/themes that happen to use a
                // generic folder name like "cache" or "upgrade" internally
                // (e.g. Astra's addon plugin ships "classes/cache/" as part of
                // its own code).
                $deep_excluded   = HostWPIO_FM_Helpers::own_working_dirs();
                $sibling_roots   = array( 'plugins', 'themes', 'uploads' );

                $fh = fopen( $list, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
                if ( ! $fh ) {
                        return array(
                                'cursor'   => $cursor,
                                'complete' => false,
                                'count'    => $cursor['count'],
                                'bytes'    => $cursor['bytes'],
                                'warnings' => array( 'Cannot write file list.' ),
                        );
                }

                while ( ! empty( $cursor['stack'] ) && HostWPIO_FM_Helpers::have_time( 1.5 ) ) {
                        $dir = array_pop( $cursor['stack'] );

                        $dh = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        if ( ! $dh ) {
                                $warnings[] = 'Unreadable dir skipped: ' . $dir;
                                continue;
                        }

                        // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
                        while ( false !== ( $entry = readdir( $dh ) ) ) {
                                if ( '.' === $entry || '..' === $entry ) {
                                        continue;
                                }
                                $path = $dir . '/' . $entry;
                                $rel  = ltrim( substr( $path, strlen( $base ) ), '/' );
                                $rel  = str_replace( '\\', '/', $rel );

                                // Universal exclusions — TOP-LEVEL segment only (e.g.
                                // wp-content/cache/, wp-content/upgrade/). This must
                                // NOT check every nested segment: generic names like
                                // "cache" or "upgrade" are common, legitimate
                                // subfolder names inside completely unrelated
                                // plugins/themes (see own_working_dirs()'s docblock).
                                $top = strtok( $rel, '/' );
                                if ( in_array( $top, $always_excluded, true ) || in_array( $rel, $always_excluded, true ) ) {
                                        continue;
                                }
                                // Deep match: ONLY this plugin's own uniquely-named
                                // working dirs, safe to catch at any nesting depth
                                // (e.g. uploads/hostwpio-fm-integrity/).
                                $segments = explode( '/', $rel );
                                $skip     = false;
                                foreach ( $segments as $seg ) {
                                        if ( in_array( $seg, $deep_excluded, true ) ) {
                                                $skip = true;
                                                break;
                                        }
                                }
                                if ( $skip ) {
                                        continue;
                                }
                                // "others" must not descend into plugins/themes/uploads.
                                if ( 'others' === $component && in_array( $top, $sibling_roots, true ) ) {
                                        continue;
                                }
                                // Host-specific drop-ins never travel (object-cache.php etc. —
                                // they reference the source host's infrastructure and would
                                // white-screen the destination).
                                if ( 'others' === $component && false === strpos( $rel, '/' ) && in_array( $rel, HostWPIO_FM_Helpers::dropin_files(), true ) ) {
                                        continue;
                                }
                                // Never ship FastMigrate itself; the destination has it.
                                // (Exact dir match — must not swallow e.g. "fast-migrate-server-to-server-addon".)
                                if ( 'plugins' === $component && ( 'plugins/fast-migrate-server-to-server' === $rel || 0 === strpos( $rel, 'plugins/fast-migrate-server-to-server/' ) ) ) {
                                        continue;
                                }
                                // User exclusions.
                                if ( $exclusions && HostWPIO_FM_Helpers::is_excluded( $rel, $exclusions ) ) {
                                        continue;
                                }

                                if ( is_link( $path ) ) {
                                        $real = realpath( $path );
                                        if ( false === $real ) {
                                                $warnings[] = 'Broken symlink skipped: ' . $rel;
                                                continue;
                                        }
                                        if ( is_dir( $real ) ) {
                                                $stat = @stat( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                                                $id   = $stat ? $stat['dev'] . ':' . $stat['ino'] : $real;
                                                if ( isset( $cursor['seen'][ $id ] ) ) {
                                                        $warnings[] = 'Symlink cycle skipped: ' . $rel;
                                                        continue;
                                                }
                                                $cursor['seen'][ $id ] = 1;
                                                $cursor['stack'][]     = $path;
                                                continue;
                                        }
                                }

                                if ( is_dir( $path ) ) {
                                        $cursor['stack'][] = $path;
                                } elseif ( is_file( $path ) ) {
                                        $size = @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                                        if ( false === $size ) {
                                                $warnings[] = 'Unreadable file skipped: ' . $rel;
                                                continue;
                                        }
                                        fwrite( $fh, $size . "\t" . $rel . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
                                        $cursor['count']++;
                                        $cursor['bytes'] += $size;
                                }
                        }
                        closedir( $dh );
                }

                fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions

                return array(
                        'cursor'   => $cursor,
                        'complete' => empty( $cursor['stack'] ),
                        'count'    => $cursor['count'],
                        'bytes'    => $cursor['bytes'],
                        'warnings' => $warnings,
                );
        }

        /**
         * Read a slice of a component file list.
         *
         * @param string $job_dir   Job dir.
         * @param string $component Component.
         * @param int    $offset    Line offset.
         * @param int    $limit     Max lines.
         * @return array[] Each: { size: int, rel: string }
         */
        public static function read_list( $job_dir, $component, $offset, $limit ) {
                $list = trailingslashit( $job_dir ) . 'files-' . $component . '.list';
                $out  = array();
                if ( ! is_readable( $list ) ) {
                        return $out;
                }
                $fh = fopen( $list, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
                if ( ! $fh ) {
                        return $out;
                }
                $line_no = 0;
                // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
                while ( false !== ( $line = fgets( $fh ) ) ) {
                        if ( $line_no++ < $offset ) {
                                continue;
                        }
                        if ( count( $out ) >= $limit ) {
                                break;
                        }
                        $line = rtrim( $line, "\n" );
                        $tab  = strpos( $line, "\t" );
                        if ( false === $tab ) {
                                continue;
                        }
                        $out[] = array(
                                'size' => (int) substr( $line, 0, $tab ),
                                'rel'  => substr( $line, $tab + 1 ),
                        );
                }
                fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
                return $out;
        }
}
