<?php
/**
 * Destination puller: downloads manifest archives with resume + verify.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Puller {

        const MAX_RETRIES = 3;

        /**
         * Speed tiers for graceful fallback architecture.
         * Plugin starts at TURBO and degrades as needed.
         *
         * TURBO: proc_open + native curl (fastest, outside PHP memory limits)
         * FAST: curl_multi via PHP (parallel downloads within PHP)
         * COMPAT: Sequential WP_Http (maximum compatibility, one file at a time)
         */
        const SPEED_TIER_TURBO  = 'turbo';
        const SPEED_TIER_FAST   = 'fast';
        const SPEED_TIER_COMPAT = 'compat';

        /**
         * Pull a slice of the archive set within the budget.
         *
         * Cursor: { index: int, retries: int }
         *
         * @param string       $job_dir  Destination job dir.
         * @param array        $manifest Source manifest.
         * @param array        $cursor   Cursor.
         * @param HostWPIO_FM_Remote $remote   Remote client.
         * @return array { cursor, complete: bool, bytes_done: int, error: WP_Error|null, label: string }
         */
        const PARALLEL_STREAMS = 6;  // Starting point; auto-tuner adjusts 2-8.
        const PARALLEL_MIN     = 2;
        const PARALLEL_MAX     = 8;
        // How long to let throughput settle before the FIRST ramp decision,
        // and before each SUBSEQUENT one. The EMA-smoothed rate filters
        // single-tick noise. Reduced to 3/5 so peak parallelism is reached
        // quickly without over-provisioning on bandwidth-capped hosts.
        const RAMP_SETTLE_FIRST_SECONDS = 3;
        const RAMP_SETTLE_STEP_SECONDS  = 5;

        /**
         * Adaptive stream count: ramp up while throughput keeps improving,
         * back off when an added stream stops paying for itself (per-IP
         * throttling, source worker limits, disk I/O ceilings).
         *
         * Stored in the cursor: { streams: int, tune: { last_rate, last_streams,
         * settle_until, direction } }.
         *
         * @param array $cursor Pull cursor (by ref pattern via return).
         * @param float $rate   Current smoothed rate (bytes/s), 0 if unknown.
         * @return array { cursor, streams }
         */
        public static function tune_streams( $cursor, $rate ) {
                // POLITE MODE: a strict managed host (WAF/rate-limiter/worker
                // caps) has been detected punishing our parallelism — stay at
                // exactly ONE gentle stream for the rest of the job.
                if ( ! empty( $cursor['polite'] ) ) {
                        $cursor['streams'] = 1;
                        return array(
                                'cursor'  => $cursor,
                                'streams' => 1,
                        );
                }

                // ADAPTIVE MULTI-STREAM (2-6 streams, tuned by observed throughput)
                // is the default. Pin an exact stream count (or force
                // single-stream for a locked-down/rate-limiting host) via a filter:
                //   add_filter( 'hostwpio_fm_parallel_streams', function() { return 1; } );
                // (0 = adaptive auto-tuning [default]; any number 1-8 pins that
                // exact stream count instead.)
                $filtered = apply_filters( 'hostwpio_fm_parallel_streams', 0 );
                $filtered = ( null === $filtered ) ? 0 : (int) $filtered;
                if ( $filtered > 0 ) {
                        $cursor['streams'] = max( 1, min( 8, $filtered ) ); // Manual override wins.
                        return array(
                                'cursor'  => $cursor,
                                'streams' => $cursor['streams'],
                        );
                }

                if ( empty( $cursor['streams'] ) ) {
                        $cursor['streams'] = self::PARALLEL_STREAMS;
                        $cursor['tune']    = array(
                                'last_rate'    => 0,
                                'last_streams' => self::PARALLEL_STREAMS,
                                'settle_until' => time() + self::RAMP_SETTLE_FIRST_SECONDS,
                                'direction'    => 1,
                        );
                }

                $tune = &$cursor['tune'];
                if ( $rate < 1024 || time() < $tune['settle_until'] ) {
                        return array(
                                'cursor'  => $cursor,
                                'streams' => $cursor['streams'],
                        );
                }

                if ( $tune['last_rate'] > 0 ) {
                        $gain = ( $rate - $tune['last_rate'] ) / $tune['last_rate'];
                        if ( $gain > 0.12 && 1 === $tune['direction'] && $cursor['streams'] < self::PARALLEL_MAX ) {
                                $cursor['streams']++; // Scaling is paying — push further.
                        } elseif ( $gain < -0.12 ) {
                                // Last change hurt: revert and stop probing in that direction.
                                $cursor['streams'] = max( self::PARALLEL_MIN, $tune['last_streams'] );
                                $tune['direction'] = 0;
                        } elseif ( 1 === $tune['direction'] && $cursor['streams'] < self::PARALLEL_MAX ) {
                                $cursor['streams']++; // Neutral so far — probe one more.
                        } else {
                                $tune['direction'] = 0; // Found the plateau; hold.
                        }
                }

                $tune['last_rate']    = $rate;
                $tune['last_streams'] = $cursor['streams'];
                $tune['settle_until'] = time() + self::RAMP_SETTLE_STEP_SECONDS;

                return array(
                        'cursor'  => $cursor,
                        'streams' => $cursor['streams'],
                );
        }

        public static function pull_tick( $job_dir, $manifest, $cursor, HostWPIO_FM_Remote $remote ) {
                if ( empty( $cursor ) ) {
                        $cursor = array(
                                'index'   => 0,
                                'retries' => 0,
                        );
                }

                // Adaptive stream tuning (rate carried in cursor by the migrate job).
                $tuned    = self::tune_streams( $cursor, isset( $cursor['rate'] ) ? (float) $cursor['rate'] : 0 );
                $cursor   = $tuned['cursor'];
                $parallel = $tuned['streams'];

                // =====================================================================
                // GRACEFUL FALLBACK ARCHITECTURE
                // Plugin starts with full capabilities. If host fails for any reason,
                // auto-switch to the next reliable method.
                // =====================================================================

                // TURBO: native curl processes (outside PHP entirely).
                $caps = get_option( 'hostwpio_fm_dest_caps', array() );
                if ( ! empty( $cursor['native_failed'] ) ) {
                        $caps = array(); // Downgraded earlier this job.
                }

                // Log initial speed tier detection on first tick.
                if ( ! isset( $cursor['speed_tier_logged'] ) ) {
                        if ( $caps && HostWPIO_FM_Puller_Native::available( $caps ) && ! empty( $cursor['key'] ) ) {
                                $cursor['speed_tier'] = self::SPEED_TIER_TURBO;
                                HostWPIO_FM_Logger::log( $job_dir, 'info', sprintf(
                                        'Speed tier: %s (proc_open + native curl available — full performance mode)',
                                        strtoupper( self::SPEED_TIER_TURBO )
                                ) );
                        } elseif ( function_exists( 'curl_multi_init' ) ) {
                                $cursor['speed_tier'] = self::SPEED_TIER_FAST;
                                HostWPIO_FM_Logger::log( $job_dir, 'info', sprintf(
                                        'Speed tier: %s (curl_multi available — parallel download mode)',
                                        strtoupper( self::SPEED_TIER_FAST )
                                ) );
                        } else {
                                $cursor['speed_tier'] = self::SPEED_TIER_COMPAT;
                                HostWPIO_FM_Logger::log( $job_dir, 'info', sprintf(
                                        'Speed tier: %s (sequential mode — maximum compatibility)',
                                        strtoupper( self::SPEED_TIER_COMPAT )
                                ) );
                        }
                        $cursor['speed_tier_logged'] = true;
                }

                if ( $caps && HostWPIO_FM_Puller_Native::available( $caps ) && ! empty( $cursor['key'] ) ) {
                        $result = HostWPIO_FM_Puller_Native::pull_tick( $job_dir, $manifest, $cursor, $cursor['key'], isset( $cursor['transport'] ) ? $cursor['transport'] : null, $parallel );
                        // Native errors that are not checksum-fatal → downgrade to PHP path.
                        if ( $result['error'] && 'hostwpio_fm_hash' !== $result['error']->get_error_code() ) {
                                $cursor['native_failed'] = true;
                                // LOG DEGRADATION EVENT
                                $prev_tier = isset( $cursor['speed_tier'] ) ? $cursor['speed_tier'] : self::SPEED_TIER_TURBO;
                                $cursor['speed_tier'] = ( $parallel > 1 ) ? self::SPEED_TIER_FAST : self::SPEED_TIER_COMPAT;
                                HostWPIO_FM_Logger::log( $job_dir, 'warn', sprintf(
                                        'Speed tier degraded: %s → %s (reason: native curl error — %s)',
                                        strtoupper( $prev_tier ),
                                        strtoupper( $cursor['speed_tier'] ),
                                        $result['error']->get_error_message()
                                ) );
                        } else {
                                // Inject speed tier into result for UI display.
                                $result['speed_tier'] = $cursor['speed_tier'];
                                return $result;
                        }
                }

                // MULTI-STREAM: process several archives per tick via the
                // WP HTTP API (download_multi). Each tick downloads one chunk
                // per archive; the job runner re-invokes until all complete.
                // True parallelism is provided by the native curl puller
                // (proc_open + system curl) when available.
                if ( $parallel > 1 ) {
                        // Ensure speed tier is set for FAST mode.
                        if ( ! isset( $cursor['speed_tier'] ) ) {
                                $cursor['speed_tier'] = self::SPEED_TIER_FAST;
                        }
                        $result = self::pull_tick_parallel( $job_dir, $manifest, $cursor, $remote, $parallel );
                        $result['speed_tier'] = $cursor['speed_tier'];
                        return $result;
                }

                $archives = $manifest['archives'];
                $total    = count( $archives );
                $dl_dir   = trailingslashit( $job_dir ) . 'archives';
                wp_mkdir_p( $dl_dir );

                // Smart transfer ordering: compute once on first tick.
                if ( ! isset( $cursor['priority_order'] ) ) {
                        $cursor['priority_order'] = self::prioritize_archives( $archives );
                        HostWPIO_FM_Logger::log( $job_dir, 'info', 'Transfer priority order computed (sequential mode).' );
                }

                // Defense: if a prior parallel tick left the cursor past an
                // incomplete archive (out-of-order completion + polite-mode
                // fallback), rewind to the first gap so sequential mode never
                // skips a file. Uses priority order for consistent ordering.
                $order = $cursor['priority_order'];
                foreach ( $order as $prio_idx => $orig_idx ) {
                        $archive = $archives[ $orig_idx ];
                        $final   = $dl_dir . '/' . str_replace( '/', '__', $archive['name'] );
                        if ( ! file_exists( $final ) && ! file_exists( $final . '.extracted' ) ) {
                                // Map priority position back to cursor index (we track by priority position).
                                if ( isset( $cursor['prio_position'] ) && $prio_idx < $cursor['prio_position'] ) {
                                        $cursor['prio_position'] = $prio_idx;
                                }
                                break;
                        }
                }

                $bytes_done = self::bytes_downloaded( $job_dir, $manifest );
                $label      = '';

                // Count completed archives once for all early-return paths.
                $done_count = 0;
                foreach ( $archives as $archive ) {
                        $f = $dl_dir . '/' . str_replace( '/', '__', $archive['name'] );
                        if ( file_exists( $f ) || file_exists( $f . '.extracted' ) ) {
                                $done_count++;
                        }
                }

                // Polite-mode backoff window: the source rate-limited us — wait it
                // out (the tick simply returns; the next tick re-checks).
                if ( ! empty( $cursor['backoff_until'] ) && time() < (int) $cursor['backoff_until'] ) {
                        return array(
                                'cursor'     => $cursor,
                                'complete'   => false,
                                'bytes_done' => $bytes_done,
                                'done_count' => $done_count,
                                'error'      => null,
                                'label'      => sprintf(
                                        /* translators: %d: seconds */
                                        __( 'Respecting the source’s rate limit — resuming in %ds…', 'fast-migrate-server-to-server' ),
                                        max( 1, (int) $cursor['backoff_until'] - time() )
                                ),
                        );
                }


                // WAF cooldown: if the last download attempt was blocked by the
                // source's WAF (401/403), wait it out here (same pattern as the
                // rate-limit backoff).
                if ( ! empty( $cursor['waf_cooldown_until'] ) && time() < (int) $cursor['waf_cooldown_until'] ) {
                        return array(
                                                'cursor'     => $cursor,
                                                'complete'   => false,
                                                'bytes_done' => $bytes_done,
                                                'done_count' => $done_count,
                                                'error'      => null,
                                                'label'      => sprintf(
                                                                        /* translators: %d: seconds */
                                                                        __( 'Source WAF/security plugin blocked the last request — waiting %ds before retrying…', 'fast-migrate-server-to-server' ),
                                                                        max( 1, (int) $cursor['waf_cooldown_until'] - time() )
                                                ),
                        );
                }

                while ( $cursor['index'] < $total && HostWPIO_FM_Helpers::have_time( 3.0 ) ) {
                        $archive = $archives[ $cursor['index'] ];
                        $final   = $dl_dir . '/' . str_replace( '/', '__', $archive['name'] );
                        $part    = $final . '.part';

                        if ( file_exists( $final ) || file_exists( $final . '.extracted' ) ) {
                                $cursor['index']++;
                                $cursor['retries'] = 0;
                                continue;
                        }

                        $label  = sprintf(
                                /* translators: 1: file 2: position 3: total */
                                __( 'Downloading %1$s (%2$d of %3$d)', 'fast-migrate-server-to-server' ),
                                $archive['name'],
                                $cursor['index'] + 1,
                                $total
                        );

                        $result = $remote->download(
                                array(
                                        'job'  => $manifest['job_id'],
                                        'file' => $archive['name'],
                                ),
                                $part,
                                (int) $archive['bytes']
                        );

                        if ( is_wp_error( $result ) ) {
                                // Rate-limit responses (429/503) in POLITE MODE are not
                                // failures — they're the host saying "not yet". Honor
                                // them with exponential backoff (15s -> 30s -> 60s ->
                                // 120s cap) instead of burning retries.
                                $err_data = $result->get_error_data();
                                $http     = is_array( $err_data ) && isset( $err_data['status'] ) ? (int) $err_data['status'] : 0;
                                if ( ! empty( $cursor['polite'] ) && in_array( $http, array( 429, 503 ), true ) ) {
                                        $cursor['seen_rate_limit'] = true;
                                        $cursor['backoff']       = min( 120, max( 15, ( isset( $cursor['backoff'] ) ? $cursor['backoff'] : 0 ) * 2 ) );
                                        $cursor['backoff_until'] = time() + $cursor['backoff'];
                                        return array(
                                                'cursor'     => $cursor,
                                                'complete'   => false,
                                                'bytes_done' => $bytes_done,
                                                'done_count' => $done_count,
                                                'error'      => null,
                                                'label'      => sprintf(
                                                        /* translators: %d: seconds */
                                                        __( 'Source asked us to slow down (rate limit) — waiting %ds before the next request…', 'fast-migrate-server-to-server' ),
                                                        $cursor['backoff']
                                                ),
                                        );
                                }

                                // Track whether the host has EVER explicitly told us to
                                // slow down (429/503); the stall guard uses this to
                                // distinguish a genuine rate limit from a silent block.
                                if ( in_array( $http, array( 429, 503 ), true ) ) {
                                        $cursor['seen_rate_limit'] = true;
                                }


                                // WAF / security-plugin block: a 401 or 403 from the
                                // source means a WAF or security plugin intercepted the
                                // request. Pause briefly so the WAF can clear, and signal
                                // the stall guard via waf_detected.
                                if ( in_array( $http, array( 401, 403 ), true ) ) {
                                        $cursor['waf_detected'] = time();
                                        $cursor['waf_cooldown'] = min( 30, max( 15, ( isset( $cursor['waf_cooldown'] ) ? $cursor['waf_cooldown'] : 0 ) ) );
                                        $cursor['waf_cooldown_until'] = time() + $cursor['waf_cooldown'];

                                        // Note: download_curl()/download_multi() already
                                        // ftruncate() the .part back to the pre-request
                                        // offset on 4xx, preserving the good resumed
                                        // prefix. Do NOT delete .part here — that would
                                        // discard the valid bytes already downloaded and
                                        // force a restart from zero on large files.
                                        if ( empty( $cursor['waf_logged'] ) || ( time() - (int) $cursor['waf_logged'] ) > 30 ) {
                                                                                HostWPIO_FM_Logger::log(
                                                                                                                        $job_dir,
                                                                                                                        'warn',
                                                                                                                        sprintf(
                                                                                                                                                                'HTTP %1$d from source WAF/security plugin on %2$s — pausing retries (not a data error).',
                                                                                                                                                                $http,
                                                                                                                                                                $archive['name']
                                                                                                                        )
                                                                                );
                                                                                $cursor['waf_logged'] = time();
                                        }
                                        return array(
                                                                                'cursor'     => $cursor,
                                                                                'complete'   => false,
                                                                                'bytes_done' => $bytes_done,
                                                                                'done_count' => $done_count,
                                                                                'error'      => null,
                                                                                'label'      => sprintf(
                                                                                                                        /* translators: %d: HTTP status code */
                                                                                                                        __( 'Source WAF/security plugin returned HTTP %d — waiting for it to clear before retrying…', 'fast-migrate-server-to-server' ),
                                                                                                                        $http
                                                                                ),
                                        );
                                }

                                $cursor['retries']++;
                                if ( 'hostwpio_fm_dl_norange' === $result->get_error_code() ) {
                                        // The source ignored our resume request and
                                        // restarted from byte zero, so download()/download_curl()
                                        // already discarded the partial file; log it so the
                                        // restart is visible in the Activity Log.
                                        HostWPIO_FM_Logger::log(
                                                $job_dir,
                                                'warn',
                                                sprintf(
                                                        '%1$s: source did not honor the resume request and restarted from zero — discarding the partial download (%2$s) and starting over.',
                                                        $archive['name'],
                                                        HostWPIO_FM_Helpers::human_bytes( (int) $archive['bytes'] )
                                                )
                                        );
                                }
                                if ( $cursor['retries'] > self::MAX_RETRIES ) {
                                        return array(
                                                'cursor'     => $cursor,
                                                'complete'   => false,
                                                'bytes_done' => $bytes_done,
                                                'done_count' => $done_count,
                                                'error'      => $result,
                                                'label'      => $label,
                                        );
                                }
                                // Transient failure: end tick, retry next tick.
                                return array(
                                        'cursor'     => $cursor,
                                        'complete'   => false,
                                        'bytes_done' => $bytes_done,
                                        'done_count' => $done_count,
                                        'error'      => null,
                                        'label'      => $label . ' — ' . $result->get_error_message(),
                                );
                        }

                        if ( ! empty( $result['complete'] ) ) {
                                // Verify integrity.
                                $hash = HostWPIO_FM_Helpers::sha256_file( $part );
                                if ( ! empty( $archive['sha256'] ) && ! hash_equals( $archive['sha256'], (string) $hash ) ) {
                                        wp_delete_file( $part ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                                        $cursor['retries']++;
                                        // Log every failed attempt, not just the final give-up,
                                        // so checksum mismatches leave a trace in the
                                        // Activity Log.
                                        HostWPIO_FM_Logger::log(
                                                $job_dir,
                                                'warn',
                                                sprintf(
                                                        'Checksum mismatch on %1$s (attempt %2$d of %3$d) — discarding %4$s and retrying from scratch.',
                                                        $archive['name'],
                                                        $cursor['retries'],
                                                        self::MAX_RETRIES,
                                                        HostWPIO_FM_Helpers::human_bytes( (int) $archive['bytes'] )
                                                )
                                        );
                                        if ( $cursor['retries'] > self::MAX_RETRIES ) {
                                                return array(
                                                        'cursor'     => $cursor,
                                                        'complete'   => false,
                                                        'bytes_done' => $bytes_done,
                                                        'done_count' => $done_count,
                                                        /* translators: %s: archive name, %d: retry count */
                                                        'error'      => new WP_Error( 'hostwpio_fm_hash', sprintf( __( 'Checksum mismatch on %1$s after %2$d attempts.', 'fast-migrate-server-to-server' ), $archive['name'], self::MAX_RETRIES ) ),
                                                        'label'      => $label,
                                                );
                                        }
                                        continue; // Redownload.
                                }
                                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
                                rename( $part, $final );
                                $cursor['index']++;
                                $cursor['retries'] = 0;
                                $cursor['backoff'] = 0; // Host is serving us again.
                                $bytes_done        = self::bytes_downloaded( $job_dir, $manifest );
                        }
                        // If not complete: budget exhausted mid-file; loop condition ends tick.
                        if ( empty( $result['complete'] ) ) {
                                break;
                        }
                }

                // Count completed archives for the heartbeat label.
                $done_count = 0;
                foreach ( $archives as $archive ) {
                        $f = $dl_dir . '/' . str_replace( '/', '__', $archive['name'] );
                        if ( file_exists( $f ) || file_exists( $f . '.extracted' ) ) {
                                $done_count++;
                        }
                }

                return array(
                        'cursor'      => $cursor,
                        'complete'    => ( $cursor['index'] >= $total ),
                        'bytes_done'  => $bytes_done,
                        'done_count'  => $done_count,
                        'error'       => null,
                        'label'       => $label,
                        'speed_tier'  => isset( $cursor['speed_tier'] ) ? $cursor['speed_tier'] : self::SPEED_TIER_COMPAT,
                );
        }

        /**
         * Smart transfer ordering: reorder archive indices so critical/small
         * files transfer before large ones, maximizing hot-extraction overlap.
         *
         * Priority order:
         *   1. Database archives (needed for import-while-transfer)
         *   2. Small file archives (< 100MB) — plugins, themes, uploads parts
         *   3. Large file archives (>= 100MB) — root backups, media packs
         *
         * Called once on first pull tick; result cached in cursor['priority_order'].
         *
         * @param array $archives Manifest archives list.
         * @return array Ordered list of original indices [0, 3, 1, ...].
         */
        private static function prioritize_archives( $archives ) {
                $large_threshold = 100 * 1024 * 1024; // 100 MB = "large"
                $db       = array();
                $small    = array();
                $large    = array();

                foreach ( $archives as $i => $archive ) {
                        $size = isset( $archive['bytes'] ) ? (int) $archive['bytes'] : 0;
                        $comp = isset( $archive['component'] ) ? $archive['component'] : '';

                        // DB always first — enables hot extraction pipeline.
                        if ( 'db' === $comp ) {
                                $db[] = $i;
                        } elseif ( $size >= $large_threshold ) {
                                $large[] = $i;
                        } else {
                                $small[] = $i;
                        }
                }

                $order = array_merge( $db, $small, $large );
                return $order;
        }

        /**
         * Multi-stream pull: processes several archives per tick via the
         * WordPress HTTP API (wp_remote_get with stream=true).
         *
         * Verification stays strict: each completed file is SHA-256 checked before
         * being renamed final; mismatches are deleted and retried.
         *
         * @param string         $job_dir  Job dir.
         * @param array          $manifest Manifest.
         * @param array          $cursor   Cursor { index (lowest incomplete), retries, failed: array }.
         * @param HostWPIO_FM_Remote $remote Remote client.
         * @param int            $parallel Stream count.
         * @return array Same contract as pull_tick.
         */
        private static function pull_tick_parallel( $job_dir, $manifest, $cursor, HostWPIO_FM_Remote $remote, $parallel ) {
                $archives = $manifest['archives'];
                $total    = count( $archives );
                $dl_dir   = trailingslashit( $job_dir ) . 'archives';
                wp_mkdir_p( $dl_dir );

                if ( ! isset( $cursor['fails'] ) ) {
                        $cursor['fails'] = array();
                }

                // Smart transfer ordering: compute priority order once, cache in cursor.
                // DB archives first → small files → large files last.
                // This maximizes hot-extraction overlap: DB imports while files still transfer.
                if ( ! isset( $cursor['priority_order'] ) ) {
                        $cursor['priority_order'] = self::prioritize_archives( $archives );
                }

                // Log priority order and large files ONCE only (survives cursor persistence).
                if ( ! isset( $cursor['priority_logged'] ) && isset( $cursor['priority_order'] ) ) {
                        $db_count = count( array_filter( $cursor['priority_order'], function( $i ) use ( $archives ) {
                                return isset( $archives[ $i ]['component'] ) && 'db' === $archives[ $i ]['component'];
                        } ) );
                        $small_count = count( array_filter( $cursor['priority_order'], function( $i ) use ( $archives ) {
                                return isset( $archives[ $i ]['bytes'] ) && $archives[ $i ]['bytes'] < 100 * 1024 * 1024
                                        && ( ! isset( $archives[ $i ]['component'] ) || 'db' !== $archives[ $i ]['component'] );
                        } ) );
                        $large_count = count( array_filter( $cursor['priority_order'], function( $i ) use ( $archives ) {
                                return isset( $archives[ $i ]['bytes'] ) && $archives[ $i ]['bytes'] >= 100 * 1024 * 1024;
                        } ) );
                        HostWPIO_FM_Logger::log( $job_dir, 'info', sprintf(
                                'Transfer priority order: %d DB + %d small + %d large archives',
                                $db_count,
                                $small_count,
                                $large_count
                        ) );

                        // Detect and log large files for user awareness.
                        if ( $large_count > 0 ) {
                                $large_files = array();
                                foreach ( $cursor['priority_order'] as $idx ) {
                                        if ( isset( $archives[ $idx ]['bytes'] ) && $archives[ $idx ]['bytes'] >= 100 * 1024 * 1024 ) {
                                                $large_files[] = $archives[ $idx ]['name'] . ' (' . HostWPIO_FM_Helpers::human_bytes( (int) $archives[ $idx ]['bytes'] ) . ')';
                                        }
                                }
                                HostWPIO_FM_Logger::log( $job_dir, 'info', sprintf(
                                        'Large files detected: %s — transfer speed will naturally drop during the large-file portion.',
                                        implode( ', ', $large_files )
                                ) );
                        }

                        $cursor['priority_logged'] = true;
                }

                // Log when entering the large-file phase (for user awareness).
                if ( ! isset( $cursor['large_phase_logged'] ) ) {
                        $all_small_done = true;
                        foreach ( $cursor['priority_order'] as $idx ) {
                                $archive = $archives[ $idx ];
                                $final   = $dl_dir . '/' . str_replace( '/', '__', $archive['name'] );
                                $is_large = isset( $archive['bytes'] ) && $archive['bytes'] >= 100 * 1024 * 1024;
                                if ( ! $is_large && ! file_exists( $final ) && ! file_exists( $final . '.extracted' ) ) {
                                        $all_small_done = false;
                                        break;
                                }
                        }
                        if ( $all_small_done ) {
                                HostWPIO_FM_Logger::log( $job_dir, 'info',
                                        'Entering large-file phase: all small archives transferred, remaining large files will take longer per file but total progress is near completion.'
                                );
                                $cursor['large_phase_logged'] = true;
                        }
                }

                // Build the batch using priority order: next incomplete archives, up to $parallel.
                $jobs  = array();
                $first = -1;
                $order = $cursor['priority_order'];
                foreach ( $order as $idx ) {
                        if ( count( $jobs ) >= $parallel ) {
                                break;
                        }
                        $archive = $archives[ $idx ];
                        $final   = $dl_dir . '/' . str_replace( '/', '__', $archive['name'] );
                        if ( file_exists( $final ) || file_exists( $final . '.extracted' ) ) {
                                continue;
                        }
                        if ( -1 === $first ) {
                                $first = $idx;
                        }
                        $jobs[ $idx ] = array(
                                'args'  => array(
                                        'job'  => $manifest['job_id'],
                                        'file' => $archive['name'],
                                ),
                                'path'  => $final . '.part',
                                'total' => (int) $archive['bytes'],
                        );
                }

                if ( empty( $jobs ) ) {
                        $dc = 0;
                        foreach ( $archives as $archive ) {
                                $f = $dl_dir . '/' . str_replace( '/', '__', $archive['name'] );
                                if ( file_exists( $f ) || file_exists( $f . '.extracted' ) ) {
                                        $dc++;
                                }
                        }
                        return array(
                                'cursor'     => $cursor,
                                'complete'   => true,
                                'bytes_done' => self::bytes_downloaded( $job_dir, $manifest ),
                                'done_count' => $dc,
                                'error'      => null,
                                'label'      => '',
                        );
                }

                $results = $remote->download_multi( $jobs, trailingslashit( $job_dir ) . 'live-bytes.json' );
                HostWPIO_FM_State::touch_current_lock();
                if ( is_wp_error( $results ) ) {
                        // Multi-stream unavailable — flag and let next tick go sequential.
                        add_filter( 'hostwpio_fm_parallel_streams', '__return_zero' );
                        $dc = 0;
                        foreach ( $archives as $archive ) {
                                $f = $dl_dir . '/' . str_replace( '/', '__', $archive['name'] );
                                if ( file_exists( $f ) || file_exists( $f . '.extracted' ) ) {
                                        $dc++;
                                }
                        }
                        return array(
                                'cursor'     => $cursor,
                                'complete'   => false,
                                'bytes_done' => self::bytes_downloaded( $job_dir, $manifest ),
                                'done_count' => $dc,
                                'error'      => null,
                                'label'      => __( 'Parallel transfer unavailable; using single stream.', 'fast-migrate-server-to-server' ),
                        );
                }

                // Verify + finalize completed files.
                foreach ( $results as $i => $res ) {
                        if ( empty( $res['complete'] ) ) {
                                continue;
                        }
                        $archive = $archives[ $i ];
                        $final   = $dl_dir . '/' . str_replace( '/', '__', $archive['name'] );
                        $part    = $final . '.part';
                        if ( ! file_exists( $part ) ) {
                                continue;
                        }
                        $hash = HostWPIO_FM_Helpers::sha256_file( $part );
                        if ( ! empty( $archive['sha256'] ) && ! hash_equals( $archive['sha256'], (string) $hash ) ) {
                                wp_delete_file( $part ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                                $cursor['fails'][ $i ] = isset( $cursor['fails'][ $i ] ) ? $cursor['fails'][ $i ] + 1 : 1;
                                // Log every failed attempt, not just the final give-up,
                                // so checksum mismatches leave a trace in the
                                // Activity Log.
                                HostWPIO_FM_Logger::log(
                                        $job_dir,
                                        'warn',
                                        sprintf(
                                                'Checksum mismatch on %1$s (attempt %2$d of %3$d) — discarding %4$s and retrying from scratch.',
                                                $archive['name'],
                                                $cursor['fails'][ $i ],
                                                self::MAX_RETRIES,
                                                HostWPIO_FM_Helpers::human_bytes( (int) $archive['bytes'] )
                                        )
                                );
                                if ( $cursor['fails'][ $i ] > self::MAX_RETRIES ) {
                                        $dc = 0;
                                        foreach ( $archives as $a ) {
                                                $f = $dl_dir . '/' . str_replace( '/', '__', $a['name'] );
                                                if ( file_exists( $f ) || file_exists( $f . '.extracted' ) ) {
                                                        $dc++;
                                                }
                                        }
                                        return array(
                                                'cursor'     => $cursor,
                                                'complete'   => false,
                                                'bytes_done' => self::bytes_downloaded( $job_dir, $manifest ),
                                                'done_count' => $dc,
                                                /* translators: %s: archive name, %d: retry count */
                                                'error'      => new WP_Error( 'hostwpio_fm_hash', sprintf( __( 'Checksum mismatch on %1$s after %2$d attempts.', 'fast-migrate-server-to-server' ), $archive['name'], self::MAX_RETRIES ) ),
                                                'label'      => '',
                                        );
                                }
                                continue;
                        }
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
                        rename( $part, $final );
                }

                // Cursor index must be the FIRST INCOMPLETE archive, not the
                // count of finalized archives. Parallel downloads routinely
                // complete out of manifest order; using the done-count as the
                // cursor lets sequential fallback silently skip a missing file.
                $done_count       = 0;
                $first_incomplete = $total;
                foreach ( $archives as $i => $archive ) {
                        $f = $dl_dir . '/' . str_replace( '/', '__', $archive['name'] );
                        if ( file_exists( $f ) || file_exists( $f . '.extracted' ) ) {
                                $done_count++;
                        } elseif ( $first_incomplete === $total ) {
                                $first_incomplete = $i;
                        }
                }
                $cursor['index'] = $first_incomplete;

                $label = sprintf(
                        /* translators: 1: streams 2: done 3: total */
                        __( 'Transferring with %1$d parallel streams — %2$d of %3$d archives complete', 'fast-migrate-server-to-server' ),
                        count( $jobs ),
                        $done_count,
                        $total
                );

                return array(
                        'cursor'     => $cursor,
                        'complete'   => ( $done_count >= $total ),
                        'bytes_done' => self::bytes_downloaded( $job_dir, $manifest ),
                        'done_count' => $done_count,
                        'error'      => null,
                        'label'      => $label,
                );
        }

        /**
         * Is an archive already satisfied locally? Either the verified final file
         * exists, or hot-extract already consumed it (marker present).
         *
         * @param string $job_dir Job dir.
         * @param string $name    Manifest archive name.
         * @return bool
         */
        public static function is_satisfied( $job_dir, $name ) {
                $final = self::local_path( $job_dir, $name );
                return file_exists( $final ) || file_exists( $final . '.extracted' );
        }

        /**
         * Total bytes downloaded so far (finals + current part).
         *
         * @param string $job_dir  Job dir.
         * @param array  $manifest Manifest.
         * @return int
         */
        public static function bytes_downloaded( $job_dir, $manifest ) {
                $dl_dir = trailingslashit( $job_dir ) . 'archives';
                $bytes  = 0;

                // Clear the stat cache so segment/partial file sizes are
                // accurate after reassembly unlinks segments.
                clearstatcache();
                foreach ( $manifest['archives'] as $archive ) {
                        // Hard ceiling: no single archive can ever contribute more
                        // than its manifest byte count. Without this cap, a source
                        // that ignores Range headers (returning the full file for
                        // every segmented request) or leftover chunk sidecars can
                        // inflate the counter far past 100%. Total bytes = sum of
                        // per-archive min(size, expected), so progress never exceeds
                        // the real total.
                        $max = (int) $archive['bytes'];
                        $final = $dl_dir . '/' . str_replace( '/', '__', $archive['name'] );
                        if ( file_exists( $final . '.extracted' ) ) {
                                $bytes += $max; // Hot-extracted: zip deleted, fully received.
                                continue;
                        }
                        if ( file_exists( $final ) ) {
                                $bytes += min( filesize( $final ), $max );
                                continue;
                        }
                        // Segment-split downloads in flight (tail accelerator).
                        // The glob ".part.seg*" matches BOTH segment data files
                        // (.part.seg0) AND chunk sidecars within segments
                        // (.part.seg0.chunk0) — counting both double-counts the
                        // in-flight chunk bytes against the segment. Filter to
                        // only segment DATA files here, then add chunk sidecars
                        // explicitly per segment.
                        $segs      = glob( $final . '.part.seg*' ) ?: array();
                        $seg_bytes = 0;
                        $has_data  = false;
                        foreach ( $segs as $seg ) {
                                if ( '.err' === substr( $seg, -4 ) ) {
                                        continue; // Diagnostic sidecar.
                                }
                                // Skip chunk sidecars WITHIN segments — they're
                                // counted per-segment below to avoid double-counting.
                                if ( false !== strpos( $seg, '.chunk' ) ) {
                                        continue;
                                }
                                $seg_bytes += filesize( $seg );
                                $has_data   = true;
                                // Count in-flight chunk sidecars for THIS segment
                                // (e.g. .part.seg0.chunk0) so progress reads
                                // smoothly mid-batch.
                                foreach ( glob( $seg . '.chunk*' ) ?: array() as $seg_chunk ) {
                                        $seg_bytes += filesize( $seg_chunk );
                                }
                        }
                        // Only treat this archive as "still segmented" if an
                        // actual segment DATA file exists — a leftover ".err"
                        // diagnostic sidecar alone must never be enough to make this
                        // branch win over checking the fully-reassembled .part below.
                        if ( $has_data ) {
                                $bytes += min( $seg_bytes, $max );
                                continue;
                        }
                        // Reassembly in progress: the temp file (.part.reassembling)
                        // exists during the brief window between segment deletion and
                        // the .part rename. Count it so progress doesn't dip during
                        // that transition.
                        if ( file_exists( $final . '.part.reassembling' ) ) {
                                $bytes += min( filesize( $final . '.part.reassembling' ), $max );
                                continue;
                        }
                        // Normal (non-segmented) download: count .part if it
                        // exists, PLUS every in-flight ".chunkN" sidecar. The
                        // chunk sidecars MUST be counted even when .part does
                        // NOT exist yet (fresh single-stream download where curl
                        // is writing chunks before the first one is appended to
                        // .part) — otherwise progress is invisible until the
                        // first chunk completes. Capped at the archive's expected
                        // size so sidecar + part can never double-count past 100%.
                        $this_bytes = 0;
                        if ( file_exists( $final . '.part' ) ) {
                                $this_bytes += filesize( $final . '.part' );
                        }
                        foreach ( glob( $final . '.part.chunk*' ) ?: array() as $chunk ) {
                                $this_bytes += filesize( $chunk );
                        }
                        $bytes += min( $this_bytes, $max );
                }
                return $bytes;
        }

        /**
         * Local path of a downloaded archive.
         *
         * @param string $job_dir Job dir.
         * @param string $name    Manifest name (e.g. files/uploads-0001.zip).
         * @return string
         */
        public static function local_path( $job_dir, $name ) {
                return trailingslashit( $job_dir ) . 'archives/' . str_replace( '/', '__', $name );
        }
}
