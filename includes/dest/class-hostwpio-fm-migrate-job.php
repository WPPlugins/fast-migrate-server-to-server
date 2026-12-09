<?php
/**
 * Destination-side migration job orchestrator.
 *
 * Phases: handshake → pull → import_db → replace
 *         → extract → swap → finalize → awaiting_confirm → purge → done
 * (waiting_source = transient-failure retry state for handshake: the source
 * was unreachable; retried lazily via the watchdog.)
 * Post-migration: go_live (URL search & replace to the live domain) → live.
 * Plus:  abort, rollback, rollback_done.
 *
 * @package FastMigrationServerToServer
 */

if (!defined('ABSPATH')) {
        exit;
}

class HostWPIO_FM_Migrate_Job
{

        /**
         * Start a migration from a pasted key.
         *
         * @param string $key_string Pasted key.
         * @param bool   $insecure   Allow self-signed TLS (dev).
         * @param bool   $skip_reachability_check Skip the pre-flight reachability
         *               probe and go straight to the real handshake. Other guards
         *               (self-migration, local-source, already-busy) still run.
         * @return array|WP_Error { job_id }
         */
        public static function create($key_string, $insecure = false, $skip_reachability_check = false)
        {
                $key = HostWPIO_FM_Keys::parse($key_string);
                if (is_wp_error($key)) {
                        return $key;
                }

                // Refuse to migrate a site onto itself.
                if (untrailingslashit($key['u']) === untrailingslashit(home_url())) {
                        return new WP_Error('hostwpio_fm_self', __('This key points to this very site. Paste it on the destination site instead.', 'fast-migrate-server-to-server'));
                }

                // Source must be reachable FROM THIS SERVER (we pull); skippable
                // (see docblock above) — the real handshake still runs its own auth.
                if (!$skip_reachability_check) {
                        $reach = self::check_source_reachable($key['u'], $insecure);
                        if (is_wp_error($reach)) {
                                return $reach;
                        }
                }

                $existing = HostWPIO_FM_State::get_active_job();
                if ($existing) {
                        $state = HostWPIO_FM_State::read($existing['dir']);
                        if ($state && !in_array($state['phase'], array('done', 'failed', 'rollback_done'), true)) {
                                return new WP_Error('hostwpio_fm_busy', __('Another job is already running on this site. Abort it first.', 'fast-migrate-server-to-server'));
                        }
                        if (is_dir($existing['dir'])) {
                                HostWPIO_FM_Helpers::rm_rf_budgeted($existing['dir']);
                        }
                        HostWPIO_FM_State::clear_active_job();
                }

                // Clear leftovers from any previous failed run: stale temp tables
                // and the new-paths manifest (FILE_APPEND, see
                // HostWPIO_FM_Swapper::record_new_path()) would otherwise collide
                // with or pollute the fresh import.
                HostWPIO_FM_Db_Importer::drop_temp_tables();

                // A fresh migration supersedes any earlier "take this website
                // live" state from a previous job — job-based or standalone.
                HostWPIO_FM_Go_Live::clear_live_record();
                HostWPIO_FM_Go_Live::standalone_clear();

                HostWPIO_FM_Swapper::clear_new_paths_manifest();

                // Probe this host's capabilities (drives strategy choices + UI card).
                $dest_caps = HostWPIO_FM_Prober::probe();
                update_option('hostwpio_fm_dest_caps', $dest_caps, false);

                $job_id = 'mig_' . gmdate('Ymd') . '_' . HostWPIO_FM_Helpers::random_id(6);
                $job_dir = trailingslashit(HostWPIO_FM_Helpers::incoming_dir()) . $job_id;

                if (!HostWPIO_FM_Helpers::mkdir_protected(HostWPIO_FM_Helpers::incoming_dir()) || !HostWPIO_FM_Helpers::mkdir_protected($job_dir)) {
                        return new WP_Error('hostwpio_fm_fs', __('Could not create the incoming directory under wp-content.', 'fast-migrate-server-to-server'));
                }

                $state = HostWPIO_FM_Job_Runner::new_state(
                        $job_id,
                        'handshake',
                        array(
                                'key' => $key, // Secret lives in state.json inside a protected dir; acceptable for job duration, removed at completion.
                                'insecure' => (bool) $insecure,
                                'transport' => null,
                                'manifest' => null,
                                'compat' => null,
                                'pull_cursor' => array(),
                                'import_cursor' => array(),
                                'replace_cursor' => array(),
                                'extract_cursor' => array(),
                                'swap_step' => 0,
                                'replaced_values' => 0,
                        )
                );

                HostWPIO_FM_State::write($job_dir, $state);
                HostWPIO_FM_State::set_active_job($job_id, 'dest', $job_dir);
                HostWPIO_FM_Logger::log($job_dir, 'info', 'Migration job created for source ' . $key['u']);
                HostWPIO_FM_Job_Runner::kick($state);

                return array('job_id' => $job_id);
        }

        /**
         * Pre-flight reachability check with specific failure guidance.
         *
         * Catches: localhost/LAN source URLs, self-signed certificates, Cloudflare
         * or WAF challenges blocking server-to-server requests, plain unreachability.
         *
         * @param string $source_url Source URL.
         * @param bool   $insecure   TLS verification disabled?
         * @return true|WP_Error
         */
        private static function check_source_reachable($source_url, $insecure)
        {
                $host = (string) wp_parse_url($source_url, PHP_URL_HOST);

                // Local/private source: a remote destination can never reach it.
                // Uses the same SSRF hardening check applied to redirect hops below.
                $is_local = HostWPIO_FM_Helpers::is_private_or_reserved_host($host);
                // Allow when the DESTINATION itself is also local (dev→dev is fine).
                $dest_host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
                $dest_local = HostWPIO_FM_Helpers::is_private_or_reserved_host($dest_host);
                if ($is_local && !$dest_local) {
                        return new WP_Error(
                                'hostwpio_fm_local_source',
                                __('The source site is a local/development URL that this server cannot reach over the internet. Running the migration in the other direction (from this local site as the source) is not possible either — instead, make the local site temporarily reachable (e.g. a tunnel like ngrok/LocalWP Live Link) and generate a new key, or use a host-provided import tool.', 'fast-migrate-server-to-server')
                        );
                }

                // Manually bound and validate the redirect chain so every hop
                // gets the same private/reserved-IP check (SSRF hardening).
                $check_url = $source_url . '/wp-json/';
                $response = null;
                for ($hop = 0; $hop < 4; $hop++) {
                        $hop_host = (string) wp_parse_url($check_url, PHP_URL_HOST);
                        if (HostWPIO_FM_Helpers::is_private_or_reserved_host($hop_host) && !$dest_local) {
                                return new WP_Error(
                                        'hostwpio_fm_unsafe_redirect',
                                        __('The source site redirected this request to a private or internal address. For safety, this migration was stopped. If this is unexpected, check the source site for a misconfigured redirect.', 'fast-migrate-server-to-server')
                                );
                        }
                        $response = wp_remote_get(
                                $check_url,
                                array(
                                        'timeout' => 12,
                                        'sslverify' => !$insecure,
                                        'redirection' => 0,
                                        'user-agent' => 'FastMigrate/' . HOSTWPIO_FM_VERSION . ' (reachability check)',
                                )
                        );
                        if (is_wp_error($response)) {
                                break;
                        }
                        $hop_code = wp_remote_retrieve_response_code($response);
                        if (!in_array($hop_code, array(301, 302, 303, 307, 308), true)) {
                                break;
                        }
                        $location = wp_remote_retrieve_header($response, 'location');
                        if (!$location) {
                                break;
                        }
                        $check_url = (string) WP_Http::make_absolute_url($location, $check_url);
                }

                if (is_wp_error($response)) {
                        $msg = $response->get_error_message();
                        if (false !== stripos($msg, 'ssl') || false !== stripos($msg, 'certificate')) {
                                return new WP_Error(
                                        'hostwpio_fm_ssl',
                                        __('The source site’s SSL certificate could not be verified (common with local/dev environments using self-signed certificates). If you control both sites and accept the risk, a developer can enable the hostwpio_fm_allow_insecure filter on this site.', 'fast-migrate-server-to-server')
                                );
                        }
                        return new WP_Error(
                                'hostwpio_fm_unreachable',
                                sprintf(
                                        /* translators: 1: source URL 2: error */
                                        __('This server cannot reach the source site (%1$s): %2$s. Check that the source is online and not blocking server-to-server requests (firewall, “under construction” mode, IP allow-lists).', 'fast-migrate-server-to-server'),
                                        $source_url,
                                        $msg
                                )
                        );
                }

                $code = wp_remote_retrieve_response_code($response);
                $server = strtolower((string) wp_remote_retrieve_header($response, 'server'));
                $cf_ray = (string) wp_remote_retrieve_header($response, 'cf-ray');
                $body = (string) wp_remote_retrieve_body($response);

                // Cloudflare / WAF challenge pages: HTML instead of JSON, 403/503.
                if (
                        in_array($code, array(403, 429, 503), true)
                        && ($cf_ray || false !== strpos($server, 'cloudflare') || false !== stripos($body, 'challenge') || false !== stripos($body, 'captcha'))
                ) {
                        return new WP_Error(
                                'hostwpio_fm_waf',
                                __('The source site sits behind Cloudflare or a firewall that is challenging server-to-server requests (bot protection). On the source: temporarily disable Bot Fight Mode / Under-Attack mode, or bypass the proxy (grey-cloud the DNS record) for the duration of the migration, then try again.', 'fast-migrate-server-to-server')
                        );
                }

                return true;
        }

        /**
         * Remote client for a state.
         *
         * @param array $state State.
         * @return HostWPIO_FM_Remote
         */
        private static function remote($state)
        {
                $key = $state['key'];
                if (!empty($state['source_ajax_url'])) {
                        $key['ajax_url'] = $state['source_ajax_url'];
                }
                return new HostWPIO_FM_Remote($key, $state['transport'], !empty($state['insecure']));
        }

        /**
         * One tick.
         *
         * @param string $job_dir Job dir.
         * @param array  $state   State.
         * @return array
         */
        public static function tick($job_dir, array $state)
        {
                $state = self::run_phase($job_dir, $state);
                return self::update_weighted_progress($state);
        }

        /**
         * Phase-weighted overall progress (pull dominates by bytes; later phases
         * get fixed slices) so the bar is truthful and ends at exactly 100%.
         *
         * @param array $state State.
         * @return array
         */
        private static function update_weighted_progress(array $state)
        {
                $pct = 0;
                switch ($state['phase']) {
                        case 'handshake':
                        case 'waiting_source':
                                $pct = 1;
                                break;
                        case 'pull':
                                $total = isset($state['progress']['bytes_total']) ? (float) $state['progress']['bytes_total'] : 0;
                                $done = isset($state['progress']['bytes_done']) ? (float) $state['progress']['bytes_done'] : 0;
                                $pct = 2 + 48 * ($total > 0 ? min(1, $done / $total) : 0);
                                break;
                        case 'import_db':
                                $parts = 0;
                                $idx = 0;
                                if (!empty($state['manifest']['archives'])) {
                                        foreach ($state['manifest']['archives'] as $a) {
                                                if ('db' === $a['component']) {
                                                        $parts++;
                                                }
                                        }
                                }
                                if (isset($state['import_cursor']['part'])) {
                                        $idx = (int) $state['import_cursor']['part'];
                                }
                                $pct = 50 + 15 * ($parts > 0 ? min(1, $idx / $parts) : 0);
                                break;
                        case 'replace':
                                $tables = isset($state['replace_cursor']['tables']) ? count($state['replace_cursor']['tables']) : 0;
                                $idx = isset($state['replace_cursor']['table_index']) ? (int) $state['replace_cursor']['table_index'] : 0;
                                $pct = 65 + 10 * ($tables > 0 ? min(1, $idx / $tables) : 0);
                                break;
                        case 'extract':
                                $n = 0;
                                $idx = 0;
                                if (!empty($state['manifest']['archives'])) {
                                        foreach ($state['manifest']['archives'] as $a) {
                                                if ('db' !== $a['component']) {
                                                        $n++;
                                                }
                                        }
                                }
                                if (isset($state['extract_cursor']['archive_index'])) {
                                        $idx = (int) $state['extract_cursor']['archive_index'];
                                }
                                $pct = 75 + 15 * ($n > 0 ? min(1, $idx / $n) : 0);
                                break;
                        case 'rewrite_assets':
                                $q = isset($state['asset_cursor']['queue']) && is_array($state['asset_cursor']['queue']) ? count($state['asset_cursor']['queue']) : 0;
                                $ai = isset($state['asset_cursor']['index']) ? (int) $state['asset_cursor']['index'] : 0;
                                $pct = 90 + 4 * ($q > 0 ? min(1, $ai / $q) : 1);
                                break;
                        case 'swap':
                        case 'php_gate_blocked':
                                $pct = 95;
                                break;
                        case 'finalize':
                        case 'awaiting_confirm':
                        case 'purge':
                        case 'go_live':
                        case 'live':
                        case 'done':
                                $pct = 100;
                                break;
                        case 'rollback':
                                // Counts DOWN from 100 as each restore step completes — the
                                // visual reverse of a normal migration's progress bar.
                                // Computed here (the single source of truth for
                                // progress.percent) from rollback_cursor, not in
                                // tick_rollback() itself, which this function would
                                // otherwise silently overwrite.
                                $done_steps = isset($state['rollback_cursor']['step']) ? (int) $state['rollback_cursor']['step'] : 0;
                                $pct = max(0, 100 - ($done_steps / 5 * 100));
                                break;
                        case 'rollback_done':
                                $pct = 0;
                                break;
                }
                $state['progress']['percent'] = (int) round($pct);
                return $state;
        }

        /**
         * Dispatch one phase tick.
         *
         * @param string $job_dir Job dir.
         * @param array  $state   State.
         * @return array
         */
        private static function run_phase($job_dir, array $state)
        {
                // Per-phase wall-clock timing (for the migration report receipts).
                // Time is accumulated on phase transitions.
                if (!isset($state['timings'])) {
                        $state['timings'] = array();
                }
                if (empty($state['phase_started']) || $state['phase'] !== $state['phase_started']['phase']) {
                        if (!empty($state['phase_started'])) {
                                $prev = $state['phase_started'];
                                $state['timings'][$prev['phase']] = (isset($state['timings'][$prev['phase']]) ? $state['timings'][$prev['phase']] : 0) + (time() - $prev['t']);
                        }
                        $state['phase_started'] = array(
                                'phase' => $state['phase'],
                                't' => time(),
                        );
                        // Mark when actual transfer/work started (after handshake completes).
                        // Used for honest "migrated in Xs" trophy — excludes idle pre-handshake time.
                        if (!isset($state['work_started']) && !in_array($state['phase'], array('handshake', 'waiting_source'), true)) {
                                $state['work_started'] = time();
                        }
                }

                switch ($state['phase']) {
                        case 'handshake':
                        case 'waiting_source':
                                return self::tick_handshake($job_dir, $state);
                        case 'pull':
                                return self::tick_pull($job_dir, $state);
                        case 'import_db':
                                return self::tick_import($job_dir, $state);
                        case 'replace':
                                return self::tick_replace($job_dir, $state);
                        case 'extract':
                                return self::tick_extract($job_dir, $state);
                        case 'rewrite_assets':
                                return self::tick_rewrite_assets($job_dir, $state);
                        case 'swap':
                                return self::tick_swap($job_dir, $state);
                        case 'finalize':
                                return self::tick_finalize($job_dir, $state);
                        case 'awaiting_confirm':
                                return $state;
                        case 'go_live':
                                return self::tick_go_live($job_dir, $state);
                        case 'live':
                                // Terminal phase: URL replace done, site points at the
                                // live domain. Nothing to tick.
                                return $state;
                        case 'needs_attention':
                                // Terminal phase: site migrated but health check failed.
                                // Frontend shows diagnosis UI with fix steps + rollback.
                                // User can retry (re-check) or rollback from here.
                                return $state;
                        case 'php_gate_blocked':
                                // Parked: pre-swap PHP gate found incompatible plugins.
                                // Waiting for the user to raise PHP (then reset + re-run)
                                // or force the migration with incompatible items disabled.
                                return $state;
                        case 'purge':
                                return self::tick_purge($job_dir, $state);
                        case 'abort':
                                return self::tick_abort($job_dir, $state);
                        case 'rollback':
                                return self::tick_rollback($job_dir, $state);
                }
                return $state;
        }

        /**
         * Handshake / wait for source backup.
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_handshake($job_dir, $state)
        {
                $remote = self::remote($state);
                $response = $remote->request('POST', 'handshake', array(), array('env' => HostWPIO_FM_Compat::env()));

                if (is_wp_error($response)) {
                        // AUTH/permanent failures fail immediately; only network-ish
                        // errors deserve the retry path.
                        $data = $response->get_error_data();
                        $http = is_array($data) && isset($data['status']) ? (int) $data['status'] : 0;
                        $from_us = is_array($data) && !empty($data['from_us']);
                        $permanent = in_array($http, array(401, 403, 409, 429), true);

                        if ($permanent) {
                                $msg = $response->get_error_message();
                                if ((401 === $http || 403 === $http) && $from_us) {
                                        // A genuine answer from our own signed-auth check:
                                        // the key is unknown/expired/revoked/locked out.
                                        $msg = __('The migration key is unknown, expired or revoked on the source site. Generate a fresh key there and paste it again.', 'fast-migrate-server-to-server');
                                } elseif ((401 === $http || 403 === $http) && !$from_us) {
                                        // 401/403 WITHOUT one of our own hostwpio_fm_*
                                        // codes: the response never reached our code, so
                                        // it is not a real statement about the key. Most
                                        // often a security plugin/WAF/server rule on the
                                        // SOURCE blocks unauthenticated requests to BOTH
                                        // endpoints — regenerating the key would not help.
                                        $msg = sprintf(
                                                /* translators: %d: HTTP status code */
                                                __('The source site is rejecting these requests (HTTP %d) before they ever reach the FastMigrate key check — on BOTH the REST API and the admin-ajax fallback. This is not a problem with the key itself (generating a new one will not help). It usually means a security plugin, firewall, or server rule on the SOURCE is blocking unauthenticated requests entirely. Check the source’s security plugin settings (Wordfence, iThemes Security, or similar) for a setting restricting REST API/admin-ajax access, and temporarily allow this destination server, or pause that protection for the duration of the migration.', 'fast-migrate-server-to-server'),
                                                $http
                                        );
                                }
                                $state['errors'][] = $msg;
                                $state['phase'] = 'failed';
                                HostWPIO_FM_Logger::log($job_dir, 'error', 'Handshake rejected (HTTP ' . $http . '): ' . $response->get_error_message());
                                return $state;
                        }

                        $state['errors'][] = $response->get_error_message();
                        HostWPIO_FM_Logger::log($job_dir, 'error', 'Handshake failed: ' . $response->get_error_message());
                        $state['fatal_count'] = isset($state['fatal_count']) ? $state['fatal_count'] + 1 : 1;
                        if ($state['fatal_count'] >= 5) {
                                $state['phase'] = 'failed';
                        } else {
                                $state['phase'] = 'waiting_source'; // Transient failure: retry lazily.
                                $state['progress']['label'] = __('Source temporarily unreachable — retrying…', 'fast-migrate-server-to-server');
                        }
                        return $state;
                }

                $state['transport'] = $remote->transport();
                $state['fatal_count'] = 0;
                if (!empty($response['ajax_url'])) {
                        $state['source_ajax_url'] = $response['ajax_url'];
                }

                if (empty($response['ready'])) {
                        // No manifest yet (source still enumerating/dumping its first
                        // part); the next ticks retry.
                        $state['phase'] = 'waiting_source';
                        $state['progress']['label'] = __('Source is preparing its first pieces — transfer starts automatically in a moment…', 'fast-migrate-server-to-server');
                        return $state;
                }

                $manifest = $response['manifest'];
                $compat = HostWPIO_FM_Compat::check_destination($manifest['source'], $manifest['totals'], $manifest['archives']);

                $state['manifest'] = $manifest;
                $state['compat'] = $compat;
                $state['warnings'] = HostWPIO_FM_Helpers::append_warnings($state['warnings'], $compat['warnings']);

                // Check for plugin conflicts.
                $plugin_conflicts = HostWPIO_FM_Compat::check_plugin_conflicts();
                if ( ! empty( $plugin_conflicts ) ) {
                        $state['warnings'] = HostWPIO_FM_Helpers::append_warnings( $state['warnings'], $plugin_conflicts );
                }

                // Large-file disclaimer: when one or more archive parts are very
                // large (>= 500 MB), transfer speed drops once only the big file(s)
                // remain — a single file uses one connection. Surface this proactively
                // so the user understands why the speed readout drops near the end.
                if (empty($state['large_file_warning_shown'])) {
                        $large_threshold = 500 * 1024 * 1024; // 500 MB.
                        $large_files = array();
                        foreach ($manifest['archives'] as $archive) {
                                if (isset($archive['bytes']) && (int) $archive['bytes'] >= $large_threshold) {
                                        $large_files[] = $archive['name'] . ' (' . HostWPIO_FM_Helpers::human_bytes((int) $archive['bytes']) . ')';
                                }
                        }
                        if (!empty($large_files)) {
                                $state['warnings'] = HostWPIO_FM_Helpers::append_warnings(
                                        $state['warnings'],
                                        sprintf(
                                                /* translators: %s: list of large file names with sizes */
                                                __('⚠ Large file detected (%1$s). This file transfers using chunked byte-range requests with automatic resume on disconnect. When idle download slots are available, large files are automatically split across multiple parallel connections (tail acceleration) to maximize speed. Transfer is reliable and resumable — it may take longer than smaller files due to size, but completes safely.', 'fast-migrate-server-to-server'),
                                                implode(', ', $large_files)
                                        )
                                );
                                HostWPIO_FM_Logger::log($job_dir, 'info', 'Large files detected: ' . implode(', ', $large_files) . ' — transfer speed will naturally drop during the large-file portion.');
                        }
                        $state['large_file_warning_shown'] = true;
                }

                // Marks every archive present in this manifest as checked.
                $state['compat_checked_count'] = count($manifest['archives']);

                // .htaccess status is exposed as its own structured field on the job
                // payload (see ajax_status()'s 'htaccess_status'), rendered in one
                // dedicated spot for both calm and urgent states from the moment the
                // migration starts. NOT added to $state['warnings'] (too easy to miss
                // in the scrollable list).

                if (!empty($compat['blockers'])) {
                        $state['errors'] = array_merge($state['errors'], $compat['blockers']);
                        $state['phase'] = 'failed';
                        HostWPIO_FM_Logger::log($job_dir, 'error', 'Blocked: ' . implode(' | ', $compat['blockers']));
                        return $state;
                }

                // Use the final totals from the completed manifest.
                $state['progress']['bytes_total'] = (int) $manifest['totals']['bytes'];
                $state['phase'] = 'pull';
                $state['progress']['label'] = __('Connected. Starting transfer…', 'fast-migrate-server-to-server');
                HostWPIO_FM_Logger::log(
                        $job_dir,
                        'info',
                        'Handshake OK; manifest received (' . count($manifest['archives']) . ' archives, ' . HostWPIO_FM_Helpers::human_bytes($manifest['totals']['bytes']) . ').'
                );
                return $state;
        }

        /**
         * Pull phase.
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_pull($job_dir, $state)
        {
                // Mid-migration disk-space guard — this is the actual disk-writing
                // phase on the destination (archives land under wp-content).
                $disk_err = HostWPIO_FM_Helpers::disk_space_critical(HostWPIO_FM_Helpers::content_dir());
                if (null !== $disk_err) {
                        $state['errors'][] = $disk_err;
                        $state['phase'] = 'failed';
                        HostWPIO_FM_Logger::log($job_dir, 'error', 'Aborting: ' . $disk_err);
                        return $state;
                }

                // The native (binary curl) strategy needs key + transport to sign its
                // own requests; carried in the cursor so the puller stays decoupled.
                if (empty($state['pull_cursor']['key'])) {
                        $key = $state['key'];
                        if (!empty($state['source_ajax_url'])) {
                                $key['ajax_url'] = $state['source_ajax_url'];
                        }
                        $state['pull_cursor']['key'] = $key;
                        $state['pull_cursor']['transport'] = $state['transport'];
                }
                // Feed the smoothed rate to the adaptive stream tuner.
                $state['pull_cursor']['rate'] = isset($state['progress']['rate']) ? (float) $state['progress']['rate'] : 0;

                // Write a live-bytes.json sample at the START of the tick, before
                // calling the puller, so the UI always has a fresh sample to read
                // (the puller can block for up to 45s inside download_multi()).
                $live_path = trailingslashit($job_dir) . 'live-bytes.json';
                $current_bytes = HostWPIO_FM_Puller::bytes_downloaded($job_dir, $state['manifest']);
                @file_put_contents( // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                        $live_path,
                        wp_json_encode(array('bytes' => $current_bytes, 't' => microtime(true)))
                );

                // DB OVERLAP (pre-pull): if database parts are already on disk
                // but haven't been imported yet, run import FIRST — before the
                // puller consumes the tick budget. On slower connections the
                // puller dominates the tick and the post-pull overlap check
                // never gets budget; this guarantees DB import always gets a
                // chance as soon as all DB archives have arrived.  Import uses
                // TEMP tables only — completely safe to overlap with file downloads.
                if (empty($state['overlap_db_done']) && self::db_parts_ready($job_dir, $state) && HostWPIO_FM_Helpers::have_time(3.0)) {
                        $import = HostWPIO_FM_Db_Importer::import_tick($job_dir, $state['manifest'], $state['import_cursor']);
                        $state['import_cursor'] = $import['cursor'];
                        if ($import['error']) {
                                $state['errors'][] = $import['error'];
                                $state['phase'] = 'failed';
                                HostWPIO_FM_Logger::log($job_dir, 'error', 'Import failed (pre-pull overlap): ' . $import['error']);
                                return $state;
                        }
                        if ($import['complete']) {
                                $missing = self::verify_imported_tables($state['manifest']);
                                if (empty($missing)) {
                                        $state['overlap_db_done'] = true;
                                        $state['tables_imported'] = count(HostWPIO_FM_Db_Importer::temp_tables());
                                        self::note_skipped_session_vars($job_dir, $state, $import['cursor']);
                                        HostWPIO_FM_Logger::log($job_dir, 'info', 'Database imported (' . $import['stmts'] . ' statements, ' . $state['tables_imported'] . ' tables) while files are still transferring!');
                                } elseif (empty($state['overlap_db_retry'])) {
                                        $state['overlap_db_retry'] = true;
                                        $state['import_cursor'] = array();
                                        HostWPIO_FM_Logger::log($job_dir, 'warn', 'Pre-pull table verification found gaps — re-importing with the latest manifest.');
                                }
                        }
                }

                // ─────────────────────────────────────────────────────────────
                // Run the puller for this tick — download archive parts from the source.
                $result = HostWPIO_FM_Puller::pull_tick($job_dir, $state['manifest'], $state['pull_cursor'], self::remote($state));

                // Transfer rate (EMA-smoothed, bytes/sec) for the UI speed readout.
                // A tick with NO byte movement decays the shown rate toward zero so
                // stalls are reflected honestly instead of freezing the last number.
                $now = microtime(true);
                $prev_bytes = isset($state['rate_bytes']) ? (float) $state['rate_bytes'] : 0;
                $prev_time = isset($state['rate_time']) ? (float) $state['rate_time'] : 0;
                if ($prev_time > 0 && $now > $prev_time) {
                        $elapsed = $now - $prev_time;
                        if ($result['bytes_done'] > $prev_bytes) {
                                $instant = ($result['bytes_done'] - $prev_bytes) / $elapsed;
                                $prev_rate = isset($state['progress']['rate']) ? (float) $state['progress']['rate'] : $instant;
                                $state['progress']['rate'] = 0.7 * $prev_rate + 0.3 * $instant;
                                // Reset the zero-progress tick counter — bytes are flowing.
                                $state['zero_progress_ticks'] = 0;
                        } elseif (!empty($state['progress']['rate']) && $elapsed >= 5) {
                                // After 2 consecutive zero-progress ticks (>=10s of
                                // zero bytes), set rate to 0 immediately so the UI
                                // shows "stalled" instead of a fake number.
                                $state['zero_progress_ticks'] = isset($state['zero_progress_ticks']) ? (int) $state['zero_progress_ticks'] + 1 : 1;
                                if ($state['zero_progress_ticks'] >= 2) {
                                        $state['progress']['rate'] = 0;
                                } else {
                                        // First zero-progress tick: hold the rate for
                                        // one more sample (could be a sub-5s gap) but
                                        // don't decay — prevents the fake halving.
                                }
                        }
                }
                $state['rate_bytes'] = $result['bytes_done'];
                $state['rate_time'] = $now;

                // ─────────────────────────────────────────────────────────────
                // SLOW-HOST WARNING. A sustained, slow-but-positive transfer
                // rate usually means host-side CPU/bandwidth throttling (on the
                // source, the destination, or the network between them) — not a
                // stuck migration. Warn once the EMA rate stays under
                // SLOW_RATE_BPS for SLOW_WARN_AFTER seconds; recovers once it
                // climbs back above SLOW_RECOVER_BPS. Emitted once per job.
                if (!isset($state['slow_since'])) {
                        $state['slow_since'] = 0;
                }
                $rate_now = isset($state['progress']['rate']) ? (float) $state['progress']['rate'] : 0;
                if ($rate_now > 0 && $rate_now < HOSTWPIO_FM_SLOW_RATE_BPS) {
                        if (0 === (int) $state['slow_since']) {
                                $state['slow_since'] = time();
                        } elseif (empty($state['slow_warned']) && (time() - (int) $state['slow_since']) >= HOSTWPIO_FM_SLOW_WARN_AFTER) {
                                $state['slow_warned'] = true;
                                $slow_msg = sprintf(
                                        /* translators: %s: measured transfer speed, e.g. "310 KB/s" */
                                        __('⚠ Transfer speed is very slow (~%s). This is set by whichever host is slower — the SOURCE server’s CPU/bandwidth throttling is just as common as the destination’s, and so is a slow network path between the two. The migration will keep going, but it may take a long time; if this is unexpected, check both hosts for limits (I/O, CPU, bandwidth) or contact your host.', 'fast-migrate-server-to-server'),
                                        HostWPIO_FM_Helpers::human_bytes($rate_now) . '/s'
                                );
                                $state['warnings'] = HostWPIO_FM_Helpers::append_warnings($state['warnings'], $slow_msg);
                                HostWPIO_FM_Logger::log($job_dir, 'warn', sprintf('Slow transfer detected: %s/s sustained for %ds — warning surfaced to the user.', HostWPIO_FM_Helpers::human_bytes($rate_now), HOSTWPIO_FM_SLOW_WARN_AFTER));
                        }
                } elseif ($rate_now >= HOSTWPIO_FM_SLOW_RECOVER_BPS || 0 === $rate_now) {
                        // Fully recovered (or unknown/stalled) — clear the timer.
                        $state['slow_since'] = 0;
                }
                // else: rate between slow and recovered — hold the timer so brief
                // dips above the threshold don't reset a genuinely slow run.

                // Log each archive the moment it completes (visible progress beats).
                // Tracks which archive NAMES have already been logged and confirms
                // each not-yet-logged archive is genuinely present on disk (via
                // HostWPIO_FM_Puller::is_satisfied()) — correct regardless of
                // completion order in parallel paths, never logs twice.
                $logged_archives = isset($state['logged_archives']) ? $state['logged_archives'] : array();
                foreach ($state['manifest']['archives'] as $archive) {
                        if (isset($logged_archives[$archive['name']])) {
                                continue;
                        }
                        if (!HostWPIO_FM_Puller::is_satisfied($job_dir, $archive['name'])) {
                                continue;
                        }
                        HostWPIO_FM_Logger::log(
                                $job_dir,
                                'info',
                                sprintf(
                                        'Archive received & checksum verified: %s (%s).',
                                        $archive['name'],
                                        HostWPIO_FM_Helpers::human_bytes($archive['bytes'])
                                )
                        );
                        $logged_archives[$archive['name']] = true;
                }
                $state['logged_archives'] = $logged_archives;

                // Surface adaptive stream changes in the log.
                $prev_streams = isset($state['pull_cursor']['streams']) ? (int) $state['pull_cursor']['streams'] : 0;
                $new_streams = isset($result['cursor']['streams']) ? (int) $result['cursor']['streams'] : 0;
                if ($new_streams && $prev_streams && $new_streams !== $prev_streams) {
                        HostWPIO_FM_Logger::log(
                                $job_dir,
                                'info',
                                $new_streams > $prev_streams
                                ? sprintf('Throughput rising — increasing to %d parallel streams.', $new_streams)
                                : sprintf('Backing off to %d parallel streams (more was not faster).', $new_streams)
                        );
                }
                if (!empty($result['cursor']['segments']) && empty($state['pull_cursor']['segments'])) {
                        HostWPIO_FM_Logger::log($job_dir, 'info', 'Tail accelerator: splitting the last large archive into byte-range segments so all streams stay busy.');
                }

                $state['pull_cursor'] = $result['cursor'];
                $state['progress']['bytes_done'] = $result['bytes_done'];
                if ($result['label']) {
                        $state['progress']['label'] = $result['label'];
                }

                if (empty($state['last_heartbeat']) || (time() - (int) $state['last_heartbeat']) >= 10) {
                        $total_b = (float) $state['progress']['bytes_total'];
                        $done_b = (float) $result['bytes_done'];
                        $remaining = max(0, $total_b - $done_b);
                        $pct = $total_b > 0 ? round(100 * $done_b / $total_b) : 0;
                        $rate = !empty($state['progress']['rate']) ? (float) $state['progress']['rate'] : 0;
                        $extra = $rate > 0 ? ' at ' . HostWPIO_FM_Helpers::human_bytes($rate) . '/s' : '';
                        $eta = '';
                        if ($rate > 1024 && $remaining > 0) {
                                $secs = (int) ($remaining / $rate);
                                $eta = $secs >= 90 ? ', ~' . round($secs / 60) . ' min left' : ', ~' . $secs . 's left';
                        }
                        HostWPIO_FM_Logger::log(
                                $job_dir,
                                'info',
                                sprintf(
                                        'Transferring: %s of %s received (%d of %d archives)%s — %d%% done, %s remaining%s',
                                        HostWPIO_FM_Helpers::human_bytes($done_b),
                                        HostWPIO_FM_Helpers::human_bytes($total_b),
                                        isset($result['done_count']) ? (int) $result['done_count'] : 0,
                                        count($state['manifest']['archives']),
                                        $extra,
                                        $pct,
                                        HostWPIO_FM_Helpers::human_bytes($remaining),
                                        $eta
                                )
                        );
                        $state['last_heartbeat'] = time();
                }

                if ($result['error']) {
                        $state['errors'][] = $result['error']->get_error_message();
                        $state['phase'] = 'failed';
                        HostWPIO_FM_Logger::log($job_dir, 'error', 'Pull failed: ' . $result['error']->get_error_message());
                        return $state;
                }

                // Stall guard with POLITE-MODE de-escalation. Ladder:
                //   ~75s zero progress  → drop to ONE gentle stream, kill in-flight
                //                         processes, back off, retry.
                //   4+ more minutes still zero → fail with host-aware guidance.
                $state['stall_bytes'] = isset($state['stall_bytes']) ? $state['stall_bytes'] : -1;
                if ((float) $result['bytes_done'] > (float) $state['stall_bytes']) {
                        $state['stall_bytes'] = (float) $result['bytes_done'];
                        $state['stall_since'] = time();
                } elseif (!empty($state['stall_since']) && !$result['complete']) {
                        $stalled_for = time() - (int) $state['stall_since'];

                        // WAF-aware polite mode trigger: a 401/403 from the
                        // source's WAF/security plugin means the block has
                        // nothing to do with parallelism — dropping to 1 stream
                        // doesn't help. The pullers set waf_detected on these
                        // codes. When WAF activity is recent (within 120 s),
                        // skip polite mode and use a more generous stall window
                        // — most WAFs unblock an IP after 30–60 s of silence.
                        $waf_active = !empty($state['pull_cursor']['waf_detected'])
                                && (time() - (int) $state['pull_cursor']['waf_detected']) < 120;

                        // Track whether the host has EVER explicitly told us to
                        // slow down (429/503). Used to size the polite-mode
                        // failure window: if the host explicitly said "slow down",
                        // give polite mode a generous 600s; if it never did
                        // (silent CDN/firewall block), cap at 180s so we don't
                        // waste the user's time.
                        $seen_rate_limit = !empty($state['pull_cursor']['seen_rate_limit']);

                        // At 75s zero progress, enter polite mode (1 stream +
                        // backoff) UNLESS the stall is WAF-related (401/403).
                        // Polite mode helps traditional rate-limiters and gives
                        // the source a chance to recover from transient blocks.
                        // WAF blocks are handled separately below (polite mode
                        // doesn't help — a single request gets the same 401).
                        if ($stalled_for > 75 && empty($state['pull_cursor']['polite']) && !$waf_active) {
                                HostWPIO_FM_Puller_Native::kill_all($state['pull_cursor']);
                                $state['pull_cursor']['polite'] = true;
                                // FULL reset of native-puller state: not just procs
                                // and segments, but also the per-archive flags that
                                // can silently prevent re-spawning (no_segment from
                                // a failed reassembly, waf_cooldown from a stale 401,
                                // leftover batch records, chunk-fail counters).
                                // Without this, an archive that hit a reassembly
                                // failure before the stall would be permanently
                                // skipped even in polite mode.
                                $state['pull_cursor']['procs'] = array();
                                unset($state['pull_cursor']['segments']);
                                unset($state['pull_cursor']['batches']);
                                unset($state['pull_cursor']['no_segment']);
                                unset($state['pull_cursor']['waf_cooldown']);
                                unset($state['pull_cursor']['chunk_fails']);
                                unset($state['pull_cursor']['chunk_fail_logged']);
                                $state['pull_cursor']['last_spawn'] = 0;
                                $state['stall_since'] = time();
                                $state['progress']['label'] = __('The source host is limiting parallel downloads — switching to a single gentle stream…', 'fast-migrate-server-to-server');
                                $state['warnings'] = HostWPIO_FM_Helpers::append_warnings($state['warnings'], __('The source host appears to rate-limit bulk downloads. Continuing politely with one stream — slower, but it usually gets through.', 'fast-migrate-server-to-server'));
                                HostWPIO_FM_Logger::log($job_dir, 'warn', 'Zero progress for ' . $stalled_for . 's — POLITE MODE: dropping to 1 stream with backoff (all native-puller state reset).');
                                return $state;
                        }

                        // WAF stall handling: 401/403 from the source. Polite
                        // mode is counterproductive. Give the WAF 180s to clear;
                        // if it does, parallel streams resume. If not, fail with
                        // WAF-specific guidance.
                        if ($waf_active && $stalled_for > 180 && empty($state['pull_cursor']['polite'])) {
                                $state['errors'][] = __('A security plugin or WAF on the SOURCE site is blocking download requests (HTTP 401/403). This is not a rate limit — reducing parallel streams does not help. Options: temporarily disable the security plugin or WAF rule on the source site for this migration, whitelist this server\'s IP, or re-run during off-peak hours.', 'fast-migrate-server-to-server');
                                $state['phase'] = 'failed';
                                HostWPIO_FM_Logger::log($job_dir, 'error', 'Pull stalled at ' . HostWPIO_FM_Helpers::human_bytes($result['bytes_done']) . ' — WAF block on source did not clear after 3 min. Failing with guidance.');
                                return $state;
                        }

                        // Polite-mode failure window: if the host explicitly
                        // signaled rate-limiting (429/503), give 600s for
                        // backoff cycles to work. If no explicit signal was
                        // ever seen (silent block), cap at 180s — polite mode
                        // is unlikely to help a CDN/firewall that drops
                        // connections without any HTTP status.
                        $stall_limit = !empty($state['pull_cursor']['polite']) ? 600 : 240;
                        if (!$seen_rate_limit && !$waf_active) {
                                $stall_limit = min($stall_limit, 180);
                        }
                        if (!empty($state['pull_cursor']['backoff_until']) && time() < (int) $state['pull_cursor']['backoff_until']) {
                                $stall_limit += (int) $state['pull_cursor']['backoff'];
                        }
                        if ($stalled_for > $stall_limit) {
                                $state['errors'][] = !empty($state['pull_cursor']['polite'])
                                        ? __('Transfer stalled even with a single gentle stream. The source host is blocking bulk downloads from this server (strict WAF or PHP worker limits — common on tightly managed platforms). Options: re-run during the source’s off-peak hours, ask the source host to allowlist this server’s IP, or use their export tool to move the site out.', 'fast-migrate-server-to-server')
                                        : __('Transfer stalled — no progress for over 4 minutes on the remaining archive(s). This usually means a proxy/CDN in front of the source is interfering with large downloads. Try again; if it persists, temporarily bypass the source’s proxy/CDN for the migration.', 'fast-migrate-server-to-server');
                                $state['phase'] = 'failed';
                                HostWPIO_FM_Logger::log($job_dir, 'error', 'Pull stalled at ' . HostWPIO_FM_Helpers::human_bytes($result['bytes_done']) . (!empty($state['pull_cursor']['polite']) ? ' (even in polite mode)' : '') . ' — failing with guidance.');
                                return $state;
                        }
                }

                // DB OVERLAP: once every published DB part is verified locally,
                // import it in this tick's spare time — while file parts keep downloading.
                // NOTE: This is safe because DB import writes to TEMP tables only,
                // not touching live data until swap phase.
                if (empty($state['overlap_db_done']) && self::db_parts_ready($job_dir, $state) && HostWPIO_FM_Helpers::have_time(4.0)) {
                        $import = HostWPIO_FM_Db_Importer::import_tick($job_dir, $state['manifest'], $state['import_cursor']);
                        $state['import_cursor'] = $import['cursor'];
                        if ($import['error']) {
                                $state['errors'][] = $import['error'];
                                $state['phase'] = 'failed';
                                HostWPIO_FM_Logger::log($job_dir, 'error', 'Import failed (overlapped): ' . $import['error']);
                                return $state;
                        }
                        if ($import['complete']) {
                                $missing = self::verify_imported_tables($state['manifest']);
                                if (!empty($missing)) {
                                        // The manifest may have grown between the
                                        // last import tick and now (an extra db part published
                                        // late). Retry the import once with the fresh manifest
                                        // before declaring failure. Do NOT drop temp tables here —
                                        // the dump's DROP TABLE IF EXISTS handles cleanup per-table,
                                        // and dropping ALL tables would destroy tables that were
                                        // already successfully imported.
                                        if (empty($state['overlap_db_retry'])) {
                                                $state['overlap_db_retry'] = true;
                                                $state['import_cursor'] = array();
                                                HostWPIO_FM_Logger::log($job_dir, 'warn', 'Table verification found gaps (' . implode(', ', array_slice($missing, 0, 5)) . '…) — re-importing with the latest manifest.');
                                                return $state;
                                        }
                                        $state['errors'][] = sprintf(
                                                /* translators: %s: table list */
                                                __('Import incomplete — missing tables: %s. The live site was NOT touched. Re-run the migration.', 'fast-migrate-server-to-server'),
                                                implode(', ', array_slice($missing, 0, 10)) . (count($missing) > 10 ? '…' : '')
                                        );
                                        $state['phase'] = 'failed';
                                        HostWPIO_FM_Logger::log($job_dir, 'error', 'Table verification failed (overlapped): missing ' . implode(', ', $missing));
                                        return $state;
                                }
                                $state['overlap_db_done'] = true;
                                $state['tables_imported'] = count(HostWPIO_FM_Db_Importer::temp_tables());
                                self::note_skipped_session_vars($job_dir, $state, $import['cursor']);
                                HostWPIO_FM_Logger::log($job_dir, 'info', 'Database imported (' . $import['stmts'] . ' statements, ' . $state['tables_imported'] . ' tables) while files are still transferring!');
                        }
                }

                // SEQUENTIAL PHASE ARCHITECTURE:
                // Deliberately NOT "hot extraction" (extracting while still
                // downloading) — this uses a sequential Updraft-style approach:
                //
                //   Phase 1: DOWNLOAD  - Download ALL archives completely (this phase)
                //   Phase 2: EXTRACT    - Extract all archives sequentially (after download)
                //   Phase 3: IMPORT_DB  - Import database (or done during download via overlap)
                //   Phase 4: REPLACE    - URL rewriting
                //   Phase 5: SWAP       - Atomic file/DB swap
                //
                // This eliminates I/O contention that caused file skipping issues
                // when disk was busy with simultaneous download + extract + zip operations.
                // The parallel download speed is preserved; only extraction is deferred.

                if ($result['complete']) {
                        // All archives downloaded! Validate them before proceeding.
                        $validation = self::validate_downloaded_archives($job_dir, $state['manifest']);
                        if (is_wp_error($validation)) {
                                $state['errors'][] = $validation->get_error_message();
                                $state['phase'] = 'failed';
                                HostWPIO_FM_Logger::log($job_dir, 'error', 'Archive validation failed: ' . $validation->get_error_message());
                                return $state;
                        }

                        HostWPIO_FM_Logger::log($job_dir, 'info', sprintf(
                                'All %d archives downloaded & validated (%s total). Proceeding to extraction.',
                                count($state['manifest']['archives']),
                                HostWPIO_FM_Helpers::human_bytes($result['bytes_done'])
                        ));

                        // Files ALWAYS need extraction — the downloaded archives are
                        // still zipped, and tick_extract() is the only phase that
                        // unzips them into the staging dir the swap step reads from.
                        // The overlap_db_done flag (DB import already finished during
                        // the download-overlap window — the common fast path) only
                        // controls what tick_extract() does AFTER extraction
                        // completes (skip straight to rewrite_assets instead of
                        // import_db); it must never skip extraction itself, or the
                        // staging dir is missing and the swap step fails with
                        // "Staging directory missing." on every migration whose DB
                        // import happens to finish before the file downloads do.
                        $state['phase'] = 'extract';
                        $state['progress']['label'] = __('Transfer complete. Extracting files…', 'fast-migrate-server-to-server');
                        HostWPIO_FM_Logger::log($job_dir, 'info', 'All archives downloaded. Starting sequential extraction phase.');
                }
                return $state;
        }

        /**
         * Are all database parts published, downloaded and verified?
         *
         * The source dumps the DB first and flags it via db_tables in the live
         * manifest; we additionally require every db/* archive to exist locally
         * (verified by the puller before rename — local presence = checksummed).
         *
         * @param string $job_dir Job dir.
         * @param array  $state   State.
         * @return bool
         */
        private static function db_parts_ready($job_dir, $state)
        {
                if (empty($state['manifest']['db_tables'])) {
                        return false; // DB not fully published yet.
                }
                $found = 0;
                foreach ($state['manifest']['archives'] as $archive) {
                        if ('db' !== $archive['component']) {
                                continue;
                        }
                        if (!file_exists(HostWPIO_FM_Puller::local_path($job_dir, $archive['name']))) {
                                return false;
                        }
                        $found++;
                }
                return $found > 0;
        }

        /**
         * DB import phase.
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_import($job_dir, $state)
        {
                $result = HostWPIO_FM_Db_Importer::import_tick($job_dir, $state['manifest'], $state['import_cursor']);

                $db_parts = 0;
                foreach ($state['manifest']['archives'] as $a) {
                        if ('db' === $a['component']) {
                                $db_parts++;
                        }
                }
                $part_now = isset($result['cursor']['part']) ? min($result['cursor']['part'] + 1, $db_parts) : 1;

                $state['import_cursor'] = $result['cursor'];
                $state['progress']['label'] = sprintf(
                        /* translators: 1: statements 2: current part 3: total parts */
                        __('Importing database — %1$s statements executed (part %2$d of %3$d)', 'fast-migrate-server-to-server'),
                        number_format_i18n($result['stmts']),
                        $part_now,
                        max(1, $db_parts)
                );

                if (empty($state['last_heartbeat']) || (time() - (int) $state['last_heartbeat']) >= 10) {
                        HostWPIO_FM_Logger::log($job_dir, 'info', sprintf('Importing database: %s statements executed, part %d/%d…', number_format_i18n($result['stmts']), $part_now, max(1, $db_parts)));
                        $state['last_heartbeat'] = time();
                }

                if ($result['error']) {
                        $state['errors'][] = $result['error'];
                        $state['phase'] = 'failed';
                        HostWPIO_FM_Logger::log($job_dir, 'error', 'Import failed: ' . $result['error']);
                        return $state;
                }

                if ($result['complete']) {
                        // Verify every dumped table actually arrived. A truncated dump
                        // must fail HERE, loudly — not as mystery errors on the live site.
                        $missing = self::verify_imported_tables($state['manifest']);
                        if (!empty($missing)) {
                                $state['errors'][] = sprintf(
                                        /* translators: %s: table list */
                                        __('Import incomplete — missing tables: %s. The live site was NOT touched. Re-run the migration.', 'fast-migrate-server-to-server'),
                                        implode(', ', array_slice($missing, 0, 10)) . (count($missing) > 10 ? '…' : '')
                                );
                                $state['phase'] = 'failed';
                                HostWPIO_FM_Logger::log($job_dir, 'error', 'Table verification failed: ' . implode(', ', $missing));
                                return $state;
                        }
                        $state['tables_imported'] = count(HostWPIO_FM_Db_Importer::temp_tables());
                        self::note_skipped_session_vars($job_dir, $state, $result['cursor']);
                        $state['phase'] = 'replace';
                        $state['progress']['label'] = __('Database imported. Rewriting URLs…', 'fast-migrate-server-to-server');
                        HostWPIO_FM_Logger::log($job_dir, 'info', 'Database import complete (' . $result['stmts'] . ' statements, ' . $state['tables_imported'] . ' tables verified).');
                }
                return $state;
        }

        /**
         * Validate all downloaded archives after transfer completes.
         *
         * This is a critical integrity check that ensures every archive:
         * 1. Exists on disk (not missing)
         * 2. Has valid ZIP structure (can be opened)
         * 3. Contains expected entries (not empty/corrupt)
         * 4. Matches SHA256 checksum from manifest
         *
         * Modeled after UpdraftPlus's post-backup validation pattern.
         *
         * @param string $job_dir   Job directory.
         * @param array  $manifest Source manifest with archive metadata.
         * @return true|WP_Error True if all valid, WP_Error with details if any fail.
         */
        private static function validate_downloaded_archives($job_dir, array $manifest)
        {
                if (empty($manifest['archives'])) {
                        return new WP_Error('hostwpio_fm_no_archives', __('No archives found in manifest — source backup may have failed.', 'fast-migrate-server-to-server'));
                }

                $failed = array();
                $total_size = 0;

                foreach ($manifest['archives'] as $archive) {
                        $local_path = HostWPIO_FM_Puller::local_path($job_dir, $archive['name']);
                        $is_gz = (substr($archive['name'], -3) === '.gz'); // DB dumps
                        $is_zip = (substr($archive['name'], -4) === '.zip');

                        // Check 1: File exists
                        if (!file_exists($local_path)) {
                                $failed[] = sprintf('Missing: %s', $archive['name']);
                                HostWPIO_FM_Logger::log($job_dir, 'error', 'Validation failed - archive missing: ' . $archive['name']);
                                continue;
                        }

                        // Check 2: File has reasonable size (gzip min is 10 bytes, zip min is 22)
                        clearstatcache(true, $local_path);
                        $file_size = filesize($local_path);
                        $min_size = $is_gz ? 10 : 22;
                        if (false === $file_size || $file_size < $min_size) {
                                $failed[] = sprintf('Too small/corrupt (%d bytes): %s', $file_size ?: 0, $archive['name']);
                                HostWPIO_FM_Logger::log($job_dir, 'error', 'Validation failed - archive too small: ' . $archive['name'] . ' (' . ($file_size ?: 0) . ' bytes)');
                                continue;
                        }

                        $total_size += $file_size;

                        // Check 3: Validate structure based on file type
                        if ($is_gz) {
                                // GZ files: Verify gzip magic bytes (1f 8b) — a bounded
                                // 2-byte read, so a single file_get_contents() call with
                                // an explicit length is simpler and just as safe as a
                                // fopen/fread/fclose triplet for this tiny, fixed-size read.
                                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                                $magic = (string) file_get_contents($local_path, false, null, 0, 2);
                                if ($magic !== "\x1f\x8b") {
                                        $failed[] = sprintf('Invalid GZIP header: %s', $archive['name']);
                                        HostWPIO_FM_Logger::log($job_dir, 'error', 'Validation failed - invalid gzip: ' . $archive['name']);
                                        continue;
                                }
                                // GZ passes on valid header — no ZipArchive needed
                        } elseif ($is_zip && class_exists('ZipArchive')) {
                                // ZIP files: Open and verify entries (defensive — no CHECKCONS)
                                $entry_count = null;
                                try {
                                        $zip_test = new ZipArchive();
                                        $open_res = @$zip_test->open($local_path);
                                        if (true === $open_res) {
                                                $entry_count = $zip_test->numFiles;
                                                @$zip_test->close();
                                        } else {
                                                // Open failed — don't touch the object further
                                                $failed[] = sprintf('Cannot open ZIP (code %d): %s', $open_res, $archive['name']);
                                                HostWPIO_FM_Logger::log($job_dir, 'error', 'Validation failed - corrupt zip: ' . $archive['name'] . ' (code ' . $open_res . ')');
                                                continue;
                                        }
                                } catch (\Exception $e) {
                                        $failed[] = sprintf('ZIP exception (%s): %s', $e->getMessage(), $archive['name']);
                                        HostWPIO_FM_Logger::log($job_dir, 'error', 'ZIP exception on ' . $archive['name'] . ': ' . $e->getMessage());
                                        continue;
                                } catch (\Error $e) {
                                        $failed[] = sprintf('ZIP error (%s): %s', $e->getMessage(), $archive['name']);
                                        HostWPIO_FM_Logger::log($job_dir, 'error', 'ZIP error on ' . $archive['name'] . ': ' . $e->getMessage());
                                        continue;
                                }
                                if (!isset($entry_count) || $entry_count <= 0) {
                                        $failed[] = sprintf('Empty ZIP (0 entries): %s', $archive['name']);
                                        HostWPIO_FM_Logger::log($job_dir, 'error', 'Validation failed - empty archive: ' . $archive['name']);
                                        continue;
                                }
                        }

                        // Check 4: SHA256 checksum matches manifest
                        if (!empty($archive['sha256'])) {
                                $actual_hash = HostWPIO_FM_Helpers::sha256_file($local_path);
                                if (!hash_equals($archive['sha256'], (string) $actual_hash)) {
                                        $failed[] = sprintf('Checksum mismatch: %s', $archive['name']);
                                        HostWPIO_FM_Logger::log($job_dir, 'error', 'Validation failed - checksum mismatch: ' . $archive['name']);
                                        continue;
                                }
                        }
                }

                if (!empty($failed)) {
                        $message = sprintf(
                                /* translators: %d: number of failed archives, %s: list of failures */
                                _n(
                                        '%1$d archive failed validation: %2$s. The migration cannot proceed safely. Please re-run the migration from the beginning.',
                                        '%1$d archives failed validation: %2$s. The migration cannot proceed safely. Please re-run the migration from the beginning.',
                                        count($failed),
                                        'fast-migrate-server-to-server'
                                ),
                                count($failed),
                                implode('; ', array_slice($failed, 0, 5)) . (count($failed) > 5 ? '…' : '')
                        );
                        return new WP_Error('hostwpio_fm_validation_failed', $message);
                }

                HostWPIO_FM_Logger::log($job_dir, 'info', sprintf(
                        'Archive validation passed: %d archives verified (%s total), all checksums match.',
                        count($manifest['archives']),
                        HostWPIO_FM_Helpers::human_bytes($total_size)
                ));

                return true;
        }

        /**
         * Surface any cross-engine SQL statements (e.g. session variables the
         * destination database doesn't recognize) that were safely skipped
         * during import, as an informational note rather than leaving them
         * silently discarded. Data tables are never affected by this.
         *
         * @param string $job_dir Job dir.
         * @param array  $state   State (by ref).
         * @param array  $cursor  Import cursor.
         * @return void
         */
        private static function note_skipped_session_vars($job_dir, &$state, $cursor)
        {
                if (empty($cursor['skipped_session_vars']) || !is_array($cursor['skipped_session_vars'])) {
                        return;
                }
                $count = count($cursor['skipped_session_vars']);
                $note = sprintf(
                        /* translators: %d: number of statements skipped */
                        _n(
                                'Note: %d database configuration statement from the source could not be applied on this server and was safely skipped (it does not affect your data or content).',
                                'Note: %d database configuration statements from the source could not be applied on this server and were safely skipped (they do not affect your data or content).',
                                $count,
                                'fast-migrate-server-to-server'
                        ),
                        $count
                );
                $state['warnings'] = HostWPIO_FM_Helpers::append_warnings($state['warnings'], $note);
                HostWPIO_FM_Logger::log($job_dir, 'info', 'Skipped ' . $count . ' cross-engine SQL configuration statement(s) during import (data unaffected).');
        }

        /**
         * Compare imported temp tables against the manifest's dumped table list.
         *
         * @param array $manifest Manifest.
         * @return string[] Missing (unprefixed) table names.
         */
        private static function verify_imported_tables($manifest)
        {
                global $wpdb;
                if (empty($manifest['db_tables'])) {
                        return array(); // Pre-0.1.5 source: nothing to verify against.
                }
                $tmp_prefix = HOSTWPIO_FM_TMP_PREFIX . $wpdb->prefix;
                $have = array();
                foreach (HostWPIO_FM_Db_Importer::temp_tables() as $t) {
                        $have[substr($t, strlen($tmp_prefix))] = true;
                }
                $missing = array();
                foreach ($manifest['db_tables'] as $expected) {
                        if (!isset($have[$expected['name']])) {
                                $missing[] = $expected['name'];
                        }
                }
                return $missing;
        }

        /**
         * Search-replace phase (on temp tables).
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_replace($job_dir, $state)
        {
                $map = HostWPIO_FM_Replacer::build_map($state['manifest']['source']);
                $result = HostWPIO_FM_Replacer::replace_tick($state['replace_cursor'], $map);

                $tables_total = isset($result['cursor']['tables']) ? count($result['cursor']['tables']) : 0;
                $tables_done = isset($result['cursor']['table_index']) ? (int) $result['cursor']['table_index'] : 0;

                $state['replace_cursor'] = $result['cursor'];
                $state['replaced_values'] = $result['replaced'];
                $state['progress']['label'] = sprintf(
                        /* translators: 1: tables done 2: tables total 3: values updated */
                        __('Rewriting URLs — table %1$d of %2$d (%3$s values updated)', 'fast-migrate-server-to-server'),
                        min($tables_done + 1, $tables_total),
                        max(1, $tables_total),
                        number_format_i18n($result['replaced'])
                );

                if (empty($state['last_heartbeat']) || (time() - (int) $state['last_heartbeat']) >= 10) {
                        HostWPIO_FM_Logger::log($job_dir, 'info', sprintf('Rewriting URLs: table %d/%d, %s values updated…', min($tables_done + 1, $tables_total), max(1, $tables_total), number_format_i18n($result['replaced'])));
                        $state['last_heartbeat'] = time();
                        HostWPIO_FM_State::touch_current_lock();
                }

                if ($result['complete']) {
                        // SEQUENTIAL FLOW: extraction happens BEFORE this phase.
                        // If we're here, files are already extracted. Move to asset rewriting.
                        $state['phase'] = 'rewrite_assets';
                        $state['progress']['label'] = __('URLs rewritten. Updating URLs inside asset files…', 'fast-migrate-server-to-server');
                        HostWPIO_FM_Logger::log($job_dir, 'info', 'Search-replace complete (' . $result['replaced'] . ' values).');
                }
                return $state;
        }

        /**
         * Extract phase.
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_extract($job_dir, $state)
        {
                // Mid-migration disk-space guard — extraction also writes large
                // amounts of new data to disk on the destination.
                $disk_err = HostWPIO_FM_Helpers::disk_space_critical(HostWPIO_FM_Helpers::content_dir());
                if (null !== $disk_err) {
                        $state['errors'][] = $disk_err;
                        $state['phase'] = 'failed';
                        HostWPIO_FM_Logger::log($job_dir, 'error', 'Aborting: ' . $disk_err);
                        return $state;
                }

                // One-time announcement of which unzip engine this migration is
                // using, mirroring the download phase's "Speed tier" line — so a
                // slow extraction phase is diagnosable from the activity log alone
                // instead of requiring code inspection to notice a silent fallback.
                if (empty($state['extract_cursor'])) {
                        $caps = get_option('hostwpio_fm_dest_caps', array());
                        $native_ready = !empty($caps['proc_open']) && !empty($caps['bin']['unzip'])
                                && apply_filters('hostwpio_fm_native_unzip', true);
                        HostWPIO_FM_Logger::log(
                                $job_dir,
                                'info',
                                $native_ready
                                ? 'Extraction engine: native unzip binary (fastest).'
                                : 'Extraction engine: PHP ZipArchive (native unzip unavailable on this server — slower on very large sites).'
                        );
                }

                $result = HostWPIO_FM_Unzipper::extract_tick($job_dir, $state['manifest'], $state['extract_cursor']);

                $state['extract_cursor'] = $result['cursor'];
                if ($result['label']) {
                        $state['progress']['label'] = $result['label'];
                }

                if (empty($state['last_heartbeat']) || (time() - (int) $state['last_heartbeat']) >= 10) {
                        HostWPIO_FM_Logger::log($job_dir, 'info', sprintf('Extracting files: %s entries unpacked…', number_format_i18n(isset($result['cursor']['extracted']) ? $result['cursor']['extracted'] : 0)));
                        $state['last_heartbeat'] = time();
                        // Keep the owner lock's heartbeat alive through the (often
                        // long) extraction phase so a second worker can never steal
                        // the job mid-extract and run it twice concurrently.
                        HostWPIO_FM_State::touch_current_lock();
                }

                if ($result['error']) {
                        $state['errors'][] = $result['error'];
                        $state['phase'] = 'failed';
                        HostWPIO_FM_Logger::log($job_dir, 'error', 'Extract failed: ' . $result['error']);
                        return $state;
                }

                if ($result['complete']) {
                        // Surface anything host-specific that was staged but will be skipped.
                        $staging = trailingslashit($job_dir) . 'staging';
                        foreach (HostWPIO_FM_Helpers::dropin_files() as $dropin) {
                                if (file_exists($staging . '/' . $dropin)) {
                                        HostWPIO_FM_Logger::log($job_dir, 'info', 'Skipping host-specific drop-in from source: ' . $dropin . ' (destination keeps its own).');
                                }
                        }
                        if (is_dir($staging . '/mu-plugins')) {
                                HostWPIO_FM_Logger::log($job_dir, 'info', 'Skipping mu-plugins from source (host-specific). Use the hostwpio_fm_include_mu_plugins filter to override.');
                        }

                        // SEQUENTIAL FLOW: After extraction, determine next phase.
                        // If DB was already imported during download overlap → the
                        // database URL/path search-replace (tick_replace(), which
                        // runs HostWPIO_FM_Replacer::replace_tick() across posts,
                        // postmeta, options, usermeta, etc.) has NOT run yet — it
                        // only ever runs as its own 'replace' phase. Jumping straight
                        // to 'rewrite_assets' would skip that phase entirely:
                        // rewrite_assets only touches static CSS/JS/JSON files, never
                        // the database, so every migrated post/option/usermeta value
                        // would silently keep pointing at the SOURCE site's URLs.
                        // Always go through 'replace' — its own completion routes to
                        // 'rewrite_assets' afterward (see tick_replace()).
                        // Otherwise (DB not yet imported) → import DB first, which
                        // itself transitions to 'replace' once done.
                        if (!empty($state['overlap_db_done'])) {
                                $state['phase'] = 'replace';
                                $state['progress']['label'] = __('Files extracted. Rewriting URLs…', 'fast-migrate-server-to-server');
                        } else {
                                $state['phase'] = 'import_db';
                                $state['progress']['label'] = __('Files extracted. Importing database…', 'fast-migrate-server-to-server');
                        }
                        HostWPIO_FM_Logger::log($job_dir, 'info', 'Extraction complete (' . $result['cursor']['extracted'] . ' entries).');
                }
                return $state;
        }

        /**
         * Asset-rewrite phase: source URLs inside staged css/js/json/svg files.
         *
         * Builders bake ABSOLUTE source URLs into generated files; the DB rewrite
         * can't reach those.
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_rewrite_assets($job_dir, $state)
        {
                $map = HostWPIO_FM_Replacer::build_map($state['manifest']['source']);

                // Two staging areas share this phase: the wp-content mirror
                // ('staging') and, if any root files were migrated, the site-root
                // mirror ('staging-root'). Tracked in SEPARATE state keys (not
                // nested inside asset_cursor): rewrite_tick() fully owns and
                // replaces its cursor argument on its first call for a given
                // staging dir, which would silently discard any extra keys nested
                // inside it.
                $result = HostWPIO_FM_Asset_Rewriter::rewrite_tick($job_dir, isset($state['asset_cursor']) ? $state['asset_cursor'] : array(), $map);
                $state['asset_cursor'] = $result['cursor'];

                $root_rewritten = isset($state['root_asset_rewritten']) ? (int) $state['root_asset_rewritten'] : 0;
                $rewritten = $result['rewritten'] + $root_rewritten;
                $state['progress']['label'] = sprintf(
                        /* translators: 1: rewritten 2: scanned */
                        __('Updating URLs inside asset files — %1$s files updated (%2$s checked)', 'fast-migrate-server-to-server'),
                        number_format_i18n($rewritten),
                        number_format_i18n(isset($result['cursor']['scanned']) ? $result['cursor']['scanned'] : 0)
                );

                if (empty($state['last_heartbeat']) || (time() - (int) $state['last_heartbeat']) >= 10) {
                        HostWPIO_FM_Logger::log($job_dir, 'info', sprintf('Rewriting asset files: %d updated, %d checked…', $rewritten, isset($result['cursor']['scanned']) ? $result['cursor']['scanned'] : 0));
                        $state['last_heartbeat'] = time();
                        HostWPIO_FM_State::touch_current_lock();
                }

                $root_staging_exists = is_dir(trailingslashit($job_dir) . 'staging-root');
                $root_done = !$root_staging_exists || !empty($state['root_asset_done']);

                if ($result['complete'] && !$root_done) {
                        // Main staging done; now do the small site-root staging area
                        // (.htaccess, robots.txt…) with its own independent cursor.
                        $root_cursor = isset($state['root_asset_cursor']) ? $state['root_asset_cursor'] : array();
                        $root_result = HostWPIO_FM_Asset_Rewriter::rewrite_tick($job_dir, $root_cursor, $map, 'staging-root');
                        $state['root_asset_cursor'] = $root_result['cursor'];
                        $state['root_asset_rewritten'] = $root_result['rewritten'];
                        if ($root_result['complete']) {
                                $state['root_asset_done'] = true;
                                $root_done = true;
                        }
                }

                $fully_complete = $result['complete'] && $root_done;

                if ($fully_complete) {
                        $state['phase'] = 'swap';
                        $state['progress']['label'] = __('Assets updated. Activating the migrated site…', 'fast-migrate-server-to-server');
                        HostWPIO_FM_Logger::log($job_dir, 'info', 'Asset rewrite complete (' . $rewritten . ' files updated) — generated CSS/JS now point at this site.');
                }
                return $state;
        }

        /**
         * Swap phase: prepare DB → swap files → swap DB. Steps tracked so a crash
         * mid-way resumes at the right step.
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_swap($job_dir, $state)
        {
                // The swap phase does heavy filesystem + DB work that can exceed
                // PHP's default max_execution_time on strict hosts. Raise the
                // limit via BOTH set_time_limit and ini_set — some hosts block
                // one but allow the other.
                if (function_exists('set_time_limit')) {
                        @set_time_limit(300); // phpcs:ignore
                }
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged
                @ini_set('max_execution_time', '300');
                // Override the default 45s tick budget for the swap phase —
                // file renames and DB RENAME TABLE need more headroom on large
                // sites. 120s is safe even on hosts with max_execution_time=120
                // (the budget is "time left", not "total time").
                HostWPIO_FM_Helpers::set_tick_budget(120);

                // Pre-issue the post-migration login URL BEFORE the swap kills the
                // admin's session: after the user table is replaced, this tab's AJAX
                // polls fail auth. The JS holds this URL and redirects to wp-login the
                // moment the session dies — the user signs in with the SOURCE site's
                // credentials (no auto-login by design).
                if (empty($state['login_redirect'])) {
                        // After signing in (with SOURCE credentials), land directly on
                        // the FastMigrate screen: the awaiting-confirm decision
                        // (keep it / rollback) is waiting there.
                        // HOSTWPIO_FM_ADMIN_SLUG (not HostWPIO_FM_Admin::SLUG): this
                        // tick can run via the watchdog cron, where is_admin() is
                        // false and HostWPIO_FM_Admin is never loaded — referencing
                        // the class here would fatal exactly when the plugin's own
                        // "safe to close this tab" background-processing promise is
                        // being relied on. See the constant's own comment.
                        $state['login_redirect'] = wp_login_url(admin_url('admin.php?page=' . HOSTWPIO_FM_ADMIN_SLUG));
                        HostWPIO_FM_State::write($job_dir, $state);
                }

                // PRE-SWAP PHP COMPATIBILITY GATE. A Composer platform check (or any
                // version_compare fatal) in a migrated plugin will brick the site
                // after the swap, including wp-login and our own pages. The swap tick
                // is the last guaranteed execution point — scan the staged plugins for
                // explicit PHP floors above this server's version and refuse the swap
                // BEFORE any damage.
                if (empty($state['php_gate_done'])) {
                        $php_reqs = self::scan_staged_php_requirements($job_dir);
                        $has_issues = !empty($php_reqs['plugins']) || !empty($php_reqs['themes']);

                        if ($has_issues && empty($state['php_gate_force'])) {
                                // PARK for a human decision instead of failing: the
                                // destination is untouched, and the user can either raise
                                // this server's PHP and re-run, or continue now with the
                                // incompatible plugins disabled.
                                $state['phase'] = 'php_gate_blocked';
                                $state['php_gate_blockers'] = $php_reqs;
                                $state['progress']['percent'] = 95;
                                $state['progress']['label'] = self::php_gate_blocked_message($state, $php_reqs);
                                $state['warnings'] = HostWPIO_FM_Helpers::append_warnings($state['warnings'], $state['progress']['label']);
                                HostWPIO_FM_Logger::log(
                                        $job_dir,
                                        'warn',
                                        'Pre-swap PHP gate: paused — ' . implode(', ', self::php_gate_flat_list($php_reqs)) . ' require newer PHP than ' . PHP_VERSION . '. Site untouched.'
                                );
                                HostWPIO_FM_State::write($job_dir, $state);
                                return $state;
                        }

                        if ($has_issues) {
                                // User chose "Migrate anyway": disable incompatible plugins
                                // (and switch away from an incompatible active theme) so the
                                // site cannot white-screen, then continue the swap.
                                $disabled = self::deactivate_incompatible_plugins($job_dir, $php_reqs['plugins']);
                                $theme_switch = self::switch_incompatible_theme($job_dir, $php_reqs['themes']);

                                if (!empty($disabled)) {
                                        $state['warnings'] = HostWPIO_FM_Helpers::append_warnings(
                                                $state['warnings'],
                                                sprintf(
                                                        /* translators: 1: PHP version 2: plugin list */
                                                        __('These migrated plugins were disabled because this server runs PHP %1$s but they require a newer version (they may not work at all here): %2$s. Raise this server’s PHP version, then re-enable them on the destination.', 'fast-migrate-server-to-server'),
                                                        PHP_VERSION,
                                                        implode(', ', array_map('basename', $disabled))
                                                )
                                        );
                                }
                                if (is_string($theme_switch) && 'none-compatible' !== $theme_switch) {
                                        $state['warnings'] = HostWPIO_FM_Helpers::append_warnings(
                                                $state['warnings'],
                                                sprintf(
                                                        /* translators: %s: theme slug */
                                                        __('The migrated site’s active theme requires a newer PHP version than this server runs, so it was switched to "%s". Raise this server’s PHP version, then re-activate your theme.', 'fast-migrate-server-to-server'),
                                                        $theme_switch
                                                )
                                        );
                                } elseif ('none-compatible' === $theme_switch) {
                                        $state['warnings'] = HostWPIO_FM_Helpers::append_warnings(
                                                $state['warnings'],
                                                __('The migrated site’s active theme requires a newer PHP version than this server runs, and no compatible theme is available — the site may display incorrectly until you raise this server’s PHP version.', 'fast-migrate-server-to-server')
                                        );
                                }
                                HostWPIO_FM_Logger::log(
                                        $job_dir,
                                        'warn',
                                        'Pre-swap PHP gate: user chose to continue — disabled ' . count($disabled) . ' incompatible plugin(s)' . (is_string($theme_switch) ? ', switched theme to ' . $theme_switch : '') . '.'
                                );
                        }

                        $state['php_gate_done'] = true;
                        HostWPIO_FM_Logger::log($job_dir, 'info', 'Pre-swap PHP gate: ' . ($has_issues ? 'forced through with incompatible items disabled (server PHP ' . PHP_VERSION . ').' : 'staged plugins/themes compatible with PHP ' . PHP_VERSION . '.'));
                        HostWPIO_FM_State::write($job_dir, $state);
                        // Only return if budget is low — on fast hosts the PHP gate
                        // takes <5s and we can continue to DB prep in the same tick.
                        // On strict hosts, the gate can take 10-20s, so we return
                        // to give DB prep a fresh tick.
                        if (!HostWPIO_FM_Helpers::have_time(30.0)) {
                                return $state;
                        }
                }

                // Step 0: prepare temp DB (remap prefixed keys, preserve options, ensure plugin active).
                if ($state['swap_step'] < 1) {
                        $source_prefix = isset($state['manifest']['source']['prefix']) ? $state['manifest']['source']['prefix'] : '';
                        $err = HostWPIO_FM_Swapper::prepare_db_swap($source_prefix);
                        if ($err) {
                                $state['errors'][] = $err;
                                $state['phase'] = 'failed';
                                HostWPIO_FM_Logger::log($job_dir, 'error', 'DB swap prep failed: ' . $err);
                                return $state;
                        }
                        $state['swap_step'] = 1;
                        HostWPIO_FM_State::write($job_dir, $state);
                        HostWPIO_FM_State::touch_current_lock();
                        // Only return if budget is low — on fast hosts DB prep takes
                        // <3s and we can continue to file swap in the same tick.
                        // On strict hosts, DB prep can take 10-30s, so we return
                        // to give file swap a fresh tick.
                        if (!HostWPIO_FM_Helpers::have_time(20.0)) {
                                HostWPIO_FM_Logger::log($job_dir, 'info', 'DB prep complete — file swap starts next tick.');
                                $state['progress']['label'] = __('Preparing file swap…', 'fast-migrate-server-to-server');
                                return $state;
                        }
                }

                // Step 1: swap files (can take 30-120s on large sites — touch lock
                // before and after to prevent it from expiring mid-rename).
                HostWPIO_FM_State::touch_current_lock();
                if ($state['swap_step'] < 2) {
                        // The .htaccess warning is already shown earlier at handshake
                        // (see tick_handshake()); this just logs a plain diagnostic
                        // line for the activity log.
                        if (empty($state['htaccess_check_done'])) {
                                $staged_htaccess = trailingslashit($job_dir) . 'staging-root/.htaccess';
                                if (file_exists($staged_htaccess)) {
                                        HostWPIO_FM_Logger::log($job_dir, 'warn', 'Migration includes a custom .htaccess — flagged as a possible 403-lockout cause.');
                                }
                                $state['htaccess_check_done'] = true;
                        }

                        HostWPIO_FM_Logger::log($job_dir, 'info', 'File swap: moving staged directories into wp-content…');
                        $err = HostWPIO_FM_Swapper::swap_files($job_dir);
                        if ($err) {
                                // "retry:" = budgeted work not finished (e.g. clearing a huge
                                // leftover rollback dir) — stay in the swap phase and continue
                                // next tick instead of failing.
                                if (0 === strpos($err, 'retry:')) {
                                        $state['progress']['label'] = substr($err, 6);
                                        if (empty($state['last_heartbeat']) || (time() - (int) $state['last_heartbeat']) >= 10) {
                                                HostWPIO_FM_Logger::log($job_dir, 'info', substr($err, 6));
                        $state['last_heartbeat'] = time();
                        HostWPIO_FM_State::touch_current_lock();
                }
                                        return $state;
                                }
                                $state['errors'][] = $err;
                                $state['phase'] = 'failed';
                                $state['rollback_available'] = true;
                                HostWPIO_FM_Logger::log($job_dir, 'error', 'File swap failed: ' . $err);
                                return $state;
                        }
                        $state['swap_step'] = 2;
                        HostWPIO_FM_State::write($job_dir, $state);
                }

                // Step 2: swap DB.
                if ($state['swap_step'] < 3) {
                        // Diagnostic: log temp table count right before swap.
                        $pre_swap_count = count(HostWPIO_FM_Db_Importer::temp_tables());

                        // SWAP-IN-PROGRESS DETECTION: if a previous tick started
                        // the swap but PHP was killed by max_execution_time before
                        // it could save state, MySQL may have completed the RENAME
                        // on its side. Detect this by checking: if there are NO
                        // temp tables but hfmold_* tables exist, the swap already
                        // happened — skip straight to step 3 without the 2-minute
                        // wait for a re-entered RENAME that would find nothing.
                        if (0 === $pre_swap_count) {
                                global $wpdb;
                                $old_like = $wpdb->esc_like(HOSTWPIO_FM_OLD_PREFIX . $wpdb->prefix) . '%';
                                $old_tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $old_like)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                                if (!empty($old_tables)) {
                                        HostWPIO_FM_Logger::log($job_dir, 'info', 'DB swap: already complete (detected on re-entry after timeout) — ' . count($old_tables) . ' old tables present, 0 temp tables.');
                                        $state['swap_step'] = 3;
                                        HostWPIO_FM_State::write($job_dir, $state);
                                        HostWPIO_FM_State::touch_current_lock();
                                        // Fall through to step 3 (don't return — keep working).
                                } else {
                                        $state['errors'][] = 'No imported tables found to swap.';
                                        $state['phase'] = 'failed';
                                        return $state;
                                }
                        } else {
                                // The RENAME TABLE with hundreds of pairs can take >60s
                                // on shared hosting. Give PHP enough headroom to let
                                // MySQL finish the atomic rename instead of being killed
                                // mid-statement. Try BOTH set_time_limit AND ini_set
                                // (some hosts block one but allow the other).
                                if (function_exists('set_time_limit')) {
                                        @set_time_limit(300); // phpcs:ignore
                                }
                                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged
                                @ini_set('max_execution_time', '300');

                                // Log the start only on the first batch (not on
                                // re-entries where the count is lower due to
                                // already-renamed tables).
                                if (empty($state['db_swap_started'])) {
                                        $state['db_swap_started'] = true;
                                        $state['db_swap_total'] = $pre_swap_count;
                                        HostWPIO_FM_Logger::log($job_dir, 'info', sprintf('DB swap: starting atomic RENAME for %d tables (this may take up to 2 min on shared hosts — do not close this page).', $pre_swap_count));
                                }

                                $swap_start = microtime(true);
                                $err = HostWPIO_FM_Swapper::swap_db();
                                $swap_elapsed = microtime(true) - $swap_start;
                                if ($err) {
                                        // "retry:" = batched RENAME didn't finish within the
                                        // tick budget — stay in the swap phase and continue
                                        // next tick. Tables already renamed are gone from
                                        // temp_tables(), so the next call picks up where this
                                        // one left off.
                                        if (0 === strpos($err, 'retry:')) {
                                                $state['progress']['label'] = substr($err, 6);
                                                if (empty($state['last_heartbeat']) || (time() - (int) $state['last_heartbeat']) >= 10) {
                                                        HostWPIO_FM_Logger::log($job_dir, 'info', substr($err, 6));
                                                        $state['last_heartbeat'] = time();
                                                }
                                                return $state;
                                        }
                                        $state['errors'][] = $err;
                                        $state['phase'] = 'failed';
                                        $state['rollback_available'] = true;
                                        HostWPIO_FM_Logger::log($job_dir, 'error', 'DB swap failed: ' . $err);
                                        return $state;
                                }
                                $total_swapped = !empty($state['db_swap_total']) ? (int) $state['db_swap_total'] : $pre_swap_count;
                                HostWPIO_FM_Logger::log($job_dir, 'info', sprintf('DB swap complete (%d tables renamed in %.1fs).', $total_swapped, $swap_elapsed));
                                $state['swap_step'] = 3;
                                HostWPIO_FM_State::write($job_dir, $state);
                                HostWPIO_FM_State::touch_current_lock();
                        }
                }

                // Step 3: carry over SAFE wp-config.php constants from the source
                // (memory limits, revision limits, etc.) — never the file itself,
                // never credentials, never anything the destination already defines.
                // Best-effort: a failure here is a WARNING, not a job failure — the
                // migration itself already succeeded.
                if ($state['swap_step'] < 4) {
                        $constants = isset($state['manifest']['wp_config_constants']) ? $state['manifest']['wp_config_constants'] : array();
                        $bridge = HostWPIO_FM_Wp_Config_Bridge::apply_safe_constants($constants);
                        if ($bridge['error']) {
                                $state['warnings'][] = $bridge['error'];
                                HostWPIO_FM_Logger::log($job_dir, 'warn', 'wp-config.php bridge: ' . $bridge['error']);
                        } elseif (!empty($bridge['applied'])) {
                                $state['warnings'][] = sprintf(
                                        /* translators: %s: comma-separated constant names */
                                        __('Carried over from the source’s wp-config.php: %s. This server’s database credentials and secret keys were, as always, left untouched.', 'fast-migrate-server-to-server'),
                                        implode(', ', $bridge['applied'])
                                );
                                HostWPIO_FM_Logger::log($job_dir, 'info', 'wp-config.php: applied safe settings from source — ' . implode(', ', $bridge['applied']) . '.');
                        }
                        // Anything NOT auto-applied — surfaced for a manual glance,
                        // never guessed at. Secret-shaped values are never shown.
                        $review = array();
                                foreach ($constants as $c) {
                                        if (isset($c['category']) && 'review' === $c['category']) {
                                                $review[] = $c['name'] . ' = ' . (empty($c['secret']) ? $c['display'] : '(hidden for security)');
                                        }
                                }
                        if (!empty($review)) {
                                $state['warnings'][] = sprintf(
                                        /* translators: %s: comma-separated constant names/values */
                                        __('The source’s wp-config.php also defines these custom constants, which were NOT carried over automatically (review and add manually if needed): %s', 'fast-migrate-server-to-server'),
                                        implode(', ', array_slice($review, 0, 15)) . (count($review) > 15 ? '…' : '')
                                );
                                HostWPIO_FM_Logger::log($job_dir, 'info', 'wp-config.php: custom constants found for manual review — ' . implode(', ', $review) . '.');
                        }
                        $state['swap_step'] = 4;
                        HostWPIO_FM_State::write($job_dir, $state);
                        HostWPIO_FM_State::touch_current_lock();
                }

                // The DB and files are now swapped. Run the health check, notify
                // the source, and set up the checklist — ALL before issuing the
                // login redirect. This way, when the user logs in, everything
                // is already done and they see "Migration complete" immediately.
                global $wp_rewrite;
                if ($wp_rewrite instanceof WP_Rewrite) {
                        $wp_rewrite->init();
                }
                wp_cache_flush();

                // POST-SWAP HEALTH CHECK: run HERE (before login redirect) so
                // the user sees the result immediately after logging in, instead
                // of waiting for another tick after login. The health check is
                // just a wp_remote_get to the front page — no auth needed.
                $health = wp_remote_get(
                        home_url('/'),
                        array(
                                'timeout' => 5,
                                'redirection' => 2,
                                'sslverify' => apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                        )
                );
                if (!is_wp_error($health)) {
                        $code = wp_remote_retrieve_response_code($health);
                        $body = (string) wp_remote_retrieve_body($health);
                        if (
                                $code >= 500 || false !== strpos($body, 'critical error on this website')
                                || false !== stripos($body, 'Composer detected issues')
                        ) {
                                $hint = (false !== stripos($body, 'Composer') || false !== stripos($body, 'PHP version'))
                                        ? __('A migrated plugin or theme requires a newer PHP version than this server runs. Either raise this server’s PHP version in your hosting panel and reload the site, or click Rollback to restore the previous site.', 'fast-migrate-server-to-server')
                                        : __('A migrated plugin or theme is failing on this server. Check the site, raise the PHP version if prompted, or click Rollback to restore the previous site.', 'fast-migrate-server-to-server');
                                $state['warnings'][] = __('⚠ IMPORTANT: the migrated site is showing a critical error on its front page.', 'fast-migrate-server-to-server') . ' ' . $hint;
                                HostWPIO_FM_Logger::log($job_dir, 'warn', 'Post-swap health check: front page returns an error (HTTP ' . $code . '). ' . $hint);
                        } else {
                                HostWPIO_FM_Logger::log($job_dir, 'info', 'Post-swap health check: front page OK (HTTP ' . $code . ').');
                        }
                }

                // Notify source (best effort, non-blocking). Prefer the source's
                // own ajax_url (captured during handshake via admin_url() on the
                // source side — respects non-standard wp-admin locations);
                // fall back to the conventional path relative to the source's
                // base URL if that's missing for some reason. Skip entirely
                // only if we have no base URL at all — it's best-effort.
                $source_ajax = !empty($state['source_ajax_url'])
                        ? $state['source_ajax_url']
                        : '';
                $notify_url = $source_ajax ? add_query_arg(
                        array(
                                'action' => 'hostwpio_fm_api',
                                'route' => 'complete',
                        ),
                        $source_ajax
                ) : '';
                if ($notify_url) {
                        wp_remote_post(
                                $notify_url,
                                array(
                                        'timeout' => 3,
                                        'blocking' => false,
                                        'body' => wp_json_encode(array('job' => $state['manifest']['job_id'])),
                                )
                        );
                }

                // Remove the secret from persisted state now that the source is done with us.
                $state['key'] = array('u' => $state['key']['u']);

                // Post-migration checklist.
                $checklist = array(
                        __('Checklist: log in with the SOURCE site’s credentials.', 'fast-migrate-server-to-server'),
                        __('Checklist: if pages look unstyled, regenerate page-builder CSS (e.g. Elementor → Tools → Regenerate CSS) and clear caches.', 'fast-migrate-server-to-server'),
                        __('Checklist: builders with code-signing (Bricks → Settings → Custom code → “Sign all code”, Oxygen → re-sign shortcodes) require ONE re-sign after any migration — custom JS/code blocks stay disabled until you do.', 'fast-migrate-server-to-server'),
                        __('Checklist: domain-bound license keys (premium plugins/themes) may need re-activation on the new domain.', 'fast-migrate-server-to-server'),
                        __('Checklist: review SMTP/email settings — sender domains from the source may not be authorized to send from this server.', 'fast-migrate-server-to-server'),
                        __('Checklist: plugin errors in debug.log are usually inherited from the source or caused by PHP version differences — check whether the source logs the same errors before suspecting the migration.', 'fast-migrate-server-to-server'),
                        __('Checklist: wp-config.php itself was never copied (by design — it holds server-specific database credentials and secret keys). Safe settings from the source were carried over automatically where possible; see the messages above for what was applied and what needs a manual look.', 'fast-migrate-server-to-server'),
                );
                $state['warnings'] = array_merge($state['warnings'], $checklist);

                // Report + trophy stats — generated HERE (in tick_swap) so they're
                // ready before the login redirect, and the user sees the final
                // "Migration complete" screen immediately after logging in.
                // Duration uses job start time (when key was pasted) so the
                // trophy always reflects the real wall-clock time the user
                // experienced, including any stalls.
                $phase_timings = isset($state['timings']) ? $state['timings'] : array();
                $work_start = (int) $state['started'];
                $active_duration = max(time() - $work_start, 1);
                $report = array(
                        'completed' => gmdate('c'),
                        'source' => $state['manifest']['source']['home'],
                        'bytes' => $state['manifest']['totals']['bytes'],
                        'archives' => count($state['manifest']['archives']),
                        'db_statements' => isset($state['import_cursor']['stmts']) ? $state['import_cursor']['stmts'] : 0,
                        'db_tables' => isset($state['tables_imported']) ? $state['tables_imported'] : 0,
                        'values_replaced' => $state['replaced_values'],
                        'warnings' => $state['warnings'],
                        'duration_s' => $active_duration, // Active work time only (excludes idle pre-pull).
                        'timings' => $phase_timings,
                        'source_timings' => isset($state['manifest']['timings']) ? $state['manifest']['timings'] : array(),
                );
                HostWPIO_FM_Logger::log(
                        $job_dir,
                        'info',
                        'Phase timings: ' . implode(
                                ', ',
                                array_map(
                                        function ($k, $v) {
                                                return $k . '=' . $v . 's';
                                        },
                                        array_keys($report['timings']),
                                        $report['timings']
                                )
                        ) . '.'
                );
                HostWPIO_FM_Helpers::atomic_write(trailingslashit($job_dir) . 'report.json', wp_json_encode($report, JSON_PRETTY_PRINT));

                // Trophy stats.
                $totals = $state['manifest']['totals'];
                $bytes = isset($totals['bytes_raw']) ? (float) $totals['bytes_raw'] : (float) $totals['bytes'];
                $wire_bytes = (float) $totals['bytes'];
                $elapsed = max(1, (int) $report['duration_s']);
                $pull_secs = !empty($report['timings']['pull']) ? max(1, (int) $report['timings']['pull']) : $elapsed;
                $avg_rate = $wire_bytes / $pull_secs;
                $state['trophy'] = array(
                        'bytes' => $bytes,
                        'size' => HostWPIO_FM_Helpers::human_bytes($bytes),
                        'seconds' => $elapsed,
                        'time' => HostWPIO_FM_Helpers::human_duration($elapsed),
                        'rate' => HostWPIO_FM_Helpers::human_bytes($avg_rate) . '/s',
                );
                HostWPIO_FM_Logger::log($job_dir, 'info', sprintf('🏆 %s migrated in %s at an average of %s.', $state['trophy']['size'], $state['trophy']['time'], $state['trophy']['rate']));

                $state['rollback_available'] = true;

                // Determine if site is healthy after swap.
                // If NOT healthy, enter needs_attention phase (show diagnosis UI)
                // instead of redirecting to login where user sees generic WP error.
                $site_broken = false;
                if (!is_wp_error($health)) {
                        $health_code = wp_remote_retrieve_response_code($health);
                        $health_body = (string) wp_remote_retrieve_body($health);
                        if (
                                $health_code >= 500 || false !== strpos($health_body, 'critical error on this website')
                                || false !== stripos($health_body, 'Composer detected issues')
                        ) {
                                $site_broken = true;
                        }
                }

                if ($site_broken) {
                        // Build diagnosis for the UI.
                        $src_php = isset($state['manifest']['source_env']['php']) ? $state['manifest']['source_env']['php'] : __('unknown', 'fast-migrate-server-to-server');
                        $dst_php = PHP_VERSION;
                        $php_drift = version_compare(implode('.', array_slice(explode('.', $dst_php), 0, 2)), implode('.', array_slice(explode('.', $src_php), 0, 2)), '<');

                        $diagnosis = array(
                                'http_code' => isset($health_code) ? $health_code : 0,
                                'body_hint' => isset($health_body) ? substr($health_body, 0, 500) : '',
                                'src_php' => $src_php,
                                'dst_php' => $dst_php,
                                'php_mismatch' => $php_drift,
                                'likely_cause' => $php_drift ? 'php_version' : 'plugin_incompatible',
                                'timestamp' => gmdate('c'),
                        );

                        // Write diagnostic HTML file to uploads/ (accessible even when WP is broken).
                        self::write_diagnostic_file($job_dir, $diagnosis);

                        $state['diagnosis'] = $diagnosis;
                        $state['phase'] = 'needs_attention';
                        $state['progress']['label'] = __('⚠ Migration completed but your site needs attention — see below.', 'fast-migrate-server-to-server');
                        $state['progress']['percent'] = 100;
                        HostWPIO_FM_Logger::log($job_dir, 'warn', 'Site unhealthy after swap — entering needs_attention phase with diagnosis.');
                } else {
                        $state['phase'] = 'awaiting_confirm';
                        $state['progress']['label'] = __('Migration complete! Heading to the login screen — sign in with your SOURCE site’s credentials…', 'fast-migrate-server-to-server');
                        $state['progress']['percent'] = 100;
                        HostWPIO_FM_Logger::log($job_dir, 'info', 'Migration finished in ' . $report['duration_s'] . 's. Login redirect issued (wp-login).');
                }
                return $state;
        }

        /**
         * Write a diagnostic HTML file to uploads/ that's accessible even when
         * WordPress is broken (500 error, fatal PHP error, etc.). This gives users
         * a clear path to fix the issue or rollback without needing to guess.
         *
         * @param string $job_dir   Job directory.
         * @param array  $diagnosis Diagnosis data from health check.
         */
        private static function write_diagnostic_file($job_dir, array $diagnosis)
        {
                $upload_dir = wp_upload_dir();
                if (empty($upload_dir['basedir']) || !is_dir($upload_dir['basedir'])) {
                        return;
                }

                $file_path = trailingslashit($upload_dir['basedir']) . 'fast-migrate-diagnosis.html';
                $file_url = trailingslashit($upload_dir['baseurl']) . 'fast-migrate-diagnosis.html';

                // Determine cause and fix instructions.
                $cause_title = __('Plugin or Theme Incompatibility', 'fast-migrate-server-to-server');
                $fix_steps = array(
                        __('1. Check your hosting error log for specific error messages', 'fast-migrate-server-to-server'),
                        __('2. Try disabling recently installed plugins via FTP/File Manager', 'fast-migrate-server-to-server'),
                        __('3. If the error mentions PHP version, update your server\'s PHP in the hosting panel', 'fast-migrate-server-to-server'),
                        __('4. If nothing works, use FastMigrate\'s Rollback button to restore your previous site', 'fast-migrate-server-to-server'),
                );

                if (!empty($diagnosis['php_mismatch']) && $diagnosis['php_mismatch']) {
                        $cause_title = sprintf(
                                /* translators: %s: PHP version number */
                                __('PHP Version Mismatch', 'fast-migrate-server-to-server')
                        );
                        $fix_steps = array(
                                sprintf(
                                        /* translators: 1: source PHP version 2: destination PHP version */
                                        __('Your SOURCE server runs <strong>PHP %1$s</strong> but this server runs <strong>PHP %2$s</strong>.', 'fast-migrate-server-to-server'),
                                        esc_html($diagnosis['src_php']),
                                        esc_html($diagnosis['dst_php'])
                                ),
                                __('Migrated plugins/themes may require features from the newer PHP version.', 'fast-migrate-server-to-server'),
                                '',
                                '<strong>' . esc_html__('To fix:', 'fast-migrate-server-to-server') . '</strong>',
                                __('1. Log into your hosting control panel (cPanel, Plesk, etc.)', 'fast-migrate-server-to-server'),
                                __('2. Find "PHP Selector", "PHP Config", or "PHP Version"', 'fast-migrate-server-to-server'),
                                sprintf(
                                        /* translators: %s: PHP version number */
                                        __('3. Switch to PHP <strong>%s</strong> or higher', 'fast-migrate-server-to-server'),
                                        esc_html($diagnosis['src_php'])
                                ),
                                __('4. Save changes and wait 1-2 minutes for the change to take effect', 'fast-migrate-server-to-server'),
                                __('5. Reload this page — your site should work now!', 'fast-migrate-server-to-server'),
                                '',
                                __('If you still see errors after changing PHP, click Rollback in FastMigrate.', 'fast-migrate-server-to-server'),
                        );
                }

                $body_snippet = !empty($diagnosis['body_hint'])
                        ? '<pre style="background:#f5f5f5;padding:10px;border-radius:4px;overflow:auto;font-size:12px;">' . esc_html(substr($diagnosis['body_hint'], 0, 1000)) . '</pre>'
                        : '';

                $html = '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>' . esc_html__('FastMigrate — Site Diagnosis', 'fast-migrate-server-to-server') . '</title>
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f0f0f1; color: #1d2327; line-height: 1.6; padding: 20px; }
.container { max-width: 700px; margin: 40px auto; }
.card { background: #fff; border-radius: 8px; box-shadow: 0 2px 6px rgba(0,0,0,.1); overflow: hidden; margin-bottom: 20px; }
.header { background: #d63638; color: #fff; padding: 24px; text-align: center; }
.header h1 { font-size: 22px; font-weight: 600; }
.header p { opacity: .9; margin-top: 8px; font-size: 14px; }
.body { padding: 24px; }
.cause { background: #fcf9e8; border-left: 4px solid #f0b849; padding: 16px; margin-bottom: 20px; border-radius: 0 4px 4px 0; }
.cause strong { display: block; margin-bottom: 8px; font-size: 15px; }
.steps { list-style: none; padding: 0; }
.steps li { padding: 10px 0; border-bottom: 1px solid #eee; font-size: 14px; }
.steps li:last-child { border-bottom: none; }
.tech { background: #f6f7f7; padding: 16px; border-radius: 4px; margin-top: 20px; }
.tech h3 { font-size: 13px; text-transform: uppercase; color: #646970; margin-bottom: 10px; letter-spacing: .5px; }
.actions { display: flex; gap: 12px; margin-top: 24px; flex-wrap: wrap; }
.btn { display: inline-block; padding: 12px 24px; border-radius: 6px; text-decoration: none; font-weight: 500; font-size: 14px; cursor: pointer; border: none; }
.btn-primary { background: #2271b1; color: #fff; }
.btn-primary:hover { background: #135e96; }
.btn-secondary { background: #fff; color: #2271b1; border: 1px solid #2271b1; }
.btn-secondary:hover { background: #f0f6fc; }
.btn-danger { background: #d63638; color: #fff; }
.btn-danger:hover { background: #b32426; }
.footer { text-align: center; padding: 16px; font-size: 12px; color: #646970; }
</style>
</head>
<body>
<div class="container">
<div class="card">
<div class="header">
<h1>⚠ ' . esc_html__('Site Needs Attention After Migration', 'fast-migrate-server-to-server') . '</h1>
<p>' . esc_html__('Your migration completed but something isn\'t working correctly on your new server.', 'fast-migrate-server-to-server') . '</p>
</div>
<div class="body">

<div class="cause">
<strong>' . esc_html__('Most Likely Cause:', 'fast-migrate-server-to-server') . '</strong>
<span>' . esc_html($cause_title) . '</span>
</div>

<ul class="steps">';
                foreach ($fix_steps as $step) {
                        if ('' === trim($step)) {
                                continue;
                        }
                        $html .= '<li>' . wp_kses_post($step) . '</li>';
                }
                $html .= '</ul>';

                if ($body_snippet) {
                        $html .= '
<div class="tech">
<h3>' . esc_html__('Technical Details', 'fast-migrate-server-to-server') . '</h3>
<p><strong>HTTP Status:</strong> ' . (int) $diagnosis['http_code'] . '</p>
' . $body_snippet . '
<p style="margin-top:10px;font-size:12px;color:#646970;">' . esc_html__('Generated by FastMigrate at:', 'fast-migrate-server-to-server') . ' ' . esc_html($diagnosis['timestamp']) . '</p>
</div>';
                }

                $html .= '
<div class="actions">
<a class="btn btn-primary" href="' . esc_url(admin_url()) . '" target="_blank">' . esc_html__('Go to WordPress Admin', 'fast-migrate-server-to-server') . '</a>
<a class="btn btn-secondary" href="' . esc_url(home_url('/')) . '">' . esc_html__('Try Reloading Site', 'fast-migrate-server-to-server') . '</a>
<a class="btn btn-danger" href="' . esc_url(wp_login_url()) . '">' . esc_html__('Access Rollback', 'fast-migrate-server-to-server') . '</a>
</div>

</div>
</div>
<div class="footer">
<p>' . esc_html__('This file was generated automatically by FastMigrate. It is safe to delete once your site is working.', 'fast-migrate-server-to-server') . '</p>
</div>
</div>
</body>
</html>';

                HostWPIO_FM_Helpers::atomic_write($file_path, $html);

                // Store URL in state so frontend can show a link.
                HostWPIO_FM_Logger::log($job_dir, 'info', 'Diagnostic file written: ' . $file_url);
        }

        /**
         * Probe a URL for hard-fatal symptoms; capture diagnostics.
         *
         * @param string $url URL.
         * @return array { checked: bool, broken: bool, code: int, snippet: string, php_issue: bool }
         */
        private static function probe_url($url)
        {
                $response = wp_remote_get(
                        $url,
                        array(
                                'timeout' => 20,
                                'redirection' => 3,
                                'sslverify' => apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                        )
                );
                if (is_wp_error($response)) {
                        return array(
                                'checked' => false,
                                'broken' => false,
                                'code' => 0,
                                'snippet' => '',
                                'php_issue' => false,
                        );
                }
                $code = (int) wp_remote_retrieve_response_code($response);
                $body = (string) wp_remote_retrieve_body($response);
                // 403 is deliberately treated as broken here, same as a 5xx: a
                // freshly-swapped site returning "Forbidden" on its own front page
                // is virtually never intentional — the overwhelming real-world cause
                // is a migrated .htaccess with rules (IP allow lists, deny blocks,
                // auth requirements) that don't fit this server.
                $htaccess_issue = (403 === $code);
                // 5xx is broken by default — but a maintenance/coming-soon plugin
                // deliberately returning 503 during a real migration (a common SEO
                // practice for planned downtime) would otherwise look identical to a
                // genuinely broken site and trigger an unwanted auto-rollback.
                // Advanced users can opt specific codes out via this filter — e.g.
                // add_filter( 'hostwpio_fm_health_check_exempt_codes', fn() => [ 503 ] );
                // Off by default.
                $exempt_codes = (array) apply_filters('hostwpio_fm_health_check_exempt_codes', array());
                $broken = ($code >= 500 && !in_array($code, $exempt_codes, true))
                        || ($htaccess_issue && !in_array($code, $exempt_codes, true))
                        || false !== stripos($body, 'critical error on this website')
                        || false !== stripos($body, 'Composer detected issues');

                // Diagnostics: pull the most informative line out of the error body.
                $snippet = '';
                if ($broken) {
                        if ($htaccess_issue) {
                                $snippet = __('HTTP 403 Forbidden — almost always caused by a migrated .htaccess file with rules (IP allow-lists, deny blocks, auth requirements) that this server doesn’t satisfy.', 'fast-migrate-server-to-server');
                        } elseif (preg_match('/(Composer detected issues[^<.]*|Fatal error[^<\n]{0,160}|Uncaught [^<\n]{0,160})/i', $body, $m)) {
                                $snippet = trim(wp_strip_all_tags($m[1]));
                        }
                        $hint = $htaccess_issue
                                ? __('Connect via File Manager or FTP and rename .htaccess (e.g. to .htaccess-old) to restore access, then in wp-admin go to Settings → Permalinks and click Save to generate a fresh, working .htaccess — then reapply any custom rules you actually need.', 'fast-migrate-server-to-server')
                                : self::resolution_hint($snippet ? $snippet : $body);
                        if ($hint) {
                                $snippet .= ' → ' . $hint;
                        }
                }

                return array(
                        'checked' => true,
                        'broken' => $broken,
                        'code' => $code,
                        'snippet' => $snippet,
                        'htaccess_issue' => $htaccess_issue,
                        'php_issue' => (false !== stripos($body, 'Composer') || false !== stripos($body, 'PHP version')),
                );
        }

        /**
         * Map a captured fatal to a human resolution hint.
         *
         * Covers the recurring classes of post-migration fatals; everything else
         * gets generic guidance. Filterable so hosts can add their own patterns.
         *
         * @param string $error Error text.
         * @return string Hint or ''.
         */
        private static function resolution_hint($error)
        {
                $hints = apply_filters(
                        'hostwpio_fm_resolution_hints',
                        array(
                                '/Composer detected issues|requires? a PHP version/i' => __('Raise this server’s PHP version in your hosting panel, then reload.', 'fast-migrate-server-to-server'),
                                '/Call to undefined function\s+([a-z0-9_\\\\]+)/i' => __('A PHP extension is missing on this server (common: intl, gd, imagick, soap, bcmath) — enable it in the hosting panel.', 'fast-migrate-server-to-server'),
                                '/Class ["\']?([A-Za-z0-9_\\\\]+)["\']? not found/i' => __('A plugin’s files may be incomplete or it depends on another plugin that is inactive — deactivate the plugin named in the path, or reinstall it.', 'fast-migrate-server-to-server'),
                                '/Allowed memory size .* exhausted/i' => __('Raise PHP memory_limit on this server (256M+ recommended).', 'fast-migrate-server-to-server'),
                                '/Maximum execution time/i' => __('Raise max_execution_time on this server, then reload.', 'fast-migrate-server-to-server'),
                                '/syntax error|unexpected (?:token|end of file)/i' => __('Usually a PHP version mismatch (old PHP parsing new syntax) — raise this server’s PHP version.', 'fast-migrate-server-to-server'),
                                '/wp-content\/(?:plugins|themes)\/([a-z0-9-]+)\//i' => __('The fatal originates in the plugin/theme named in the path — deactivate or update it (rename its folder via file manager if wp-admin is unreachable).', 'fast-migrate-server-to-server'),
                        )
                );
                foreach ($hints as $pattern => $hint) {
                        if (preg_match($pattern, $error)) {
                                return $hint;
                        }
                }
                return '' !== trim($error)
                        ? __('Check wp-content/debug.log on this server for the full trace; deactivating the plugin/theme named in the error usually restores the site.', 'fast-migrate-server-to-server')
                        : '';
        }

        /**
         * Scan staged plugins AND themes for PHP requirements this server
         * cannot satisfy.
         *
         * Two signals, both cheap (headers only, no code execution):
         * 1. The "Requires PHP:" header (WordPress standard).
         * 2. Composer installations: vendor/composer/platform_check.php contains
         *    the literal required version (e.g. 80100).
         *
         * @param string $job_dir Job dir.
         * @return array { plugins: array<string,string>, themes: array<string,string> }
         *                slug => required PHP for items above this server's PHP.
         */
        private static function scan_staged_php_requirements($job_dir)
        {
                $result = array('plugins' => array(), 'themes' => array());
                foreach (array('plugins', 'themes') as $kind) {
                        $root = trailingslashit($job_dir) . 'staging/' . $kind;
                        if (!is_dir($root)) {
                                continue;
                        }
                        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: array() as $dir) {
                                // Defense in depth: glob()/file_get_contents() below
                                // transparently follow symlinks. The extractor already
                                // strips every symlink right after unpacking — kept as a
                                // second, independent guard.
                                if (is_link($dir)) {
                                        continue;
                                }
                                $required = self::scan_item_php_requirement($dir);
                                if (null !== $required && version_compare(PHP_VERSION, $required, '<')) {
                                        $result[ $kind ][ basename($dir) ] = $required;
                                }
                        }
                }
                return apply_filters('hostwpio_fm_php_gate_blockers', $result, $job_dir);
        }

        /**
         * Highest PHP requirement declared by one staged plugin/theme folder.
         *
         * @param string $dir Item directory.
         * @return string|null Required PHP (e.g. "8.2") or null.
         */
        private static function scan_item_php_requirement($dir)
        {
                $required = null;

                // Signal 1: "Requires PHP" header in the main file(s).
                foreach (glob($dir . '/*.php') ?: array() as $file) {
                        if (is_link($file)) {
                                continue;
                        }
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                        $head = (string) file_get_contents($file, false, null, 0, 8192);
                        if (preg_match('/^\s*\*?\s*Requires PHP:\s*([0-9.]+)/mi', $head, $m)) {
                                $required = $m[1];
                                break;
                        }
                        // Only inspect headers of files that look like plugin mains.
                        if (false !== strpos($head, 'Plugin Name:') || false !== strpos($head, 'Theme Name:')) {
                                break;
                        }
                }

                // Signal 2: Composer platform check.
                $platform = $dir . '/vendor/composer/platform_check.php';
                if (file_exists($platform) && !is_link($platform)) {
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                        $src = (string) file_get_contents($platform, false, null, 0, 4096);
                        if (preg_match('/PHP_VERSION_ID\s*<\s*(\d{5,6})/', $src, $m)) {
                                $id = (int) $m[1];
                                $ver = floor($id / 10000) . '.' . floor(($id % 10000) / 100);
                                if (null === $required || version_compare($ver, $required, '>')) {
                                        $required = $ver;
                                }
                        }
                }

                return $required;
        }

        /**
         * Flat "slug (needs PHP X.Y)" list from the structured scanner result.
         *
         * @param array $php_reqs Structured { plugins, themes } maps.
         * @return string[]
         */
        private static function php_gate_flat_list($php_reqs)
        {
                $list = array();
                foreach (array('plugins', 'themes') as $kind) {
                        foreach ((array) $php_reqs[ $kind ] as $slug => $ver) {
                                $list[] = $slug . ' (needs PHP ' . $ver . ')';
                        }
                }
                return $list;
        }

        /**
         * Human-readable warning shown while the job is parked on the PHP gate.
         *
         * @param array $state    Job state.
         * @param array $php_reqs Structured { plugins, themes } maps.
         * @return string
         */
        private static function php_gate_blocked_message($state, $php_reqs)
        {
                $src_php = isset($state['manifest']['source_env']['php'])
                        ? $state['manifest']['source_env']['php']
                        : __('unknown', 'fast-migrate-server-to-server');
                return sprintf(
                        /* translators: 1: this server's PHP version 2: plugin/theme list 3: source PHP version */
                        __('⚠ Migration paused before activating: this server runs PHP %1$s, but these migrated plugins/themes require a newer PHP and may cause a FATAL error (white screen) on this server: %2$s. Make sure this server’s PHP version matches the source (which ran PHP %3$s). You can raise this server’s PHP version and re-run, or click "Migrate anyway" to continue with the incompatible plugins disabled. Your site was NOT modified yet.', 'fast-migrate-server-to-server'),
                        PHP_VERSION,
                        implode(', ', self::php_gate_flat_list($php_reqs)),
                        $src_php
                );
        }

        /**
         * Remove incompatible plugins from the imported active_plugins list so
         * they cannot fatal the migrated site. Runs against the temp options
         * table before the DB swap.
         *
         * @param string $job_dir Job dir (kept for signature symmetry).
         * @param array  $plugins slug => required PHP.
         * @return string[] active_plugins entries that were removed.
         */
        private static function deactivate_incompatible_plugins($job_dir, array $plugins)
        {
                global $wpdb;
                if (empty($plugins)) {
                        return array();
                }
                $tmp_options = HOSTWPIO_FM_TMP_PREFIX . $wpdb->prefix . 'options';
                if (!in_array($tmp_options, HostWPIO_FM_Db_Importer::temp_tables(), true)) {
                        return array();
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $active_raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $tmp_options, 'active_plugins'));
                $active = $active_raw ? @unserialize($active_raw, array('allowed_classes' => false)) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
                if (!is_array($active)) {
                        $active = array();
                }
                $slugs = array_keys($plugins);
                $disabled = array();
                $kept = array();
                foreach ($active as $entry) {
                        $dir = strtok((string) $entry, '/');
                        if (in_array($dir, $slugs, true)) {
                                $disabled[] = $entry;
                                continue;
                        }
                        $kept[] = $entry;
                }
                if (!empty($disabled)) {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                        $wpdb->query(
                                $wpdb->prepare(
                                        'UPDATE %i SET option_value = %s WHERE option_name = %s',
                                        $tmp_options,
                                        serialize(array_values($kept)), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
                                        'active_plugins'
                                )
                        );
                }
                return $disabled;
        }

        /**
         * Switch the imported site's active theme away from an incompatible
         * theme to the first compatible staged theme (best effort).
         *
         * @param string $job_dir Job dir.
         * @param array  $themes  slug => required PHP.
         * @return string|null New theme slug, 'none-compatible', or null (no change).
         */
        private static function switch_incompatible_theme($job_dir, array $themes)
        {
                global $wpdb;
                if (empty($themes)) {
                        return null;
                }
                $tmp_options = HOSTWPIO_FM_TMP_PREFIX . $wpdb->prefix . 'options';
                if (!in_array($tmp_options, HostWPIO_FM_Db_Importer::temp_tables(), true)) {
                        return null;
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $template   = (string) $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $tmp_options, 'template'));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $stylesheet = (string) $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $tmp_options, 'stylesheet'));
                if (empty($themes[ $template ]) && empty($themes[ $stylesheet ])) {
                        return null; // Active theme is compatible.
                }
                $staged_themes = trailingslashit($job_dir) . 'staging/themes';
                $candidate = '';
                if (is_dir($staged_themes)) {
                        foreach (scandir($staged_themes) as $t) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_scandir
                                if ('.' === $t || '..' === $t || !is_dir($staged_themes . '/' . $t)) {
                                        continue;
                                }
                                if (isset($themes[ $t ])) {
                                        continue;
                                }
                                $candidate = $t;
                                break;
                        }
                }
                if ('' === $candidate) {
                        return 'none-compatible';
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wpdb->query($wpdb->prepare('UPDATE %i SET option_value = %s WHERE option_name = %s', $tmp_options, $candidate, 'template'));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wpdb->query($wpdb->prepare('UPDATE %i SET option_value = %s WHERE option_name = %s', $tmp_options, $candidate, 'stylesheet'));
                return $candidate;
        }

        /**
         * Finalize: caches, permalinks, notify source, write report.
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_finalize($job_dir, $state)
        {
                // The health check, source notification, and checklist already
                // ran in tick_swap. This phase handles flush_rewrite_rules only
                // (kept for resumability if a prior tick's state lands here).

                // $wp_rewrite->init() before flushing.
                global $wp_rewrite;
                if ($wp_rewrite instanceof WP_Rewrite) {
                        $wp_rewrite->init();
                }
                wp_cache_flush();
                flush_rewrite_rules();

                // Report.
                $phase_timings_fail = isset($state['timings']) ? $state['timings'] : array();
                $work_start_fail = (int) $state['started'];
                $active_duration_fail = max(time() - $work_start_fail, 1);
                $report = array(
                        'completed' => gmdate('c'),
                        'source' => $state['manifest']['source']['home'],
                        'bytes' => $state['manifest']['totals']['bytes'],
                        'archives' => count($state['manifest']['archives']),
                        'db_statements' => isset($state['import_cursor']['stmts']) ? $state['import_cursor']['stmts'] : 0,
                        'db_tables' => isset($state['tables_imported']) ? $state['tables_imported'] : 0,
                        'values_replaced' => $state['replaced_values'],
                        'warnings' => $state['warnings'],
                        'duration_s' => $active_duration_fail, // Active work time only (excludes idle pre-pull).
                        'timings' => $phase_timings_fail,
                        'source_timings' => isset($state['manifest']['timings']) ? $state['manifest']['timings'] : array(),
                );
                HostWPIO_FM_Logger::log(
                        $job_dir,
                        'info',
                        'Phase timings: ' . implode(
                                ', ',
                                array_map(
                                        function ($k, $v) {
                                                return $k . '=' . $v . 's';
                                        },
                                        array_keys($report['timings']),
                                        $report['timings']
                                )
                        ) . '.'
                );
                HostWPIO_FM_Helpers::atomic_write(trailingslashit($job_dir) . 'report.json', wp_json_encode($report, JSON_PRETTY_PRINT));

                // 🏆 Trophy stats: bytes migrated, total time, average transfer
                // speed. The headline SIZE shown is the RAW, pre-compression site
                // size. Falls back to the compressed archive total on older manifests
                // that predate bytes_raw (format < 2 sources).
                $totals = $state['manifest']['totals'];
                $bytes = isset($totals['bytes_raw']) ? (float) $totals['bytes_raw'] : (float) $totals['bytes'];
                $wire_bytes = (float) $totals['bytes']; // What actually moved over the wire — used for the rate, which must stay honest about real transfer speed even though the headline size doesn't.
                $elapsed = max(1, (int) $report['duration_s']);
                $pull_secs = !empty($report['timings']['pull']) ? max(1, (int) $report['timings']['pull']) : $elapsed;
                $avg_rate = $wire_bytes / $pull_secs;
                $state['trophy'] = array(
                        'bytes' => $bytes,
                        'size' => HostWPIO_FM_Helpers::human_bytes($bytes),
                        'seconds' => $elapsed,
                        'time' => HostWPIO_FM_Backup_Job::human_duration($elapsed),
                        'rate' => HostWPIO_FM_Helpers::human_bytes($avg_rate) . '/s',
                );
                HostWPIO_FM_Logger::log($job_dir, 'info', sprintf('🏆 %s migrated in %s at an average of %s.', $state['trophy']['size'], $state['trophy']['time'], $state['trophy']['rate']));

                // The login_redirect URL (wp-login) was pre-issued just before the
                // swap; the migration tab redirects there and the user signs in with
                // the source site's credentials.
                $state['rollback_available'] = true;
                $state['phase'] = 'awaiting_confirm';
                $state['progress']['label'] = __('Migration complete! Heading to the login screen — sign in with your SOURCE site’s credentials…', 'fast-migrate-server-to-server');
                HostWPIO_FM_Logger::log($job_dir, 'info', 'Migration finished in ' . $report['duration_s'] . 's. Login redirect issued (wp-login).');
                return $state;
        }

        /**
         * Go Live phase: URL search & replace to point this migrated site at
         * the live domain, running as normal background ticks so it is
         * resumable and shows live progress. Delegates the actual work to
         * HostWPIO_FM_Go_Live (WP-CLI subprocess per table, or the built-in
         * PHP replacer when no WP-CLI binary exists).
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_go_live($job_dir, $state)
        {
                if (empty($state['go_live'])) {
                        // Defensive: a tick reaching this phase without a go_live
                        // record can only mean corrupted state — park back in a
                        // human-readable phase instead of spinning.
                        $state['phase'] = 'awaiting_confirm';
                        return $state;
                }

                HostWPIO_FM_Go_Live::advance($state['go_live']);

                if ('done' === $state['go_live']['status']) {
                        $state['phase'] = 'live';
                        $state['progress']['percent'] = 100;
                        $state['progress']['label'] = !empty($state['go_live']['label']) ? $state['go_live']['label'] : $state['progress']['label'];
                        HostWPIO_FM_Logger::log($job_dir, 'info', 'Go Live complete — the site now points at ' . $state['go_live']['replace'] . '. Next step: point the domain’s DNS at this server.');
                } elseif ('error' === $state['go_live']['status']) {
                        $state['errors'][] = $state['go_live']['error'];
                        $state['phase'] = 'failed';
                        HostWPIO_FM_Logger::log($job_dir, 'error', 'Go Live failed: ' . $state['go_live']['error']);
                } else {
                        $state['progress']['label'] = !empty($state['go_live']['label']) ? $state['go_live']['label'] : $state['progress']['label'];
                        if (empty($state['last_heartbeat']) || (time() - (int) $state['last_heartbeat']) >= 10) {
                                HostWPIO_FM_Logger::log($job_dir, 'info', $state['go_live']['label']);
                                $state['last_heartbeat'] = time();
                                HostWPIO_FM_State::touch_current_lock();
                        }
                }
                return $state;
        }

        /**
         * Start the "Take this website live" step.
         *
         * Validates the phase (only after a completed destination migration),
         * records the search/replace strings, picks the engine (WP-CLI when a
         * binary is usable, else the built-in PHP replacer), and hands the job
         * to the normal tick machinery.
         *
         * @param string $search  Text to find (usually the temporary URL).
         * @param string $replace Text to replace with (usually the live domain).
         * @return true|WP_Error
         */
        public static function start_go_live($search, $replace)
        {
                $search  = trim((string) $search);
                $replace = trim((string) $replace);

                if ('' === $search || '' === $replace) {
                        return new WP_Error('hostwpio_fm_golive_empty', __('Both the "find" and "replace" values are required.', 'fast-migrate-server-to-server'));
                }
                if ($search === $replace) {
                        return new WP_Error('hostwpio_fm_golive_same', __('The "find" and "replace" values are identical — there is nothing to change.', 'fast-migrate-server-to-server'));
                }

                $job = HostWPIO_FM_State::get_active_job();
                if (!$job || 'dest' !== $job['role']) {
                        return new WP_Error('hostwpio_fm_no_job', __('No destination migration job found.', 'fast-migrate-server-to-server'));
                }
                $state = HostWPIO_FM_State::read($job['dir']);
                if (!$state) {
                        return new WP_Error('hostwpio_fm_no_state', __('Job state unreadable.', 'fast-migrate-server-to-server'));
                }
                // A Go Live that errored is retryable from the failed phase —
                // the user fixes the strings and tries again.
                if (!in_array($state['phase'], array('awaiting_confirm', 'done'), true)) {
                        $go_live_error = !empty($state['go_live']['status']) && 'error' === $state['go_live']['status'];
                        if (!('failed' === $state['phase'] && $go_live_error)) {
                                return new WP_Error('hostwpio_fm_bad_phase', __('"Take this website live" is only available after a completed migration.', 'fast-migrate-server-to-server'));
                        }
                }
                if (!empty($state['go_live']['status']) && 'done' === $state['go_live']['status']) {
                        return new WP_Error('hostwpio_fm_already_live', __('This site is already live.', 'fast-migrate-server-to-server'));
                }

                // Job-based go_live supersedes any standalone (no-job) record.
                HostWPIO_FM_Go_Live::standalone_clear();

                $state['go_live'] = array(
                        'search'     => $search,
                        'replace'    => $replace,
                        'status'     => 'queued',
                        'tables'     => array(),
                        'index'      => 0,
                        'replaced'   => 0,
                        'php_cursor' => array(),
                        'error'      => null,
                        'label'      => __('Replacing URLs to take this site live…', 'fast-migrate-server-to-server'),
                        'started'    => time(),
                        'finished'   => null,
                );
                $state['phase'] = 'go_live';
                $state['progress']['label'] = __('Replacing URLs to take this site live…', 'fast-migrate-server-to-server');
                $state['progress']['percent'] = 100;

                HostWPIO_FM_Logger::log(
                        $job['dir'],
                        'info',
                        sprintf(
                                'Go Live started: replacing "%s" with "%s".',
                                $search,
                                $replace
                        )
                );

                HostWPIO_FM_State::write($job['dir'], $state);
                HostWPIO_FM_Job_Runner::kick($state);
                return true;
        }

        /**
         * Purge phase: delete rollback data + incoming archives.
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_purge($job_dir, $state)
        {
                $tables_done = HostWPIO_FM_Swapper::purge_rollback_data();
                $dir_done = true;

                // Delete everything except report + log + state.
                foreach (array('archives', 'staging', 'staging-root') as $sub) {
                        $path = trailingslashit($job_dir) . $sub;
                        if (is_dir($path) && !HostWPIO_FM_Helpers::rm_rf_budgeted($path)) {
                                $dir_done = false;
                        }
                }

		if ($tables_done && $dir_done) {
			$state['phase'] = 'done';
			$state['rollback_available'] = false;
			$state['progress']['label'] = __('All done. Welcome to your migrated site!', 'fast-migrate-server-to-server');
			HostWPIO_FM_Logger::log($job_dir, 'info', 'Rollback data purged. Job done.');

			// Notify admin of successful completion.
			$job = HostWPIO_FM_State::get_active_job();
			if ($job) {
				HostWPIO_FM_Notifications::notify_completed($state, $job);
			}
		}
		return $state;
	}

	/**
	 * Abort: clean temp tables + incoming dir; live site untouched (pre-swap).
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_abort($job_dir, $state)
        {
                // Stop any native curl processes still downloading.
                if (!empty($state['pull_cursor'])) {
                        HostWPIO_FM_Puller_Native::kill_all($state['pull_cursor']);
                }
                $tables_done = HostWPIO_FM_Db_Importer::drop_temp_tables();
                $dir_done = true;
                foreach (array('archives', 'staging', 'staging-root') as $sub) {
                        $path = trailingslashit($job_dir) . $sub;
                        if (is_dir($path) && !HostWPIO_FM_Helpers::rm_rf_budgeted($path)) {
                                $dir_done = false;
                        }
                }
		if ($tables_done && $dir_done) {
			// Tell source we gave up (best effort, secret may already be gone).
			if (!empty($state['key']['s'])) {
				self::remote($state)->request('POST', 'abort', array(), array());
			}
			$state['phase'] = 'failed';
			$state['progress']['label'] = __('Migration aborted. Your site was not modified.', 'fast-migrate-server-to-server');
			HostWPIO_FM_Logger::log($job_dir, 'info', 'Aborted by admin.');

			// Notify admin of abort.
			$job = HostWPIO_FM_State::get_active_job();
			if ($job) {
				HostWPIO_FM_Notifications::notify_failed($state, $job);
			}
		}
		return $state;
	}

	/**
	 * Rollback: restore pre-migration tables/dirs.
         *
         * Step-by-step and resumable (see HostWPIO_FM_Swapper::rollback_tick())
         * so the progress bar can genuinely count DOWN — 100% → 80% → 60% →
         * 40% → 20% → 0% as each restore step completes (computed in
         * update_weighted_progress() from the same rollback_cursor this
         * advances). The 5th step removes any brand-new custom content the
         * migration introduced that had no prior original to restore to (see
         * HostWPIO_FM_Swapper::rollback_new_paths()).
         *
         * Also drives the auto-cleanup once restore itself is complete:
         * rollback data, the incoming job directory, and the migration key are
         * ALL cleared automatically (same budgeted, resumable calls "Start
         * over" uses). Cleanup is itself budget-aware and re-enters on the
         * NEXT tick if a huge job directory can't be fully removed in one pass.
         *
         * @param string $job_dir Dir.
         * @param array  $state   State.
         * @return array
         */
        private static function tick_rollback($job_dir, $state)
        {
                // Restore itself already finished on an earlier tick (cursor says
                // step 5) — this tick's only job is finishing cleanup.
                $already_restored = isset($state['rollback_cursor']['step']) && 5 === (int) $state['rollback_cursor']['step'];

                if (!$already_restored) {
                        $cursor = isset($state['rollback_cursor']) ? $state['rollback_cursor'] : array();
                        $result = HostWPIO_FM_Swapper::rollback_tick($cursor);
                        $state['rollback_cursor'] = $result['cursor'];

			if ($result['error']) {
				$state['errors'][] = $result['error'];
				$state['phase'] = 'failed';
				HostWPIO_FM_Logger::log($job_dir, 'error', 'Rollback failed: ' . $result['error']);

				// Notify admin of rollback failure.
				$job = HostWPIO_FM_State::get_active_job();
				if ($job) {
					HostWPIO_FM_Notifications::notify_failed($state, $job);
				}
				return $state;
			}

                        if (!$result['complete']) {
                                $done_steps = isset($result['cursor']['step']) ? (int) $result['cursor']['step'] : 0;
                                $labels = array(
                                        1 => __('Rolling back… restoring your original database.', 'fast-migrate-server-to-server'),
                                        2 => __('Rolling back… restoring your original files.', 'fast-migrate-server-to-server'),
                                        3 => __('Rolling back… restoring your original root files.', 'fast-migrate-server-to-server'),
                                        4 => __('Rolling back… removing any custom content this migration added.', 'fast-migrate-server-to-server'),
                                );
                                $state['progress']['label'] = isset($labels[$done_steps]) ? $labels[$done_steps] : __('Rolling back…', 'fast-migrate-server-to-server');
                                return $state;
                        }

                        HostWPIO_FM_Logger::log($job_dir, 'info', 'Rolled back to pre-migration state (including removing any custom content the migration added). Cleaning up…');

                        // Explicitly re-init $wp_rewrite before flushing after the
                        // DB swap-back: the Rollback button drives every rollback tick
                        // (including the table RENAME that swaps wp_options back) in
                        // one continuous do-while loop inside a SINGLE PHP request, so
                        // by the time this line runs $wp_rewrite is still holding the
                        // MIGRATED site's permalink_structure in memory. Only
                        // WP_Rewrite::init() re-reads 'permalink_structure' from the
                        // database (flush_rewrite_rules() alone never does).
                        global $wp_rewrite;
                        if ($wp_rewrite instanceof WP_Rewrite) {
                                $wp_rewrite->init();
                        }
                        wp_cache_flush();
                        flush_rewrite_rules();
                }

                // Restore is done — now auto-clean everything a completed
                // migration would otherwise leave behind, so the site is back
                // exactly as it was before. Mirrors tick_purge()'s pattern: removes
                // the incoming archives/staging dirs (the actual disk space), but
                // deliberately leaves state.json/the log/the report in $job_dir
                // alone — this tick still needs to write its own state.json back to
                // that same directory right after returning, and the next
                // migration's create() clears the whole dir anyway. Budgeted and
                // resumable: stay in the 'rollback' phase if a huge staging dir
                // can't be fully removed in this tick.
                $tables_done = HostWPIO_FM_Swapper::purge_rollback_data();
                $dir_done = true;
                foreach (array('archives', 'staging', 'staging-root') as $sub) {
                        $path = trailingslashit($job_dir) . $sub;
                        if (is_dir($path) && !HostWPIO_FM_Helpers::rm_rf_budgeted($path)) {
                                $dir_done = false;
                        }
                }

                if (!$tables_done || !$dir_done) {
                        $state['progress']['label'] = __('Rolling back… cleaning up migration data.', 'fast-migrate-server-to-server');
                        return $state;
                }

                HostWPIO_FM_Keys::revoke();
                delete_transient('hostwpio_fm_live_prev');
                delete_transient('hostwpio_fm_disk_estimate');
                // A rollback restores the pre-migration site — it is no longer
                // "live" at whatever domain Go Live had pointed it to, and any
                // standalone search & replace state is moot.
                HostWPIO_FM_Go_Live::clear_live_record();
                HostWPIO_FM_Go_Live::standalone_clear();

                $state['phase'] = 'rollback_done';
                $state['rollback_available'] = false;
                $state['progress']['label'] = __('Rollback complete — your original site is restored.', 'fast-migrate-server-to-server');
                HostWPIO_FM_Logger::log($job_dir, 'info', 'Rollback and cleanup complete — site fully restored, zero leftovers.');
                return $state;
        }

        /* ---------------------------------------------------------------------
         * Admin-triggered transitions
         * ------------------------------------------------------------------- */

        /**
         * Request a phase change from the admin UI.
         *
         * @param string $action confirm|abort|rollback.
         * @return true|WP_Error
         */
        public static function admin_action($action)
        {
                $job = HostWPIO_FM_State::get_active_job();
                if (!$job || 'dest' !== $job['role']) {
                        return new WP_Error('hostwpio_fm_no_job', __('No migration job found.', 'fast-migrate-server-to-server'));
                }
                $state = HostWPIO_FM_State::read($job['dir']);
                if (!$state) {
                        return new WP_Error('hostwpio_fm_no_state', __('Job state unreadable.', 'fast-migrate-server-to-server'));
                }

                switch ($action) {
                        case 'confirm':
                                if (!in_array($state['phase'], array('awaiting_confirm', 'live'), true)) {
                                        return new WP_Error('hostwpio_fm_bad_phase', __('Nothing to confirm right now.', 'fast-migrate-server-to-server'));
                                }
                                $state['phase'] = 'purge';
                                break;
                        case 'abort':
                                if (in_array($state['phase'], array('swap', 'finalize', 'awaiting_confirm', 'purge', 'done', 'live'), true)) {
                                        return new WP_Error('hostwpio_fm_bad_phase', __('Too late to abort — use Rollback instead.', 'fast-migrate-server-to-server'));
                                }
                                $state['phase'] = 'abort';
                                break;
                        case 'rollback':
                                if (empty($state['rollback_available'])) {
                                        return new WP_Error('hostwpio_fm_bad_phase', __('No rollback data is available.', 'fast-migrate-server-to-server'));
                                }
                                $state['phase'] = 'rollback';
                                break;
                        case 'force_php_gate':
                                if ('php_gate_blocked' !== $state['phase']) {
                                        return new WP_Error('hostwpio_fm_bad_phase', __('Nothing to force right now.', 'fast-migrate-server-to-server'));
                                }
                                // User accepted the risk: proceed with the swap and
                                // disable incompatible plugins (handled inside tick_swap
                                // when php_gate_force is set).
                                $state['php_gate_force'] = true;
                                $state['phase'] = 'swap';
                                break;
                        default:
                                return new WP_Error('hostwpio_fm_bad_action', __('Unknown action.', 'fast-migrate-server-to-server'));
                }

		HostWPIO_FM_State::write($job['dir'], $state);
		HostWPIO_FM_Job_Runner::kick($state);
		return true;
	}

	/**
	 * Get actionable recovery guidance for an error code.
	 *
	 * @param string $error_code WP_Error code.
	 * @return array|null { title: string, steps: string[] } or null if no guidance.
	 */
	public static function get_error_guidance( $error_code ) {
		$guidance = array(
			'hostwpio_fm_self' => array(
				'title' => __( 'Self-Migration Detected', 'fast-migrate-server-to-server' ),
				'steps' => array(
					__( 'This key points to this very site.', 'fast-migrate-server-to-server' ),
					__( 'Paste the key on the DESTINATION site instead.', 'fast-migrate-server-to-server' ),
					__( 'The destination is where you want to migrate TO.', 'fast-migrate-server-to-server' ),
				),
			),
			'hostwpio_fm_busy' => array(
				'title' => __( 'Another Migration Is Running', 'fast-migrate-server-to-server' ),
				'steps' => array(
					__( 'A previous migration is still active.', 'fast-migrate-server-to-server' ),
					__( 'Click "Abort" to stop it, then try again.', 'fast-migrate-server-to-server' ),
					__( 'Or click "Start Over" to begin fresh.', 'fast-migrate-server-to-server' ),
				),
			),
			'hostwpio_fm_fs' => array(
				'title' => __( 'File System Error', 'fast-migrate-server-to-server' ),
				'steps' => array(
					__( 'Could not create required directories.', 'fast-migrate-server-to-server' ),
					__( 'Check that wp-content is writable by the web server.', 'fast-migrate-server-to-server' ),
					__( 'Contact your hosting provider if the issue persists.', 'fast-migrate-server-to-server' ),
				),
			),
			'hostwpio_fm_auth' => array(
				'title' => __( 'Authentication Failed', 'fast-migrate-server-to-server' ),
				'steps' => array(
					__( 'The migration key was rejected by the source.', 'fast-migrate-server-to-server' ),
					__( 'Generate a new key on the source site.', 'fast-migrate-server-to-server' ),
					__( 'Make sure server clocks are accurate (check timezone settings).', 'fast-migrate-server-to-server' ),
				),
			),
			'hostwpio_fm_remote' => array(
				'title' => __( 'Could Not Reach Source Site', 'fast-migrate-server-to-server' ),
				'steps' => array(
					__( 'The source site is unreachable from this server.', 'fast-migrate-server-to-server' ),
					__( 'Check that the source site URL is correct and accessible.', 'fast-migrate-server-to-server' ),
					__( 'Verify no firewall is blocking outgoing connections.', 'fast-migrate-server-to-server' ),
					__( 'If source is behind a VPN, ensure this server can reach it.', 'fast-migrate-server-to-server' ),
				),
			),
			'hostwpio_fm_disk' => array(
				'title' => __( 'Insufficient Disk Space', 'fast-migrate-server-to-server' ),
				'steps' => array(
					__( 'Not enough free disk space to complete migration.', 'fast-migrate-server-to-server' ),
					__( 'Free up disk space by deleting old backups or unused files.', 'fast-migrate-server-to-server' ),
					__( 'Contact your hosting provider to increase disk quota.', 'fast-migrate-server-to-server' ),
				),
			),
			'hostwpio_fm_no_job' => array(
				'title' => __( 'No Migration Found', 'fast-migrate-server-to-server' ),
				'steps' => array(
					__( 'No active migration job was found.', 'fast-migrate-server-to-server' ),
					__( 'Start a new migration by pasting a key.', 'fast-migrate-server-to-server' ),
				),
			),
			'hostwpio_fm_bad_phase' => array(
				'title' => __( 'Action Not Available', 'fast-migrate-server-to-server' ),
				'steps' => array(
					__( 'This action is not available in the current migration phase.', 'fast-migrate-server-to-server' ),
					__( 'Check the current status and available actions.', 'fast-migrate-server-to-server' ),
				),
			),
		);

		return isset( $guidance[ $error_code ] ) ? $guidance[ $error_code ] : null;
	}

	/**
	 * Store recovery guidance in state for an error.
	 *
	 * @param array  $state      Job state (by reference).
	 * @param string $error_code WP_Error code.
	 */
	private static function set_recovery_guidance( &$state, $error_code ) {
		$guidance = self::get_error_guidance( $error_code );
		if ( $guidance ) {
			$state['recovery_guidance'] = $guidance;
		}
	}
}
