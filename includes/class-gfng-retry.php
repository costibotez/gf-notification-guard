<?php
/**
 * Retry engine: automatic backoff retries and one-click manual resend.
 *
 * @package GF_Notification_Guard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Schedules and executes notification resends via WP-Cron.
 *
 * A failed ledger row is retried up to MAX_ATTEMPTS times with an increasing
 * backoff. Each attempt re-runs GFCommon::send_notification for the original
 * notification and updates the ledger row in place.
 */
class GFNG_Retry {

	const MAX_ATTEMPTS = 3;

	/**
	 * Backoff in seconds, indexed by the attempt number about to run
	 * (attempt 1 => 5 min, attempt 2 => 30 min, attempt 3 => 120 min).
	 *
	 * @var int[]
	 */
	private static $backoff = array(
		1 => 300,
		2 => 1800,
		3 => 7200,
	);

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'gfng_notification_failed', array( __CLASS__, 'schedule_retry' ), 10, 2 );
		add_action( 'gfng_retry', array( __CLASS__, 'run_retry' ), 10, 1 );
	}

	/**
	 * Schedule the first retry for a freshly failed row.
	 *
	 * @param int   $row_id Ledger row ID.
	 * @param array $base   Notification snapshot.
	 * @return void
	 */
	public static function schedule_retry( $row_id, $base ) {
		if ( ! self::retries_enabled() ) {
			return;
		}

		$row = GFNG_Ledger::get( $row_id );
		if ( ! $row ) {
			return;
		}

		$next_attempt = (int) $row['attempts'] + 1;
		if ( $next_attempt > self::MAX_ATTEMPTS ) {
			return;
		}

		$delay = self::$backoff[ $next_attempt ] ?? end( self::$backoff );

		GFNG_Ledger::update(
			$row_id,
			array(
				'status' => GFNG_Ledger::STATUS_RETRYING,
				'reason' => sprintf(
					/* translators: 1: attempt number, 2: max attempts, 3: human-readable delay. */
					__( 'Retry %1$d of %2$d scheduled in %3$s.', 'gf-notification-guard' ),
					$next_attempt,
					self::MAX_ATTEMPTS,
					human_time_diff( time(), time() + $delay )
				),
			)
		);

		if ( ! wp_next_scheduled( 'gfng_retry', array( $row_id ) ) ) {
			wp_schedule_single_event( time() + $delay, 'gfng_retry', array( $row_id ) );
		}
	}

	/**
	 * Execute one retry attempt for a ledger row.
	 *
	 * @param int $row_id Ledger row ID.
	 * @return void
	 */
	public static function run_retry( $row_id ) {
		$row = GFNG_Ledger::get( $row_id );
		if ( ! $row || GFNG_Ledger::STATUS_RETRYING !== $row['status'] || (int) $row['attempts'] >= self::MAX_ATTEMPTS ) {
			return;
		}

		$attempt = (int) $row['attempts'] + 1;
		$result  = self::resend_row( $row );

		if ( is_wp_error( $result ) ) {
			GFNG_Ledger::update(
				$row_id,
				array(
					'status'   => GFNG_Ledger::STATUS_FAILED,
					'attempts' => $attempt,
					'reason'   => $result->get_error_message(),
				)
			);

			// Chain the next attempt if we have budget left.
			if ( $attempt < self::MAX_ATTEMPTS && self::retries_enabled() ) {
				self::schedule_retry( $row_id, self::row_to_base( $row ) );
			}
			return;
		}

		GFNG_Ledger::update(
			$row_id,
			array(
				'status'   => GFNG_Ledger::STATUS_SENT,
				'attempts' => $attempt,
				'reason'   => sprintf(
					/* translators: %d: attempt number on which the send succeeded. */
					__( 'Resent successfully on attempt %d.', 'gf-notification-guard' ),
					$attempt
				),
			)
		);
	}

	/**
	 * Manual resend triggered from the ledger row action.
	 *
	 * @param int $row_id Ledger row ID.
	 * @return true|WP_Error
	 */
	public static function manual_resend( $row_id ) {
		$row = GFNG_Ledger::get( $row_id );
		if ( ! $row ) {
			return new WP_Error( 'gfng_no_row', __( 'That ledger entry no longer exists.', 'gf-notification-guard' ) );
		}

		$result = self::resend_row( $row );

		if ( is_wp_error( $result ) ) {
			GFNG_Ledger::update(
				$row_id,
				array(
					'status' => GFNG_Ledger::STATUS_FAILED,
					'reason' => $result->get_error_message(),
				)
			);
			return $result;
		}

		GFNG_Ledger::update(
			$row_id,
			array(
				'status'   => GFNG_Ledger::STATUS_SENT,
				'attempts' => (int) $row['attempts'] + 1,
				'reason'   => __( 'Resent manually from the ledger.', 'gf-notification-guard' ),
			)
		);

		return true;
	}

	/**
	 * Re-send the notification behind a ledger row.
	 *
	 * @param array $row Ledger row.
	 * @return true|WP_Error
	 */
	private static function resend_row( array $row ) {
		if ( ! class_exists( 'GFAPI' ) || ! class_exists( 'GFCommon' ) ) {
			return new WP_Error( 'gfng_no_gf', __( 'Gravity Forms is not available.', 'gf-notification-guard' ) );
		}

		$entry = GFAPI::get_entry( (int) $row['entry_id'] );
		if ( is_wp_error( $entry ) ) {
			return new WP_Error( 'gfng_no_entry', __( 'The original entry could not be found.', 'gf-notification-guard' ) );
		}

		$form = GFAPI::get_form( (int) $row['form_id'] );
		if ( ! $form ) {
			return new WP_Error( 'gfng_no_form', __( 'The original form could not be found.', 'gf-notification-guard' ) );
		}

		$notification = self::find_notification( $form, (string) $row['notification_id'] );
		if ( ! $notification ) {
			return new WP_Error( 'gfng_no_notification', __( 'The original notification no longer exists on this form.', 'gf-notification-guard' ) );
		}

		// Capture the real delivery result without recursively recording new rows.
		return GFNG_Capture::resend_notification( $notification, $form, $entry );
	}

	/**
	 * Locate a notification on a form by ID.
	 *
	 * @param array  $form Form.
	 * @param string $id   Notification ID.
	 * @return array|null
	 */
	private static function find_notification( $form, $id ) {
		if ( empty( $form['notifications'] ) ) {
			return null;
		}

		foreach ( $form['notifications'] as $notification ) {
			if ( (string) rgar( $notification, 'id' ) === $id ) {
				return $notification;
			}
		}

		return null;
	}

	/**
	 * Reduce a ledger row to the snapshot shape schedule_retry expects.
	 *
	 * @param array $row Ledger row.
	 * @return array
	 */
	private static function row_to_base( array $row ) {
		return array(
			'entry_id'          => (int) $row['entry_id'],
			'form_id'           => (int) $row['form_id'],
			'notification_id'   => (string) $row['notification_id'],
			'notification_name' => (string) $row['notification_name'],
			'recipient'         => (string) $row['recipient'],
		);
	}

	/**
	 * Whether automatic retries are enabled in settings.
	 *
	 * @return bool
	 */
	private static function retries_enabled() {
		$addon = gfng();
		if ( ! $addon ) {
			return true;
		}

		return '0' !== (string) $addon->get_plugin_setting( 'enable_retries' );
	}
}
