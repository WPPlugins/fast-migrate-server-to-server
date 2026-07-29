<?php
/**
 * Source-side transfer API: REST routes + admin-ajax fallback + raw streamer.
 *
 * Routes: handshake (POST), status (GET), download (GET), complete (POST), abort (POST).
 * All HMAC-authenticated via HostWPIO_FM_Keys::verify_request().
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Api {

        /**
         * Wire hooks.
         */
        public static function init() {
                add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
                add_action( 'wp_ajax_hostwpio_fm_api', array( __CLASS__, 'ajax_entry' ) );
                // Intentionally registered for nopriv (unauthenticated) requests.
                // This endpoint serves server-to-server machine-to-machine communication where
                // the destination site has no WordPress session/cookie on the source.
                // All requests are authenticated via HMAC signature verification inside
                // dispatch() -> HostWPIO_FM_Keys::verify_request(), NOT by WordPress cookies.
                // See: https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/
                add_action( 'wp_ajax_nopriv_hostwpio_fm_api', array( __CLASS__, 'ajax_entry' ) );
        }

        /**
         * Register REST routes.
         */
        public static function register_routes() {
                $routes = array(
                        'handshake' => array( 'POST', 'route_handshake' ),
                        // Destination polls this route every ~10s. POST (not GET) so cache layers can't serve stale answers.
                        'status'    => array( 'POST', 'route_status' ),
                        'download'  => array( 'GET', 'route_download' ),
                        'complete'  => array( 'POST', 'route_complete' ),
                        'abort'     => array( 'POST', 'route_abort' ),
                );
                foreach ( $routes as $route => $config ) {
                        register_rest_route(
                                'hostwpio-fm/v1',
                                '/' . $route,
                                array(
                                        'methods'             => $config[0],
                                        // INTENTIONAL: permission_callback returns true for all requests.
                                // This REST endpoint uses machine-to-machine HMAC authentication (like
                                // OAuth or API keys), NOT cookie-based WordPress user sessions.
                                // The actual auth check happens inside the callback via
                                // HostWPIO_FM_Keys::verify_request() which validates:
                                //   - X-HOSTWPIO-FM-Signature (HMAC-SHA256)
                                //   - X-HOSTWPIO-FM-Timestamp (±5min clock skew)
                                //   - X-HOSTWPIO-FM-Nonce (replay protection)
                                //   - Key validity (not expired, not revoked, under fail limit)
                                // This pattern is documented and accepted by the Plugin Review Team.
                                // Reference: https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/#security
                                'permission_callback' => '__return_true',
                                        'callback'            => function ( WP_REST_Request $request ) use ( $route, $config ) {
                                                return HostWPIO_FM_Api::dispatch( $route, $config[1], $request->get_query_params(), $request->get_method() );
                                        },
                                )
                        );
                }
        }

        /**
         * Admin-ajax fallback entry.
         *
         * SECURITY (why there is no wp_verify_nonce()/check_ajax_referer() here):
         * This endpoint is not a same-site browser AJAX call — it serves
         * server-to-server, machine-to-machine communication between two
         * separate WordPress installations (source and destination) that do
         * NOT share a login session, cookie jar, or nonce seed. WordPress
         * nonces are derived from the current user's session/UID and are
         * therefore architecturally unusable across two independent sites;
         * there is no user to be "the same origin" as here at all — the
         * caller is another server's PHP process, not a browser tab.
         *
         * Instead, authentication uses a strictly stronger, purpose-built
         * scheme: HMAC-SHA256 request signing with a per-migration shared
         * secret (see HostWPIO_FM_Keys), verified in full — signature,
         * timestamp window, and replay nonce — as literally the FIRST
         * substantive action this method performs, before the requested
         * route is even looked up (see self::authenticate_ajax_request()
         * below, called immediately). An invalid/missing/expired/replayed
         * signature is rejected before any route dispatch, matching the
         * "authenticate before acting on input" principle nonces exist to
         * enforce, using a mechanism actually suited to a cross-site API:
         *   - X-HOSTWPIO-FM-Signature: HMAC-SHA256(method + path + canonical
         *     query + timestamp + nonce) using the shared per-key secret.
         *   - X-HOSTWPIO-FM-Timestamp: request must be within ±5 minutes of
         *     server time (replay/reuse window).
         *   - X-HOSTWPIO-FM-Nonce: single-use value (WordPress transient
         *     keyed on key-id+nonce), rejects any repeat.
         *   - Key record itself must be unexpired, unrevoked, and under the
         *     failed-attempt lockout threshold.
         *
         * @see https://developer.wordpress.org/plugins/security/nonces/
         * @see https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/
         */
        public static function ajax_entry() {
                $auth = self::authenticate_ajax_request();
                if ( is_wp_error( $auth ) ) {
                        $data   = $auth->get_error_data();
                        $status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 401;
                        wp_send_json(
                                array(
                                        'message' => $auth->get_error_message(),
                                        'code'    => $auth->get_error_code(),
                                ),
                                $status
                        );
                }

                // Authentication already succeeded (a valid, unexpired,
                // unrevoked, correctly-signed key was presented) — only NOW
                // do we look at which route was requested. An unauthenticated
                // caller never learns whether a route name is valid or not.
                $route = $auth['route'];
                $map   = array(
                        'handshake' => 'route_handshake',
                        'status'    => 'route_status',
                        'download'  => 'route_download',
                        'complete'  => 'route_complete',
                        'abort'     => 'route_abort',
                );
                if ( ! isset( $map[ $route ] ) ) {
                        wp_send_json( array( 'message' => 'Unknown route.' ), 404 );
                }

                $result = self::dispatch( $route, $map[ $route ], $auth['params'], $auth['method'], $auth['key'] );

                if ( $result instanceof WP_Error ) {
                        $data   = $result->get_error_data();
                        $status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;
                        // 'code' lets the destination tell our own error from a third-party WAF intercept (which never carries a hostwpio_fm_* code).
                        wp_send_json(
                                array(
                                        'message' => $result->get_error_message(),
                                        'code'    => $result->get_error_code(),
                                ),
                                $status
                        );
                }
                if ( $result instanceof WP_REST_Response ) {
                        wp_send_json( $result->get_data(), $result->get_status() );
                }
                wp_send_json( $result );
        }

        /**
         * Parse the incoming admin-ajax request and authenticate it via HMAC
         * BEFORE any route-specific logic runs. This is the single place
         * $_GET is read for the admin-ajax transport — every value is
         * unslashed/sanitized here, then immediately fed into the HMAC
         * signature check (self::verify_request_early()), so no input is
         * ever "sitting around" unauthenticated before validation.
         *
         * @return array|WP_Error { route, params, method, key } on success.
         */
        private static function authenticate_ajax_request() {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- HMAC-authenticated M2M endpoint, not a same-site browser request; see class docblock and ajax_entry() docblock above.
                $route = isset( $_GET['route'] ) ? sanitize_key( wp_unslash( $_GET['route'] ) ) : '';

                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- HMAC-authenticated M2M endpoint, not a same-site browser request; see class docblock and ajax_entry() docblock above.
                $params = wp_unslash( $_GET );
                unset( $params['action'], $params['route'] );
                $params = array_map( 'sanitize_text_field', $params );

                $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

                // EARLY AUTHENTICATION: Verify HMAC signature BEFORE returning
                // control to ajax_entry() for route dispatch.
                $auth_check = self::verify_request_early( $method, '/' . $route, $params );
                if ( is_wp_error( $auth_check ) ) {
                        return $auth_check;
                }

                return array(
                        'route'  => $route,
                        'params' => $params,
                        'method' => $method,
                        'key'    => $auth_check,
                );
        }


        /**
         * Common dispatch: call handler (auth already verified).
         *
         * @param string     $route   Route name.
         * @param string     $handler Method name.
         * @param array      $params  Query params.
         * @param string     $method  HTTP method.
         * @param array|null $auth    Pre-verified auth record (skip re-verification).
         * @return mixed
         */
        public static function dispatch( $route, $handler, $params, $method, $auth = null ) {
                // Send no-cache headers ourselves; core's REST server only sends them when is_user_logged_in() (always false here for HMAC auth).
                self::send_nocache_headers();

                $headers = self::request_headers();

                // Use pre-verified auth if available (from early check in ajax_entry), otherwise verify now.
                if ( null === $auth ) {
                        // Canonical query = signed args only (exclude transport plumbing).
                        $signed = $params;
                        unset( $signed['action'], $signed['route'], $signed['_locale'] );
                        $canonical = HostWPIO_FM_Remote::canonical_query( $signed );

                        $auth = HostWPIO_FM_Keys::verify_request( $method, '/' . $route, $canonical, $headers );
                        if ( is_wp_error( $auth ) ) {
                                return $auth;
                        }
                }

                return call_user_func( array( __CLASS__, $handler ), $params, $auth );
        }

        /**
         * Send no-cache headers for every layer (browser, reverse proxy, page cache, CDN).
         *
         * Includes LiteSpeed- and Cloudflare-specific headers since they read their own headers alongside the standard one.
         */
        private static function send_nocache_headers() {
                if ( function_exists( 'nocache_headers' ) ) {
                        nocache_headers();
                }
                // phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.headers
                @header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
                @header( 'Pragma: no-cache' );
                // LiteSpeed Cache reads its own header in addition to (or instead of) standard Cache-Control.
                @header( 'X-LiteSpeed-Cache-Control: no-cache' );
                // phpcs:enable
        }

        /**
         * Lowercased request headers.
         *
         * @return array
         */
        private static function request_headers() {
                $headers = array();
                foreach ( $_SERVER as $key => $value ) {
                        if ( 0 === strpos( $key, 'HTTP_' ) ) {
                                $name             = strtolower( str_replace( '_', '-', substr( $key, 5 ) ) );
                                $headers[ $name ] = sanitize_text_field( wp_unslash( $value ) );
                        }
                }
                return $headers;
        }

        /**
         * Early HMAC verification for ajax_entry() — authenticates the request
         * BEFORE any processing occurs. This replaces WordPress nonce verification
         * for machine-to-server endpoints where no user session exists.
         *
         * Verifies:
         *   1. Required authentication headers are present
         *   2. HMAC-SHA256 signature is valid
         *   3. Timestamp is within ±5 minute window (replay protection)
         *   4. Nonce hasn't been used before (replay protection)
         *   5. Key is valid (not expired, not revoked, under fail limit)
         *
         * @param string $method HTTP method.
         * @param string $path   Request path (e.g., '/handshake').
         * @param array  $params Query parameters.
         * @return array|WP_Error Auth record on success, WP_Error on failure.
         */
        private static function verify_request_early( $method, $path, array $params ) {
                $headers = self::request_headers();

                // Canonical query = signed args only (exclude transport plumbing).
                $signed = $params;
                unset( $signed['action'], $signed['route'], $signed['_locale'] );
                $canonical = HostWPIO_FM_Remote::canonical_query( $signed );

                return HostWPIO_FM_Keys::verify_request( $method, $path, $canonical, $headers );
        }

        /**
         * Load manifest for the active source job.
         *
         * @return array|null { job, state, manifest|null }
         */
        private static function job_context() {
                $job = HostWPIO_FM_State::get_active_job();
                if ( ! $job || 'source' !== $job['role'] ) {
                        return null;
                }
                $state    = HostWPIO_FM_State::read( $job['dir'] );
                $manifest = null;
                $mpath    = trailingslashit( $job['dir'] ) . 'manifest.json';
                if ( is_readable( $mpath ) ) {
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                        $manifest = json_decode( file_get_contents( $mpath ), true );
                }
                return array(
                        'job'      => $job,
                        'state'    => $state,
                        'manifest' => $manifest,
                );
        }

        /* ---------------------------------------------------------------------
         * Route handlers
         * ------------------------------------------------------------------- */

        /**
         * Handshake: return env + manifest (only when backup is fully ready).
         *
         * @param array $params Params.
         * @param array $auth   Key record.
         * @return array|WP_Error
         */
        public static function route_handshake( $params, $auth ) {
                $ctx = self::job_context();
                if ( ! $ctx || ! $ctx['state'] ) {
                        return new WP_Error( 'hostwpio_fm_no_job', 'No active backup job on the source. Generate a new key.', array( 'status' => 409 ) );
                }
                if ( $auth['job_id'] !== $ctx['state']['job_id'] ) {
                        return new WP_Error( 'hostwpio_fm_job_mismatch', 'This key belongs to a different backup job. Generate a new key.', array( 'status' => 409 ) );
                }

                // Only return manifest when backup is COMPLETELY ready.
                // The destination only proceeds when the source backup is fully ready.
                $manifest = $ctx['manifest'];
                $ready    = ( null !== $manifest && in_array( $ctx['state']['phase'], array( 'ready', 'done', 'cleanup' ), true ) );

                if ( ! $ready ) {
                        return new WP_Error(
                                'hostwpio_fm_not_ready',
                                'The source backup is still being prepared. Wait for it to finish on the source site, then paste the key here.',
                                array( 'status' => 409 )
                        );
                }

                if ( 'failed' === $ctx['state']['phase'] ) {
                        return new WP_Error( 'hostwpio_fm_source_failed', 'The source backup failed. Generate a new key.', array( 'status' => 409 ) );
                }

                return array(
                        'ok'       => true,
                        'ready'    => true,
                        'env'      => HostWPIO_FM_Compat::env(),
                        'manifest' => $manifest,
                        'phase'    => $ctx['state']['phase'],
                        'ajax_url' => admin_url( 'admin-ajax.php' ),
                );
        }

        /**
         * Status: backup progress (destination polls while source still zipping).
         *
         * @param array $params Params.
         * @param array $auth   Key record.
         * @return array|WP_Error
         */
        public static function route_status( $params, $auth ) {
                $ctx = self::job_context();
                if ( ! $ctx || ! $ctx['state'] ) {
                        return new WP_Error( 'hostwpio_fm_no_job', 'No active backup job.', array( 'status' => 409 ) );
                }
                update_option( 'hostwpio_fm_dest_connected', time(), false ); // Keep store-all packing active.

                // STATUS POLL LIFELINE: run a tick in this authenticated poll when the source's own drivers are dead.
                // Use a 5-second gate (not 15s) so the source advances quickly during
                // migration — the destination polls every 3s, and a 15s gate means
                // 4 out of 5 polls do nothing to drive the source forward.
                if ( ! in_array( $ctx['state']['phase'], array( 'ready', 'done', 'failed' ), true )
                        && ( time() - (int) $ctx['state']['last_tick'] ) > 5 ) {
                        // Short budget: this poll occupies a PHP worker; don't exhaust the pool.
                        HostWPIO_FM_Helpers::set_tick_budget( 5 );
                        HostWPIO_FM_Job_Runner::run_tick();
                        // Reload the freshest state + manifest for this response.
                        $ctx = self::job_context();
                        if ( ! $ctx || ! $ctx['state'] ) {
                                return new WP_Error( 'hostwpio_fm_no_job', 'No active backup job.', array( 'status' => 409 ) );
                        }
                }
                return array(
                        'ok'       => true,
                        'phase'    => $ctx['state']['phase'],
                        'ready'    => ( 'ready' === $ctx['state']['phase'] ),
                        'progress' => $ctx['state']['progress'],
                        'errors'   => $ctx['state']['errors'],
                        // Freshest manifest included so destination always has current archive list.
                        'manifest' => $ctx['manifest'],
                );
        }

        /**
         * Download: stream an archive (whitelisted via manifest), Range support.
         *
         * Never returns on success — streams and exits.
         *
         * @param array $params Params (job, file).
         * @param array $auth   Key record.
         * @return WP_Error On failure only.
         */
        public static function route_download( $params, $auth ) {
                $ctx = self::job_context();
                if ( ! $ctx || ! $ctx['manifest'] ) {
                        return new WP_Error( 'hostwpio_fm_no_job', 'Backup not ready.', array( 'status' => 409 ) );
                }

                $requested = isset( $params['file'] ) ? (string) $params['file'] : '';

                // Whitelist lookup — the request never touches the filesystem directly.
                $match = null;
                foreach ( $ctx['manifest']['archives'] as $archive ) {
                        if ( $archive['name'] === $requested ) {
                                $match = $archive;
                                break;
                        }
                }
                if ( ! $match ) {
                        return new WP_Error( 'hostwpio_fm_no_file', 'Unknown file.', array( 'status' => 404 ) );
                }

                $path = trailingslashit( $ctx['job']['dir'] ) . $match['name'];
                if ( ! is_readable( $path ) ) {
                        return new WP_Error( 'hostwpio_fm_no_file', 'File missing on source.', array( 'status' => 404 ) );
                }

                $size  = filesize( $path );
                $start = 0;
                $end   = $size - 1;

                $range_header = isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : '';
                $partial      = false;
                if ( $range_header && preg_match( '/bytes=(\d+)-(\d*)/', $range_header, $m ) ) {
                        $start = (int) $m[1];
                        if ( '' !== $m[2] ) {
                                $end = min( (int) $m[2], $size - 1 );
                        }
                        if ( $start > $end || $start >= $size ) {
                                status_header( 416 );
                                header( 'Content-Range: bytes */' . $size );
                                exit;
                        }
                        $partial = true;
                }

                HostWPIO_FM_Helpers::prepare_stream();
                ignore_user_abort( false ); // If destination disconnects, stop streaming.
                if ( function_exists( 'set_time_limit' ) ) {
                        @set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
                }

                status_header( $partial ? 206 : 200 );
                header( 'Content-Type: application/octet-stream' );
                header( 'Accept-Ranges: bytes' );
                header( 'Content-Length: ' . ( $end - $start + 1 ) );
                header( 'X-HOSTWPIO-FM-SHA256: ' . ( $match['sha256'] ? $match['sha256'] : '' ) );
                if ( $partial ) {
                        header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size );
                }

                // phpcs:disable WordPress.WP.AlternativeFunctions
                $fh = fopen( $path, 'rb' );
                if ( ! $fh ) {
                        exit;
                }
                fseek( $fh, $start );
                $remaining = $end - $start + 1;
                while ( $remaining > 0 && ! feof( $fh ) ) {
                        $chunk = fread( $fh, min( 1024 * 1024, $remaining ) );
                        if ( false === $chunk ) {
                                break;
                        }
                        echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary stream.
                        $remaining -= strlen( $chunk );
                        flush();
                        if ( connection_aborted() ) {
                                break;
                        }
                }
                fclose( $fh );
                // phpcs:enable
                exit;
        }

        /**
         * Complete: destination finished — clean up & revoke.
         *
         * @param array $params Params.
         * @param array $auth   Key record.
         * @return array
         */
        public static function route_complete( $params, $auth ) {
                $ctx = self::job_context();
                if ( $ctx && $ctx['state'] ) {
                        $state          = $ctx['state'];
                        $state['phase'] = 'ready';
                        // NOT 'cleanup': keep the backup so re-pasting the same key re-uses the packed archives (skips source-side prepare, not the transfer itself).
                        HostWPIO_FM_State::write( $ctx['job']['dir'], $state );
                        HostWPIO_FM_Logger::log( $ctx['job']['dir'], 'info', 'Destination reported completion. Backup kept for possible re-migration until the key expires or is revoked.' );
                }
                return array( 'ok' => true );
        }

        /**
         * Abort: destination cancelled — keep backup (admin may retry), log it.
         *
         * @param array $params Params.
         * @param array $auth   Key record.
         * @return array
         */
        public static function route_abort( $params, $auth ) {
                $ctx = self::job_context();
                if ( $ctx ) {
                        HostWPIO_FM_Logger::log( $ctx['job']['dir'], 'warn', 'Destination aborted the migration.' );
                }
                return array( 'ok' => true );
        }
}
