<?php
/**
 * Asset rewriter: replaces source URLs INSIDE staged text assets.
 *
 * Builders and optimizers write generated files to disk with ABSOLUTE source
 * URLs baked into their content (post CSS, merged/minified JS bundles,
 * cache-plugin output, settings JSON). After migration those files load from
 * the new domain but still reference the old one. Runs tick-budgeted over the
 * staging dir before the swap; only known TEXT formats are touched.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Asset_Rewriter {

        /**
         * Extensions whose CONTENT may embed absolute URLs and is safe to edit.
         *
         * @return array<string,bool>
         */
        public static function text_extensions() {
                static $map = null;
                if ( null === $map ) {
                        $exts = apply_filters(
                                'hostwpio_fm_asset_rewrite_extensions',
                                array( 'css', 'js', 'json', 'svg', 'htm', 'html', 'xml', 'txt', 'map' )
                        );
                        $map = array_fill_keys( $exts, true );
                }
                return $map;
        }

        /**
         * Max file size to rewrite (bigger = likely not a generated asset).
         *
         * @return int Bytes.
         */
        private static function max_bytes() {
                return (int) apply_filters( 'hostwpio_fm_asset_rewrite_max_bytes', 8 * 1024 * 1024 );
        }

        /**
         * Rewrite a slice of staged assets within the tick budget.
         *
         * Cursor: { queue: string[]|null, index: int, rewritten: int, scanned: int }
         * The file queue is built once (only candidate extensions) and persisted.
         *
         * @param string $job_dir     Job dir.
         * @param array  $cursor      Cursor.
         * @param array  $map         Replacement map (from HostWPIO_FM_Replacer::build_map).
         * @param string $staging_sub Staging subdirectory name (default 'staging';
         *                            pass 'staging-root' for the site-root files
         *                            staging area).
         * @return array { cursor, complete: bool, rewritten: int }
         */
        public static function rewrite_tick( $job_dir, $cursor, $map, $staging_sub = 'staging' ) {
                $staging = trailingslashit( $job_dir ) . $staging_sub;

                if ( ! isset( $cursor['queue'] ) || null === $cursor['queue'] ) {
                        $cursor = array(
                                'queue'     => self::build_queue( $staging ),
                                'index'     => 0,
                                'rewritten' => 0,
                                'scanned'   => 0,
                        );
                }

                if ( empty( $map ) || empty( $cursor['queue'] ) ) {
                        return array(
                                'cursor'    => $cursor,
                                'complete'  => true,
                                'rewritten' => $cursor['rewritten'],
                        );
                }

                // Fast prefilter: cheapest needle (bare source host) for strpos checks.
                $needles = array_keys( $map );

                $total = count( $cursor['queue'] );
                while ( $cursor['index'] < $total && HostWPIO_FM_Helpers::have_time( 2.0 ) ) {
                        $rel  = $cursor['queue'][ $cursor['index'] ];
                        $path = $staging . '/' . $rel;
                        $cursor['index']++;
                        $cursor['scanned']++;

                        if ( ! is_file( $path ) || filesize( $path ) > self::max_bytes() ) {
                                continue;
                        }
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                        $content = file_get_contents( $path );
                        if ( false === $content ) {
                                continue;
                        }

                        $hit = false;
                        foreach ( $needles as $needle ) {
                                if ( false !== strpos( $content, $needle ) ) {
                                        $hit = true;
                                        break;
                                }
                        }
                        if ( ! $hit ) {
                                continue;
                        }

                        $new = HostWPIO_FM_Replacer::apply_map( $content, $map );
                        if ( $new !== $content ) {
                                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                                file_put_contents( $path, $new );
                                $cursor['rewritten']++;
                        }
                }

                return array(
                        'cursor'    => $cursor,
                        'complete'  => ( $cursor['index'] >= $total ),
                        'rewritten' => $cursor['rewritten'],
                );
        }

        /**
         * Extensionless files whose content is still plain text and may embed
         * absolute source URLs — matched by filename since
         * SplFileInfo::getExtension() returns '' for dotfiles like .htaccess.
         *
         * @return array<string,bool>
         */
        public static function text_filenames() {
                static $map = null;
                if ( null === $map ) {
                        $names = apply_filters(
                                'hostwpio_fm_asset_rewrite_filenames',
                                array( '.htaccess', 'humans.txt', 'security.txt' )
                        );
                        $map = array_fill_keys( $names, true );
                }
                return $map;
        }

        /**
         * Collect candidate files (text extensions, plus known extensionless
         * text files such as .htaccess) under staging.
         *
         * @param string $staging Staging dir.
         * @return string[] Relative paths.
         */
        private static function build_queue( $staging ) {
                $queue = array();
                if ( ! is_dir( $staging ) ) {
                        return $queue;
                }
                $exts     = self::text_extensions();
                $names    = self::text_filenames();
                $it       = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator( $staging, FilesystemIterator::SKIP_DOTS ),
                        RecursiveIteratorIterator::LEAVES_ONLY,
                        RecursiveIteratorIterator::CATCH_GET_CHILD
                );
                $base_len = strlen( trailingslashit( $staging ) );
                $cap      = 200000; // Sanity cap.
                foreach ( $it as $file ) {
                        // Defense in depth: the extractor already strips every symlink
                        // right after unpacking, so isFile() here should never actually
                        // be true for a symlink target — kept as a second guard.
                        if ( ! $file->isFile() || $file->isLink() ) {
                                continue;
                        }
                        $ext = strtolower( $file->getExtension() );
                        if ( isset( $exts[ $ext ] ) || isset( $names[ $file->getFilename() ] ) ) {
                                $queue[] = substr( $file->getPathname(), $base_len );
                                if ( count( $queue ) >= $cap ) {
                                        break;
                                }
                        }
                }
                return $queue;
        }
}
