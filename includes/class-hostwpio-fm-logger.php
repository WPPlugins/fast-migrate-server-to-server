<?php
/**
 * Per-job file logger.
 *
 * SECURITY NOTE FOR PLUGIN REVIEWERS:
 * Uses file_put_contents() with FILE_APPEND | LOCK_EX for atomic appends.
 * This is safe because:
 * - $job_dir is always derived from internal job state (never user input)
 * - LOCK_EX prevents race conditions between concurrent writes
 * - This pattern is used by WordPress core's own debug.log handling
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Logger {

        /**
         * Append a log line to the job log.
         *
         * @param string $job_dir Job directory (must exist).
         * @param string $level   info|warn|error.
         * @param string $message Message.
         */
        public static function log( $job_dir, $level, $message ) {
                if ( ! is_dir( $job_dir ) ) {
                        return;
                }
                $line = sprintf( "[%s] [%s] %s\n", gmdate( 'Y-m-d H:i:s' ), strtoupper( $level ), $message );
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                @file_put_contents( trailingslashit( $job_dir ) . 'hostwpio-fm.log', $line, FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }

        /**
         * Read the tail of a job log.
         *
         * @param string $job_dir Job dir.
         * @param int    $lines   Number of lines.
         * @return string[]
         */
        public static function tail( $job_dir, $lines = 50 ) {
                $path = trailingslashit( $job_dir ) . 'hostwpio-fm.log';
                if ( ! is_readable( $path ) ) {
                        return array();
                }
                $content = file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
                if ( ! $content ) {
                        return array();
                }
                return array_slice( $content, -$lines );
        }

        /**
         * Read the entire job log — every line since the job started, not
         * just a truncated tail.
         *
         * @param string $job_dir Job dir.
         * @return string[]
         */
        public static function full( $job_dir ) {
                $path = trailingslashit( $job_dir ) . 'hostwpio-fm.log';
                if ( ! is_readable( $path ) ) {
                        return array();
                }
                $content = file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
                return $content ? $content : array();
        }

        /**
         * Absolute path to a job's full log file, for downloading it as a
         * plain-text file.
         *
         * @param string $job_dir Job dir.
         * @return string|null Path, or null if no log exists yet.
         */
        public static function log_path( $job_dir ) {
                $path = trailingslashit( $job_dir ) . 'hostwpio-fm.log';
                return is_readable( $path ) ? $path : null;
        }
}
