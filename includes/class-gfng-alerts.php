<?php
/**
 * Independent alerts: notify an out-of-band channel when a lead's
 * notification fails or is skipped.
 *
 * @package GF_Notification_Guard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Dispatches alerts on an independent channel (secondary email + webhook).
 *
 * Alerts are throttled to at most one per form per 15 minutes. The first
 * failure in a window sends immediately and opens the window; further failures
 * in that window are queued and flushed as a single batched alert when the
 * window closes.
 */
class GFNG_Alerts {

	const THROTTLE_SECONDS = 900; // 15 minutes.

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'gfng_notification_failed', array( __CLASS__, 'on_failure' ), 20, 2 );
		add_action( 'gfng_notification_unconfirmed', array( __CLASS__, 'on_failure' ), 20, 2 );
		add_action( 'gfng_alert_flush', array( __CLASS__, 'flush_queue' ), 10, 1 );
	}

	/**
	 * Handle a failure event: send now or enqueue for the batch.
	 *
	 * @param int   $row_id Ledger row ID.
	 * @param array $base   Notification snapshot.
	 * @return void
	 */
	public static function on_failure( $row_id, $base ) {
		if ( ! self::alerts_enabled() ) {
			return;
		}

		$form_id      = (int) ( $base['form_id'] ?? 0 );
		$throttle_key = 'gfng_alert_throttle_' . $form_id;

		$item = array(
			'entry_id'          => (int) ( $base['entry_id'] ?? 0 ),
			'notification_name' => (string) ( $base['notification_name'] ?? '' ),
		);

		if ( get_transient( $throttle_key ) ) {
			self::enqueue( $form_id, $item );
			return;
		}

		// Open the throttle window and alert immediately for this first hit.
		set_transient( $throttle_key, 1, self::THROTTLE_SECONDS );
		self::dispatch( $form_id, array( $item ) );

		// Schedule a flush to send anything queued during the window.
		if ( ! wp_next_scheduled( 'gfng_alert_flush', array( $form_id ) ) ) {
			wp_schedule_single_event( time() + self::THROTTLE_SECONDS, 'gfng_alert_flush', array( $form_id ) );
		}
	}

	/**
	 * Flush the queued alerts for a form as one batched message.
	 *
	 * @param int $form_id Form ID.
	 * @return void
	 */
	public static function flush_queue( $form_id ) {
		$form_id = (int) $form_id;
		$queue   = get_transient( self::queue_key( $form_id ) );

		delete_transient( self::queue_key( $form_id ) );

		if ( empty( $queue ) || ! is_array( $queue ) ) {
			return;
		}

		self::dispatch( $form_id, $queue );
	}

	/**
	 * Append a failure to the pending batch for a form.
	 *
	 * @param int   $form_id Form ID.
	 * @param array $item    Failure summary.
	 * @return void
	 */
	private static function enqueue( $form_id, array $item ) {
		$key   = self::queue_key( $form_id );
		$queue = get_transient( $key );
		if ( ! is_array( $queue ) ) {
			$queue = array();
		}

		$queue[] = $item;
		set_transient( $key, $queue, self::THROTTLE_SECONDS + MINUTE_IN_SECONDS );
	}

	/**
	 * Send an alert across every enabled channel.
	 *
	 * @param int   $form_id Form ID.
	 * @param array $items   List of failure summaries.
	 * @return void
	 */
	private static function dispatch( $form_id, array $items ) {
		$form_title = self::form_title( $form_id );
		$count      = count( $items );

		$addon = gfng();

		$email = self::resolve_alert_email( $addon, $form_id );
		if ( $email && is_email( $email ) ) {
			self::send_email_alert( $email, $form_title, $count, $items );
		}

		$webhook = $addon ? trim( (string) $addon->get_plugin_setting( 'alert_webhook' ) ) : '';
		if ( $webhook ) {
			self::send_webhook_alert( $webhook, $form_id, $form_title, $count, $items );
		}
	}

	/**
	 * Compose and send the secondary-address email alert.
	 *
	 * @param string $to         Recipient.
	 * @param string $form_title Form title.
	 * @param int    $count      Number of failures.
	 * @param array  $items      Failure summaries.
	 * @return void
	 */
	private static function send_email_alert( $to, $form_title, $count, array $items ) {
		$subject = sprintf(
			/* translators: 1: number of failures, 2: form title. */
			_n( '[Notification Guard] %1$d lead notification failed on %2$s', '[Notification Guard] %1$d lead notifications failed on %2$s', $count, 'gf-notification-guard' ),
			$count,
			$form_title
		);

		$lines   = array();
		$lines[] = sprintf(
			/* translators: %s: form title. */
			__( 'One or more notifications failed or could not be verified for the form "%s".', 'gf-notification-guard' ),
			$form_title
		);
		$lines[] = '';

		foreach ( $items as $item ) {
			$lines[] = sprintf(
				/* translators: 1: entry ID, 2: notification name. */
				__( '• Entry #%1$d — notification "%2$s"', 'gf-notification-guard' ),
				(int) $item['entry_id'],
				$item['notification_name']
			);
		}

		$lines[] = '';
		$lines[] = __( 'Open the Notification Guard ledger in your WordPress admin to review and resend.', 'gf-notification-guard' );

		wp_mail( $to, $subject, implode( "\n", $lines ) );
	}

	/**
	 * POST a Slack-compatible JSON payload to the configured webhook.
	 *
	 * Privacy-safe by default: only entry IDs and the form title are sent.
	 * Enabling the "include detail" setting adds notification names.
	 *
	 * @param string $webhook    Webhook URL.
	 * @param int    $form_id    Form ID.
	 * @param string $form_title Form title.
	 * @param int    $count      Number of failures.
	 * @param array  $items      Failure summaries.
	 * @return void
	 */
	private static function send_webhook_alert( $webhook, $form_id, $form_title, $count, array $items ) {
		$addon          = gfng();
		$include_detail = $addon && '1' === (string) $addon->get_plugin_setting( 'alert_webhook_detail' );

		$entry_ids = array_map(
			static function ( $item ) {
				return (int) $item['entry_id'];
			},
			$items
		);

		$text = sprintf(
			/* translators: 1: number of failures, 2: form title. */
			_n( ':rotating_light: %1$d lead notification failed on *%2$s*', ':rotating_light: %1$d lead notifications failed on *%2$s*', $count, 'gf-notification-guard' ),
			$count,
			$form_title
		);

		$text .= "\n" . sprintf(
			/* translators: %s: comma-separated entry IDs. */
			__( 'Affected entries: %s', 'gf-notification-guard' ),
			implode( ', ', array_map( static fn( $id ) => '#' . $id, $entry_ids ) )
		);

		$payload = array(
			'text'  => $text,
			'event' => 'gfng_notification_failed',
			'form'  => array(
				'id'    => $form_id,
				'title' => $form_title,
			),
			'count' => $count,
		);

		if ( $include_detail ) {
			$payload['failures'] = array_map(
				static function ( $item ) {
					return array(
						'entry_id'          => (int) $item['entry_id'],
						'notification_name' => (string) $item['notification_name'],
					);
				},
				$items
			);
		} else {
			$payload['entry_ids'] = $entry_ids;
		}

		/**
		 * Filter the webhook payload before it is sent.
		 *
		 * @param array  $payload The JSON payload.
		 * @param int    $form_id Form ID.
		 * @param array  $items   Failure summaries.
		 */
		$payload = apply_filters( 'gfng_webhook_payload', $payload, $form_id, $items );

		wp_remote_post(
			$webhook,
			array(
				'timeout'  => 8,
				'blocking' => false,
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => wp_json_encode( $payload ),
			)
		);
	}

	/**
	 * Resolve the alert email, honouring a per-form override.
	 *
	 * @param GFNG_Addon|null $addon   The add-on instance.
	 * @param int             $form_id Form ID.
	 * @return string
	 */
	private static function resolve_alert_email( $addon, $form_id ) {
		if ( ! $addon ) {
			return '';
		}

		if ( class_exists( 'GFAPI' ) ) {
			$form = GFAPI::get_form( (int) $form_id );
			if ( $form ) {
				$settings = $addon->get_form_settings( $form );
				$override = trim( (string) ( $settings['gfng_form_alert_email'] ?? '' ) );
				if ( '' !== $override ) {
					return $override;
				}
			}
		}

		return trim( (string) $addon->get_plugin_setting( 'alert_email' ) );
	}

	/**
	 * Resolve a form's title, tolerating a missing form.
	 *
	 * @param int $form_id Form ID.
	 * @return string
	 */
	private static function form_title( $form_id ) {
		if ( class_exists( 'GFAPI' ) ) {
			$form = GFAPI::get_form( (int) $form_id );
			if ( $form && ! empty( $form['title'] ) ) {
				return (string) $form['title'];
			}
		}

		/* translators: %d: form ID. */
		return sprintf( __( 'Form #%d', 'gf-notification-guard' ), (int) $form_id );
	}

	/**
	 * Whether alerts are enabled and at least one channel is configured.
	 *
	 * @return bool
	 */
	private static function alerts_enabled() {
		$addon = gfng();
		if ( ! $addon ) {
			return false;
		}

		if ( '0' === (string) $addon->get_plugin_setting( 'enable_alerts' ) ) {
			return false;
		}

		$email   = trim( (string) $addon->get_plugin_setting( 'alert_email' ) );
		$webhook = trim( (string) $addon->get_plugin_setting( 'alert_webhook' ) );

		return ( '' !== $email || '' !== $webhook );
	}

	/**
	 * Transient key for a form's pending alert batch.
	 *
	 * @param int $form_id Form ID.
	 * @return string
	 */
	private static function queue_key( $form_id ) {
		return 'gfng_alert_queue_' . (int) $form_id;
	}
}
