<?php
/**
 * Budgeted unzipper: extracts downloaded archive parts into staging dirs.
 * Zip-slip guarded; resumable by entry index.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Unzipper {

        const ENTRIES_PER_LOOP = 500;

        /**
         * Native unzip: spawn once per archive, poll across ticks via the
         * cursor's unzip_pid. Returns the standard slice result, or null when
         * the binary can't be used (caller falls back to ZipArchive).
         *
         * Zip-slip safety: unzip itself refuses absolute paths and strips ../
         * by default (does not write outside the target dir without -:), and we
         * extract into the isolated staging dir.
         *
         * @param string $unzip_bin Binary path.
         * @param string $zip_path  Archive.
         * @param string $staging   Staging dir.
         * @param array  $cursor    Cursor (by ref).
         * @param string $job_dir   Job dir (for logging only).
         * @return array|null
         */
        private static function native_unzip_slice( $unzip_bin, $zip_path, $staging, &$cursor, $job_dir = '' ) {
                $err_path = $zip_path . '.unzip.err';

                // Already running?
                if ( ! empty( $cursor['unzip_pid'] ) ) {
                        $alive = trim( (string) HostWPIO_FM_Prober::run( 'kill -0 ' . escapeshellarg( (string) $cursor['unzip_pid'] ) . ' 2>/dev/null && echo yes', 3 ) );
                        if ( 'yes' === $alive ) {
                                return array(
                                        'archive_done' => false,
                                        'error'        => null,
                                );
                        }
                        // Finished: check outcome.
                        $err_txt = is_readable( $err_path ) ? trim( (string) file_get_contents( $err_path ) ) : ''; // phpcs:ignore
                        @unlink( $err_path ); // phpcs:ignore
                        $pid_done            = $cursor['unzip_pid'];
                        $cursor['unzip_pid'] = null;
                        if ( $err_txt && preg_match( '/cannot|error|incomplete|bad zipfile/i', $err_txt ) ) {
                                return array(
                                        'archive_done' => false,
                                        'error'        => 'unzip failed on ' . basename( $zip_path ) . ': ' . substr( $err_txt, 0, 200 ),
                                );
                        }
                        // Count entries for the progress counter (cheap: zipinfo via unzip -Z).
                        $count = (int) trim( (string) HostWPIO_FM_Prober::run( escapeshellarg( $unzip_bin ) . ' -Z -h ' . escapeshellarg( $zip_path ) . " 2>/dev/null | sed -n 's/.* \\([0-9]*\\) entries.*/\\1/p'", 5 ) );
                        $cursor['extracted'] += max( 1, $count );
                        return array(
                                'archive_done' => true,
                                'error'        => null,
                        );
                }

                // Spawn. -o overwrite, -q quiet; UTF-8 locale so emoji/CJK/RTL
                // filenames extract with their exact original bytes.
                $cmd = 'LC_ALL=C.UTF-8 ' . escapeshellarg( $unzip_bin ) . ' -oq ' . escapeshellarg( $zip_path )
                        . ' -d ' . escapeshellarg( $staging )
                        . ' >/dev/null 2>' . escapeshellarg( $err_path ) . ' & echo $!';
                $pid = trim( (string) HostWPIO_FM_Prober::run( $cmd, 5 ) );
                if ( ! $pid || ! ctype_digit( $pid ) ) {
                        // Spawn failed (proc_open disabled by the host mid-job, unzip
                        // binary missing/unreadable, etc.) — log it once so a slow
                        // extraction phase is diagnosable from the activity log alone
                        // instead of requiring code inspection to notice the silent
                        // fallback to the much slower PHP-only ZipArchive/PclZip path.
                        HostWPIO_FM_Logger::log( $job_dir, 'warn', 'Native unzip unavailable for ' . basename( $zip_path ) . ' — falling back to PHP ZipArchive (slower).' );
                        return null; // Spawn failed → ZipArchive fallback.
                }
                $cursor['unzip_pid'] = (int) $pid;
                return array(
                        'archive_done' => false,
                        'error'        => null,
                );
        }

        /**
         * Extract a slice within the budget.
         *
         * Cursor: { archive_index: int, entry_index: int, extracted: int }
         *
         * @param string $job_dir  Job dir.
         * @param array  $manifest Manifest.
         * @param array  $cursor   Cursor.
         * @return array { cursor, complete: bool, error: string|null, label: string }
         */
        /**
         * HOT-EXTRACT: during the pull phase, extract any archives that have
         * already arrived (verified + renamed final) without requiring the rest.
         * Works through the SAME cursor/markers as extract_tick, so when the
         * dedicated extract phase runs later it skips everything done here.
         *
         * Unlike extract_tick, a not-yet-downloaded archive is not an error —
         * it simply stops and waits for the next opportunity.
         *
         * @param string $job_dir  Job dir.
         * @param array  $manifest Manifest from source (complete when ready).
         * @param array  $cursor   Shared extract cursor.
         * @return array { cursor, extracted_now: int }
         */
        public static function hot_extract_tick( $job_dir, $manifest, $cursor ) {
                $file_archives = array();
                foreach ( $manifest['archives'] as $archive ) {
                        if ( 'db' !== $archive['component'] ) {
                                $file_archives[] = $archive;
                        }
                }

                if ( empty( $cursor ) ) {
                        $cursor = array(
                                'archive_index' => 0,
                                'entry_index'   => 0,
                                'extracted'     => 0,
                        );
                }

                $staging      = trailingslashit( $job_dir ) . 'staging';
                $staging_root = trailingslashit( $job_dir ) . 'staging-root';
                wp_mkdir_p( $staging );
                $before = $cursor['extracted'];

                while ( $cursor['archive_index'] < count( $file_archives ) && HostWPIO_FM_Helpers::have_time( 3.0 ) ) {
                        $archive = $file_archives[ $cursor['archive_index'] ];
                        $path    = HostWPIO_FM_Puller::local_path( $job_dir, $archive['name'] );
                        $marker  = $path . '.extracted';

                        if ( ! file_exists( $path ) ) {
                                if ( file_exists( $marker ) ) {
                                        $cursor['archive_index']++;
                                        $cursor['entry_index'] = 0;
                                        continue;
                                }
                                break; // Not downloaded yet — that's fine, try again later.
                        }

                        // "root" archives (site-root files: .htaccess, robots.txt…)
                        // extract to a SEPARATE staging dir — they must land in
                        // ABSPATH, not be merged into the wp-content mirror.
                        $target = ( 'root' === $archive['component'] ) ? $staging_root : $staging;
                        if ( 'root' === $archive['component'] ) {
                                wp_mkdir_p( $staging_root );
                        }

                        $result = self::extract_archive_slice( $path, $target, $cursor, $job_dir );
                        if ( null !== $result['error'] ) {
                                // Hot path is best-effort: log-worthy but never job-fatal;
                                // the dedicated extract phase will retry and surface errors.
                                break;
                        }

                        if ( $result['archive_done'] ) {
                                // Zip-slip / symlink hardening: strip any symlink this archive's
                                // entries just created, BEFORE any later phase (asset rewrite,
                                // swap) ever reads from the staging tree.
                                HostWPIO_FM_Helpers::strip_symlinks( $target );
                                $cursor['archive_index']++;
                                $cursor['entry_index'] = 0;
                                @file_put_contents( $marker, (string) time() ); // phpcs:ignore
                                wp_delete_file( $path );
                        } else {
                                break; // Budget exhausted mid-archive.
                        }
                }

                return array(
                        'cursor'        => $cursor,
                        'extracted_now' => $cursor['extracted'] - $before,
                );
        }

        public static function extract_tick( $job_dir, $manifest, $cursor ) {
                $file_archives = array();
                foreach ( $manifest['archives'] as $archive ) {
                        if ( 'db' !== $archive['component'] ) {
                                $file_archives[] = $archive;
                        }
                }

                if ( empty( $cursor ) ) {
                        $cursor = array(
                                'archive_index' => 0,
                                'entry_index'   => 0,
                                'extracted'     => 0,
                        );
                }

                $staging      = trailingslashit( $job_dir ) . 'staging';
                $staging_root = trailingslashit( $job_dir ) . 'staging-root';
                wp_mkdir_p( $staging );
                $label = '';

                while ( $cursor['archive_index'] < count( $file_archives ) && HostWPIO_FM_Helpers::have_time( 3.0 ) ) {
                        $archive = $file_archives[ $cursor['archive_index'] ];
                        $path    = HostWPIO_FM_Puller::local_path( $job_dir, $archive['name'] );
                        $label   = sprintf(
                                /* translators: 1: archive 2: pos 3: total */
                                __( 'Extracting %1$s (%2$d of %3$d)', 'fast-migrate-server-to-server' ),
                                $archive['name'],
                                $cursor['archive_index'] + 1,
                                count( $file_archives )
                        );

                        // Idempotency marker: written AFTER an archive fully extracts and
                        // BEFORE its zip is deleted. If a stale cursor ever re-visits this
                        // index (crash recovery, tick race), the marker proves the work is
                        // done and the missing zip is fine — skip instead of failing.
                        $marker = $path . '.extracted';

                        if ( ! file_exists( $path ) ) {
                                if ( file_exists( $marker ) ) {
                                        $cursor['archive_index']++;
                                        $cursor['entry_index'] = 0;
                                        continue; // Already extracted in a previous pass.
                                }
                                return array(
                                        'cursor'   => $cursor,
                                        'complete' => false,
                                        'error'    => 'Archive missing: ' . $archive['name'],
                                        'label'    => $label,
                                );
                        }

                        // "root" archives (site-root files: .htaccess, robots.txt…)
                        // extract to a SEPARATE staging dir — they must land in
                        // ABSPATH, not be merged into the wp-content mirror.
                        $target = ( 'root' === $archive['component'] ) ? $staging_root : $staging;
                        if ( 'root' === $archive['component'] ) {
                                wp_mkdir_p( $staging_root );
                        }

                        $result = self::extract_archive_slice( $path, $target, $cursor, $job_dir );
                        if ( null !== $result['error'] ) {
                                return array(
                                        'cursor'   => $cursor,
                                        'complete' => false,
                                        'error'    => $result['error'],
                                        'label'    => $label,
                                );
                        }

                        if ( $result['archive_done'] ) {
                                // Zip-slip / symlink hardening: strip any symlink this archive's
                                // entries just created, BEFORE any later phase (asset rewrite,
                                // swap) ever reads from the staging tree.
                                HostWPIO_FM_Helpers::strip_symlinks( $target );
                                $cursor['archive_index']++;
                                $cursor['entry_index'] = 0;
                                // Marker FIRST, then delete the zip to free disk: the gap
                                // between the two operations is now crash/race-safe.
                                @file_put_contents( $marker, (string) time() ); // phpcs:ignore
                                wp_delete_file( $path );
                        } else {
                                break; // Budget exhausted mid-archive.
                        }
                }

                return array(
                        'cursor'   => $cursor,
                        'complete' => ( $cursor['archive_index'] >= count( $file_archives ) ),
                        'error'    => null,
                        'label'    => $label,
                );
        }

        /**
         * Extract entries from one archive under budget.
         *
         * @param string $zip_path Zip file.
         * @param string $staging  Staging root (content-relative paths inside).
         * @param array  $cursor   Cursor (by ref semantics via return).
         * @param string $job_dir  Job dir (for logging only).
         * @return array { archive_done: bool, error: string|null }
         */
        private static function extract_archive_slice( $zip_path, $staging, &$cursor, $job_dir = '' ) {
                // TURBO: native unzip binary — extracts the whole archive in one
                // background process while ticks poll. Skipped for archives we've
                // already started with ZipArchive (entry_index > 0): mixed-engine
                // resume would double-extract.
                $caps = get_option( 'hostwpio_fm_dest_caps', array() );
                if ( 0 === (int) $cursor['entry_index']
                        && empty( $cursor['native_unzip_failed'] )
                        && ! empty( $caps['proc_open'] ) && ! empty( $caps['bin']['unzip'] )
                        && apply_filters( 'hostwpio_fm_native_unzip', true ) ) {
                        $native = self::native_unzip_slice( $caps['bin']['unzip'], $zip_path, $staging, $cursor, $job_dir );
                        if ( null !== $native ) {
                                return $native;
                        }
                        $cursor['native_unzip_failed'] = true; // Fall through to ZipArchive.
                }

                if ( class_exists( 'ZipArchive' ) ) {
                        $zip = new ZipArchive();
                        if ( true !== $zip->open( $zip_path ) ) {
                                return array(
                                        'archive_done' => false,
                                        'error'        => 'Cannot open archive ' . basename( $zip_path ),
                                );
                        }

                        $count = $zip->numFiles;
                        while ( $cursor['entry_index'] < $count && HostWPIO_FM_Helpers::have_time( 2.0 ) ) {
                                $batch = array();
                                $limit = min( $cursor['entry_index'] + self::ENTRIES_PER_LOOP, $count );
                                for ( $i = $cursor['entry_index']; $i < $limit; $i++ ) {
                                        $name = $zip->getNameIndex( $i );
                                        if ( false === $name ) {
                                                continue;
                                        }
                                        // Zip-slip guard.
                                        if ( false !== strpos( $name, '..' ) || preg_match( '#^([a-zA-Z]:)?[/\\\\]#', $name ) ) {
                                                continue;
                                        }
                                        $batch[] = $name;
                                }
                                if ( $batch && ! $zip->extractTo( $staging, $batch ) ) {
                                        $zip->close();
                                        return array(
                                                'archive_done' => false,
                                                'error'        => 'Extraction failed in ' . basename( $zip_path ) . ' around entry ' . $cursor['entry_index'],
                                        );
                                }
                                $cursor['extracted']  += count( $batch );
                                $cursor['entry_index'] = $limit;
                        }

                        $done = ( $cursor['entry_index'] >= $count );
                        $zip->close();
                        return array(
                                'archive_done' => $done,
                                'error'        => null,
                        );
                }

                // PclZip fallback (slow; whole archive per tick — acceptable as last resort).
                if ( ! class_exists( 'PclZip' ) ) {
                        require_once HostWPIO_FM_Helpers::site_root() . 'wp-admin/includes/class-pclzip.php';
                }
                $pcl    = new PclZip( $zip_path );
                // Zip-slip guard: PclZip's PCLZIP_OPT_PATH extraction does NOT
                // validate entry names against directory traversal on its own, so
                // this callback rejects (via PCLZIP_CB_PRE_EXTRACT returning 0)
                // any entry whose name contains '..' or an absolute/drive-rooted
                // path BEFORE PclZip ever writes it to disk — identical rule to
                // the ZipArchive zip-slip guard above.
                $pcl_guard = function ( $event, $header ) {
                        if ( false !== strpos( $header['filename'], '..' ) || preg_match( '#^([a-zA-Z]:)?[/\\\\]#', $header['filename'] ) ) {
                                return 0; // Skip this entry — never extracted.
                        }
                        return 1;
                };
                $result = $pcl->extract( PCLZIP_OPT_PATH, $staging, PCLZIP_CB_PRE_EXTRACT, $pcl_guard );
                if ( 0 === $result ) {
                        return array(
                                'archive_done' => false,
                                'error'        => 'PclZip: ' . $pcl->errorInfo( true ),
                        );
                }
                return array(
                        'archive_done' => true,
                        'error'        => null,
                );
        }
}
