<?php
/**
 * WP-CLI commands: wp hostwpio-fm backup|migrate|status|tick|confirm|rollback|abort.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
        exit;
}

/**
 * FastMigrate CLI.
 */
class HostWPIO_FM_CLI {

        /**
         * Create a backup + migration key on this (source) site and run it to completion.
         *
         * Migrates the entire WordPress installation by default — database,
         * plugins, themes, uploads, and every other file/folder at the site
         * root — except wp-config.php, WordPress core files, .git, and
         * vendor/node_modules, which are never migrated.
         *
         * ## OPTIONS
         *
         * [--exclude=<paths>]
         * : Comma-separated paths to exclude, relative to the WordPress
         *   installation folder. Matches both wp-content paths (e.g.
         *   uploads/videos) and site-root paths (e.g. a custom folder you
         *   keep next to wp-content).
         *
         * ## EXAMPLES
         *     wp hostwpio-fm backup
         *     wp hostwpio-fm backup --exclude=uploads/videos,uploads/backups
         *
         * @param array $args       Args.
         * @param array $assoc_args Assoc args.
         */
        public function backup( $args, $assoc_args ) {
                $exclusions = array();
                if ( ! empty( $assoc_args['exclude'] ) ) {
                        $exclusions = array_map( 'trim', explode( ',', $assoc_args['exclude'] ) );
                }
                $result = HostWPIO_FM_Backup_Job::create(
                        array(
                                'exclusions' => $exclusions,
                        )
                );
                if ( is_wp_error( $result ) ) {
                        WP_CLI::error( $result->get_error_message() );
                }
                /* translators: %s: job ID */
                WP_CLI::log( __( 'Job: %s', 'fast-migrate-server-to-server' ), $result['job_id'] );
                // The key does not exist yet at this point — HostWPIO_FM_Backup_Job::create()
                // only returns job_id. The key is generated once the backup reaches the
                // 'ready' phase (all parts zipped + hashed), so it must be read back from
                // the finished job's state AFTER driving the ticks to completion below.
                $this->drive( 'ready' );

                $job = HostWPIO_FM_State::get_active_job();
                $key = null;
                if ( $job && 'source' === $job['role'] ) {
                        $state = HostWPIO_FM_State::read( $job['dir'] );
                        if ( $state && ! empty( $state['key'] ) ) {
                                $key = $state['key'];
                        }
                }

                if ( $key ) {
                        /* translators: %s: migration key */
                        WP_CLI::log( __( 'Key: %s', 'fast-migrate-server-to-server' ), $key );
                        WP_CLI::success( __( 'Backup ready. Paste the key on the destination site (or run: wp hostwpio-fm migrate <key> there).', 'fast-migrate-server-to-server' ) );
                } else {
                        WP_CLI::error( __( 'Backup did not reach the ready phase — no key was generated. Check the Activity Log for errors.', 'fast-migrate-server-to-server' ) );
                }
        }

        /**
         * Migrate a source site onto this (destination) site.
         *
         * ## OPTIONS
         *
         * <key>
         * : The migration key from the source site.
         *
         * [--insecure]
         * : Allow invalid SSL certificates on the source.
         *
         * [--skip-reachability-check]
         * : Skip the pre-flight reachability probe (which can produce a false
         *   positive on a single test request) and go straight to the real
         *   handshake. Does not skip any other safety check.
         *
         * [--force-php-gate]
         * : If migrated plugins/themes require a newer PHP version than this
         *   server runs, continue anyway with the incompatible plugins disabled
         *   (and the active theme switched to a compatible one if needed) instead
         *   of pausing for a decision.
         *
         * [--yes]
         * : Skip the destructive-operation confirmation.
         *
         * @param array $args       Args.
         * @param array $assoc_args Assoc args.
         */
        public function migrate( $args, $assoc_args ) {
                WP_CLI::confirm( __( 'This REPLACES everything on this site with the source site. Continue?', 'fast-migrate-server-to-server' ), $assoc_args );

                $result = HostWPIO_FM_Migrate_Job::create( $args[0], ! empty( $assoc_args['insecure'] ), ! empty( $assoc_args['skip-reachability-check'] ) );
                if ( is_wp_error( $result ) ) {
                        WP_CLI::error( $result->get_error_message() );
                }

                // Opt out of the PHP-gate pause up front (the swap will disable
                // incompatible plugins instead of waiting for a decision).
                if ( ! empty( $assoc_args['force-php-gate'] ) ) {
                        $job = HostWPIO_FM_State::get_active_job();
                        $state = $job ? HostWPIO_FM_State::read( $job['dir'] ) : null;
                        if ( $state ) {
                                $state['php_gate_force'] = true;
                                HostWPIO_FM_State::write( $job['dir'], $state );
                                WP_CLI::warning( __( '--force-php-gate: incompatible plugins will be disabled on the destination.', 'fast-migrate-server-to-server' ) );
                        }
                }

                $this->drive( 'awaiting_confirm' );

                // drive() also stops on a PHP-gate pause — surface it instead of
                // claiming the migration completed.
                $job = HostWPIO_FM_State::get_active_job();
                $state = $job ? HostWPIO_FM_State::read( $job['dir'] ) : null;
                if ( $state && 'php_gate_blocked' === $state['phase'] ) {
                        WP_CLI::warning( isset( $state['progress']['label'] ) ? $state['progress']['label'] : '' );
                        WP_CLI::error( __( 'Migration paused on the PHP gate. Raise this server’s PHP version (at least to the source’s) and re-run, or re-run with --force-php-gate to continue with the incompatible plugins disabled.', 'fast-migrate-server-to-server' ) );
                }

                WP_CLI::success( __( 'Migration complete. Verify the site, then run: wp hostwpio-fm confirm  (keeps rollback data until you do).', 'fast-migrate-server-to-server' ) );
        }

        /**
         * Show current job status.
         */
        public function status() {
                $job = HostWPIO_FM_State::get_active_job();
                if ( ! $job ) {
                        WP_CLI::log( __( 'No active job.', 'fast-migrate-server-to-server' ) );
                        return;
                }
                $state = HostWPIO_FM_State::read( $job['dir'] );
                /* translators: %s: job role (source/destination) */
                WP_CLI::log( __( 'Role: %s', 'fast-migrate-server-to-server' ), $job['role'] );
                /* translators: %s: job ID */
                WP_CLI::log( __( 'Job: %s', 'fast-migrate-server-to-server' ), $state['job_id'] );
                /* translators: %s: current phase name */
                WP_CLI::log( __( 'Phase: %s', 'fast-migrate-server-to-server' ), $state['phase'] );
                /* translators: %s: progress label text */
                WP_CLI::log( __( 'Info: %s', 'fast-migrate-server-to-server' ), $state['progress']['label'] );
                if ( $state['errors'] ) {
                        WP_CLI::warning( implode( "\n", $state['errors'] ) );
                }
        }

        /**
         * Run ticks until the job reaches a terminal/waiting phase.
         */
        public function tick() {
                $this->drive( null );
        }

        /**
         * Confirm the migration result and purge rollback data.
         */
        public function confirm() {
                $result = HostWPIO_FM_Migrate_Job::admin_action( 'confirm' );
                if ( is_wp_error( $result ) ) {
                        WP_CLI::error( $result->get_error_message() );
                }
                $this->drive( 'done' );
                WP_CLI::success( __( 'Rollback data removed. Migration finalized.', 'fast-migrate-server-to-server' ) );
        }

        /**
         * Roll back to the pre-migration site.
         */
        public function rollback() {
                $result = HostWPIO_FM_Migrate_Job::admin_action( 'rollback' );
                if ( is_wp_error( $result ) ) {
                        WP_CLI::error( $result->get_error_message() );
                }
                $this->drive( 'rollback_done' );
                WP_CLI::success( __( 'Rolled back.', 'fast-migrate-server-to-server' ) );
        }

        /**
         * Abort the current destination job (pre-swap only).
         */
        public function abort() {
                $result = HostWPIO_FM_Migrate_Job::admin_action( 'abort' );
                if ( is_wp_error( $result ) ) {
                        WP_CLI::error( $result->get_error_message() );
                }
                $this->drive( 'failed' );
                WP_CLI::success( __( 'Aborted. Site untouched.', 'fast-migrate-server-to-server' ) );
        }

        /**
         * Drive the tick loop synchronously.
         *
         * @param string|null $until Stop when this phase is reached (besides terminals).
         */
        private function drive( $until ) {
                // Single source of truth (see HostWPIO_FM_Job_Runner::parked_phases()
                // for why 'needs_attention' must be included here too — a migration
                // that finishes but fails its post-swap health check parks there,
                // and a stale terminal list would spin this loop forever waiting
                // for a phase transition that will never come without admin action).
                $terminals = HostWPIO_FM_Job_Runner::parked_phases();
                $spinner   = 0;
                while ( true ) {
                        $state = HostWPIO_FM_Job_Runner::run_tick();
                        if ( ! $state ) {
                                break;
                        }
                        if ( 0 === ( $spinner++ % 5 ) ) {
                                /* translators: %1$s: phase name, %2$s: progress label */
                                WP_CLI::log( sprintf( __( '[%1$s] %2$s', 'fast-migrate-server-to-server' ), $state['phase'], $state['progress']['label'] ) );
                        }
                        if ( in_array( $state['phase'], $terminals, true ) || ( $until && $state['phase'] === $until ) ) {
                                if ( 'failed' === $state['phase'] && $state['errors'] ) {
                                        WP_CLI::error( implode( ' | ', array_slice( $state['errors'], -3 ) ), false );
                                }
                                break;
                        }
                        if ( 'waiting_source' === $state['phase'] ) {
                                /* translators: %s: progress label text */
                                WP_CLI::log( sprintf( __( 'Waiting for source backup… %s', 'fast-migrate-server-to-server' ), $state['progress']['label'] ) );
                                sleep( 5 );
                        }
                }
        }
}

WP_CLI::add_command( 'hostwpio-fm', 'HostWPIO_FM_CLI' );
