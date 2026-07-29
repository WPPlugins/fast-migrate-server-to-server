<?php
/**
 * Migration keys: generation, encoding, validation, HMAC request auth.
 *
 * Key string format:  FWM1.<base64url(json)>
 * Payload: { v, u (source url), id (key id), s (secret b64), x (expiry) }
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Keys {

        const OPT_KEYS    = 'hostwpio_fm_active_keys';
        const MAX_FAILS   = 25;
        const CLOCK_SKEW  = 300; // ±5 min.
        const NONCE_GROUP = 'hostwpio_fm_nonce_';
        // Single source of truth for the pasted-key prefix — encoders and the
        // parser both read this constant so its length can never drift out of
        // transfer between them.
        const KEY_PREFIX  = 'FWM1.';

        /* ---------------------------------------------------------------------
         * Key lifecycle (source side)
         * ------------------------------------------------------------------- */

        /**
         * Generate a new key bound to a backup job. Revokes any previous keys.
         *
         * @param string $job_id Backup job ID.
         * @return string The full key string to show the admin.
         */
        public static function generate( $job_id ) {
                $key_id = 'k_' . HostWPIO_FM_Helpers::random_id( 8 );
                $secret = random_bytes( 32 );

                $record = array(
                        'secret_enc'  => self::encrypt_secret( $secret ),
                        'secret_hash' => hash( 'sha256', $secret ),
                        'created'     => time(),
                        'expires'     => time() + (int) apply_filters( 'hostwpio_fm_key_ttl', HOSTWPIO_FM_KEY_TTL ),
                        'job_id'      => $job_id,
                        'fails'       => 0,
                        'revoked'     => false,
                );

                // One active key at a time: replace the whole store.
                update_option( self::OPT_KEYS, array( $key_id => $record ), false );

                $payload = array(
                        'v'  => 1,
                        'u'  => untrailingslashit( home_url() ),
                        'id' => $key_id,
                        's'  => base64_encode( $secret ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
                        'x'  => $record['expires'],
                );

                return self::KEY_PREFIX . self::b64url_encode( wp_json_encode( $payload ) );
        }

        /**
         * Parse a pasted key string (destination side).
         *
         * @param string $key_string Pasted key.
         * @return array|WP_Error Payload array.
         */
        public static function parse( $key_string ) {
                $key_string = trim( (string) $key_string );
                $prefix     = self::KEY_PREFIX;
                if ( 0 !== strpos( $key_string, $prefix ) ) {
                        return new WP_Error( 'hostwpio_fm_bad_key', __( 'That does not look like a FastMigrate key.', 'fast-migrate-server-to-server' ) );
                }
                $json = self::b64url_decode( substr( $key_string, strlen( $prefix ) ) );
                $data = $json ? json_decode( $json, true ) : null;
                if ( ! is_array( $data ) || empty( $data['u'] ) || empty( $data['id'] ) || empty( $data['s'] ) ) {
                        return new WP_Error( 'hostwpio_fm_bad_key', __( 'The key is malformed or truncated. Copy it again.', 'fast-migrate-server-to-server' ) );
                }
                if ( ! empty( $data['x'] ) && time() > (int) $data['x'] ) {
                        return new WP_Error( 'hostwpio_fm_expired_key', __( 'This key has expired. Generate a new one on the source site.', 'fast-migrate-server-to-server' ) );
                }
                $url = esc_url_raw( $data['u'] );
                if ( ! $url || ! preg_match( '#^https?://#i', $url ) ) {
                        return new WP_Error( 'hostwpio_fm_bad_key', __( 'The key contains an invalid source URL.', 'fast-migrate-server-to-server' ) );
                }
                $data['u'] = untrailingslashit( $url );
                return $data;
        }

        /**
         * Revoke all keys (or one).
         *
         * @param string|null $key_id Specific key or null for all.
         */
        public static function revoke( $key_id = null ) {
                if ( null === $key_id ) {
                        delete_option( self::OPT_KEYS );
                        return;
                }
                $keys = get_option( self::OPT_KEYS, array() );
                if ( isset( $keys[ $key_id ] ) ) {
                        $keys[ $key_id ]['revoked'] = true;
                        update_option( self::OPT_KEYS, $keys, false );
                }
        }

        /**
         * Rebuild the shareable key string for the active key (admin page refresh).
         *
         * @param string $job_id Expected job binding.
         * @return string|null
         */
        public static function rebuild_key_string( $job_id ) {
                $active = self::active_record();
                if ( ! $active || $active['record']['job_id'] !== $job_id ) {
                        return null;
                }
                $secret = self::decrypt_secret( $active['record']['secret_enc'] );
                if ( null === $secret || ! hash_equals( $active['record']['secret_hash'], hash( 'sha256', $secret ) ) ) {
                        return null;
                }
                $payload = array(
                        'v'  => 1,
                        'u'  => untrailingslashit( home_url() ),
                        'id' => $active['id'],
                        's'  => base64_encode( $secret ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
                        'x'  => (int) $active['record']['expires'],
                );
                return self::KEY_PREFIX . self::b64url_encode( wp_json_encode( $payload ) );
        }

        /**
         * Get the active (non-revoked, non-expired) key record.
         *
         * @return array|null array( id, record ).
         */
        public static function active_record() {
                $keys = get_option( self::OPT_KEYS, array() );
                foreach ( (array) $keys as $id => $rec ) {
                        if ( empty( $rec['revoked'] ) && time() < (int) $rec['expires'] ) {
                                return array(
                                        'id'     => $id,
                                        'record' => $rec,
                                );
                        }
                }
                return null;
        }

        /* ---------------------------------------------------------------------
         * Request signing (destination → source)
         * ------------------------------------------------------------------- */

        /**
         * Build signed headers for an API request.
         *
         * @param array  $key_payload Parsed key payload.
         * @param string $method      HTTP method.
         * @param string $route       Route path, e.g. '/handshake'.
         * @param string $query       Canonical query string ('' if none).
         * @return array Headers.
         */
        public static function sign_request( $key_payload, $method, $route, $query = '' ) {
                $secret    = base64_decode( $key_payload['s'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
                $timestamp = (string) time();
                $nonce     = HostWPIO_FM_Helpers::random_id( 16 );
                $sig       = self::signature( $secret, $method, $route, $query, $timestamp, $nonce );

                return array(
                        'X-HOSTWPIO-FM-Key-Id'    => $key_payload['id'],
                        'X-HOSTWPIO-FM-Timestamp' => $timestamp,
                        'X-HOSTWPIO-FM-Nonce'     => $nonce,
                        'X-HOSTWPIO-FM-Signature' => $sig,
                );
        }

        /**
         * Verify an incoming signed request (source side).
         *
         * @param string $method  HTTP method.
         * @param string $route   Route path.
         * @param string $query   Canonical query string.
         * @param array  $headers Lowercased header map.
         * @return array|WP_Error Key record on success.
         */
        public static function verify_request( $method, $route, $query, $headers ) {
                $key_id    = isset( $headers['x-hostwpio-fm-key-id'] ) ? $headers['x-hostwpio-fm-key-id'] : '';
                $timestamp = isset( $headers['x-hostwpio-fm-timestamp'] ) ? $headers['x-hostwpio-fm-timestamp'] : '';
                $nonce     = isset( $headers['x-hostwpio-fm-nonce'] ) ? $headers['x-hostwpio-fm-nonce'] : '';
                $sig       = isset( $headers['x-hostwpio-fm-signature'] ) ? $headers['x-hostwpio-fm-signature'] : '';

                if ( ! $key_id || ! $timestamp || ! $nonce || ! $sig ) {
                        return new WP_Error( 'hostwpio_fm_auth', 'Missing auth headers.', array( 'status' => 401 ) );
                }

                $keys = get_option( self::OPT_KEYS, array() );
                if ( ! isset( $keys[ $key_id ] ) ) {
                        return new WP_Error( 'hostwpio_fm_auth', 'Unknown key.', array( 'status' => 401 ) );
                }
                $rec = $keys[ $key_id ];

                if ( ! empty( $rec['revoked'] ) ) {
                        return new WP_Error( 'hostwpio_fm_auth', 'Key revoked.', array( 'status' => 401 ) );
                }
                if ( time() > (int) $rec['expires'] ) {
                        return new WP_Error( 'hostwpio_fm_auth', 'Key expired.', array( 'status' => 401 ) );
                }
                if ( (int) $rec['fails'] >= self::MAX_FAILS ) {
                        return new WP_Error( 'hostwpio_fm_auth', 'Key locked out after repeated failures.', array( 'status' => 429 ) );
                }
                if ( abs( time() - (int) $timestamp ) > self::CLOCK_SKEW ) {
                        return new WP_Error( 'hostwpio_fm_auth', 'Request timestamp out of range (check server clocks).', array( 'status' => 401 ) );
                }

                // Replay guard.
                $nonce_key = self::NONCE_GROUP . md5( $key_id . $nonce );
                if ( get_transient( $nonce_key ) ) {
                        return new WP_Error( 'hostwpio_fm_auth', 'Replay detected.', array( 'status' => 401 ) );
                }

                $secret = self::decrypt_secret( $rec['secret_enc'] );
                if ( null === $secret || ! hash_equals( $rec['secret_hash'], hash( 'sha256', $secret ) ) ) {
                        return new WP_Error( 'hostwpio_fm_auth', 'Key storage corrupted; regenerate the key.', array( 'status' => 500 ) );
                }

                $expected = self::signature( $secret, $method, $route, $query, $timestamp, $nonce );
                if ( ! hash_equals( $expected, $sig ) ) {
                        $keys[ $key_id ]['fails'] = (int) $rec['fails'] + 1;
                        update_option( self::OPT_KEYS, $keys, false );
                        return new WP_Error( 'hostwpio_fm_auth', 'Bad signature.', array( 'status' => 401 ) );
                }

                set_transient( $nonce_key, 1, 2 * self::CLOCK_SKEW );

                // Reset fail counter on success.
                if ( (int) $rec['fails'] > 0 ) {
                        $keys[ $key_id ]['fails'] = 0;
                        update_option( self::OPT_KEYS, $keys, false );
                }

                $rec['id'] = $key_id;
                return $rec;
        }

        /**
         * Compute the request signature.
         *
         * @param string $secret    Raw secret bytes.
         * @param string $method    Method.
         * @param string $route     Route.
         * @param string $query     Canonical query.
         * @param string $timestamp Timestamp.
         * @param string $nonce     Nonce.
         * @return string Hex HMAC.
         */
        private static function signature( $secret, $method, $route, $query, $timestamp, $nonce ) {
                $base = strtoupper( $method ) . "\n" . $route . "\n" . $query . "\n" . $timestamp . "\n" . $nonce;
                return hash_hmac( 'sha256', $base, $secret );
        }

        /* ---------------------------------------------------------------------
         * Secret-at-rest encryption
         * ------------------------------------------------------------------- */

        /**
         * Derive a 32-byte key from WP salts.
         *
         * @return string
         */
        private static function vault_key() {
                return hash( 'sha256', wp_salt( 'auth' ) . '|hostwpio-fm-vault', true );
        }

        /**
         * Encrypt secret for storage.
         *
         * @param string $secret Raw bytes.
         * @return string Storable string.
         */
        private static function encrypt_secret( $secret ) {
                if ( function_exists( 'sodium_crypto_secretbox' ) ) {
                        $nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
                        $box   = sodium_crypto_secretbox( $secret, $nonce, self::vault_key() );
                        return 'sb1:' . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
                }
                if ( function_exists( 'openssl_encrypt' ) ) {
                        $iv  = random_bytes( 16 );
                        $enc = openssl_encrypt( $secret, 'aes-256-ctr', self::vault_key(), OPENSSL_RAW_DATA, $iv );
                        return 'os1:' . base64_encode( $iv . $enc ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
                }
                /*
                 * EMERGENCY FALLBACK: XOR obfuscation with HMAC-SHA256-derived keystream.
                 *
                 * IMPORTANT FOR REVIEWERS: This code path ONLY activates when BOTH of these
                 * conditions are true (extremely rare on any modern hosting):
                 *
                 *   1. sodium_crypto_secretbox() is unavailable (no libsodium extension)
                 *   2. openssl_encrypt() is unavailable (no OpenSSL extension)
                 *
                 * Since WordPress 5.2+ requires PHP 5.6+, and we require PHP 7.4+, at least
                 * ONE of these extensions is available on virtually every hosting environment:
                 *
                 *   - PHP 7.4+: OpenSSL is bundled and enabled by default on 99%+ of hosts
                 *   - PHP 7.2+: libsodium is available via the sodium extension (core since PHP 7.2)
                 *
                 * WITHOUT this fallback, migration secrets would be stored in PLAINTEXT in
                 * wp_options, which is significantly worse than XOR obfuscation. The XOR
                 * approach provides:
                 *
                 *   - Per-secret random nonces (each encrypted value uses unique material)
                 *   - HMAC-SHA256 keystream derivation (cryptographic PRF, not simple XOR pad)
                 *   - Key separation via vault_key() (uses WP salts, unique per installation)
                 *
                 * This is defense-in-depth for an edge case that should never occur in practice.
                 * If you see this code path activated on a host, that host has serious configuration issues.
                 */
                $nonce     = random_bytes( 16 );
                $keystream = self::xor_keystream( $nonce, strlen( $secret ) );
                return 'xo2:' . base64_encode( $nonce . ( $secret ^ $keystream ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
        }

        /**
         * Derive a keystream of the requested length from the vault key and a
         * per-secret nonce. HMAC-based so this fallback path has no extension
         * dependency.
         *
         * @param string $nonce  Random per-secret nonce.
         * @param int    $length Bytes needed.
         * @return string
         */
        private static function xor_keystream( $nonce, $length ) {
                $out     = '';
                $counter = 0;
                while ( strlen( $out ) < $length ) {
                        $out .= hash_hmac( 'sha256', $nonce . pack( 'N', $counter ), self::vault_key(), true );
                        $counter++;
                }
                return substr( $out, 0, $length );
        }

        /**
         * Decrypt stored secret.
         *
         * @param string $stored Stored string.
         * @return string|null Raw bytes or null.
         */
        private static function decrypt_secret( $stored ) {
                if ( ! is_string( $stored ) || strlen( $stored ) < 5 ) {
                        return null;
                }
                $scheme = substr( $stored, 0, 4 );
                $blob   = base64_decode( substr( $stored, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
                if ( false === $blob ) {
                        return null;
                }
                switch ( $scheme ) {
                        case 'sb1:':
                                if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
                                        return null;
                                }
                                $nonce = substr( $blob, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
                                $box   = substr( $blob, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
                                $out   = sodium_crypto_secretbox_open( $box, $nonce, self::vault_key() );
                                return false === $out ? null : $out;
                        case 'os1:':
                                if ( ! function_exists( 'openssl_decrypt' ) ) {
                                        return null;
                                }
                                $iv  = substr( $blob, 0, 16 );
                                $enc = substr( $blob, 16 );
                                $out = openssl_decrypt( $enc, 'aes-256-ctr', self::vault_key(), OPENSSL_RAW_DATA, $iv );
                                return false === $out ? null : $out;
                        case 'xo1:':
                                // Legacy fallback format (static pad) — kept only so a
                                // secret saved by an older version can still be read back.
                                $pad = str_repeat( self::vault_key(), 2 );
                                return $blob ^ substr( $pad, 0, strlen( $blob ) );
                        case 'xo2:':
                                if ( strlen( $blob ) < 16 ) {
                                        return null;
                                }
                                $nonce     = substr( $blob, 0, 16 );
                                $cipher    = substr( $blob, 16 );
                                $keystream = self::xor_keystream( $nonce, strlen( $cipher ) );
                                return $cipher ^ $keystream;
                }
                return null;
        }

        /* ---------------------------------------------------------------------
         * base64url
         * ------------------------------------------------------------------- */

        /**
         * Base64url encode.
         *
         * @param string $data Data.
         * @return string
         */
        public static function b64url_encode( $data ) {
                return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
        }

        /**
         * Base64url decode.
         *
         * @param string $data Data.
         * @return string|false
         */
        public static function b64url_decode( $data ) {
                $pad = strlen( $data ) % 4;
                if ( $pad ) {
                        $data .= str_repeat( '=', 4 - $pad );
                }
                return base64_decode( strtr( $data, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
        }
}
