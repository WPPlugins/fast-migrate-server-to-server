<?php
/**
 * TURBO puller: downloads via the system curl binary, spawned in parallel.
 * Verification stays in PHP (streamed SHA-256 against the manifest).
 *
 * @package FastMigrationServerToServer
 */

if (!defined('ABSPATH')) {
        exit;
}

class HostWPIO_FM_Puller_Native
{

        /**
         * Available on this host?
         *
         * @param array $caps Capability map.
         * @return bool
         */
        public static function available($caps)
        {
                return !empty($caps['proc_open']) && !empty($caps['bin']['curl'])
                        && apply_filters('hostwpio_fm_native_curl', true);
        }

        /**
         * How many bounded chunks to request through ONE reused curl
         * connection per process spawn.
         *
         * Reusing one connection across several ranges avoids re-paying the
         * TCP/TLS setup cost between them; each chunk still lands in its own
         * sidecar file and is verified independently.
         *
         * @return int
         */
        private static function chunks_per_connection()
        {
                return max(1, (int) apply_filters('hostwpio_fm_chunks_per_connection', HOSTWPIO_FM_CHUNKS_PER_CONNECTION));
        }

        /**
         * Ensure up to $parallel curl processes are running for incomplete
         * archives; reap finished ones; verify + finalize completed files.
         *
         * Cursor: { procs: { index → pid }, fails: { index → int }, index: int }
         *
         * @param string           $job_dir  Job dir.
         * @param array            $manifest Manifest.
         * @param array            $cursor   Cursor.
         * @param array            $key      Parsed key payload.
         * @param string|null      $transport Known transport.
         * @param int              $parallel  Max concurrent processes.
         * @return array Same contract as HostWPIO_FM_Puller::pull_tick.
         */
        public static function pull_tick($job_dir, $manifest, $cursor, $key, $transport, $parallel)
        {
                $archives = $manifest['archives'];
                $total = count($archives);
                $dl_dir = trailingslashit($job_dir) . 'archives';
                wp_mkdir_p($dl_dir);

                if (!isset($cursor['procs'])) {
                        $cursor['procs'] = array();
                }
                if (!isset($cursor['fails'])) {
                        $cursor['fails'] = array();
                }

                // 1) Reap: drop pids that are no longer running.
                foreach ($cursor['procs'] as $i => $pid) {
                        $alive = trim((string) HostWPIO_FM_Prober::run('kill -0 ' . escapeshellarg((string) $pid) . ' 2>/dev/null && echo yes', 3));
                        if ('yes' !== $alive) {
                                unset($cursor['procs'][$i]);

                                // 1b) Append the finished batch's chunks onto its archive's
                                // .part file, IN ORDER. A failed/short chunk stops the
                                // append (no byte-gap); later chunks get re-requested
                                // fresh on a later tick.
                                if (isset($archives[$i], $cursor['batches'][$i]) && is_array($cursor['batches'][$i])) {
                                        $archive_i = $archives[$i];
                                        $final_i = $dl_dir . '/' . str_replace('/', '__', $archive_i['name']);
                                        $part_i = $final_i . '.part';
                                        $batch = $cursor['batches'][$i];
                                        $batch_err = $part_i . '.batch.err';

                                        // NO-RANGE MODE: curl wrote the whole file directly
                                        // to .part (the batch entry's path IS .part, not a
                                        // sidecar). Skip the chunk-append logic entirely —
                                        // step 2 below will verify size + checksum and
                                        // promote .part → final.
                                        $is_no_range_batch = !empty($batch[0]['no_range']);
                                        if ($is_no_range_batch) {
                                                // Just process the batch_err for WAF/rate-limit
                                                // detection, then clean up. The .part file is
                                                // already written by curl.
                                                if (is_readable($batch_err)) {
                                                        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                                                        $batch_diag = (string) file_get_contents($batch_err);
                                                        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                                                        @file_put_contents($part_i . '.err', $batch_diag, FILE_APPEND | LOCK_EX);
                                                        @unlink($batch_err); // phpcs:ignore
                                                        if (preg_match('/http_code=(401|403)/', $batch_diag)) {
                                                                $cursor['waf_detected'] = time();
                                                                $cursor['waf_cooldown'][$i] = time();
                                                        }
                                                        if (preg_match('/http_code=(429|503)/', $batch_diag)) {
                                                                $cursor['seen_rate_limit'] = true;
                                                        }
                                                }
                                                unset($cursor['batches'][$i]);
                                                continue; // Skip to next proc; step 2 handles verification.
                                        }

                                        $full_file_used = false;
                                        foreach ($batch as $entry) {
                                                clearstatcache(true, $entry['path']);
                                                clearstatcache(true, $part_i);
                                                $expect_bytes = (int) $entry['end'] - (int) $entry['offset'] + 1;
                                                $have_before = file_exists($part_i) ? filesize($part_i) : 0;
                                                $chunk_size = file_exists($entry['path']) ? filesize($entry['path']) : 0;
                                                $archive_total = (int) $archive_i['bytes'];

                                                // CASE 1: Chunk arrived exactly as requested → append.
                                                if ($chunk_size === $expect_bytes && $have_before === (int) $entry['offset']) {
                                                        // phpcs:disable WordPress.WP.AlternativeFunctions
                                                        $out = fopen($part_i, 'ab');
                                                        $in = fopen($entry['path'], 'rb');
                                                        if ($out && $in) {
                                                                stream_copy_to_stream($in, $out);
                                                        }
                                                        if ($in) {
                                                                fclose($in);
                                                        }
                                                        if ($out) {
                                                                fclose($out);
                                                        }
                                                        // phpcs:enable
                                                        @unlink($entry['path']); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                                                        continue;
                                                }

                                                // CASE 2: Oversized chunk that equals the FULL archive
                                                // → server/proxy ignored our Range header and returned
                                                // the whole file. Instead of discarding + re-downloading
                                                // forever, verify and USE it directly.
                                                if ($chunk_size > $expect_bytes && $chunk_size === $archive_total) {
                                                        $hash = HostWPIO_FM_Helpers::sha256_file($entry['path']);
                                                        if (empty($archive_i['sha256']) || hash_equals($archive_i['sha256'], (string) $hash)) {
                                                                // Checksum matches — the chunk IS the complete file.
                                                                // Rename it to .part; step 2 (verify & finalize) will
                                                                // promote it to the final filename next tick.
                                                                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
                                                                @rename($entry['path'], $part_i);
                                                                $full_file_used = true;
                                                                $cursor['no_range'][$i] = true; // Remember for future re-downloads.
                                                                HostWPIO_FM_Logger::log(
                                                                        $job_dir,
                                                                        'info',
                                                                        sprintf(
                                                                                'Source ignored Range request for %1$s — received full file (%2$s) in one chunk; checksum OK, using it directly.',
                                                                                $archive_i['name'],
                                                                                HostWPIO_FM_Helpers::human_bytes($chunk_size)
                                                                        )
                                                                );
                                                                break;
                                                        } else {
                                                                // Full file but wrong hash — discard, set no_range
                                                                // so the spawn loop falls back to whole-file download.
                                                                @unlink($entry['path']); // phpcs:ignore
                                                                $cursor['no_range'][$i] = true;
                                                                HostWPIO_FM_Logger::log(
                                                                        $job_dir,
                                                                        'warn',
                                                                        sprintf(
                                                                                'Source ignored Range for %1$s — full file received but checksum mismatch; will retry as whole-file download.',
                                                                                $archive_i['name']
                                                                        )
                                                                );
                                                                break;
                                                        }
                                                }

                                                // CASE 3: Oversized but NOT the full file (proxy returned
                                                // garbage) → server doesn't honor Range. Mark no_range so
                                                // the spawn loop downloads the whole file in one shot.
                                                if ($chunk_size > $expect_bytes) {
                                                        @unlink($entry['path']); // phpcs:ignore
                                                        $cursor['no_range'][$i] = true;
                                                        if (empty($cursor['no_range_logged'][$i]) || (time() - (int) $cursor['no_range_logged'][$i]) > 60) {
                                                                $cursor['no_range_logged'][$i] = time();
                                                                HostWPIO_FM_Logger::log(
                                                                        $job_dir,
                                                                        'warn',
                                                                        sprintf(
                                                                                'Source ignored Range request for %1$s (requested %2$s, got %3$s) — switching to whole-file download mode.',
                                                                                $archive_i['name'],
                                                                                HostWPIO_FM_Helpers::human_bytes($expect_bytes),
                                                                                HostWPIO_FM_Helpers::human_bytes($chunk_size)
                                                                        )
                                                                );
                                                        }
                                                        break;
                                                }

                                                // CASE 4: Short or missing chunk → curl may have failed
                                                // silently. Track for diagnostics; retry next tick.
                                                $cursor['chunk_fails'][$i] = isset($cursor['chunk_fails'][$i]) ? $cursor['chunk_fails'][$i] + 1 : 1;
                                                if (empty($cursor['chunk_fail_logged'][$i]) || (time() - (int) $cursor['chunk_fail_logged'][$i]) > 30) {
                                                        $cursor['chunk_fail_logged'][$i] = time();
                                                        HostWPIO_FM_Logger::log(
                                                                $job_dir,
                                                                'warn',
                                                                sprintf(
                                                                        'Download chunk for %1$s came back short/empty (expected %2$s, got %3$s) — curl may be failing silently. Will retry.',
                                                                        $archive_i['name'],
                                                                        HostWPIO_FM_Helpers::human_bytes($expect_bytes),
                                                                        HostWPIO_FM_Helpers::human_bytes($chunk_size)
                                                                )
                                                        );
                                                }
                                                break;
                                        }
                                        // Discard any leftover entries (unless the full file was
                                        // already used and renamed to .part — in that case the
                                        // chunk sidecar is already gone).
                                        if (!$full_file_used) {
                                                foreach ($batch as $entry) {
                                                        if (file_exists($entry['path'])) {
                                                                @unlink($entry['path']); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                                                        }
                                                }
                                        }
                                        // Accumulate the batch's curl diagnostics onto the
                                        // archive-level ".part.err".
                                        if (is_readable($batch_err)) {
                                                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                                                $batch_diag = (string) file_get_contents($batch_err);
                                                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                                                @file_put_contents($part_i . '.err', $batch_diag, FILE_APPEND | LOCK_EX);
                                                @unlink($batch_err); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink

                                                // WAF / security-plugin detection: a 401 or 403 from
                                                // the source means a WAF, security plugin, or reverse
                                                // proxy intercepted the request. Briefly pause retries
                                                // so the WAF can clear; the stall guard honors the
                                                // waf_detected flag instead of escalating to polite mode.
                                                if (preg_match('/http_code=(401|403)/', $batch_diag, $waf_m)) {
                                                        $cursor['waf_detected'] = time();

                                                        // Note: the chunk-reap logic above already
                                                        // verifies each chunk's byte count before
                                                        // appending, and discards oversized/short
                                                        // chunks. A 401 error body lands in the chunk
                                                        // sidecar (not .part directly), and is caught
                                                        // by the size check. Do NOT delete .part here
                                                        // — that would discard valid resumed bytes and
                                                        // force a restart from zero on large files.

                                                        if (
                                                                empty($cursor['waf_cooldown'][$i])
                                                                || (time() - (int) $cursor['waf_cooldown'][$i]) > 30
                                                        ) {
                                                                HostWPIO_FM_Logger::log(
                                                                        $job_dir,
                                                                        'warn',
                                                                        sprintf(
                                                                                'HTTP %1$d from source WAF/security plugin on %2$s — pausing retries for 15 s (this is not a data error and does not count against the retry limit).',
                                                                                (int) $waf_m[1],
                                                                                $archive_i['name']
                                                                        )
                                                                );
                                                        }
                                                        $cursor['waf_cooldown'][$i] = time();
                                                }

                                                // Track whether the host has explicitly rate-limited
                                                // (429/503); the stall guard uses this to distinguish
                                                // a rate limit from a silent block.
                                                if (preg_match('/http_code=(429|503)/', $batch_diag)) {
                                                        $cursor['seen_rate_limit'] = true;
                                                }
                                        }
                                        unset($cursor['batches'][$i]);
                                }
                        }
                }

                // 1c) Reap in-flight per-SEGMENT batches (tail accelerator, step 3b
                // below creates these). Each segment uses the same batched-chunk
                // technique as a normal archive.
                if (!empty($cursor['segments'])) {
                        foreach ($cursor['segments'] as $i => &$segs) {
                                foreach ($segs as $s => &$seg) {
                                        if (empty($seg['pid'])) {
                                                continue;
                                        }
                                        $alive = trim((string) HostWPIO_FM_Prober::run('kill -0 ' . escapeshellarg((string) $seg['pid']) . ' 2>/dev/null && echo yes', 3));
                                        if ('yes' === $alive) {
                                                continue; // Still running.
                                        }
                                        $seg['pid'] = null;
                                        if (empty($seg['batch']) || !is_array($seg['batch'])) {
                                                continue; // Defensive: nothing to reap.
                                        }
                                        $batch = $seg['batch'];
                                        $batch_err = $seg['path'] . '.batch.err';

                                        foreach ($batch as $entry) {
                                                // $entry['offset']/['end'] are ABSOLUTE positions in
                                                // the whole archive, but $seg['path'] is its own
                                                // file starting at 0. Convert to an offset relative
                                                // to this segment's own file (offset - from).
                                                $expect_bytes = (int) $entry['end'] - (int) $entry['offset'] + 1;
                                                $expect_off_in_seg = (int) $entry['offset'] - (int) $seg['from'];
                                                clearstatcache(true, $entry['path']);
                                                clearstatcache(true, $seg['path']);
                                                $have_before = file_exists($seg['path']) ? filesize($seg['path']) : 0;
                                                $chunk_size = file_exists($entry['path']) ? filesize($entry['path']) : 0;

                                                if ($have_before === $expect_off_in_seg && $chunk_size === $expect_bytes) {
                                                        // phpcs:disable WordPress.WP.AlternativeFunctions
                                                        $out = fopen($seg['path'], 'ab');
                                                        $in = fopen($entry['path'], 'rb');
                                                        if ($out && $in) {
                                                                stream_copy_to_stream($in, $out);
                                                        }
                                                        if ($in) {
                                                                fclose($in);
                                                        }
                                                        if ($out) {
                                                                fclose($out);
                                                        }
                                                        // phpcs:enable
                                                        @unlink($entry['path']); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                                                } elseif ($chunk_size > $expect_bytes) {
                                                        // Oversized chunk = the server/proxy ignored our
                                                        // Range; mark the segment corrupted AND set the
                                                        // no_range flag on the whole archive so the
                                                        // fallback single-stream download uses whole-file
                                                        // mode (no -r flag) instead of retrying ranges.
                                                        $seg['corrupted'] = true;
                                                        $cursor['no_range'][$i] = true;
                                                        @unlink($entry['path']); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                                                        break;
                                                } else {
                                                        break; // Short/missing — stop; discard the rest below.
                                                }
                                        }
                                        foreach ($batch as $entry) {
                                                if (file_exists($entry['path'])) {
                                                        @unlink($entry['path']); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                                                }
                                        }
                                        if (is_readable($batch_err)) {
                                                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                                                $seg_batch_diag = (string) file_get_contents($batch_err);
                                                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                                                @file_put_contents($seg['path'] . '.err', $seg_batch_diag, FILE_APPEND | LOCK_EX);
                                                @unlink($batch_err); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink

                                                // WAF detection for segment downloads — same as the
                                                // archive-level batch reap above.
                                                if (preg_match('/http_code=(401|403)/', $seg_batch_diag, $seg_waf_m)) {
                                                        $cursor['waf_detected'] = time();
                                                        $cursor['waf_cooldown'][$i] = time();

                                                        // Note: the chunk-reap logic above already
                                                        // verifies each chunk's byte count before
                                                        // appending. A 401 error body is caught by
                                                        // the size check. Do NOT delete the segment
                                                        // file — that would discard valid resumed
                                                        // bytes.
                                                }
                                                // Track rate-limit signals for segments.
                                                if (preg_match('/http_code=(429|503)/', $seg_batch_diag)) {
                                                        $cursor['seen_rate_limit'] = true;
                                                }
                                        }
                                        $seg['batch'] = null;
                                }
                                unset($seg);
                        }
                        unset($segs);
                }

                // 2) Verify & finalize any .part that reached full size with no proc.
                foreach ($archives as $i => $archive) {
                        $final = $dl_dir . '/' . str_replace('/', '__', $archive['name']);
                        $part = $final . '.part';
                        if (file_exists($final) || file_exists($final . '.extracted') || isset($cursor['procs'][$i]) || !file_exists($part)) {
                                continue;
                        }
                        clearstatcache(true, $part);
                        if (filesize($part) < (int) $archive['bytes']) {
                                continue; // Will be resumed by a future spawn.
                        }
                        $hash = HostWPIO_FM_Helpers::sha256_file($part);
                        if (!empty($archive['sha256']) && !hash_equals($archive['sha256'], (string) $hash)) {
                                // Read curl's own diagnostic output BEFORE deleting anything
                                // — this file carries curl's view of what it saw for the
                                // transfer (HTTP code, bytes received).
                                $err_path = $part . '.err';
                                $curl_diag = is_readable($err_path) ? trim((string) file_get_contents($err_path)) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                                $diag_suffix = $curl_diag ? ' curl reported: ' . str_replace("\n", ' ', $curl_diag) : ' (no curl diagnostic output captured)';

                                @unlink($part); // phpcs:ignore
                                @unlink($err_path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                                $cursor['fails'][$i] = isset($cursor['fails'][$i]) ? $cursor['fails'][$i] + 1 : 1;
                                // Log every failed attempt, not just the final give-up,
                                // so checksum mismatches leave a trace in the Activity Log.
                                HostWPIO_FM_Logger::log(
                                        $job_dir,
                                        'warn',
                                        sprintf(
                                                'Checksum mismatch on %1$s (attempt %2$d of %3$d) — discarding %4$s and retrying from scratch.%5$s',
                                                $archive['name'],
                                                $cursor['fails'][$i],
                                                HostWPIO_FM_Puller::MAX_RETRIES,
                                                HostWPIO_FM_Helpers::human_bytes((int) $archive['bytes']),
                                                $diag_suffix
                                        )
                                );
                                if ($cursor['fails'][$i] > HostWPIO_FM_Puller::MAX_RETRIES) {
                                        /* translators: %s: archive name, %d: retry count */
                                        return self::result($cursor, $job_dir, $manifest, false, new WP_Error('hostwpio_fm_hash', sprintf(__('Checksum mismatch on %1$s after %2$d attempts.', 'fast-migrate-server-to-server'), $archive['name'], HostWPIO_FM_Puller::MAX_RETRIES)));
                                }
                                continue;
                        }
                        rename($part, $final); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
                        // curl's diagnostic sidecar is only useful for
                        // troubleshooting a failed transfer.
                        @unlink($part . '.err'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                }

                // 3) Spawn: fill free slots with the next incomplete archives.
                // POLITE MODE: one stream max, with a cool-down gap between spawns —
                // strict hosts forgive slow steady clients but blackhole bursts.
                $caps = get_option('hostwpio_fm_dest_caps', array());
                $curl = isset($caps['bin']['curl']) ? $caps['bin']['curl'] : 'curl';
                $polite = !empty($cursor['polite']);
                $batch_size = self::chunks_per_connection();

                // WAF cooldown: when a 401/403 was just seen for an
                // archive, skip spawning its next batch for 15 s so the
                // source's WAF has time to unblock the IP. Per-archive
                // so other archives keep downloading normally.
                $waf_cooldown_secs = 15;
                if ($polite) {
                        $parallel = 1;
                        $gap = (int) apply_filters('hostwpio_fm_polite_spawn_gap', 8);
                        if (!empty($cursor['last_spawn']) && (time() - (int) $cursor['last_spawn']) < $gap) {
                                $parallel = 0; // Cooling down between requests.
                        }
                }
                foreach ($archives as $i => $archive) {
                        if (count($cursor['procs']) >= $parallel) {
                                break;
                        }
                        $final = $dl_dir . '/' . str_replace('/', '__', $archive['name']);
                        if (file_exists($final) || file_exists($final . '.extracted') || isset($cursor['procs'][$i]) || isset($cursor['segments'][$i])) {
                                continue;
                        }
                        $part = $final . '.part';
                        clearstatcache(true, $part);
                        if (file_exists($part) && filesize($part) >= (int) $archive['bytes']) {
                                continue; // Awaiting verification next loop.
                        }


                        // Skip this archive if it was recently WAF-blocked —
                        // the cooldown was set during reap and the WAF needs
                        // time to clear before we retry. Other archives that
                        // aren't blocked continue downloading at full speed.
                        if (
                                !empty($cursor['waf_cooldown'][$i])
                                && (time() - (int) $cursor['waf_cooldown'][$i]) < $waf_cooldown_secs
                        ) {
                                continue;
                        }

                        // NO-RANGE MODE: this source/proxy ignored our Range
                        // header on a previous attempt. Don't request byte ranges
                        // at all — download the whole file in one curl process,
                        // directly to .part. This avoids the infinite loop of
                        // "request chunk → get full file → discard → request chunk".
                        if (!empty($cursor['no_range'][$i])) {
                                // If .part already exists at full size, DON'T delete
                                // it — CASE 2 in the reap loop may have already
                                // renamed a verified full-file chunk to .part. Let
                                // step 2 (verify & finalize) handle it. Deleting a
                                // complete .part here would discard already-verified
                                // data and force a full re-download.
                                clearstatcache(true, $part);
                                $part_size = file_exists($part) ? filesize($part) : 0;
                                if ($part_size >= (int) $archive['bytes']) {
                                        continue; // Already complete; awaiting verification.
                                }
                                // Partial .part from a previous no_range attempt that
                                // got cut off mid-download — can't resume without Range
                                // support, so start fresh.
                                if ($part_size > 0) {
                                        @unlink($part); // phpcs:ignore
                                }
                                $batch_err = $part . '.batch.err';
                                @unlink($batch_err); // phpcs:ignore
                                // Single "chunk" covering the whole file, with the
                                // no_range flag set so spawn_curl_batch omits -r.
                                $whole_batch = array(
                                        array(
                                                'offset' => 0,
                                                'end' => (int) $archive['bytes'] - 1,
                                                'path' => $part, // Download directly to .part
                                                'no_range' => true,
                                        ),
                                );
                                $pid = self::spawn_curl_batch($curl, $key, $transport, $manifest['job_id'], $archive['name'], $whole_batch, $batch_err);
                                if ($pid) {
                                        $cursor['batches'][$i] = $whole_batch;
                                        $cursor['procs'][$i] = $pid;
                                        $cursor['last_spawn'] = time();
                                }
                                continue;
                        }

                        // Request a BATCH of bounded chunks through ONE reused curl
                        // connection — never the whole remaining file in one HTTP
                        // request/response regardless of how large the archive is.
                        $offset = (file_exists($part) ? filesize($part) : 0);
                        $total_bytes = (int) $archive['bytes'];
                        if ($offset >= $total_bytes) {
                                continue; // Nothing left to request; awaiting verification.
                        }
                        $batch = array();
                        $cur = $offset;
                        for ($b = 0; $b < $batch_size && $cur < $total_bytes; $b++) {
                                $chunk_end = min($total_bytes - 1, $cur + HOSTWPIO_FM_MAX_DOWNLOAD_CHUNK_BYTES - 1);
                                $chunk_path = $part . '.chunk' . $b;
                                // A stale chunk file from an aborted earlier tick
                                // can't be trusted; always start from a clean file.
                                @unlink($chunk_path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                                $batch[] = array(
                                        'offset' => $cur,
                                        'end' => $chunk_end,
                                        'path' => $chunk_path,
                                );
                                $cur = $chunk_end + 1;
                        }
                        if (empty($batch)) {
                                continue;
                        }
                        $batch_err = $part . '.batch.err';
                        @unlink($batch_err); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink

                        $pid = self::spawn_curl_batch($curl, $key, $transport, $manifest['job_id'], $archive['name'], $batch, $batch_err);
                        if ($pid) {
                                $cursor['batches'][$i] = $batch;
                                $cursor['procs'][$i] = $pid;
                                $cursor['last_spawn'] = time();
                        }
                }

                // 3b) SEGMENT SPLIT (tail accelerator): if streams sit idle because
                // fewer archives remain than slots, split a big in-flight download
                // into byte-range segments so every stream stays busy. Only for
                // fresh, large files (>=256 MB) with at least 2 idle slots.
                // Every segment downloads its own slice using the same
                // batched-bounded-chunk technique as a normal archive. Disable with:
                //   add_filter( 'hostwpio_fm_disable_tail_accelerator', '__return_true' );
                $tail_accelerator_disabled = (bool) apply_filters('hostwpio_fm_disable_tail_accelerator', false);
                $idle = $parallel - count($cursor['procs']) - count(isset($cursor['segments']) ? $cursor['segments'] : array());
                if (!$tail_accelerator_disabled && !$polite && $idle >= 2 && empty($cursor['segments'])) {
                        foreach ($archives as $i => $archive) {
                                $final = $dl_dir . '/' . str_replace('/', '__', $archive['name']);
                                $part = $final . '.part';
                                $size = (int) $archive['bytes'];
                                // Candidate: not done, not yet meaningfully started, big,
                                // and not already known to ignore byte-range requests OR
                                // already attempted via tail accelerator (prevents re-split loop).
                                // Also skip archives already flagged no_range — segments
                                // require Range support, which this source has shown it
                                // doesn't have for this file.
                                if (file_exists($final) || file_exists($final . '.extracted') || $size < 150 * 1024 * 1024 || !empty($cursor['no_segment'][$i]) || !empty($cursor['tail_split_done'][$i]) || !empty($cursor['no_range'][$i])) {
                                        continue;
                                }
                                clearstatcache(true, $part);
                                $started = file_exists($part) ? filesize($part) : 0;
                                if ($started > $size * 0.3) {
                                        continue; // Too far along; not worth restarting as segments.
                                }

                                // RANGE PROBE: before spending any effort splitting
                                // this big file, verify the source actually honors
                                // HTTP Range requests. A source that ignores Range
                                // would return the FULL file for every segment —
                                // catastrophic bandwidth waste and a stalled tail.
                                // Probe once per file and remember the result.
                                if (empty($cursor['range_probed'][$i])) {
                                        $cursor['range_probed'][$i] = true;
                                        $range_ok = self::probe_range_support($curl, $key, $transport, $manifest['job_id'], $archive['name']);
                                        if ($range_ok) {
                                                $cursor['range_ok'][$i] = true;
                                        } else {
                                                // Range ignored — never split this file.
                                                // Mark no_range so the normal spawn loop
                                                // downloads it whole in one shot.
                                                $cursor['no_range'][$i] = true;
                                                $cursor['no_segment'][$i] = true;
                                                if (empty($cursor['no_range_logged'][$i]) || (time() - (int) $cursor['no_range_logged'][$i]) > 60) {
                                                        $cursor['no_range_logged'][$i] = time();
                                                        HostWPIO_FM_Logger::log(
                                                                $job_dir,
                                                                'warn',
                                                                sprintf(
                                                                        'Source does not honor HTTP Range requests for %1$s — downloading it whole instead of splitting into segments.',
                                                                        $archive['name']
                                                                )
                                                        );
                                                }
                                                continue; // Skip splitting; whole-file path handles it.
                                        }
                                } elseif (empty($cursor['range_ok'][$i])) {
                                        // Already probed and Range is not supported.
                                        continue;
                                }

                                // Kill the single-stream proc for this archive if running.
                                if (isset($cursor['procs'][$i])) {
                                        HostWPIO_FM_Prober::run('kill ' . escapeshellarg((string) $cursor['procs'][$i]) . ' 2>/dev/null', 2);
                                        unset($cursor['procs'][$i]);
                                }
                                @unlink($part); // phpcs:ignore
                                // Clean up the killed proc's batch sidecars and stale batch
                                // record so step 1/1b never reaps chunks for a non-running
                                // process.
                                if (isset($cursor['batches'][$i])) {
                                        foreach ((array) $cursor['batches'][$i] as $entry) {
                                                if (!empty($entry['path']) && file_exists($entry['path'])) {
                                                        @unlink($entry['path']); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                                                }
                                        }
                                        unset($cursor['batches'][$i]);
                                }
                                @unlink($part . '.batch.err'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink

                                $seg_count = min($idle + 1, 4); // The file's own slot + idle ones, max 4 segments.
                                $seg_size = (int) ceil($size / $seg_count);
                                $segs = array();
                                for ($s = 0; $s < $seg_count; $s++) {
                                        $from = $s * $seg_size;
                                        $to = min($size - 1, ($s + 1) * $seg_size - 1);
                                        $seg_path = $part . '.seg' . $s;
                                        $seg_stub = array(
                                                'from' => $from,
                                                'to' => $to,
                                                'path' => $seg_path,
                                        );
                                        $seg_batch = self::build_segment_batch($seg_stub, $batch_size);
                                        $seg_err = $seg_path . '.batch.err';
                                        @unlink($seg_err); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                                        $pid = self::spawn_curl_batch($curl, $key, $transport, $manifest['job_id'], $archive['name'], $seg_batch, $seg_err);
                                        $segs[$s] = array(
                                                'pid' => $pid,
                                                'path' => $seg_path,
                                                'from' => $from,
                                                'to' => $to,
                                                'batch' => $seg_batch,
                                        );
                                }
                                $cursor['segments'][$i] = $segs;
                                $cursor['tail_split_done'][$i] = true; // Prevent re-splitting.
                                break; // One split at a time.
                        }
                }

                // 3b-ii) Keep every segment's OWN batch pipeline fed: once a
                // segment's most recent batch has been reaped (1c, above) and
                // appended, and the segment isn't finished yet, spawn its next
                // batch of bounded chunks over a fresh reused connection. Mirrors
                // the main archive spawn loop (step 3) one level down, per
                // segment instead of per archive.
                if (!empty($cursor['segments'])) {
                        foreach ($cursor['segments'] as $i => &$segs) {
                                foreach ($segs as $s => &$seg) {
                                        if (!empty($seg['pid']) || !empty($seg['corrupted']) || !empty($seg['batch'])) {
                                                continue; // Busy, already broken, or a batch is still being reaped.
                                        }
                                        $next_batch = self::build_segment_batch($seg, $batch_size);
                                        if (empty($next_batch)) {
                                                continue; // This segment is fully downloaded.
                                        }
                                        $seg_err = $seg['path'] . '.batch.err';
                                        @unlink($seg_err); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                                        $seg['pid'] = self::spawn_curl_batch($curl, $key, $transport, $manifest['job_id'], $archives[$i]['name'], $next_batch, $seg_err);
                                        $seg['batch'] = $next_batch;
                                }
                                unset($seg);
                        }
                        unset($segs);
                }

                // 3c) Reassemble finished segment sets → normal .part file.
                if (!empty($cursor['segments'])) {
                        foreach ($cursor['segments'] as $i => $segs) {
                                $all_done = true;
                                $corrupted = false;
                                foreach ($segs as $seg) {
                                        // Set during chunk-reap (step 1c) when a chunk came
                                        // back larger than requested — the server/proxy
                                        // ignored our Range on that chunk.
                                        if (!empty($seg['corrupted'])) {
                                                $corrupted = true;
                                                break;
                                        }
                                        $alive = $seg['pid'] ? trim((string) HostWPIO_FM_Prober::run('kill -0 ' . escapeshellarg((string) $seg['pid']) . ' 2>/dev/null && echo yes', 2)) : '';
                                        clearstatcache(true, $seg['path']);
                                        $want = $seg['to'] - $seg['from'] + 1;
                                        $have = file_exists($seg['path']) ? filesize($seg['path']) : 0;
                                        // Belt-and-suspenders: verify the assembled segment
                                        // file never exceeds $want ("never trust a
                                        // wrong-sized file" posture).
                                        if ($have > $want) {
                                                $corrupted = true;
                                                break;
                                        }
                                        if ('yes' === $alive || $have < $want) {
                                                $all_done = false;
                                                break;
                                        }
                                }

                                if ($corrupted) {
                                        // Kill still-running segment processes, discard
                                        // every segment, and fall back to single-stream
                                        // whole-file download next tick.
                                        foreach ($segs as $seg) {
                                                if (!empty($seg['pid'])) {
                                                        HostWPIO_FM_Prober::run('kill ' . escapeshellarg((string) $seg['pid']) . ' 2>/dev/null', 2);
                                                }
                                                wp_delete_file($seg['path']); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                                        }
                                        unset($cursor['segments'][$i]);
                                        // Remember this archive ignored Range mid-segment so a
                                        // later idle-stream check doesn't re-split it.
                                        $cursor['no_segment'][$i] = true;
                                        continue;
                                }

                                if (!$all_done) {
                                        continue;
                                }
                                // Concatenate segments in order (budget-guarded: ~1 GB/s typical).
                                // Write to a TEMP file (.part.reassembling) and rename only
                                // after verifying the final size so bytes_downloaded() never
                                // sees both segments and .part at the same time.
                                $archive = $archives[$i];
                                $final = $dl_dir . '/' . str_replace('/', '__', $archive['name']);
                                $part = $final . '.part';
                                $tmp = $part . '.reassembling';
                                // phpcs:disable WordPress.WP.AlternativeFunctions
                                $out = fopen($tmp, 'wb');
                                $ok = (bool) $out;
                                foreach ($segs as $seg) {
                                        if (!$ok) {
                                                break;
                                        }
                                        $in = fopen($seg['path'], 'rb');
                                        if (!$in) {
                                                $ok = false;
                                                break;
                                        }
                                        stream_copy_to_stream($in, $out);
                                        fclose($in);
                                }
                                if ($out) {
                                        fclose($out);
                                }
                                // phpcs:enable

                                // Verify the reassembled temp file before committing.
                                clearstatcache(true, $tmp);
                                $tmp_size = file_exists($tmp) ? filesize($tmp) : 0;

                                if (!$ok || $tmp_size !== (int) $archive['bytes']) {
                                        // Reassembly failed or wrong size. Discard the
                                        // temp file AND every segment so the spawn loop
                                        // (step 3) can retry this archive as a fresh
                                        // single-stream download — keeping the segments
                                        // would leave the archive stuck in a retry loop
                                        // (step 3c retries reassembly, spawn loop skips
                                        // archives that still have segments in cursor).
                                        if (file_exists($tmp)) {
                                                wp_delete_file($tmp); // phpcs:ignore
                                        }
                                        foreach ($segs as $seg) {
                                                @unlink($seg['path']); // phpcs:ignore
                                                @unlink($seg['path'] . '.err'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                                        }
                                        unset($cursor['segments'][$i]);
                                        $cursor['no_segment'][$i] = true;
                                        HostWPIO_FM_Logger::log(
                                                $job_dir,
                                                'warn',
                                                sprintf(
                                                        'Tail-accelerator reassembly failed for %1$s (temp size %2$s, expected %3$s) — falling back to single-stream download.',
                                                        $archive['name'],
                                                        HostWPIO_FM_Helpers::human_bytes($tmp_size),
                                                        HostWPIO_FM_Helpers::human_bytes((int) $archive['bytes'])
                                                )
                                        );
                                        continue;
                                }

                                // Atomic commit: unlink segments FIRST, then rename temp → .part.
                                // Segments are unlinked before the rename so bytes_downloaded()
                                // never sees both segments and .part at the same time.
                                foreach ($segs as $seg) {
                                        @unlink($seg['path']); // phpcs:ignore
                                        @unlink($seg['path'] . '.err'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                                }

                                // Rename temp → .part (atomic on same filesystem).
                                if (!@rename($tmp, $part)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
                                        // Rename failed — fall back to copy.
                                        @copy($tmp, $part); // phpcs:ignore
                                        wp_delete_file($tmp); // phpcs:ignore
                                }

                                unset($cursor['segments'][$i]);
                                // Belt-and-suspenders: verify the reassembled file
                                // matches the manifest's expected total before
                                // handing it to the checksum step.
                                clearstatcache(true, $part);
                                if (!$ok || (file_exists($part) && filesize($part) !== (int) $archive['bytes'])) {
                                        $actual_size = file_exists($part) ? filesize($part) : 0;
                                        wp_delete_file($part); // phpcs:ignore — retry whole-file next tick.
                                        $cursor['no_segment'][$i] = true;
                                        HostWPIO_FM_Logger::log(
                                                $job_dir,
                                                'warn',
                                                sprintf(
                                                        'Reassembled .part for %1$s had wrong size (%2$s, expected %3$s) — discarding and falling back to single-stream.',
                                                        $archive['name'],
                                                        HostWPIO_FM_Helpers::human_bytes($actual_size),
                                                        HostWPIO_FM_Helpers::human_bytes((int) $archive['bytes'])
                                                )
                                        );
                                }
                                // Verification happens in step 2 next tick (full-size .part).

                        }
                }

                // 4) Live byte counter for the realtime speed readout (segments included).
                //
                // Segments take priority over .part, never both, to avoid
                // double-counting data during step 3c's reassembly.
                // Each archive is capped at its manifest byte count so a
                // Range-ignoring source or leftover chunk sidecars can never
                // push the counter past 100%.
                // Keep the owner lock's heartbeat alive through the spawn/reap
                // work above so no second worker can reclaim the job mid-pull.
                HostWPIO_FM_State::touch_current_lock();
                $live = 0;
                foreach ($archives as $idx => $archive) {
                        $max = (int) $archive['bytes'];
                        $final = $dl_dir . '/' . str_replace('/', '__', $archive['name']);
                        if (file_exists($final . '.extracted')) {
                                $live += $max;
                        } elseif (file_exists($final)) {
                                $live += min(filesize($final), $max);
                        } elseif (!empty($cursor['segments'][$idx])) {
                                $this_bytes = 0;
                                foreach ($cursor['segments'][$idx] as $seg) {
                                        if (file_exists($seg['path'])) {
                                                $this_bytes += filesize($seg['path']);
                                        }
                                        // Count a segment's own in-flight batch of chunk
                                        // sidecars too, so a tail-accelerated file's speed
                                        // reads smoothly.
                                        $this_bytes += self::sum_chunk_sidecars($seg['path']);
                                }
                                $live += min($this_bytes, $max);
                        } elseif (file_exists($final . '.part.reassembling')) {
                                // Reassembly in progress: count the temp file so
                                // progress doesn't dip during the brief window
                                // between segment deletion and .part rename.
                                $live += min(filesize($final . '.part.reassembling'), $max);
                        } elseif (file_exists($final . '.part')) {
                                $this_bytes = filesize($final . '.part');
                                // Count every in-progress .chunkN sidecar's current
                                // size too, so progress reads smoothly during a batch.
                                $this_bytes += self::sum_chunk_sidecars($final . '.part');
                                $live += min($this_bytes, $max);
                        }
                }
                @file_put_contents( // phpcs:ignore
                        trailingslashit($job_dir) . 'live-bytes.json',
                        wp_json_encode(array('bytes' => $live, 't' => microtime(true)))
                );

                // 5) Done? Cursor must point to the FIRST INCOMPLETE archive,
                // not the done-count. Streams can finish out of manifest order;
                // using the count as the cursor lets a later sequential fallback
                // walk past a gap and claim completion while a file is still
                // missing on disk.
                $done_count = 0;
                $first_incomplete = $total;
                foreach ($archives as $i => $archive) {
                        $f = $dl_dir . '/' . str_replace('/', '__', $archive['name']);
                        if (file_exists($f) || file_exists($f . '.extracted')) {
                                $done_count++;
                        } elseif ($first_incomplete === $total) {
                                $first_incomplete = $i;
                        }
                }
                $cursor['index'] = $first_incomplete;

                // Count every in-flight segment across every archive too (not
                // just top-level archive procs) so the stream label matches what's
                // actually happening on the wire.
                $stream_count = count($cursor['procs']);
                foreach ((isset($cursor['segments']) ? $cursor['segments'] : array()) as $segs) {
                        foreach ($segs as $seg) {
                                if (!empty($seg['pid'])) {
                                        $stream_count++;
                                }
                        }
                }

                return self::result($cursor, $job_dir, $manifest, ($done_count >= $total), null, sprintf(
                        /* translators: 1: streams 2: done 3: total */
                        __('Transferring with %1$d native streams — %2$d of %3$d archives complete', 'fast-migrate-server-to-server'),
                        max(1, $stream_count),
                        $done_count,
                        $total
                ));
        }

        /**
         * Sum the current size of every in-progress ".chunkN" sidecar file
         * for a given base path. Used by the live-progress counters.
         *
         * @param string $base_path Base path (".part" or segment path).
         * @return int
         */
        private static function sum_chunk_sidecars($base_path)
        {
                $sum = 0;
                $files = glob($base_path . '.chunk*') ?: array();
                foreach ($files as $f) {
                        // Chunk sidecars are named "$base.chunk0", "$base.chunk1", ...
                        // — the diagnostics file "$base.batch.err" deliberately does
                        // not match this glob, so no .err filtering is needed.
                        $sum += filesize($f);
                }
                return $sum;
        }

        /**
         * Compute the next batch of bounded chunk ranges still needed for a
         * tail-accelerator segment (or an empty array if that segment is
         * already fully downloaded).
         *
         * @param array $seg        { from: int, to: int, path: string }.
         * @param int   $batch_size Max chunks to include in this batch.
         * @return array List of { offset, end, path }.
         */
        private static function build_segment_batch($seg, $batch_size)
        {
                clearstatcache(true, $seg['path']);
                $have = file_exists($seg['path']) ? filesize($seg['path']) : 0;
                $want = (int) $seg['to'] - (int) $seg['from'] + 1;
                if ($have >= $want) {
                        return array();
                }
                $offset = (int) $seg['from'] + $have;
                $entries = array();
                $b = 0;
                while ($b < $batch_size && $offset <= (int) $seg['to']) {
                        $end = min((int) $seg['to'], $offset + HOSTWPIO_FM_MAX_DOWNLOAD_CHUNK_BYTES - 1);
                        $path = $seg['path'] . '.chunk' . $b;
                        // A stale chunk file from an aborted earlier tick can't be
                        // trusted; always start each new chunk from a clean file.
                        @unlink($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                        $entries[] = array(
                                'offset' => $offset,
                                'end' => $end,
                                'path' => $path,
                        );
                        $offset = $end + 1;
                        $b++;
                }
                return $entries;
        }

        /**
         * Spawn ONE background curl process that requests a whole BATCH of
         * bounded byte ranges, chained together with curl's own "--next" so
         * every range reuses the SAME underlying TCP/TLS connection.
         *
         * Per-transfer options (--http1.1, -w, -H, -r) are NOT global across
         * "--next", so they are deliberately repeated for every range. Each
         * range's output file (checked at reap time) is the only reliable
         * per-range success signal.
         *
         * @param string $curl      Curl binary path.
         * @param array  $key       Key payload.
         * @param string|null $transport rest|ajax.
         * @param string $job_id    Source job id.
         * @param string $file      Manifest file name.
         * @param array  $batch     List of { offset, end, path }.
         * @param string $err_path  Shared diagnostics file for the WHOLE batch.
         * @return int|null PID, or null if the batch was empty or spawn failed.
         */
        private static function spawn_curl_batch($curl, $key, $transport, $job_id, $file, array $batch, $err_path)
        {
                if (empty($batch)) {
                        return null;
                }
                $base = untrailingslashit($key['u']);
                $segments = array();
                foreach ($batch as $entry) {
                        // Cache-bust EVERY range in the batch with its OWN fresh
                        // nonce: a caching layer keying on URL alone could serve
                        // one range's response to another. A fresh nonce per range
                        // also satisfies the source's replay guard.
                        $args = HostWPIO_FM_Remote::cache_bust(
                                array(
                                        'job' => $job_id,
                                        'file' => $file,
                                )
                        );
                        $headers = HostWPIO_FM_Keys::sign_request($key, 'GET', '/download', HostWPIO_FM_Remote::canonical_query($args));
                        // Use the source's own ajax_url (sent via admin_url() on
                        // the source side during handshake — respects non-standard
                        // wp-admin locations). No fallback: if the handshake hasn't
                        // provided the source's ajax_url yet, skip the ajax transport
                        // and rely on the REST transport instead.
                        $ajax_url = !empty($key['ajax_url']) ? $key['ajax_url'] : '';
                        $url = ('ajax' === $transport)
                                ? add_query_arg(array_merge(array('action' => 'hostwpio_fm_api', 'route' => 'download'), array_map('rawurlencode', $args)), $ajax_url)
                                : add_query_arg(array_map('rawurlencode', $args), $base . '/wp-json/hostwpio-fm/v1/download');

                        // Deliberately NO --retry: this class has its own retry
                        // logic (MAX_RETRIES) one level up.
                        //
                        // --http1.1 forces HTTP/1.1 (avoids curl error 92 with HTTP/2
                        // streams); repeated per range since it is not global across
                        // --next.
                        //
                        // -w appends per-range diagnostics (http_code, size_download,
                        // speed_download) to the shared diagnostics file; also
                        // repeated per range.
                        $seg = '-sS --http1.1 --speed-limit 1024 --speed-time 30'
                                . ' --connect-timeout 15 --max-redirs 3 -L'
                                . ' -w ' . escapeshellarg('\ncurl-diag: http_code=%{http_code} size_download=%{size_download} speed=%{speed_download}\n');
                        // NO-RANGE mode: omit the -r flag entirely so curl
                        // downloads the whole file in one shot. Used when the
                        // source/proxy has shown it ignores Range headers.
                        if (empty($entry['no_range'])) {
                                $seg .= ' -r ' . escapeshellarg($entry['offset'] . '-' . $entry['end']);
                        }
                        foreach ($headers as $hk => $hv) {
                                $seg .= ' -H ' . escapeshellarg($hk . ': ' . $hv);
                        }
                        $seg .= ' -o ' . escapeshellarg($entry['path']) . ' ' . escapeshellarg($url);
                        $segments[] = $seg;
                }

                $cmd = escapeshellarg($curl) . ' ' . implode(' --next ', $segments)
                        . ' >>' . escapeshellarg($err_path) . ' 2>&1 & echo $!';

                $pid = trim((string) HostWPIO_FM_Prober::run($cmd, 5));
                return ($pid && ctype_digit($pid)) ? (int) $pid : null;
        }

        /**
         * Probe whether the source honors HTTP Range requests for a given
         * archive, WITHOUT downloading the whole file.
         *
         * Some sources/proxies ignore the Range header and respond with the
         * full file (200) instead of a partial (206). Splitting such a file
         * into byte-range segments is catastrophic: every segment re-downloads
         * the ENTIRE file, wasting huge bandwidth and stalling the tail. This
         * probe requests a single 1-byte range with a tight max-filesize, so a
         * Range-ignoring source is detected immediately (curl aborts after a
         * few KB of the full response) instead of after multiple full-file
         * downloads.
         *
         * @param string      $curl      Curl binary path.
         * @param array       $key       Key payload.
         * @param string|null $transport rest|ajax.
         * @param string      $job_id    Source job id.
         * @param string      $file      Manifest file name.
         * @return bool True if the source returned 206 (Range honored).
         */
        private static function probe_range_support($curl, $key, $transport, $job_id, $file)
        {
                $base = untrailingslashit($key['u']);
                $args = HostWPIO_FM_Remote::cache_bust(array('job' => $job_id, 'file' => $file));
                $headers = HostWPIO_FM_Keys::sign_request($key, 'GET', '/download', HostWPIO_FM_Remote::canonical_query($args));
                $ajax_url = !empty($key['ajax_url']) ? $key['ajax_url'] : '';
                $url = ('ajax' === $transport)
                        ? add_query_arg(array_merge(array('action' => 'hostwpio_fm_api', 'route' => 'download'), array_map('rawurlencode', $args)), $ajax_url)
                        : add_query_arg(array_map('rawurlencode', $args), $base . '/wp-json/hostwpio-fm/v1/download');

                // Request bytes 0-0 (1 byte). If the source honors Range it
                // returns HTTP 206 with ~1 byte; if it ignores Range it returns
                // 200 with the full file — but --max-filesize 2048 makes curl
                // abort after ~2KB, so we never download the whole thing.
                $header_flags = '';
                foreach ($headers as $hk => $hv) {
                        $header_flags .= ' -H ' . escapeshellarg($hk . ': ' . $hv);
                }
                $cmd = escapeshellarg($curl)
                        . ' -sS --http1.1 -r 0-0 --max-filesize 2048 --max-time 8'
                        . ' -o /dev/null -w "%{http_code}"'
                        . $header_flags
                        . ' ' . escapeshellarg($url);
                $code = trim((string) HostWPIO_FM_Prober::run($cmd, 12));
                return '206' === $code;
        }

        /**
         * Kill any curl processes this job spawned (abort path).
         *
         * @param array $cursor Pull cursor.
         */
        public static function kill_all($cursor)
        {
                foreach ((array) (isset($cursor['procs']) ? $cursor['procs'] : array()) as $pid) {
                        HostWPIO_FM_Prober::run('kill ' . escapeshellarg((string) $pid) . ' 2>/dev/null', 2);
                }
                foreach ((array) (isset($cursor['segments']) ? $cursor['segments'] : array()) as $segs) {
                        foreach ($segs as $seg) {
                                if (!empty($seg['pid'])) {
                                        HostWPIO_FM_Prober::run('kill ' . escapeshellarg((string) $seg['pid']) . ' 2>/dev/null', 2);
                                }
                        }
                }
        }

        /**
         * Build the standard result array.
         *
         * @param array         $cursor   Cursor.
         * @param string        $job_dir  Job dir.
         * @param array         $manifest Manifest.
         * @param bool          $complete Complete flag.
         * @param WP_Error|null $error    Error.
         * @param string        $label    Label.
         * @return array
         */
        private static function result($cursor, $job_dir, $manifest, $complete, $error = null, $label = '')
        {
                // Count completed archives for the heartbeat label.
                $dl_dir = trailingslashit($job_dir) . 'archives';
                $done_count = 0;
                foreach ($manifest['archives'] as $archive) {
                        $f = $dl_dir . '/' . str_replace('/', '__', $archive['name']);
                        if (file_exists($f) || file_exists($f . '.extracted')) {
                                $done_count++;
                        }
                }
                return array(
                        'cursor' => $cursor,
                        'complete' => $complete,
                        'bytes_done' => HostWPIO_FM_Puller::bytes_downloaded($job_dir, $manifest),
                        'done_count' => $done_count,
                        'error' => $error,
                        'label' => $label,
                );
        }
}
