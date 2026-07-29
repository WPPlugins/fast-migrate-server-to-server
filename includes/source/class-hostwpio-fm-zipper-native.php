<?php
/**
 * TURBO zipper: native `zip` binary, spawned per part.
 *
 * PHP bins files into ≤cap parts; the binary compresses in the background while ticks poll. Output parts are 100% standard zips.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Zipper_Native {

        /**
         * Available on this host?
         *
         * @param array $caps Capability map.
         * @return bool
         */
        public static function available( $caps ) {
                return ! empty( $caps['proc_open'] ) && ! empty( $caps['bin']['zip'] )
                        && apply_filters( 'hostwpio_fm_native_zip', true );
        }

        /**
         * Zip a slice of a component within the budget, using the binary.
         *
         * Cursor: { line, part, part_bytes, files_done, pid: int|null,
         *           list_path: string|null, part_files: int, store_all: bool, skipped_count: int }
         *
         * @param string $job_dir   Job dir.
         * @param string $component Component.
         * @param array  $cursor    Cursor.
         * @param int    $part_cap  Max source bytes per part.
         * @param array  $caps      Capability map.
         * @param bool   $store_all Adaptive compression: store everything (fast pipe).
         * @return array { cursor, complete, finalized_parts, warnings, error, skipped_count: int }
         */
        public static function zip_tick( $job_dir, $component, $cursor, $part_cap, $caps, $store_all = false ) {
                $warnings     = array();
                $finalized    = array();
                $skipped_count = isset( $cursor['skipped_count'] ) ? (int) $cursor['skipped_count'] : 0;

                if ( empty( $cursor ) ) {
                        $cursor = array(
                                'line'       => 0,
                                'part'       => 1,
                                'part_bytes' => 0,
                                'files_done' => 0,
                                'pid'        => null,
                                'list_path'  => null,
                                'part_files' => 0,
                                'store_all'  => (bool) $store_all,
                        );
                        wp_mkdir_p( trailingslashit( $job_dir ) . 'files' );
                }

                // A part is currently being zipped by the binary: poll it.
                if ( ! empty( $cursor['pid'] ) ) {
                        $alive = trim( (string) HostWPIO_FM_Prober::run( 'kill -0 ' . escapeshellarg( (string) $cursor['pid'] ) . ' 2>/dev/null && echo yes', 3 ) );
                        if ( 'yes' === $alive ) {
                                return array(
                                        'cursor'          => $cursor,
                                        'complete'        => false,
                                        'finalized_parts' => $finalized,
                                        'warnings'        => $warnings,
                                        'error'           => null,
                                );
                        }
                        // Finished: validate the produced part.
                        $part_path = trailingslashit( $job_dir ) . 'files/' . HostWPIO_FM_Zipper::part_name( $component, $cursor['part'] );
                        $err_path  = $part_path . '.err';
                        clearstatcache( true, $part_path );
                        $err_txt = is_readable( $err_path ) ? trim( (string) file_get_contents( $err_path ) ) : ''; // phpcs:ignore
                        @unlink( $err_path ); // phpcs:ignore
                        if ( ! file_exists( $part_path ) || filesize( $part_path ) < 22 ) {
                                // Binary failed → caller downgrades to PHP zipper for this job.
                                return array(
                                        'cursor'          => $cursor,
                                        'complete'        => false,
                                        'finalized_parts' => $finalized,
                                        'warnings'        => $warnings,
                                        'error'           => 'zip binary failed: ' . substr( $err_txt ? $err_txt : 'no output produced', 0, 200 ),
                                );
                        }
                        if ( $err_txt && preg_match( '/error|cannot|missing/i', $err_txt ) ) {
                                // Count how many files were skipped by the native zip binary.
                                // Common patterns: "warning: cannot open: No such file" or
                                // "zip warning: name not matched: <filename>"
                                preg_match_all( '/(?:warning|error).*?(?:cannot open|not found|not matched|missing|permission denied)/i', $err_txt, $zip_warns );
                                $part_skipped = count( $zip_warns[0] );
                                if ( $part_skipped > 0 ) {
                                        $skipped_count += $part_skipped;
                                        $warnings[] = 'CRITICAL: Native zip skipped ' . $part_skipped . ' file(s) in ' . basename( $part_path );
                                } else {
                                        $warnings[] = 'zip warnings on ' . basename( $part_path ) . ': ' . substr( $err_txt, 0, 200 );
                                }
                        }
                        @unlink( $cursor['list_path'] ); // phpcs:ignore
                        $finalized[]          = HostWPIO_FM_Zipper::part_name( $component, $cursor['part'] );
                        $cursor['files_done'] += $cursor['part_files'];
                        $cursor['pid']        = null;
                        $cursor['list_path']  = null;
                        $cursor['part']++;
                        $cursor['part_bytes'] = 0;
                        $cursor['part_files'] = 0;
                }

                // Bin the next part's file list (cheap PHP work).
                $entries_total = 0;
                $list          = array();
                $list_bytes    = 0;
                $batch         = 2000;
                while ( HostWPIO_FM_Helpers::have_time( 2.0 ) ) {
                        $entries = HostWPIO_FM_Enumerator::read_list( $job_dir, $component, $cursor['line'] + $entries_total, $batch );
                        if ( empty( $entries ) ) {
                                break;
                        }
                        $stop = false;
                        foreach ( $entries as $entry ) {
                                if ( $list && ( $list_bytes + $entry['size'] ) > $part_cap ) {
                                        $stop = true;
                                        break;
                                }
                                $list[]      = $entry['rel'];
                                $list_bytes += $entry['size'];
                                $entries_total++;
                        }
                        if ( $stop || count( $entries ) < $batch ) {
                                break;
                        }
                }

                // Persist skipped count in cursor so it accumulates across ticks.
                $cursor['skipped_count'] = $skipped_count;

                if ( empty( $list ) ) {
                        // No more files in this component.
                        return array(
                                'cursor'          => $cursor,
                                'complete'        => true,
                                'finalized_parts' => $finalized,
                                'warnings'        => $warnings,
                                'error'           => null,
                                'skipped_count'   => $skipped_count,
                        );
                }

                // Write the list file and spawn the binary for this part.
                $part_path = trailingslashit( $job_dir ) . 'files/' . HostWPIO_FM_Zipper::part_name( $component, $cursor['part'] );
                $list_path = $part_path . '.list';
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                if ( false === file_put_contents( $list_path, implode( "\n", $list ) . "\n" ) ) {
                        return array(
                                'cursor'          => $cursor,
                                'complete'        => false,
                                'finalized_parts' => $finalized,
                                'warnings'        => $warnings,
                                'error'           => 'Cannot write part list file.',
                        );
                }

                $zip_bin = $caps['bin']['zip'];
                $level   = $cursor['store_all'] ? '-0' : '-1'; // Adaptive: store-all on fast pipes, light deflate otherwise.
                // UTF-8 locale: emoji/CJK/RTL filenames must round-trip intact; zip 3.0 flags entries as UTF-8 when locale is UTF-8.
                // "root" entries are relative to ABSPATH (site root), NOT wp-content — see HostWPIO_FM_Enumerator::enumerate_root_tick().
                $cwd = ( 'root' === $component ) ? untrailingslashit( HostWPIO_FM_Helpers::site_root() ) : untrailingslashit( HostWPIO_FM_Helpers::content_dir() );
                $cmd = 'cd ' . escapeshellarg( $cwd ) . ' && LC_ALL=C.UTF-8 '
                        . escapeshellarg( $zip_bin ) . ' -q ' . $level . ' -X';
                if ( ! $cursor['store_all'] ) {
                        // Media formats: store without deflate even at -1.
                        $suffixes = array_keys( HostWPIO_FM_Zipper::store_only_extensions() );
                        $cmd     .= ' -n ' . escapeshellarg( '.' . implode( ':.', $suffixes ) );
                }
                $cmd .= ' ' . escapeshellarg( $part_path ) . ' -@ < ' . escapeshellarg( $list_path )
                        . ' >/dev/null 2>' . escapeshellarg( $part_path . '.err' ) . ' & echo $!';

                $pid = trim( (string) HostWPIO_FM_Prober::run( $cmd, 5 ) );
                if ( ! $pid || ! ctype_digit( $pid ) ) {
                        @unlink( $list_path ); // phpcs:ignore
                        return array(
                                'cursor'          => $cursor,
                                'complete'        => false,
                                'finalized_parts' => $finalized,
                                'warnings'        => $warnings,
                                'error'           => 'Could not spawn zip binary.',
                        );
                }

                $cursor['pid']        = (int) $pid;
                $cursor['list_path']  = $list_path;
                $cursor['line']      += $entries_total;
                $cursor['part_bytes'] = $list_bytes;
                $cursor['part_files'] = count( $list );

                // Persist skipped count in cursor.
                $cursor['skipped_count'] = $skipped_count;

                return array(
                        'cursor'          => $cursor,
                        'complete'        => false,
                        'finalized_parts' => $finalized,
                        'warnings'        => $warnings,
                        'error'           => null,
                        'skipped_count'   => $skipped_count,
                );
        }

        /**
         * Kill an in-flight zip process (cancel path).
         *
         * @param array $cursor Zip cursor.
         */
        public static function kill( $cursor ) {
                if ( ! empty( $cursor['pid'] ) ) {
                        HostWPIO_FM_Prober::run( 'kill ' . escapeshellarg( (string) $cursor['pid'] ) . ' 2>/dev/null', 2 );
                }
        }
}
