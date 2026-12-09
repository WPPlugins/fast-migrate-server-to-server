<?php
/**
 * Email notifications for migration events.
 *
 * Sends email to admin when migration completes or fails.
 *
 * @package FastMigrationServerToServer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HostWPIO_FM_Notifications {

	/**
	 * Send an email notification.
	 *
	 * @param string $subject Email subject.
	 * @param string $message Email message (plain text).
	 * @return bool Whether the email was sent.
	 */
	public static function send( $subject, $message ) {
		$admin_email = get_option( 'admin_email' );
		if ( empty( $admin_email ) || ! is_email( $admin_email ) ) {
			return false;
		}

		$site_name = get_bloginfo( 'name' );
		$headers   = array( 'Content-Type: text/plain; charset=UTF-8' );

		$body  = sprintf( /* translators: %s: site name */ __( 'Site: %s', 'fast-migrate-server-to-server' ), $site_name ) . "\n";
		$body .= sprintf( /* translators: %s: site URL */ __( 'URL: %s', 'fast-migrate-server-to-server' ), home_url() ) . "\n";
		$body .= sprintf( /* translators: %s: date/time */ __( 'Time: %s', 'fast-migrate-server-to-server' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) . "\n";
		$body .= "\n---\n\n";
		$body .= $message;

		return wp_mail( $admin_email, '[FastMigrate] ' . $subject, $body, $headers );
	}

	/**
	 * Notify admin that migration completed successfully.
	 *
	 * @param array $state Job state.
	 * @param array $job   Active job record.
	 */
	public static function notify_completed( $state, $job ) {
		$role      = isset( $job['role'] ) ? $job['role'] : 'unknown';
		$site_name = get_bloginfo( 'name' );

		if ( 'destination' === $role ) {
			$trophy  = isset( $state['trophy'] ) ? $state['trophy'] : array();
			$source  = isset( $state['manifest']['source']['home'] ) ? $state['manifest']['source']['home'] : __( 'Unknown', 'fast-migrate-server-to-server' );

			$message = __( 'Migration completed successfully!', 'fast-migrate-server-to-server' ) . "\n\n";
			$message .= sprintf( /* translators: %s: source site URL */ __( 'Source: %s', 'fast-migrate-server-to-server' ), $source ) . "\n";

			if ( ! empty( $trophy ) ) {
				$message .= sprintf( /* translators: %s: size migrated */ __( 'Size: %s', 'fast-migrate-server-to-server' ), isset( $trophy['size'] ) ? $trophy['size'] : '—' ) . "\n";
				$message .= sprintf( /* translators: %s: duration */ __( 'Duration: %s', 'fast-migrate-server-to-server' ), isset( $trophy['time'] ) ? $trophy['time'] : '—' ) . "\n";
				$message .= sprintf( /* translators: %s: average rate */ __( 'Average speed: %s', 'fast-migrate-server-to-server' ), isset( $trophy['rate'] ) ? $trophy['rate'] : '—' ) . "\n";
			}

			$message .= "\n" . __( 'Next steps:', 'fast-migrate-server-to-server' ) . "\n";
			$message .= '1. ' . __( 'Log in with your SOURCE site credentials.', 'fast-migrate-server-to-server' ) . "\n";
			$message .= '2. ' . __( 'Verify everything looks correct.', 'fast-migrate-server-to-server' ) . "\n";
			$message .= '3. ' . __( 'Click "Site looks good" to remove rollback data.', 'fast-migrate-server-to-server' ) . "\n";

			$subject = sprintf( /* translators: %s: site name */ __( 'Migration complete — %s', 'fast-migrate-server-to-server' ), $site_name );
		} else {
			// Source side completion.
			$message = __( 'Your source site has been migrated successfully!', 'fast-migrate-server-to-server' ) . "\n\n";
			$message .= __( 'The destination site has confirmed receipt of all data.', 'fast-migrate-server-to-server' ) . "\n";
			$message .= __( 'Your source site backup files have been cleaned up.', 'fast-migrate-server-to-server' ) . "\n";

			$subject = sprintf( /* translators: %s: site name */ __( 'Migration finished — %s', 'fast-migrate-server-to-server' ), $site_name );
		}

		self::send( $subject, $message );
	}

	/**
	 * Notify admin that migration failed.
	 *
	 * @param array $state Job state.
	 * @param array $job   Active job record.
	 */
	public static function notify_failed( $state, $job ) {
		$role      = isset( $job['role'] ) ? $job['role'] : 'unknown';
		$site_name = get_bloginfo( 'name' );
		$phase     = isset( $state['phase'] ) ? $state['phase'] : 'unknown';

		// Get the last error.
		$last_error = '';
		if ( ! empty( $state['errors'] ) ) {
			$errors      = (array) $state['errors'];
			$last_error  = end( $errors );
		}

		$message = __( 'A migration has failed.', 'fast-migrate-server-to-server' ) . "\n\n";
		$message .= sprintf( /* translators: %s: current phase */ __( 'Failed at phase: %s', 'fast-migrate-server-to-server' ), $phase ) . "\n";

		if ( 'destination' === $role ) {
			$source = isset( $state['manifest']['source']['home'] ) ? $state['manifest']['source']['home'] : '';
			if ( $source ) {
				$message .= sprintf( /* translators: %s: source URL */ __( 'Source: %s', 'fast-migrate-server-to-server' ), $source ) . "\n";
			}
		}

		if ( $last_error ) {
			$message .= "\n" . __( 'Error:', 'fast-migrate-server-to-server' ) . "\n" . $last_error . "\n";
		}

		$message .= "\n" . __( 'What you can do:', 'fast-migrate-server-to-server' ) . "\n";

		if ( ! empty( $state['rollback_available'] ) ) {
			$message .= '1. ' . __( 'Click "Rollback" in the FastMigrate admin to restore your previous site.', 'fast-migrate-server-to-server' ) . "\n";
			$message .= '2. ' . __( 'Check the error details in the admin panel.', 'fast-migrate-server-to-server' ) . "\n";
			$message .= '3. ' . __( 'Try again after addressing the issue.', 'fast-migrate-server-to-server' ) . "\n";
		} else {
			$message .= '1. ' . __( 'Check the FastMigrate admin panel for error details.', 'fast-migrate-server-to-server' ) . "\n";
			$message .= '2. ' . __( 'Start a new migration attempt.', 'fast-migrate-server-to-server' ) . "\n";
		}

		$subject = sprintf( /* translators: %s: site name */ __( 'Migration failed — %s', 'fast-migrate-server-to-server' ), $site_name );

		self::send( $subject, $message );
	}
}
