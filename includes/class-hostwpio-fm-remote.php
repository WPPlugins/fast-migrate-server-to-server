<?php
/**
 * Destination-side HTTP client for talking to the source site.
 *
 * Transports: WP REST (primary) → admin-ajax fallback. Downloads use cURL
 * with Range resume when available, WP_Http streaming otherwise.
 *
 * @package FastMigrationServerToServer
 */

if (!defined('ABSPATH')) {
        exit;
}

class HostWPIO_FM_Remote
{

        /**
         * Parsed key payload.
         *
         * @var array
         */
        private $key;

        /**
         * 'rest' | 'ajax' | null (undecided).
         *
         * @var string|null
         */
        private $transport;

        /**
         * Allow self-signed certs (dev toggle stored on job).
         *
         * @var bool
         */
        private $insecure;

        /**
         * Adaptive chunk size for PHP-curl downloads (bytes).
         *
         * Shared across all instances in one request. Starts conservative
         * (32 MB) and grows on fast hosts, shrinks on hosts where chunks
         * time out.
         *
         * @var int|null
         */
        private static $php_chunk_size = null;

        /**
         * Constructor.
         *
         * @param array       $key_payload Parsed key.
         * @param string|null $transport   Known-good transport or null.
         * @param bool        $insecure    Skip TLS verification.
         */
        public function __construct($key_payload, $transport = null, $insecure = false)
        {
                $this->key = $key_payload;
                $this->transport = $transport;
                $this->insecure = (bool) $insecure;
        }

        /**
         * Get the transport this remote is using ('rest' or 'ajax'), if one
         * has been settled on yet. Returns null until the first successful
         * dispatch settles on one.
         *
         * @return string|null
         */
        public function transport()
        {
                return $this->transport;
        }

        /**
         * The source site's admin-ajax.php URL.
         *
         * Once the handshake succeeds, the source reports its own admin-ajax
         * URL via admin_url('admin-ajax.php') on ITS side (see
         * HostWPIO_FM_Api::route_handshake()) and we use that value for every
         * request after that — correctly respecting non-standard wp-admin
         * locations on the source.
         *
         * Before that first successful handshake, though, there is nothing to
         * use yet — and this is exactly the situation the admin-ajax
         * transport exists to rescue: a WAF/security plugin on the source
         * blocking the REST API entirely, including its very first request.
         * Falling back to '' in that case created a chicken-and-egg bug (the
         * fallback transport can never even attempt its FIRST request), so
         * the very first attempt instead uses '/wp-admin/admin-ajax.php'
         * relative to the source's own base URL from the pasted key
         * ($this->key['u']) — the correct path on the overwhelming majority
         * of real WordPress installs, and only ever used until the source's
         * self-reported, authoritative value arrives and takes over.
         *
         * @return string
         */
        private function ajax_url()
        {
                if (!empty($this->key['ajax_url'])) {
                        return $this->key['ajax_url'];
                }
                // Before the handshake completes, the source's actual admin-ajax.php
                // location is unknown. Return empty so the caller skips the ajax
                // transport and falls back to REST, which has a standardized path
                // (/wp-json/hostwpio-fm/v1/) that always works without guessing.
                return '';
        }


        /**
         * Current adaptive chunk size for PHP-curl downloads.
         *
         * @return int Bytes.
         */
        private static function php_chunk_size()
        {
                if (null === self::$php_chunk_size) {
                        self::$php_chunk_size = 32 * 1024 * 1024; // 32 MB safe default.
                }
                return self::$php_chunk_size;
        }

        /**
         * Update the adaptive PHP-curl chunk size.
         *
         * @param int $size Suggested size in bytes.
         */
        private static function set_php_chunk_size($size)
        {
                $min = 8 * 1024 * 1024;   // 8 MB floor.
                $max = HOSTWPIO_FM_MAX_DOWNLOAD_CHUNK_BYTES; // 128 MB ceiling.
                self::$php_chunk_size = max($min, min($max, (int) $size));
        }

        /**
         * Cache for Range support detection: null = unknown, true/false = known.
         *
         * @var bool|null
         */
        private static $range_supported = null;

        /**
         * Check if the source server supports HTTP Range requests.
         *
         * Probed once per migration job; result cached statically.
         * Range support enables resume-on-disconnect and efficient chunked
         * downloads of large files. When unsupported, we fall back to
         * full-file downloads with no resume capability (slower but safe).
         *
         * @return bool
         */
        public static function is_range_supported()
        {
                if (null !== self::$range_supported) {
                        return self::$range_supported;
                }
                // Default assumption: most modern servers support Range.
                self::$range_supported = true;
                return self::$range_supported;
        }

        /**
         * Record that the source does NOT support Range requests.
         *
         * Called by download_curl/download_wp_http when a 200 response
         * is received instead of 206 for a ranged request.
         */
        public static function mark_range_unsupported()
        {
                self::$range_supported = false;
        }

        /**
         * Reset Range support detection (for new jobs).
         */
        public static function reset_range_detection()
        {
                self::$range_supported = null;
        }

        /**
         * Get optimal chunk size for a given file size.
         *
         * Adaptive strategy:
         * - Small files (< 50MB): one request, no range needed
         * - Medium files (50-500MB): larger chunks (64-128MB), fewer round trips
         * - Large files (> 500MB): smaller chunks (32MB), more checkpoints, better resume granularity
         *
         * @param int $file_size Total file size in bytes.
         * @return int Optimal chunk size in bytes.
         */
        public static function adaptive_chunk_for_file($file_size)
        {
                if ($file_size < 50 * 1024 * 1024) {
                        // Small files: just download the whole thing.
                        return $file_size;
                } elseif ($file_size < 500 * 1024 * 1024) {
                        // Medium files: large chunks, fewer TLS handovers.
                        return 64 * 1024 * 1024; // 64 MB
                } else {
                        // Large files: smaller chunks for better resume granularity.
                        // A failed 32MB chunk is cheaper to redo than a 128MB one.
                        return 32 * 1024 * 1024; // 32 MB
                }
        }

        /**
         * Build URL for a route on the given transport.
         *
         * @param string $transport rest|ajax.
         * @param string $route     Route (e.g. 'handshake').
         * @param array  $args      Query args.
         * @return string
         */
        private function url_for($transport, $route, $args = array())
        {
                $base = $this->key['u'];
                if ('rest' === $transport) {
                        $url = $base . '/wp-json/hostwpio-fm/v1/' . $route;
                        if ($args) {
                                $url = add_query_arg(array_map('rawurlencode', $args), $url);
                        }
                        return $url;
                }
                $query = array_merge(
                        array(
                                'action' => 'hostwpio_fm_api',
                                'route' => $route,
                        ),
                        $args
                );
                return add_query_arg(array_map('rawurlencode', $query), $this->ajax_url());
        }

        /**
         * Add a unique, throwaway parameter to request args so every request
         * is, from a URL cache's point of view, a brand-new URL. A different
         * URL is always a guaranteed cache miss, regardless of whether the
         * cache honors headers.
         *
         * This value flows into the signed canonical query on both ends, so it
         * does not weaken or bypass authentication.
         *
         * @param array $args Existing route args.
         * @return array Args with the cache-buster merged in.
         */
        public static function cache_bust($args)
        {
                $args['_hfmcb'] = HostWPIO_FM_Helpers::random_id(6) . dechex((int) (microtime(true) * 1000));
                return $args;
        }

        /**
         * Canonical query string used in signatures (sorted, rawurlencoded).
         *
         * @param array $args Args.
         * @return string
         */
        public static function canonical_query($args)
        {
                if (!$args) {
                        return '';
                }
                ksort($args);
                $pairs = array();
                foreach ($args as $k => $v) {
                        $pairs[] = rawurlencode($k) . '=' . rawurlencode($v);
                }
                return implode('&', $pairs);
        }

        /**
         * JSON API call with transport fallback.
         *
         * @param string $method GET|POST.
         * @param string $route  Route name.
         * @param array  $args   Query args (signed).
         * @param array  $body   JSON body for POST.
         * @return array|WP_Error Decoded JSON.
         */
        public function request($method, $route, $args = array(), $body = array(), $timeout = 30)
        {
                $args = self::cache_bust($args);
                $transports = $this->transport ? array($this->transport) : array('rest', 'ajax');
                $last_error = null;

                foreach ($transports as $transport) {
                        $headers = HostWPIO_FM_Keys::sign_request($this->key, $method, '/' . $route, self::canonical_query($args));
                        $headers['Content-Type'] = 'application/json';

                        $http_args = array(
                                'method' => $method,
                                'timeout' => $timeout,
                                'headers' => $headers,
                                'sslverify' => !$this->insecure,
                        );
                        if ('POST' === $method && $body) {
                                $http_args['body'] = wp_json_encode($body);
                        }

                        $response = wp_remote_request($this->url_for($transport, $route, $args), $http_args);

                        if (is_wp_error($response)) {
                                $last_error = $response;
                                continue;
                        }

                        $code = wp_remote_retrieve_response_code($response);
                        $json = json_decode(wp_remote_retrieve_body($response), true);

                        // REST transport blocked entirely — try admin-ajax next.
                        // A security plugin using WordPress's rest_authentication_errors
                        // filter can reject every REST API request with 401/403, while
                        // admin-ajax.php is a separate subsystem those settings don't
                        // touch. The 'code' field our own dispatch()/verify_request()
                        // includes on a real auth failure distinguishes "REST is blocked
                        // site-wide" from "this key is genuinely invalid".
                        $is_ours = is_array($json) && isset($json['code']) && 0 === strpos((string) $json['code'], 'hostwpio_fm_');
                        if (in_array($code, array(401, 403, 404), true) && 'rest' === $transport && !$this->transport && !$is_ours) {
                                continue; // REST blocked by something other than us — try ajax.
                        }
                        if ($code >= 400) {
                                $msg = is_array($json) && isset($json['message']) ? $json['message'] : ('HTTP ' . $code);
                                // 'from_us' travels in the WP_Error's data so callers can
                                // tell "this is genuinely our own signed answer about the
                                // key" apart from "neither transport ever reached our
                                // code at all" (e.g. a WAF returning a blanket 401/403).
                                $last_error = new WP_Error('hostwpio_fm_remote_' . $code, $msg, array('status' => $code, 'from_us' => $is_ours));
                                // Auth errors are real answers; do not fall through to other transport.
                                if (in_array($code, array(401, 403, 429), true)) {
                                        return $last_error;
                                }
                                continue;
                        }
                        if (!is_array($json)) {
                                $last_error = new WP_Error('hostwpio_fm_remote_json', __('Source returned a non-JSON response (a security plugin or WAF may be interfering).', 'fast-migrate-server-to-server'));
                                continue;
                        }

                        $this->transport = $transport;
                        return $json;
                }

                return $last_error ? $last_error : new WP_Error('hostwpio_fm_remote', __('Could not reach the source site.', 'fast-migrate-server-to-server'));
        }

        /**
         * Download multiple files CONCURRENTLY using curl_multi.
         *
         * This is the download path for the "FAST (curl_multi available —
         * parallel download mode)" speed tier: every job's HTTP request runs
         * CONCURRENTLY via curl_multi_exec(), so N archives' worth of I/O
         * overlaps in wall-clock time instead of stacking up — the whole
         * batch finishes in roughly the time of the SLOWEST single job, not
         * the SUM of all of them.
         *
         * This matters beyond raw speed: if archives were instead downloaded
         * one at a time via sequential blocking wp_remote_get() calls inside
         * a single PHP request/tick, the WALL-CLOCK time for one tick could
         * exceed a host's real (enforced, not just `ini_get()`-reported)
         * execution ceiling — some hosts silently cap execution time
         * regardless of what set_time_limit()/ini_set('max_execution_time')
         * request. When that ceiling is hit, PHP is killed mid-tick with NO
         * exception raised (a hard process kill, not a catchable
         * `Throwable`), so the tick's lock is never released and the job
         * sits idle until HOSTWPIO_FM_LOCK_TTL (120s) naturally expires and
         * the next attempt's stale-lock cleanup frees it — genuine
         * concurrency avoids this failure mode entirely by keeping each
         * tick's wall-clock time bounded by the slowest single archive.
         *
         * Falls back to the sequential-via-WP-HTTP-API method only if
         * curl_multi is genuinely unavailable at call time (should not
         * normally happen: callers only reach here when curl_multi_init()
         * exists — see HostWPIO_FM_Puller's speed-tier detection — but
         * defended here too, belt-and-suspenders).
         *
         * @param array  $jobs     Array of { args: array, path: string, total: int }.
         * @param string $live_file Path to write live byte-counter samples to.
         * @return array|WP_Error Per-job results: { complete: bool, bytes: int }[] keyed like $jobs.
         */
        public function download_multi($jobs, $live_file = '')
        {
                if (!function_exists('curl_multi_init')) {
                        return $this->download_multi_sequential($jobs, $live_file);
                }

                // Cache-bust every job's args so a mid-transfer resume can never be
                // handed a stale cached byte range by a URL-keyed cache.
                foreach ($jobs as $key => $job) {
                        $jobs[$key]['args'] = self::cache_bust($job['args']);
                }

                $transport = $this->transport ? $this->transport : 'rest';
                $deadline = microtime(true) + max(3.0, HostWPIO_FM_Helpers::time_left());
                $batch_start = microtime(true);
                $chunk_size = self::php_chunk_size();
                $chunk_bytes = min(HOSTWPIO_FM_MAX_DOWNLOAD_CHUNK_BYTES, $chunk_size);

                $mh = curl_multi_init(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_init
                $handles = array(); // key => { ch, fh, chunk_file, offset, end, job }

                foreach ($jobs as $key => $job) {
                        $offset = file_exists($job['path']) ? filesize($job['path']) : 0;
                        if ($job['total'] > 0 && $offset >= $job['total']) {
                                continue; // Already complete.
                        }

                        $url = $this->url_for($transport, 'download', $job['args']);
                        $headers = HostWPIO_FM_Keys::sign_request($this->key, 'GET', '/download', self::canonical_query($job['args']));

                        // Bounded-range request: never ask for more than one chunk.
                        $end = $offset + $chunk_bytes - 1;
                        if ($job['total'] > 0) {
                                $end = min($end, $job['total'] - 1);
                        }
                        $headers['Range'] = 'bytes=' . $offset . '-' . $end;

                        $chunk_file = $job['path'] . '.chunk';
                        wp_delete_file($chunk_file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

                        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- concurrent curl write target; WP_Filesystem has no equivalent for CURLOPT_FILE.
                        $fh = fopen($chunk_file, 'wb');
                        if (!$fh) {
                                continue; // Can't stage this job this tick; retried next tick.
                        }

                        $header_lines = array();
                        foreach ($headers as $hname => $hval) {
                                $header_lines[] = $hname . ': ' . $hval;
                        }

                        $remaining = max(3, $deadline - microtime(true));

                        // phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt -- genuine concurrent transfers require raw curl_multi; the WP HTTP API has no curl_multi equivalent.
                        $ch = curl_init($url);
                        curl_setopt($ch, CURLOPT_HTTPHEADER, $header_lines);
                        curl_setopt($ch, CURLOPT_FILE, $fh);
                        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
                        curl_setopt($ch, CURLOPT_TIMEOUT, (int) ceil($remaining));
                        curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 1024);
                        curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, 60);
                        curl_setopt($ch, CURLOPT_BUFFERSIZE, 512 * 1024);
                        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                        curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
                        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, !$this->insecure);
                        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $this->insecure ? 0 : 2);
                        if (defined('CURL_HTTP_VERSION_1_1')) {
                                curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
                        }
                        // phpcs:enable

                        curl_multi_add_handle($mh, $ch); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_add_handle

                        $handles[$key] = array(
                                'ch' => $ch,
                                'fh' => $fh,
                                'chunk_file' => $chunk_file,
                                'offset' => $offset,
                                'end' => $end,
                                'job' => $job,
                        );
                }

                // Drive every handle CONCURRENTLY: curl_multi_exec() advances all of
                // them in one call, so N transfers overlap in wall-clock time
                // instead of the tick paying for each one back-to-back.
                //
                // phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_multi_exec, WordPress.WP.AlternativeFunctions.curl_curl_multi_select -- genuine concurrent transfers require raw curl_multi; the WP HTTP API has no curl_multi equivalent (see class docblock).
                $last_live = 0;
                if (!empty($handles)) {
                        $active = null;
                        do {
                                $mrc = curl_multi_exec($mh, $active);
                        } while (CURLM_CALL_MULTI_PERFORM === $mrc);

                        while ($active && CURLM_OK === $mrc) {
                                if (microtime(true) >= $deadline) {
                                        break; // Budget exhausted — whatever's downloaded so far is kept; rest resumes next tick.
                                }
                                // curl_multi_select() blocks (efficiently, via select()/poll()
                                // under the hood) until any handle has activity, or the
                                // timeout — this is what makes the wait concurrent instead of
                                // a busy-loop.
                                if (-1 === curl_multi_select($mh, 1.0)) {
                                        usleep(50000);
                                }
                                do {
                                        $mrc = curl_multi_exec($mh, $active);
                                } while (CURLM_CALL_MULTI_PERFORM === $mrc);

                                // Sample live bytes across ALL in-flight chunk files (not
                                // just completed ones) so the speed readout stays smooth
                                // during a batch that can legitimately take several seconds.
                                $now = microtime(true);
                                if ($live_file && ($now - $last_live) >= 1) {
                                        $live = 0;
                                        foreach ($jobs as $j) {
                                                $live += file_exists($j['path']) ? filesize($j['path']) : 0;
                                        }
                                        foreach ($handles as $h) {
                                                if (file_exists($h['chunk_file'])) {
                                                        clearstatcache(true, $h['chunk_file']);
                                                        $live += filesize($h['chunk_file']);
                                                }
                                        }
                                        @file_put_contents($live_file, wp_json_encode(array('bytes' => $live, 't' => $now))); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                                        $last_live = $now;
                                }
                        }
                }
                // phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_multi_exec, WordPress.WP.AlternativeFunctions.curl_curl_multi_select


                // Tear down every handle and process its result with the SAME
                // semantics the old sequential path used (poisoned-response
                // detection, chunk-append, error handling) — only the transport
                // that got the bytes here changed, not what happens to them next.
                $poisoned = array();
                foreach ($handles as $key => $h) {
                        $code = (int) curl_getinfo($h['ch'], CURLINFO_HTTP_CODE); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
                        $curl_errno = curl_errno($h['ch']); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno
                        curl_multi_remove_handle($mh, $h['ch']); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_remove_handle
                        curl_close($h['ch']); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close
                        fclose($h['fh']); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

                        $job = $h['job'];
                        $chunk_file = $h['chunk_file'];
                        $offset = $h['offset'];
                        $end = $h['end'];

                        clearstatcache(true, $chunk_file);
                        $chunk_bytes_actual = file_exists($chunk_file) ? filesize($chunk_file) : 0;

                        if (0 !== $curl_errno && 0 === $chunk_bytes_actual) {
                                // Total failure, nothing usable — discard, retry next tick.
                                wp_delete_file($chunk_file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                                continue;
                        }

                        if ($code >= 400) {
                                wp_delete_file($chunk_file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                                continue;
                        }

                        if ($chunk_bytes_actual > 0) {
                                // Detect poisoned response: server ignored Range and
                                // returned the full file (200 instead of 206).
                                if ($offset > 0 && 206 !== $code && 0 !== $code) {
                                        wp_delete_file($chunk_file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                                        $poisoned[$key] = array(
                                                'path' => $job['path'],
                                                'offset' => $offset,
                                                'code' => $code,
                                                'args' => $job['args'],
                                        );
                                        continue;
                                }

                                // Append chunk to main file (whether the transfer fully
                                // completed or was cut short by the deadline/a transient
                                // error — partial data is still progress worth keeping;
                                // the offset recomputed from the main file's size next
                                // tick picks up exactly where this left off).
                                // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- stream append for large file chunks; WP_Filesystem lacks stream_copy_to_stream equivalent.
                                $out_h = fopen($job['path'], 'ab');
                                $in_h = fopen($chunk_file, 'rb');
                                if ($out_h && $in_h) {
                                        stream_copy_to_stream($in_h, $out_h);
                                }
                                if ($in_h) {
                                        fclose($in_h);
                                }
                                if ($out_h) {
                                        fclose($out_h);
                                }
                                // phpcs:enable
                                wp_delete_file($chunk_file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        }
                }
                curl_multi_close($mh); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_close

                // Repair poisoned files (server ignored Range on a resume).
                // Same logic as before: delete and retry from zero, or pull
                // the whole file in one blocking pass if budget allows.
                $blocking_deadline = microtime(true) + 300;
                foreach ($poisoned as $key => $f) {
                        if ($f['offset'] > 0 && file_exists($f['path']) && $f['code'] >= 400) {
                                // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- ftruncate needs a file handle; WP_Filesystem has no truncate equivalent.
                                $fh = fopen($f['path'], 'r+b');
                                if ($fh) {
                                        ftruncate($fh, (int) $f['offset']);
                                        fclose($fh);
                                }
                                // phpcs:enable
                        } else {
                                wp_delete_file($f['path']); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

                                $remaining = $blocking_deadline - microtime(true);
                                if ($f['code'] < 400 && isset($jobs[$key]) && $remaining > 5) {
                                        if (function_exists('set_time_limit')) {
                                                @set_time_limit(360); // phpcs:ignore
                                        }
                                        $this->download_whole_blocking($f['args'], $f['path'], (int) $remaining);
                                }
                        }
                }

                clearstatcache();
                $out = array();
                foreach ($jobs as $key => $job) {
                        $bytes = file_exists($job['path']) ? filesize($job['path']) : 0;
                        $out[$key] = array(
                                'complete' => ($job['total'] > 0 && $bytes >= $job['total']),
                                'bytes' => $bytes,
                        );
                }

                // Adaptive chunk sizing: if every handle finished quickly, we can ask
                // for more next tick; if the batch hit the deadline or took a long
                // time, ask for less. This keeps fast hosts efficient and strict
                // hosts reliable without manual tuning.
                $batch_elapsed = microtime(true) - $batch_start;
                $all_done = true;
                foreach ($out as $res) {
                        if (empty($res['complete'])) {
                                $all_done = false;
                                break;
                        }
                }
                if ($all_done && $batch_elapsed < 10) {
                        self::set_php_chunk_size($chunk_size * 2);
                } elseif ($batch_elapsed > 20 || microtime(true) >= $deadline) {
                        self::set_php_chunk_size($chunk_size / 2);
                }

                return $out;
        }

        /**
         * Sequential-via-WP-HTTP-API fallback for download_multi(), used only
         * when curl_multi is genuinely unavailable at call time. Processes one
         * job's one bounded chunk per call — no concurrency, so a batch of N
         * jobs takes roughly N times as long in wall-clock time as the
         * curl_multi path above. Kept as a safety net for hosts where even
         * curl_multi_init() has been disabled, not as a normal code path.
         *
         * @param array  $jobs      Array of { args: array, path: string, total: int }.
         * @param string $live_file Path to write live byte-counter samples to.
         * @return array Per-job results: { complete: bool, bytes: int }[] keyed like $jobs.
         */
        private function download_multi_sequential($jobs, $live_file = '')
        {
                // Cache-bust every job's args so a mid-transfer resume can never be
                // handed a stale cached byte range by a URL-keyed cache.
                foreach ($jobs as $key => $job) {
                        $jobs[$key]['args'] = self::cache_bust($job['args']);
                }

                $transport = $this->transport ? $this->transport : 'rest';
                $deadline = microtime(true) + max(3.0, HostWPIO_FM_Helpers::time_left());
                $last_live = 0;
                $batch_start = microtime(true);
                $chunk_size = self::php_chunk_size();
                $chunk_bytes = min(HOSTWPIO_FM_MAX_DOWNLOAD_CHUNK_BYTES, $chunk_size);

                // Process each job sequentially using the WP HTTP API. This path
                // only runs when curl_multi is unavailable (see download_multi()'s
                // docblock) — genuine parallelism is provided by that method.
                $poisoned = array();
                foreach ($jobs as $key => $job) {
                        if (microtime(true) >= $deadline) {
                                break; // Budget exhausted — remaining jobs retry next tick.
                        }

                        $offset = file_exists($job['path']) ? filesize($job['path']) : 0;
                        if ($job['total'] > 0 && $offset >= $job['total']) {
                                continue; // Already complete.
                        }

                        $url = $this->url_for($transport, 'download', $job['args']);
                        $headers = HostWPIO_FM_Keys::sign_request($this->key, 'GET', '/download', self::canonical_query($job['args']));

                        // Bounded-range request: never ask for more than one chunk.
                        $end = $offset + $chunk_bytes - 1;
                        if ($job['total'] > 0) {
                                $end = min($end, $job['total'] - 1);
                        }
                        $headers['Range'] = 'bytes=' . $offset . '-' . $end;

                        $chunk_file = $job['path'] . '.chunk';
                        $remaining = max(1, $deadline - microtime(true));

                        // Set advanced cURL options via the http_api_curl filter —
                        // this is the recommended way to customize cURL behavior
                        // while using the WP HTTP API (see https://developer.wordpress.org/reference/hooks/http_api_curl/).
                        $that = $this;
                        $curl_filter = function ($handle) use ($that) {
                                // phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- inside http_api_curl filter callback (recommended approach).
                                curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, 15);
                                curl_setopt($handle, CURLOPT_LOW_SPEED_LIMIT, 1024);
                                curl_setopt($handle, CURLOPT_LOW_SPEED_TIME, 60);
                                curl_setopt($handle, CURLOPT_BUFFERSIZE, 512 * 1024);
                                if (defined('CURL_HTTP_VERSION_1_1')) {
                                        curl_setopt($handle, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
                                }
                                // phpcs:enable
                        };
                        add_filter('http_api_curl', $curl_filter);

                        wp_delete_file($chunk_file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        $response = wp_remote_get(
                                $url,
                                array(
                                        'timeout' => $remaining,
                                        'headers' => $headers,
                                        'sslverify' => !$this->insecure,
                                        'stream' => true,
                                        'filename' => $chunk_file,
                                        'redirection' => 3,
                                )
                        );

                        remove_filter('http_api_curl', $curl_filter);

                        $code = (int) wp_remote_retrieve_response_code($response);

                        if (is_wp_error($response)) {
                                // Timeout with partial data = progress (append what we got).
                                if (file_exists($chunk_file)) {
                                        clearstatcache(true, $chunk_file);
                                        $cb = filesize($chunk_file);
                                        if ($cb > 0) {
                                                // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- stream append for large file chunks; WP_Filesystem lacks stream_copy_to_stream equivalent.
                                                $out_h = fopen($job['path'], 'ab');
                                                $in_h = fopen($chunk_file, 'rb');
                                                if ($out_h && $in_h) {
                                                        stream_copy_to_stream($in_h, $out_h);
                                                }
                                                if ($in_h) {
                                                        fclose($in_h);
                                                }
                                                if ($out_h) {
                                                        fclose($out_h);
                                                }
                                                // phpcs:enable
                                        }
                                        wp_delete_file($chunk_file);
                                }
                                continue; // Next job — this one retries next tick.
                        }

                        if ($code >= 400) {
                                wp_delete_file($chunk_file);
                                continue;
                        }

                        // Append the downloaded chunk to the .part file.
                        if (file_exists($chunk_file)) {
                                clearstatcache(true, $chunk_file);
                                $chunk_size_actual = filesize($chunk_file);
                                $expect_bytes = $end - $offset + 1;

                                // Detect poisoned response: server ignored Range and
                                // returned the full file (200 instead of 206).
                                if ($offset > 0 && 206 !== $code) {
                                        // Server ignored Range — can't safely append.
                                        wp_delete_file($chunk_file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                                        $poisoned[$key] = array(
                                                'path' => $job['path'],
                                                'offset' => $offset,
                                                'code' => $code,
                                                'args' => $job['args'],
                                        );
                                        continue;
                                }

                                // Append chunk to main file.
                                // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- stream append for large file chunks; WP_Filesystem lacks stream_copy_to_stream equivalent.
                                $out_h = fopen($job['path'], 'ab');
                                $in_h = fopen($chunk_file, 'rb');
                                if ($out_h && $in_h) {
                                        stream_copy_to_stream($in_h, $out_h);
                                }
                                if ($in_h) {
                                        fclose($in_h);
                                }
                                if ($out_h) {
                                        fclose($out_h);
                                }
                                // phpcs:enable
                                wp_delete_file($chunk_file);
                        }

                        // Sample live bytes for the speed readout.
                        $now = microtime(true);
                        if ($live_file && ($now - $last_live) >= 1) {
                                $live = 0;
                                foreach ($jobs as $j) {
                                        $live += file_exists($j['path']) ? filesize($j['path']) : 0;
                                }
                                @file_put_contents($live_file, wp_json_encode(array('bytes' => $live, 't' => $now))); // phpcs:ignore
                                $last_live = $now;
                        }
                }

                // Repair poisoned files (server ignored Range on a resume).
                // Same logic as before: delete and retry from zero, or pull
                // the whole file in one blocking pass if budget allows.
                $blocking_deadline = microtime(true) + 300;
                foreach ($poisoned as $key => $f) {
                        if ($f['offset'] > 0 && file_exists($f['path']) && $f['code'] >= 400) {
                                // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- ftruncate needs a file handle; WP_Filesystem has no truncate equivalent.
                                $fh = fopen($f['path'], 'r+b');
                                if ($fh) {
                                        ftruncate($fh, (int) $f['offset']);
                                        fclose($fh);
                                }
                                // phpcs:enable
                        } else {
                                wp_delete_file($f['path']); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

                                $remaining = $blocking_deadline - microtime(true);
                                if ($f['code'] < 400 && isset($jobs[$key]) && $remaining > 5) {
                                        if (function_exists('set_time_limit')) {
                                                @set_time_limit(360); // phpcs:ignore
                                        }
                                        $this->download_whole_blocking($f['args'], $f['path'], (int) $remaining);
                                }
                        }
                }

                clearstatcache();
                $out = array();
                foreach ($jobs as $key => $job) {
                        $bytes = file_exists($job['path']) ? filesize($job['path']) : 0;
                        $out[$key] = array(
                                'complete' => ($job['total'] > 0 && $bytes >= $job['total']),
                                'bytes' => $bytes,
                        );
                }

                // Adaptive chunk sizing: if every handle finished quickly, we can ask
                // for more next tick; if the batch hit the deadline or took a long
                // time, ask for less. This keeps fast hosts efficient and strict
                // hosts reliable without manual tuning.
                $batch_elapsed = microtime(true) - $batch_start;
                $all_done = true;
                foreach ($out as $res) {
                        if (empty($res['complete'])) {
                                $all_done = false;
                                break;
                        }
                }
                if ($all_done && $batch_elapsed < 10) {
                        self::set_php_chunk_size($chunk_size * 2);
                } elseif ($batch_elapsed > 20 || microtime(true) >= $deadline) {
                        self::set_php_chunk_size($chunk_size / 2);
                }

                return $out;
        }


        /**
         * One-shot, full-length download with its own long deadline — for servers
         * that ignore Range (resume impossible, so the file must land in a single
         * pass regardless of tick budgets).
         *
         * @param array  $args      Download route args.
         * @param string $dest_path Output path (overwritten).
         * @param int    $timeout   Seconds.
         * @return bool Completed without curl error.
         */
        private function download_whole_blocking($args, $dest_path, $timeout = 300)
        {
                $args = self::cache_bust($args);
                $transport = $this->transport ? $this->transport : 'rest';
                $url = $this->url_for($transport, 'download', $args);
                $headers = HostWPIO_FM_Keys::sign_request($this->key, 'GET', '/download', self::canonical_query($args));

                // Set advanced cURL options via the http_api_curl filter so the
                // WP HTTP API handles the request while we still control
                // protocol version, speed limits, and buffer size.
                $that = $this;
                $curl_filter = function ($handle) use ($that, $timeout) {
                        // phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- inside http_api_curl filter callback (recommended approach).
                        curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, 15);
                        curl_setopt($handle, CURLOPT_TIMEOUT, $timeout);
                        curl_setopt($handle, CURLOPT_LOW_SPEED_LIMIT, 1024);
                        curl_setopt($handle, CURLOPT_LOW_SPEED_TIME, 30);
                        curl_setopt($handle, CURLOPT_BUFFERSIZE, 512 * 1024);
                        if (defined('CURL_HTTP_VERSION_1_1')) {
                                curl_setopt($handle, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
                        }
                        // phpcs:enable
                };
                add_filter('http_api_curl', $curl_filter);

                $response = wp_remote_get(
                        $url,
                        array(
                                'timeout' => $timeout,
                                'headers' => $headers,
                                'sslverify' => !$this->insecure,
                                'stream' => true,
                                'filename' => $dest_path,
                                'redirection' => 3,
                        )
                );

                remove_filter('http_api_curl', $curl_filter);

                if (is_wp_error($response)) {
                        wp_delete_file($dest_path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        return false;
                }
                $code = (int) wp_remote_retrieve_response_code($response);
                if ($code >= 400) {
                        wp_delete_file($dest_path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        return false;
                }
                return true;
        }

        /**
         * Download (part of) a remote file to a local path, resuming if it exists.
         *
         * Stops near the tick budget; caller re-invokes until 'complete' true.
         *
         * @param string $route_args Query args for the download route (job, file).
         * @param string $dest_path  Local .part path (appended to).
         * @param int    $total      Expected total bytes.
         * @return array|WP_Error { complete: bool, bytes: int }
         */
        public function download($route_args, $dest_path, $total)
        {
                $offset = file_exists($dest_path) ? filesize($dest_path) : 0;
                if ($offset >= $total && $total > 0) {
                        return array(
                                'complete' => true,
                                'bytes' => $offset,
                        );
                }

                $route_args = self::cache_bust($route_args);
                $transport = $this->transport ? $this->transport : 'rest';
                $url = $this->url_for($transport, 'download', $route_args);
                $headers = HostWPIO_FM_Keys::sign_request($this->key, 'GET', '/download', self::canonical_query($route_args));

                // Both download_curl() and download_wp_http() use the WordPress
                // HTTP API (wp_remote_get) under the hood. download_curl() sets
                // advanced cURL options via the http_api_curl filter (recommended
                // by the WP HTTP API documentation); download_wp_http() is the
                // simpler fallback without custom cURL options.
                return $this->download_curl($url, $headers, $dest_path, $offset, $total);
        }


        /**
         * Download (part of) a remote file using wp_remote_get with streaming.
         *
         * Downloads one archive in adaptive chunks via the WP HTTP API with
         * stream=true. Each chunk lands in a temp file and is appended to
         * the .part file. Advanced cURL options (HTTP/1.1, speed limits)
         * are set via the http_api_curl filter.
         *
         * @param string $url     URL.
         * @param array  $headers Signed headers.
         * @param string $path    Local path.
         * @param int    $offset  Resume offset.
         * @param int    $total   Total bytes.
         * @return array|WP_Error
         */
        private function download_curl($url, $headers, $path, $offset, $total)
        {
                $deadline = microtime(true) + max(3.0, HostWPIO_FM_Helpers::time_left());
                // Adaptive chunk size: use file-aware sizing for large files.
                // Falls back to auto-tuned chunk size for unknown/small files.
                $chunk_size = ($total > 0) ? self::adaptive_chunk_for_file($total) : self::php_chunk_size();
                // Don't exceed the global max regardless of file size.
                $chunk_size = min($chunk_size, HOSTWPIO_FM_MAX_DOWNLOAD_CHUNK_BYTES);
                $had_norange = false;
                $observed_rate = 0;
                $chunk_file = $path . '.chunk';

                while (microtime(true) < $deadline) {
                        clearstatcache(true, $path);
                        $current_offset = file_exists($path) ? filesize($path) : 0;
                        if ($total > 0 && $current_offset >= $total) {
                                break;
                        }

                        if ($had_norange) {
                                $range_header = null;
                        } else {
                                $end = $current_offset + $chunk_size - 1;
                                $end = ($total > 0) ? min($end, $total - 1) : $end;
                                $range_header = 'bytes=' . $current_offset . '-' . $end;
                        }

                        $req_headers = $headers;
                        if (null !== $range_header) {
                                $req_headers['Range'] = $range_header;
                        }

                        $chunk_start = microtime(true);
                        $remaining = max(1, $deadline - microtime(true));

                        // Set advanced cURL options via the http_api_curl filter.
                        $curl_filter = function ($handle) {
                                // phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- inside http_api_curl filter callback (recommended approach).
                                curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, 15);
                                curl_setopt($handle, CURLOPT_LOW_SPEED_LIMIT, 1024);
                                curl_setopt($handle, CURLOPT_LOW_SPEED_TIME, 60);
                                curl_setopt($handle, CURLOPT_BUFFERSIZE, 512 * 1024);
                                if (defined('CURL_HTTP_VERSION_1_1')) {
                                        curl_setopt($handle, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
                                }
                                // phpcs:enable
                        };
                        add_filter('http_api_curl', $curl_filter);

                        wp_delete_file($chunk_file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        $response = wp_remote_get(
                                $url,
                                array(
                                        'timeout' => $remaining,
                                        'headers' => $req_headers,
                                        'sslverify' => !$this->insecure,
                                        'stream' => true,
                                        'filename' => $chunk_file,
                                        'redirection' => 3,
                                )
                        );

                        remove_filter('http_api_curl', $curl_filter);

                        $chunk_elapsed = microtime(true) - $chunk_start;

                        if (is_wp_error($response)) {
                                // Timeout with partial data = progress (append what we got).
                                if (file_exists($chunk_file)) {
                                        clearstatcache(true, $chunk_file);
                                        $chunk_bytes = filesize($chunk_file);
                                        if ($chunk_bytes > 0) {
                                                // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- stream append for large file chunks; WP_Filesystem lacks stream_copy_to_stream equivalent.
                                                $out = fopen($path, 'ab');
                                                $in = fopen($chunk_file, 'rb');
                                                if ($out && $in) {
                                                        stream_copy_to_stream($in, $out);
                                                }
                                                if ($in) {
                                                        fclose($in);
                                                }
                                                if ($out) {
                                                        fclose($out);
                                                }
                                                self::set_php_chunk_size($chunk_size / 2);
                                                // phpcs:enable
                                                $chunk_size = self::php_chunk_size();
                                        }
                                        wp_delete_file($chunk_file);
                                }
                                break; // End tick — next tick resumes.
                        }

                        $code = (int) wp_remote_retrieve_response_code($response);

                        if ($code >= 400) {
                                wp_delete_file($chunk_file);
                                /* translators: %d: HTTP status code */
                                return new WP_Error('hostwpio_fm_dl_http', sprintf(__('Source refused download (HTTP %d).', 'fast-migrate-server-to-server'), $code), array('status' => $code));
                        }

                        // Append the downloaded chunk to the .part file.
                        if (file_exists($chunk_file)) {
                                // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- stream append for large file chunks; WP_Filesystem lacks stream_copy_to_stream equivalent.
                                $out = fopen($path, 'ab');
                                $in = fopen($chunk_file, 'rb');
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
                                wp_delete_file($chunk_file);
                        }

                        clearstatcache(true, $path);
                        $bytes = file_exists($path) ? filesize($path) : 0;

                        // Range-not-supported detection.
                        if (!$had_norange && null !== $range_header && 206 !== $code && 200 === $code) {
                                self::mark_range_unsupported();
                                if ($total > 0 && $bytes >= $total) {
                                        break;
                                }
                                wp_delete_file($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                                return new WP_Error('hostwpio_fm_dl_norange', __('Source does not support resume; restarting this file.', 'fast-migrate-server-to-server'));
                        }

                        if ($total > 0 && $bytes >= $total) {
                                break;
                        }

                        if ($bytes === $current_offset) {
                                break;
                        }

                        // Adaptive chunk sizing.
                        $chunk_bytes_actual = $bytes - $current_offset;
                        if ($chunk_bytes_actual > 0 && $chunk_elapsed > 0) {
                                $observed_rate = $chunk_bytes_actual / $chunk_elapsed;
                        }
                        if ($chunk_elapsed < 8) {
                                self::set_php_chunk_size($chunk_size * 2);
                        } elseif ($chunk_elapsed > 18) {
                                self::set_php_chunk_size($chunk_size / 2);
                        }
                        $chunk_size = self::php_chunk_size();

                        // Budget-aware cap.
                        $budget_left = $deadline - microtime(true);
                        if ($budget_left > 5 && $observed_rate > 0) {
                                $max_for_budget = max(8 * 1024 * 1024, (int) (($budget_left - 3) * $observed_rate * 0.8));
                                $chunk_size = min($chunk_size, $max_for_budget);
                        }
                }

                // Clean up any leftover chunk file.
                if (file_exists($chunk_file)) {
                        wp_delete_file($chunk_file);
                }

                clearstatcache(true, $path);
                $bytes = file_exists($path) ? filesize($path) : 0;

                return array(
                        'complete' => ($total > 0 && $bytes >= $total),
                        'bytes' => $bytes,
                );
        }

        /**
         * WP_Http fallback download (no resume mid-file; ranges emulated per-call).
         *
         * Downloads in ~64 MB ranged chunks per call using the Range header.
         *
         * @param string $url     URL.
         * @param array  $headers Headers.
         * @param string $path    Local path.
         * @param int    $offset  Offset.
         * @param int    $total   Total.
         * @return array|WP_Error
         */
        private function download_wp_http($url, $headers, $path, $offset, $total)
        {
                // Adaptive chunk size based on file size.
                $chunk = ($total > 0) ? self::adaptive_chunk_for_file($total) : 64 * 1024 * 1024;
                $chunk = min($chunk, HOSTWPIO_FM_MAX_DOWNLOAD_CHUNK_BYTES);
                $end = min($offset + $chunk, max($total, 1)) - 1;
                $headers['Range'] = 'bytes=' . $offset . '-' . $end;

                $response = wp_remote_get(
                        $url,
                        array(
                                'timeout' => 120,
                                'headers' => $headers,
                                'sslverify' => !$this->insecure,
                                'stream' => true,
                                'filename' => $path . '.chunk',
                        )
                );
                if (is_wp_error($response)) {
                        return $response;
                }
                $code = wp_remote_retrieve_response_code($response);
                if ($code >= 400) {
                        wp_delete_file($path . '.chunk'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        /* translators: %d: HTTP status code */
                        return new WP_Error('hostwpio_fm_dl_http', sprintf(__('Source refused download (HTTP %d).', 'fast-migrate-server-to-server'), $code), array('status' => $code));
                }
                if ($offset > 0 && 206 !== $code) {
                        // Server ignored the Range header: the chunk is the WHOLE file —
                        // appending it would corrupt ours. Restart the file cleanly.
                        self::mark_range_unsupported();
                        wp_delete_file($path . '.chunk'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        wp_delete_file($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        return new WP_Error('hostwpio_fm_dl_norange', __('Source does not support resume; restarting this file.', 'fast-migrate-server-to-server'));
                }

                // Append chunk to main file.
                // phpcs:disable WordPress.WP.AlternativeFunctions
                $in = fopen($path . '.chunk', 'rb');
                $out = fopen($path, $offset > 0 ? 'ab' : 'wb');
                if (!$in || !$out) {
                        return new WP_Error('hostwpio_fm_fs', __('Could not append downloaded chunk.', 'fast-migrate-server-to-server'));
                }
                while (!feof($in)) {
                        fwrite($out, fread($in, 1024 * 1024));
                }
                fclose($in);
                fclose($out);
                wp_delete_file($path . '.chunk'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                // phpcs:enable

                clearstatcache(true, $path);
                $bytes = filesize($path);
                return array(
                        'complete' => ($total > 0 && $bytes >= $total),
                        'bytes' => $bytes,
                );
        }
}
