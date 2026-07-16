<?php
/**
 * Capture engine: snapshot expected notifications, record attempts, and
 * reconcile entries against the emails that should have gone out.
 *
 * @package GF_Notification_Guard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hooks Gravity Forms' notification lifecycle to build the ledger.
 *
 * The flow for a single submission:
 *   1. gform_after_submission — snapshot every notification bound to the
 *      submission event, decide skipped vs. expected, write skipped rows now,
 *      stash the expected set, and schedule a reconciliation 2 minutes out.
 *   2. gform_pre_send_email — remember which notification GF is about to send
 *      so wp_mail_failed (which has no GF context) can be attributed.
 *   3. gform_after_email — the authoritative attempt result: record sent or
 *      failed and drop the notification from the expected set.
 *   4. gfng_reconcile (cron, +2 min) — anything still in the expected set was
 *      never attempted: a silent failure.
 */
class GFNG_Capture {

	/**
	 * Context of the notification GF is currently sending, keyed by a
	 * per-send signature. Populated in gform_pre_send_email and consumed by
	 * wp_mail_failed / gform_after_email within the same request.
	 *
	 * @var array
	 */
	private static $current = array();

	/**
	 * Reason captured from the most recent wp_mail_failed within this request.
	 *
	 * @var string
	 */
	private static $last_mail_error = '';

	/**
	 * Register lifecycle hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'gform_after_submission', array( __CLASS__, 'snapshot_expected' ), 10, 2 );
		add_filter( 'gform_pre_send_email', array( __CLASS__, 'mark_attempted' ), 10, 4 );
		add_action( 'wp_mail_failed', array( __CLASS__, 'capture_mail_error' ), 10, 1 );
		add_action( 'gform_send_email_failed', array( __CLASS__, 'capture_gf_error' ), 10, 5 );
		add_action( 'gform_after_email', array( __CLASS__, 'record_result' ), 10, 13 );
		add_action( 'gfng_reconcile', array( __CLASS__, 'reconcile' ), 10, 2 );
	}

	/**
	 * Snapshot the notifications that should fire for this submission.
	 *
	 * @param array $entry The entry.
	 * @param array $form  The form.
	 * @return void
	 */
	public static function snapshot_expected( $entry, $form ) {
		if ( empty( $form['notifications'] ) || ! is_array( $form['notifications'] ) ) {
			return;
		}

		if ( ! self::form_is_monitored( $form ) ) {
			return;
		}

		$entry_id = (int) rgar( $entry, 'id' );
		$form_id  = (int) rgar( $form, 'id' );
		$expected = array();

		foreach ( $form['notifications'] as $notification ) {
			if ( ! self::is_submission_event( $notification ) ) {
				continue;
			}

			$name      = self::notification_name( $notification );
			$recipient = self::notification_recipient( $notification, $form, $entry );
			$note_id   = (string) rgar( $notification, 'id' );

			$base = array(
				'entry_id'          => $entry_id,
				'form_id'           => $form_id,
				'notification_id'   => $note_id,
				'notification_name' => $name,
				'recipient'         => $recipient,
			);

			// Disabled notifications: expected by the operator, never attempted.
			if ( ! self::is_active( $notification ) ) {
				GFNG_Ledger::insert(
					$base + array(
						'status' => GFNG_Ledger::STATUS_SKIPPED,
						'reason' => __( 'Notification is disabled — no email was sent.', 'gf-notification-guard' ),
					)
				);
				continue;
			}

			// Conditional logic that evaluates to false: an intentional skip.
			if ( ! self::passes_conditional_logic( $notification, $form, $entry ) ) {
				GFNG_Ledger::insert(
					$base + array(
						'status' => GFNG_Ledger::STATUS_SKIPPED,
						'reason' => __( 'Skipped by conditional logic — its conditions were not met by this entry.', 'gf-notification-guard' ),
					)
				);
				continue;
			}

			// Active and eligible: we expect an actual send attempt.
			$expected[ $note_id ] = $base;
		}

		if ( ! empty( $expected ) ) {
			set_transient( self::transient_key( $entry_id ), $expected, 15 * MINUTE_IN_SECONDS );

			if ( ! wp_next_scheduled( 'gfng_reconcile', array( $entry_id, $form_id ) ) ) {
				wp_schedule_single_event( time() + ( 2 * MINUTE_IN_SECONDS ), 'gfng_reconcile', array( $entry_id, $form_id ) );
			}
		}
	}

	/**
	 * Remember which notification GF is about to send.
	 *
	 * @param array  $email          Email array (to, subject, message, ...).
	 * @param string $message_format Format (html/text).
	 * @param array  $notification   Notification being sent.
	 * @param array  $entry          Entry.
	 * @return array The unmodified email array.
	 */
	public static function mark_attempted( $email, $message_format, $notification, $entry ) {
		$to = is_array( $email ) ? rgar( $email, 'to' ) : '';

		self::$current[ self::signature( $to, $notification ) ] = array(
			'entry_id'        => (int) rgar( $entry, 'id' ),
			'form_id'         => (int) rgar( $entry, 'form_id' ),
			'notification_id' => (string) rgar( $notification, 'id' ),
			'to'              => $to,
		);

		self::$last_mail_error = '';

		return $email;
	}

	/**
	 * Stash the message from a wp_mail failure for the current send.
	 *
	 * @param WP_Error $error The mail error.
	 * @return void
	 */
	public static function capture_mail_error( $error ) {
		if ( is_wp_error( $error ) ) {
			self::$last_mail_error = $error->get_error_message();
		}
	}

	/**
	 * Capture a GF-level send failure reason.
	 *
	 * GF fires this alongside gform_after_email (with $is_success = false) for
	 * the same send, so we only stash the reason here and let record_result
	 * write the single ledger row — otherwise the failure would be recorded
	 * (and alerted/retried) twice.
	 *
	 * @param WP_Error $error          The error.
	 * @param array    $email          Email array.
	 * @param string   $message_format Format.
	 * @param array    $notification   Notification.
	 * @param array    $entry          Entry.
	 * @return void
	 */
	public static function capture_gf_error( $error, $email, $message_format, $notification, $entry ) {
		if ( is_wp_error( $error ) ) {
			self::$last_mail_error = $error->get_error_message();
		}
	}

	/**
	 * Authoritative attempt result, fired after GF hands off to wp_mail.
	 *
	 * @param bool   $is_success     Whether the send succeeded.
	 * @param string $to             Recipient.
	 * @param string $subject        Subject.
	 * @param string $message        Body.
	 * @param array  $headers        Headers.
	 * @param array  $attachments    Attachments.
	 * @param string $message_format Format.
	 * @param string $from           From address.
	 * @param string $from_name      From name.
	 * @param string $bcc            Bcc.
	 * @param string $reply_to       Reply-To.
	 * @param array  $entry          Entry.
	 * @param array  $notification   Notification.
	 * @return void
	 */
	public static function record_result( $is_success, $to, $subject, $message, $headers, $attachments, $message_format, $from, $from_name, $bcc, $reply_to, $entry, $notification ) {
		if ( ! is_array( $entry ) || ! is_array( $notification ) ) {
			return;
		}

		if ( $is_success ) {
			self::write_attempt( $entry, $notification, GFNG_Ledger::STATUS_SENT, __( 'Delivered to the mail server.', 'gf-notification-guard' ), $to );
			return;
		}

		$reason = self::$last_mail_error
			? self::$last_mail_error
			: __( 'The mail server rejected or dropped the message (wp_mail returned false).', 'gf-notification-guard' );

		self::write_attempt( $entry, $notification, GFNG_Ledger::STATUS_FAILED, $reason, $to );
	}

	/**
	 * Reconciliation pass: flag expected notifications that were never
	 * attempted as silent failures.
	 *
	 * @param int $entry_id Entry ID.
	 * @param int $form_id  Form ID.
	 * @return void
	 */
	public static function reconcile( $entry_id, $form_id ) {
		$expected = get_transient( self::transient_key( $entry_id ) );

		if ( empty( $expected ) || ! is_array( $expected ) ) {
			return;
		}

		foreach ( $expected as $base ) {
			$row_id = GFNG_Ledger::insert(
				$base + array(
					'status' => GFNG_Ledger::STATUS_FAILED,
					'reason' => __( 'A notification was expected for this entry but no send was ever attempted — a likely merge-tag or PHP error swallowed it.', 'gf-notification-guard' ),
				)
			);

			/**
			 * Fires when a silent (never-attempted) failure is detected so
			 * alerts and retries can act on it.
			 *
			 * @param int   $row_id The new ledger row ID.
			 * @param array $base   Snapshot data for the notification.
			 */
			do_action( 'gfng_notification_failed', $row_id, $base );
		}

		delete_transient( self::transient_key( $entry_id ) );
	}

	/**
	 * Write an attempt result to the ledger, updating any pending row for the
	 * same notification/entry, and drop it from the expected set.
	 *
	 * @param array  $entry        Entry.
	 * @param array  $notification Notification.
	 * @param string $status       Ledger status constant.
	 * @param string $reason       Plain-English reason.
	 * @param string $recipient    Optional recipient override.
	 * @return void
	 */
	private static function write_attempt( $entry, $notification, $status, $reason, $recipient = '' ) {
		$entry_id = (int) rgar( $entry, 'id' );
		$form_id  = (int) rgar( $entry, 'form_id' );
		$note_id  = (string) rgar( $notification, 'id' );
		$name     = self::notification_name( $notification );

		// Drop from the expected set so reconciliation does not double-flag it.
		$expected = get_transient( self::transient_key( $entry_id ) );
		if ( is_array( $expected ) && isset( $expected[ $note_id ] ) ) {
			if ( '' === $recipient ) {
				$recipient = $expected[ $note_id ]['recipient'];
			}
			unset( $expected[ $note_id ] );
			set_transient( self::transient_key( $entry_id ), $expected, 15 * MINUTE_IN_SECONDS );
		}

		$row_id = GFNG_Ledger::insert(
			array(
				'entry_id'          => $entry_id,
				'form_id'           => $form_id,
				'notification_id'   => $note_id,
				'notification_name' => $name,
				'recipient'         => $recipient,
				'status'            => $status,
				'reason'            => $reason,
				'attempts'          => ( GFNG_Ledger::STATUS_SENT === $status ) ? 0 : 1,
			)
		);

		if ( GFNG_Ledger::STATUS_FAILED === $status && $row_id ) {
			do_action(
				'gfng_notification_failed',
				$row_id,
				array(
					'entry_id'          => $entry_id,
					'form_id'           => $form_id,
					'notification_id'   => $note_id,
					'notification_name' => $name,
					'recipient'         => $recipient,
				)
			);
		}
	}

	/**
	 * Whether monitoring is enabled for a form via its per-form settings tab.
	 *
	 * @param array $form Form.
	 * @return bool
	 */
	private static function form_is_monitored( $form ) {
		$addon = gfng();
		if ( ! $addon ) {
			return true;
		}

		$settings = $addon->get_form_settings( $form );

		// Default on: only an explicit '0' disables monitoring.
		return ! ( isset( $settings['gfng_enabled'] ) && '0' === (string) $settings['gfng_enabled'] );
	}

	/**
	 * Whether a notification is tied to the form-submission event.
	 *
	 * @param array $notification Notification config.
	 * @return bool
	 */
	private static function is_submission_event( $notification ) {
		$event = rgar( $notification, 'event' );

		// Empty event means the classic default: send on submission.
		return ( '' === $event || 'form_submission' === $event );
	}

	/**
	 * Whether a notification is active. GF omits isActive when true.
	 *
	 * @param array $notification Notification config.
	 * @return bool
	 */
	private static function is_active( $notification ) {
		if ( ! isset( $notification['isActive'] ) ) {
			return true;
		}

		return (bool) $notification['isActive'];
	}

	/**
	 * Evaluate a notification's conditional logic against the entry.
	 *
	 * @param array $notification Notification config.
	 * @param array $form         Form.
	 * @param array $entry        Entry.
	 * @return bool True when the notification should fire.
	 */
	private static function passes_conditional_logic( $notification, $form, $entry ) {
		$logic = rgar( $notification, 'conditionalLogic' );

		if ( empty( $logic ) ) {
			return true;
		}

		if ( is_callable( array( 'GFCommon', 'evaluate_conditional_logic' ) ) ) {
			return (bool) GFCommon::evaluate_conditional_logic( $logic, $form, $entry );
		}

		return true;
	}

	/**
	 * Resolve a human-readable recipient string for the ledger.
	 *
	 * @param array $notification Notification config.
	 * @param array $form         Form.
	 * @param array $entry        Entry.
	 * @return string
	 */
	private static function notification_recipient( $notification, $form, $entry ) {
		$to = rgar( $notification, 'to' );

		if ( ! is_string( $to ) || '' === $to ) {
			return '';
		}

		// Resolve a {field} merge tag to its entry value where possible.
		if ( 'field' === rgar( $notification, 'toType' ) && is_callable( array( 'GFCommon', 'replace_variables' ) ) ) {
			$to = GFCommon::replace_variables( '{' . $to . '}', $form, $entry, false, false, false, 'text' );
		}

		return sanitize_text_field( (string) $to );
	}

	/**
	 * A notification's display name, falling back to its subject or ID.
	 *
	 * @param array $notification Notification config.
	 * @return string
	 */
	private static function notification_name( $notification ) {
		$name = rgar( $notification, 'name' );
		if ( '' !== (string) $name ) {
			return sanitize_text_field( (string) $name );
		}

		$subject = rgar( $notification, 'subject' );
		if ( '' !== (string) $subject ) {
			return sanitize_text_field( (string) $subject );
		}

		return (string) rgar( $notification, 'id' );
	}

	/**
	 * Per-send signature used to key the current-notification context.
	 *
	 * @param string $to           Recipient.
	 * @param array  $notification Notification.
	 * @return string
	 */
	private static function signature( $to, $notification ) {
		return md5( (string) rgar( $notification, 'id' ) . '|' . (string) $to );
	}

	/**
	 * Transient key holding the expected-notification set for an entry.
	 *
	 * @param int $entry_id Entry ID.
	 * @return string
	 */
	private static function transient_key( $entry_id ) {
		return 'gfng_expected_' . (int) $entry_id;
	}
}
