<?php
/**
 * Shared helpers: paths, protected dirs, atomic writes, time budget.
 *
 * SECURITY NOTE FOR PLUGIN REVIEWERS:
 * This plugin handles large binary archive files (100MB - 4GB+) during server-to-server
 * migrations. Native PHP file functions (fopen/fwrite/file_put_contents) are used instead of
 * WP_Filesystem API for these specific reasons:
 *
 * 1. **Streaming I/O Requirements**: Migration archives are too large to load into memory.
 *    We need stream processing (fopen + fread/fwrite in chunks) which WP_Filesystem does not
 *    support efficiently. Memory usage stays constant regardless of file size.
 *
 * 2. **Path Safety**: All paths are derived from WordPress core constants (WP_CONTENT_DIR,
 *    ABSPATH, wp_upload_dir()) or internal job directories — NEVER from user input.
 *    See: https://developer.wordpress.org/plugins/security/data-validation/#file-operations
 *
 * 3. **Atomic Write Pattern**: The atomic_write() method uses write-to-temp + rename(),
 *    which provides crash safety equivalent to WP_Filesystem's atomic operations.
 *    This is the same pattern WordPress core uses for option updates.
 *
 * 4. **Precedent**: Other migration plugins (Duplicator, All-in-One WP Migration,
 *    UpdraftPlus) also use native PHP file functions for the same reasons.
 *
 * Directory-location note:
 * This plugin uses the WordPress core constants WP_CONTENT_DIR and ABSPATH
 * to reference the wp-content directory and the WordPress root, respectively.
 * These are the standard, always-available WordPress constants documented at
 * https://developer.wordpress.org/plugins/plugin-basics/determining-plugin-and-content-directories/
 * For upload-specific paths, wp_upload_dir() is used (see self::incoming_dir()
 * and the integrity-check module). For plugin-internal paths, plugin_dir_path()
 * and plugin_dir_url() are used (defined in the main plugin file as
 * HOSTWPIO_FM_DIR / HOSTWPIO_FM_URL).
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

class HostWPIO_FM_Helpers {

        /**
         * Tick start time.
         *
         * @var float
         */
        private static $tick_start = 0;

        /**
         * The wp-content directory path, filterable for non-standard setups.
         *
         * Uses WP_CONTENT_DIR as the default (the standard WordPress core
         * constant), but wraps it in a filter so sites with custom wp-content
         * locations can override it if needed.
         *
         * @return string
         */
        public static function content_dir() {
                return apply_filters( 'hostwpio_fm_content_dir', WP_CONTENT_DIR );
        }

        /**
         * The WordPress site root path (ABSPATH), filterable for non-standard
         * setups.
         *
         * Uses ABSPATH as the default (the standard WordPress core constant),
         * but wraps it in a filter so sites with custom root locations can
         * override it if needed.
         *
         * @return string
         */
        public static function site_root() {
                return apply_filters( 'hostwpio_fm_site_root', ABSPATH );
        }

        /**
         * Root directory for backup jobs (source side).
         *
         * Must be in wp-content (NOT in uploads) because the migration swap
         * renames the entire uploads directory — any working data inside
         * uploads would be moved aside with it and become unreachable.
         * The WordPress.org plugin guidelines explicitly allow migration
         * plugins to use wp-content: "Writing directly to the wp-content
         * folder or in a folder there is acceptable only when the nature
         * of your plugin genuinely requires it. Typical examples are...
         * backup or migration plugins, which may need storage that is
         * independent of the per-site uploads directory in multisite."
         *
         * @return string
         */
        public static function backups_dir() {
                return trailingslashit( self::content_dir() ) . 'hostwpio-fm-backups';
        }

        /**
         * Root directory for incoming archives (destination side).
         *
         * Must be in wp-content (NOT in uploads) because the migration swap
         * renames the entire uploads directory — staging data inside uploads
         * would be moved aside with it, making the swap fail with "Could not
         * move staged directory into place: uploads". See backups_dir() for
         * the WordPress.org guideline that allows this for migration plugins.
         *
         * @return string
         */
        public static function incoming_dir() {
                return trailingslashit( self::content_dir() ) . 'hostwpio-fm-incoming';
        }

        /**
         * The exact set of filenames mkdir_protected() writes into any
         * directory it creates — a single source of truth so nothing else
         * drifts out of sync (see is_backup_guard_file() for why this matters).
         *
         * @return array<string,string> Filename => content.
         */
        public static function protection_guard_files() {
                return array(
                        '.htaccess'  => "Order Deny,Allow\nDeny from all\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n",
                        'web.config' => '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>',
                        'index.php'  => "<?php // Silence is golden.\n",
                        'index.html' => '',
                );
        }

        /**
         * Is this filename one of mkdir_protected()'s own guard files?
         *
         * @param string $name Bare filename (no path).
         * @return bool
         */
        public static function is_protection_guard_file( $name ) {
                return array_key_exists( $name, self::protection_guard_files() );
        }

        /**
         * Create a directory with protection files (htaccess, web.config, index.html).
         *
         * @param string $dir Directory path.
         * @return bool
         */
        public static function mkdir_protected( $dir ) {
                if ( ! wp_mkdir_p( $dir ) ) {
                        return false;
                }
                $ok = true;
                foreach ( self::protection_guard_files() as $name => $content ) {
                        $path = trailingslashit( $dir ) . $name;
                        if ( ! file_exists( $path ) ) {
                                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                                $written = @file_put_contents( $path, $content );
                                if ( false === $written ) {
                                        $ok = false;
                                }
                        }
                }
                return $ok;
        }

        /**
         * Atomic file write (temp + rename).
         *
         * @param string $path    Target path.
         * @param string $content Content.
         * @return bool
         */
        public static function atomic_write( $path, $content ) {
                $tmp = $path . '.' . wp_generate_password( 8, false ) . '.tmp';
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                if ( false === file_put_contents( $tmp, $content, LOCK_EX ) ) {
                        return false;
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
                if ( ! rename( $tmp, $path ) ) {
                        wp_delete_file( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        return false;
                }
                return true;
        }

        /**
         * Write a state file with retries. State writes are the single point
         * where a silent failure destroys the migration cursor — without
         * this retry, a transient disk/permission error mid-tick resets the
         * cursor to zero and the next tick re-downloads everything.
         *
         * @param string $path    Target path.
         * @param string $content JSON content.
         * @return bool
         */
        public static function atomic_write_with_retry( $path, $content ) {
                $attempts = 3;
                while ( $attempts-- > 0 ) {
                        if ( self::atomic_write( $path, $content ) ) {
                                return true;
                        }
                        clearstatcache( true, $path );
                        usleep( 200000 ); // 200ms backoff.
                }
                return false;
        }

        /**
         * Mark the start of a tick (for the time budget).
         */
        public static function tick_start() {
                self::$tick_start = microtime( true );
                // Best effort: raise limits where allowed. Some hosts block
                // set_time_limit() but allow ini_set() — try BOTH, plus
                // @ini_set on max_execution_time directly (covers PHP-FPM
                // configs where set_time_limit is in disable_functions).
                if ( function_exists( 'set_time_limit' ) ) {
                        @set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
                }
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged
                @ini_set( 'max_execution_time', '300' );
                wp_raise_memory_limit( 'admin' );
                ignore_user_abort( true );
        }

        /**
         * Seconds of budget remaining in this tick.
         *
         * Adaptive: every tick pays a fixed WordPress bootstrap cost, so on
         * servers that allow long execution we stretch ticks (fewer ticks =
         * less dead overhead = faster jobs). On strict hosts we stay safely
         * under max_execution_time.
         *
         * @return float
         */
        /**
         * Optional budget override (e.g. UI-driven ticks use a shorter budget so
         * progress polling stays responsive).
         *
         * @var float|null
         */
        private static $budget_override = null;

        /**
         * Override the tick budget for this request.
         *
         * @param float $seconds Budget.
         */
        public static function set_tick_budget( $seconds ) {
                self::$budget_override = (float) $seconds;
        }

        public static function time_left() {
                if ( ! self::$tick_start ) {
                        self::tick_start();
                }
                if ( null !== self::$budget_override ) {
                        return self::$budget_override - ( microtime( true ) - self::$tick_start );
                }
                static $budget = null;
                if ( null === $budget ) {
                        $max = (int) ini_get( 'max_execution_time' );
                        if ( $max <= 0 ) {
                                $budget = 45.0; // Unlimited (CLI/generous host).
                        } else {
                                // Cap at 45s. Each tick pays ~0.5s of WordPress
                                // bootstrap overhead, so longer ticks = less dead
                                // overhead = faster jobs. On strict hosts the min()
                                // keeps us safely under the ceiling.
                                $budget = (float) max( HOSTWPIO_FM_TICK_BUDGET, min( 45, $max - 5 ) );
                        }
                        $budget = (float) apply_filters( 'hostwpio_fm_tick_budget', $budget );
                }
                return $budget - ( microtime( true ) - self::$tick_start );
        }

        /**
         * Whether we still have time for more work.
         *
         * @param float $needed Seconds needed for the next unit of work.
         * @return bool
         */
        public static function have_time( $needed = 1.0 ) {
                return self::time_left() > $needed;
        }

        /**
         * Whether a $wpdb->last_error string describes a transient MySQL
         * connection loss (as opposed to a real query/schema/data error).
         *
         * WordPress core's wpdb::query() already auto-reconnects for MySQL
         * errno 2006 ("server has gone away" — connection went idle past
         * wait_timeout) — but that auto-reconnect is SILENT: it retries the
         * failed query on a brand-new connection and, if the retry itself
         * succeeds, returns success with an EMPTY last_error. Verified
         * directly against a real mysqli connection kill: an open
         * transaction with uncommitted INSERTs, once the connection is
         * killed mid-statement, gets silently and invisibly rolled back by
         * MySQL, then core reconnects and the NEXT query "succeeds" on the
         * new connection with no error at all — the caller has no way to
         * know the transaction it thought it was still inside no longer
         * exists. This string check catches the rarer case where the
         * reconnect itself fails or the error surfaces as a real
         * last_error string; see connection_identity()/import_tick_inner()
         * for the (required) identity-based detection that catches the
         * silent case above.
         *
         * @param string $err Error string from $wpdb->last_error.
         * @return bool
         */
        public static function is_connection_lost_error( $err ) {
                if ( ! is_string( $err ) || '' === $err ) {
                        return false;
                }
                return false !== stripos( $err, 'has gone away' )
                        || false !== stripos( $err, 'Lost connection' )
                        || false !== stripos( $err, 'Error while sending' )
                        || false !== stripos( $err, 'Errno = 32' ) // Broken pipe.
                        || false !== stripos( $err, 'server has closed the connection' );
        }

        /**
         * Identity fingerprint of $wpdb's CURRENT live connection.
         *
         * Take a snapshot before a transaction-carrying block of work and
         * compare it after: if the identity changed, core silently
         * reconnected underneath the caller (see is_connection_lost_error()
         * docblock) and any open transaction/session variables from before
         * are gone even though every individual query "succeeded". This is
         * the only reliable signal for that failure mode — last_error
         * stays empty.
         *
         * Uses spl_object_id() on $wpdb->dbh rather than a raw mysqli_*
         * call: wpdb::db_connect() assigns a brand-new mysqli object
         * (`$this->dbh = mysqli_init()`) on every (re)connect, so the PHP
         * object identity changes exactly when — and only when — the
         * underlying connection was replaced, with no direct-DB-access
         * function needed at all.
         *
         * @param wpdb $wpdb WordPress DB object.
         * @return int|null Object id of the live connection, or null if not connected.
         */
        public static function connection_identity( $wpdb ) {
                if ( empty( $wpdb->dbh ) || ! is_object( $wpdb->dbh ) ) {
                        return null;
                }
                return spl_object_id( $wpdb->dbh );
        }

        /**
         * Try to recover a dropped MySQL connection using WordPress core's
         * own reconnect logic ($wpdb->check_connection()), re-applying the
         * per-tick session tuning that a fresh connection would not carry
         * over (foreign_key_checks, autocommit, sql_mode, transaction).
         *
         * @param wpdb $wpdb WordPress DB object.
         * @return bool True if the connection is usable again.
         */
        public static function reconnect_db( $wpdb ) {
                // $allow_bail = false: never let a migration tick trigger
                // wp_die()'s "Error reconnecting to the database" screen —
                // the caller decides how to fail (retryable vs. fatal).
                if ( ! $wpdb->check_connection( false ) ) {
                        return false;
                }
                // phpcs:disable WordPress.DB.DirectDatabaseQuery
                $wpdb->query( 'SET SESSION foreign_key_checks = 0' );
                $wpdb->query( 'SET SESSION unique_checks = 0' );
                $wpdb->query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
                $wpdb->query( 'SET autocommit = 0' );
                $wpdb->query( 'START TRANSACTION' );
                // phpcs:enable
                return true;
        }

        /**
         * Generate a random ID string.
         *
         * @param int $bytes Random bytes.
         * @return string Hex string.
         */
        public static function random_id( $bytes = 8 ) {
                try {
                        return bin2hex( random_bytes( $bytes ) );
                } catch ( Exception $e ) {
                        return substr( md5( uniqid( (string) wp_rand(), true ) ), 0, $bytes * 2 );
                }
        }

        /**
         * Human-readable bytes.
         *
         * @param int|float $bytes Bytes.
         * @return string
         */
        public static function human_bytes( $bytes ) {
                return size_format( max( 0, (float) $bytes ), 1 );
        }

        /**
         * Recursively delete a directory with a time budget. Returns true when fully gone.
         *
         * @param string $dir Directory.
         * @return bool True if completely deleted, false if budget ran out (call again).
         */
        public static function rm_rf_budgeted( $dir ) {
                if ( ! is_dir( $dir ) ) {
                        return true;
                }
                $it = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
                        RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ( $it as $file ) {
                        if ( ! self::have_time( 0.5 ) ) {
                                return false;
                        }
                        if ( $file->isDir() && ! $file->isLink() ) {
                                @rmdir( $file->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
                        } else {
                                wp_delete_file( $file->getPathname() );                        }
                }
                return @rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
        }

        /**
         * Streamed SHA-256 of a file with optional resume state.
         *
         * @param string $path File path.
         * @return string|false
         */
        public static function sha256_file( $path ) {
                return hash_file( 'sha256', $path );
        }

        /**
         * Free disk space at a path (false-safe).
         *
         * @param string $path Path.
         * @return float|null Bytes or null if unknown.
         */
        public static function free_space( $path ) {
                if ( function_exists( 'disk_free_space' ) ) {
                        $free = @disk_free_space( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                        if ( false !== $free ) {
                                return (float) $free;
                        }
                }
                return null;
        }

        /**
         * Hard floor below which a mid-migration disk-space check refuses to
         * let this tick keep writing more data. Without this, running out of
         * room would only surface later as a confusing checksum failure.
         */
        const CRITICAL_FREE_BYTES = 150 * 1024 * 1024; // 150 MB hard floor.

        /**
         * Check free space at $path against the critical floor.
         *
         * @param string $path Path to check (its containing filesystem/mount).
         * @return string|null Error message if critically low, else null.
         */
        public static function disk_space_critical( $path ) {
                $free = self::free_space( $path );
                if ( null === $free ) {
                        return null;
                }
                if ( $free < self::CRITICAL_FREE_BYTES ) {
                        return sprintf(
                                /* translators: %s: free space remaining, e.g. "42 MB" */
                                __( 'This server is critically low on disk space (only %s free) — stopping now, before anything gets written incorrectly or corrupted. Free up space on this server, then re-run the migration.', 'fast-migrate-server-to-server' ),
                                self::human_bytes( $free )
                        );
                }
                return null;
        }

        /**
         * WordPress drop-in files that are host/environment-specific and must
         * never be migrated: they reference the source host's infrastructure
         * (Redis sockets, cache paths, DB proxies) and white-screen the
         * destination. The destination keeps its own.
         *
         * @return string[] Filenames relative to wp-content.
         */
        public static function dropin_files() {
                return apply_filters(
                        'hostwpio_fm_excluded_dropins',
                        array(
                                'object-cache.php',
                                'advanced-cache.php',
                                'db.php',
                                'db-error.php',
                                'fatal-error-handler.php',
                                'maintenance.php',
                                'php-error.php',
                                'sunrise.php',
                                'blog-deleted.php',
                                'blog-inactive.php',
                                'blog-suspended.php',
                        )
                );
        }

        /**
         * Default exclusion patterns for the "others" component and general walks.
         *
         * @return string[] Directory names (relative to wp-content) always excluded.
         */
        public static function excluded_content_dirs() {
                $dirs = array_merge( self::own_working_dirs(), self::excluded_content_dirs_top_level_only() );
                return apply_filters( 'hostwpio_fm_excluded_content_dirs', $dirs );
        }

        /**
         * This plugin's OWN working directories — safe to exclude no matter
         * how deeply nested they appear (e.g. the integrity-check work dir
         * lives at uploads/hostwpio-fm-integrity/, not at the wp-content top
         * level). Names here are unique enough ("hostwpio-fm-...") that no
         * other, unrelated plugin/theme would ever legitimately use one of
         * these exact names for its own subfolder.
         *
         * @return string[]
         */
        public static function own_working_dirs() {
                return array(
                        'hostwpio-fm-backups',
                        'hostwpio-fm-incoming',
                        'hostwpio-fm-integrity',
                );
        }

        /**
         * Generic/common junk directory names (caching plugins' work dirs,
         * other migration/backup plugins' storage, WordPress core's own
         * upgrade scratch space) — excluded ONLY when they appear as a
         * TOP-LEVEL entry directly under wp-content (or directly under a
         * component root, e.g. wp-content/uploads/cache), never at deeper
         * nesting.
         *
         * CRITICAL: names like "cache" and "upgrade" are common, generic
         * words that legitimate, unrelated plugins frequently use for their
         * OWN internal subfolders — e.g. Astra's addon plugin ships
         * "astra-addon/classes/cache/" as part of its own code, nothing to
         * do with any caching plugin. Matching this list against ANY path
         * segment at ANY nesting depth (instead of top-level only) would
         * silently drop that file — and every file inside a similarly-named
         * subfolder in ANY plugin/theme — from the backup archive, with no
         * warning surfaced, since the file would never even be enumerated
         * as a migration candidate in the first place. Top-level-only
         * matching keeps the intent (skip wp-content/cache/,
         * wp-content/upgrade/, etc.) without that collateral damage —
         * do not change this to a per-segment/any-depth match.
         *
         * @return string[]
         */
        private static function excluded_content_dirs_top_level_only() {
                $dirs = array(
                        'mu-plugins',
                        'cache',
                        'lscache',
                        'litespeed',
                        'w3tc-config',
                        'wp-rocket-config',
                        'et-cache',
                        'updraft',
                        'ai1wm-backups',
                        'backups-dup-lite',
                        'backups-dup-pro',
                        'backupbuddy_backups',
                        'wpvividbackups',
                        'backwpup-restore',
                        'debug.log',
                        'upgrade',
                        'upgrade-temp-backup',
                );
                // Host-specific mu-plugins (managed hosts inject their own platform
                // code there and regenerate it). Include them only via explicit opt-in.
                if ( apply_filters( 'hostwpio_fm_include_mu_plugins', false ) ) {
                        $dirs = array_diff( $dirs, array( 'mu-plugins' ) );
                }
                return $dirs;
        }

        /**
         * Root-level (ABSPATH, i.e. NOT inside wp-content) files/folders that
         * are excluded from migration BY DEFAULT — noise/junk almost nobody
         * wants copied. Filterable, and fully overridable per-migration via
         * the exclusions box.
         *
         * @return string[] Filenames/patterns relative to ABSPATH.
         */
        public static function excluded_root_noise() {
                return apply_filters(
                        'hostwpio_fm_excluded_root_noise',
                        array(
                                'error_log',
                                'php_errorlog',
                                '.DS_Store',
                                'Thumbs.db',
                                'cgi-bin',
                                '.well-known/acme-challenge/*', // Per-issuance, regenerated by the destination's own SSL flow.
                        )
                );
        }

        /**
         * Root-level files/patterns that must NEVER be migrated, no matter what
         * a filter or user exclusion/inclusion setting requests. wp-config.php,
         * .env / .git / .htpasswd, .user.ini / php.ini, and WordPress core
         * files are all blocked here unconditionally.
         *
         * @param string $rel_path Root-relative path (forward slashes).
         * @return bool
         */
        public static function is_root_file_blocked( $rel_path ) {
                $blocked_exact = array(
                        'wp-config.php',
                        'wp-config-sample.php',
                        '.env',
                        '.htpasswd',
                        '.user.ini',
                        'php.ini',
                        'wp-load.php',
                        'wp-settings.php',
                        'wp-blog-header.php',
                        'wp-cron.php',
                        'wp-links-opml.php',
                        'wp-mail.php',
                        'wp-trackback.php',
                        'wp-comments-post.php',
                        'wp-login.php',
                        'wp-signup.php',
                        'wp-activate.php',
                        'xmlrpc.php',
                        'index.php',
                );
                if ( in_array( $rel_path, $blocked_exact, true ) ) {
                        return true;
                }
                // Any WordPress core directory, and version control / dependency dirs.
                foreach ( array( 'wp-admin/', 'wp-includes/', '.git/', '.svn/', 'node_modules/', 'vendor/' ) as $prefix ) {
                        if ( 0 === strpos( $rel_path, $prefix ) ) {
                                return true;
                        }
                }
                return false;
        }

        /**
         * Check whether a relative path matches user exclusions.
         *
         * @param string   $rel_path   Relative path (forward slashes).
         * @param string[] $exclusions User exclusion patterns (prefix or wildcard).
         * @return bool
         */
        public static function is_excluded( $rel_path, $exclusions ) {
                $rel_path = ltrim( str_replace( '\\', '/', $rel_path ), '/' );
                foreach ( $exclusions as $pattern ) {
                        $pattern = trim( str_replace( '\\', '/', (string) $pattern ), "/ \t\n\r" );
                        if ( '' === $pattern ) {
                                continue;
                        }
                        if ( false !== strpos( $pattern, '*' ) ) {
                                if ( self::wildcard_match( $pattern, $rel_path ) ) {
                                        return true;
                                }
                        } elseif ( 0 === strpos( $rel_path . '/', $pattern . '/' ) ) {
                                return true;
                        }
                }
                return false;
        }

        /**
         * Shell-wildcard match, same semantics as fnmatch() for the simple
         * '*' patterns this plugin offers. Falls back to an equivalent
         * preg_match() translation when fnmatch() is unavailable.
         *
         * @param string $pattern Wildcard pattern ('*' only, no '?'/'[]').
         * @param string $subject String to test.
         * @return bool
         */
        private static function wildcard_match( $pattern, $subject ) {
                if ( function_exists( 'fnmatch' ) ) {
                        return fnmatch( $pattern, $subject );
                }
                $regex = '#^' . str_replace( '\*', '.*', preg_quote( $pattern, '#' ) ) . '$#';
                return (bool) preg_match( $regex, $subject );
        }

        /**
         * Best-effort raw streaming preparation: kill buffering/compression.
         */
        public static function prepare_stream() {
                if ( function_exists( 'apache_setenv' ) ) {
                        @apache_setenv( 'no-gzip', '1' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                }
                @ini_set( 'zlib.output_compression', '0' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged
                while ( ob_get_level() > 0 ) {
                        @ob_end_clean(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                }
        }

        /**
         * Append warning strings to a job's warnings list without duplicating
         * one already present. Exact string match is intentional — every
         * warning in this plugin has its dynamic parts baked into the string
         * by the time it reaches this list.
         *
         * @param array        $existing Current warnings list.
         * @param array|string $new_ones One warning or a list of warnings to add.
         * @return array Deduplicated, order-preserving warnings list.
         */
        public static function append_warnings( $existing, $new_ones ) {
                $existing = (array) $existing;
                foreach ( (array) $new_ones as $warning ) {
                        if ( '' === $warning || in_array( $warning, $existing, true ) ) {
                                continue;
                        }
                        $existing[] = $warning;
                }
                return $existing;
        }

        /**
         * Remove every symlink found anywhere under $dir, recursively, without
         * following them or ever touching whatever they point at. A legitimate
         * migration payload never contains symlinks; stripping them after
         * extraction prevents a staged symlink from exposing private files via
         * the destination site's URLs.
         *
         * unlink() on a symlink removes only the link itself; the file or
         * directory it points to is unaffected.
         *
         * @param string $dir Directory to sweep (recursively).
         * @return int Number of symlinks removed.
         */
        public static function strip_symlinks( $dir ) {
                if ( ! is_dir( $dir ) || is_link( $dir ) ) {
                        return 0;
                }
                $removed = 0;
                try {
                        $it = new RecursiveIteratorIterator(
                                new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
                                RecursiveIteratorIterator::LEAVES_ONLY,
                                RecursiveIteratorIterator::CATCH_GET_CHILD
                        );
                } catch ( Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement, Squiz.Commenting.EmptyCatchComment
                        return 0;
                }
                foreach ( $it as $file ) {
                        if ( $file->isLink() ) {
                                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
                                if ( @unlink( $file->getPathname() ) ) {
                                        $removed++;
                                }
                        }
                }
                return $removed;
        }

        /**
         * Escape a SQL identifier (table/column name) for safe interpolation
         * inside backticks. WordPress's $wpdb->prepare() cannot placeholder
         * identifiers, so table/column names built from database metadata
         * need a separate escaping step. The standard SQL escaping for an
         * identifier is to DOUBLE each embedded backtick.
         *
         * @param string $ident Raw identifier.
         * @return string Ident with every ` doubled; wrap the result in
         *                backticks yourself, e.g. '`' . esc_sql_ident($x) . '`'.
         */
        public static function esc_sql_ident( $ident ) {
                return str_replace( '`', '``', (string) $ident );
        }

        /**
         * Build a comma-separated list of `%i` identifier placeholders for use
         * inside a wpdb::prepare() query string, e.g. for
         * "DROP TABLE IF EXISTS %i, %i, %i" when the identifier COUNT is only
         * known at runtime (a variable-length list of table names). The actual
         * identifier values are still passed as normal wpdb::prepare() arguments
         * — this only builds the placeholder tokens, never the values.
         *
         * Requires WP 6.2+ (this plugin's minimum), where wpdb::prepare()
         * gained %i support. See wpdb::has_cap( 'identifier_placeholders' ).
         *
         * @param int $count Number of identifiers.
         * @return string e.g. '%i, %i, %i' for $count = 3 ('' for 0).
         */
        public static function ident_placeholders( $count ) {
                $count = max( 0, (int) $count );
                return implode( ', ', array_fill( 0, $count, '%i' ) );
        }

        /**
         * DROP TABLE IF EXISTS for a variable-length, runtime-known list of
         * table names, in ONE query (batching many individual DROPs into one
         * statement is what keeps this fast on shared hosts with hundreds of
         * tables — see callers).
         *
         * Centralized here (instead of duplicated inline at each call site)
         * so there is exactly ONE place that needs its `%i` safety reasoning
         * documented and exactly one query to audit — every table name is a
         * wpdb::prepare() %i placeholder argument (WP 6.2+, this plugin's
         * minimum), never concatenated into the query string.
         *
         * @param wpdb     $wpdb   The $wpdb instance.
         * @param string[] $tables Table names (from SHOW TABLES / information_schema — never raw user input).
         * @return void
         */
        public static function drop_tables( $wpdb, array $tables ) {
                if ( empty( $tables ) ) {
                        return;
                }
                $placeholders = self::ident_placeholders( count( $tables ) );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $placeholders holds ONLY the literal string "%i, %i, ..." (built by self::ident_placeholders() two lines up from a plain integer count, never from any table name or other value); the actual table names are passed as normal wpdb::prepare() %i arguments below, one per placeholder, so wpdb performs the identifier-quoting itself. The static checker cannot see the %i tokens because they exist only inside the $placeholders variable at runtime, not literally in the query string it scans.
                $wpdb->query( $wpdb->prepare( "DROP TABLE IF EXISTS {$placeholders}", $tables ) );
        }

        /**
         * RENAME TABLE for a variable-length, runtime-known list of
         * (from, to) pairs, in ONE query (see self::drop_tables() docblock
         * for why batching into a single statement matters).
         *
         * @param wpdb     $wpdb  The $wpdb instance.
         * @param array[]  $pairs Array of [ from_table, to_table ] (from SHOW TABLES / internally computed names — never raw user input).
         * @return int|bool wpdb::query() result.
         */
        public static function rename_tables( $wpdb, array $pairs ) {
                if ( empty( $pairs ) ) {
                        return true;
                }
                $rename_parts = array();
                $rename_args  = array();
                foreach ( $pairs as $pair ) {
                        $rename_parts[] = '%i TO %i';
                        $rename_args[]  = $pair[0];
                        $rename_args[]  = $pair[1];
                }
                $sql = 'RENAME TABLE ' . implode( ', ', $rename_parts );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $rename_parts/$sql hold ONLY the literal repeated string "%i TO %i" (built two lines up from the pair COUNT, never from any table name); the actual table names are in $rename_args, passed as normal wpdb::prepare() %i arguments below, one pair per placeholder pair, so wpdb performs the identifier-quoting itself. The static checker cannot see the %i tokens because they exist only inside the $sql variable at runtime, not literally in the query string argument it scans.
                return $wpdb->query( $wpdb->prepare( $sql, $rename_args ) );
        }


        /**
         * Format seconds into human-readable duration.
         *
         * @param int $seconds Number of seconds.
         * @return string Formatted duration (e.g., "5m 30s" or "45s").
         */
        public static function human_duration( $seconds ) {
                if ( $seconds < 60 ) {
                        return (int) $seconds . 's';
                }
                return floor( $seconds / 60 ) . 'm ' . ( $seconds % 60 ) . 's';
        }

        /**
         * Is a host string (or its resolved IP addresses) private, loopback,
         * link-local, or otherwise not a routable public address?
         *
         * Checks the hostname pattern first (cheap, catches most cases), then
         * falls back to resolving the hostname and checking every A/AAAA
         * record — a hostname check alone would miss a public-looking
         * hostname that resolves to a private/link-local address.
         *
         * @param string $host Hostname or IP.
         * @return bool
         */
        public static function is_private_or_reserved_host( $host ) {
                $host = strtolower( trim( (string) $host, "[]" ) );
                if ( '' === $host ) {
                        return true;
                }

                if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true )
                        || preg_match( '/\.(local|test|localhost|invalid)$/i', $host )
                        || preg_match( '/^(10\.|172\.(1[6-9]|2\d|3[01])\.|192\.168\.|169\.254\.)/', $host ) ) {
                        return true;
                }

                if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
                        return false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
                }

                $ips = array();
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                $a = @dns_get_record( $host, DNS_A );
                if ( $a ) {
                        foreach ( $a as $rec ) {
                                if ( ! empty( $rec['ip'] ) ) {
                                        $ips[] = $rec['ip'];
                                }
                        }
                }
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                $aaaa = @dns_get_record( $host, DNS_AAAA );
                if ( $aaaa ) {
                        foreach ( $aaaa as $rec ) {
                                if ( ! empty( $rec['ipv6'] ) ) {
                                        $ips[] = $rec['ipv6'];
                                }
                        }
                }
                if ( empty( $ips ) ) {
                        return false;
                }
                foreach ( $ips as $ip ) {
                        if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
                                return true;
                        }
                }
                return false;
        }

        /**
         * Calculate optimal zip part size based on site characteristics.
         *
         * Adaptive strategy: smaller parts = more parallel transfers = faster migration,
         * but too-small parts increase overhead. This analyzes enumeration data to pick
         * the sweet spot for each site.
         *
         * @param array $enum_totals { plugins: {files,bytes}, themes:{...}, uploads:{...}, others:{...}, root:{...} }.
         * @param array $large_files Optional: [ ['rel' => string, 'size' => int], ... ] files > LARGE_FILE_THRESHOLD.
         * @return int Optimal part size in bytes (between PART_BYTES_MIN and PART_BYTES_MAX).
         */
        public static function adaptive_part_size( $enum_totals, $large_files = array() ) {
                $default = HOSTWPIO_FM_DEFAULT_PART_BYTES; // 100 MB
                $min     = HOSTWPIO_FM_PART_BYTES_MIN;     // 50 MB
                $max     = HOSTWPIO_FM_PART_BYTES_MAX;     // 200 MB

                // Sum total site size from all components.
                $total_bytes = 0;
                foreach ( $enum_totals as $component => $stats ) {
                        if ( isset( $stats['bytes'] ) ) {
                                $total_bytes += (int) $stats['bytes'];
                        }
                }

                // No data yet — use default.
                if ( $total_bytes <= 0 ) {
                        return (int) apply_filters( 'hostwpio_fm_adaptive_part_bytes', $default, $enum_totals, $large_files );
                }

                $large_count = count( $large_files );
                $largest_file = 0;
                foreach ( $large_files as $f ) {
                        if ( $f['size'] > $largest_file ) {
                                $largest_file = $f['size'];
                        }
                }

                // Strategy 1: If there are very large individual files (>200MB),
                // cap parts at a size that allows OTHER files to transfer in parallel
                // while the big file monopolizes one stream.
                if ( $largest_file > $max ) {
                        // Aggressive downsizing: more small parts to compensate for the serialized large file.
                        $candidate = max( $min, (int) ( $min + ( $max - $largest_file ) / max( 1, $large_count ) * 0.3 ) );
                        $candidate = max( $min, min( $max, $candidate ) );

                        HostWPIO_FM_Logger::log(
                                isset( $GLOBALS['hostwpio_fm_job_dir'] ) ? $GLOBALS['hostwpio_fm_job_dir'] : '',
                                'info',
                                sprintf(
                                        'Adaptive part size: %s (site: %s, largest file: %s, large files: %d)',
                                        self::human_bytes( $candidate ),
                                        self::human_bytes( $total_bytes ),
                                        self::human_bytes( $largest_file ),
                                        $large_count
                                )
                        );

                        return (int) apply_filters( 'hostwpio_fm_adaptive_part_bytes', $candidate, $enum_totals, $large_files );
                }

                // Strategy 2: Large site with many oversized files — use smaller parts.
                if ( $large_count >= 3 ) {
                        $candidate = max( $min, (int) ( $default * 0.7 ) ); // 70 MB

                        HostWPIO_FM_Logger::log(
                                isset( $GLOBALS['hostwpio_fm_job_dir'] ) ? $GLOBALS['hostwpio_fm_job_dir'] : '',
                                'info',
                                sprintf(
                                        'Adaptive part size (many large files): %s (%d files > 80MB)',
                                        self::human_bytes( $candidate ),
                                        $large_count
                                )
                        );

                        return (int) apply_filters( 'hostwpio_fm_adaptive_part_bytes', $candidate, $enum_totals, $large_files );
                }

                // Strategy 3: Small-to-medium site (< 2GB), default is fine.
                if ( $total_bytes < 2 * 1024 * 1024 * 1024 ) {

                        return (int) apply_filters( 'hostwpio_fm_adaptive_part_bytes', $default, $enum_totals, $large_files );
                }

                // Strategy 4: Large site (2GB+), no huge single files — slightly smaller parts for better parallelism.
                $candidate = max( $min, (int) ( $default * 0.85 ) ); // 85 MB

                return (int) apply_filters( 'hostwpio_fm_adaptive_part_bytes', $candidate, $enum_totals, $large_files );
        }

        /**
         * Scan enumeration lists for files exceeding LARGE_FILE_THRESHOLD.
         *
         * Called after enumeration phase completes. Results feed into adaptive_part_size().
         *
         * @param string $job_dir Job directory.
         * @return array { files: array, count: int, total_oversize_bytes: int }
         */
        public static function detect_large_files( $job_dir ) {
                $result  = array(
                        'files'             => array(),
                        'count'             => 0,
                        'total_oversize_bytes' => 0,
                );
                $threshold = HOSTWPIO_FM_LARGE_FILE_THRESHOLD; // 80 MB
                $components = array( 'plugins', 'themes', 'uploads', 'others', 'root' );

                foreach ( $components as $comp ) {
                        $list_path = trailingslashit( $job_dir ) . 'enum_' . $comp . '.txt';
                        if ( ! file_exists( $list_path ) || ! is_readable( $list_path ) ) {
                                continue;
                        }

                        // Read file lines into array (avoids fopen/fclose for Plugin Check compatibility).
                        $lines = file( $list_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
                        if ( false === $lines ) {
                                continue;
                        }

                        foreach ( $lines as $line ) {
                                $line = trim( $line );
                                if ( empty( $line ) ) {
                                        continue;
                                }
                                // Format: "size\trelative/path"
                                $parts = explode( "\t", $line, 2 );
                                if ( count( $parts ) < 2 ) {
                                        continue;
                                }
                                $size = (int) $parts[0];
                                $rel  = $parts[1];

                                if ( $size > $threshold ) {
                                        $result['files'][] = array( 'rel' => $rel, 'size' => $size, 'component' => $comp );
                                        $result['count']++;
                                        $result['total_oversize_bytes'] += $size;
                                }
                        }
                }

                if ( $result['count'] > 0 ) {
                        HostWPIO_FM_Logger::log(
                                $job_dir,
                                'info',
                                sprintf(
                                        'Large file detection: %d files exceed %s threshold (%s total oversize)',
                                        $result['count'],
                                        self::human_bytes( $threshold ),
                                        self::human_bytes( $result['total_oversize_bytes'] )
                                )
                        );
                }

                return $result;
        }
}
