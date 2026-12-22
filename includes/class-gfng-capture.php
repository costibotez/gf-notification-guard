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
 *   1. gform_entry_post_save — snapshot every notification bound to the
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

	/** @var array|null Result capture for an explicit resend, without a second ledger row. */
	private static $retry = null;

	const EXPECTED_TTL = 86400; // Retain pending entries through delayed background processing.
	const ASYNC_GRACE = 1800; // Alert after 30 minutes without an observed outcome.

	/**
	 * Register lifecycle hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'gform_entry_post_save', array( __CLASS__, 'snapshot_expected' ), PHP_INT_MAX, 2 );
		add_filter( 'gform_pre_send_email', array( __CLASS__, 'mark_attempted' ), PHP_INT_MAX, 4 );
		add_action( 'wp_mail_failed', array( __CLASS__, 'capture_mail_error' ), 10, 1 );
		add_action( 'gform_send_email_failed', array( __CLASS__, 'capture_gf_error' ), 10, 3 );
		add_action( 'gform_after_email', array( __CLASS__, 'record_result' ), 10, 12 );
		add_action( 'gfng_reconcile', array( __CLASS__, 'reconcile' ), 10, 2 );
		add_filter( 'gform_is_asynchronous_notifications_enabled', array( __CLASS__, 'observe_async' ), PHP_INT_MAX, 6 );
		add_action( 'gform_post_process_async_notifications', array( __CLASS__, 'after_async' ), 10, 5 );
	}

	/**
	 * Snapshot the notifications that should fire for this submission.
	 *
	 * @param array $entry The entry.
	 * @param array $form  The form.
	 * @return array The unmodified entry.
	 */
	public static function snapshot_expected( $entry, $form ) {
		if ( ! is_array( $entry ) || 'spam' === rgar( $entry, 'status' ) || empty( $form['notifications'] ) || ! is_array( $form['notifications'] ) ) {
			return $entry;
		}

		if ( ! self::form_is_monitored( $form ) ) {
			return $entry;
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
			set_transient( self::transient_key( $entry_id ), $expected, self::EXPECTED_TTL );

			if ( ! wp_next_scheduled( 'gfng_reconcile', array( $entry_id, $form_id ) ) ) {
				wp_schedule_single_event( time() + ( 2 * MINUTE_IN_SECONDS ), 'gfng_reconcile', array( $entry_id, $form_id ) );
			}
		}

		return $entry;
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
		if ( ! is_array( $email ) || ! is_array( $entry ) || ! is_array( $notification ) || empty( $entry['id'] ) || empty( $notification['id'] ) ) {
			return $email;
		}

		// A deliberate abort is not a lost notification and must not trigger
		// reconciliation or an independent retry.
		if ( ! empty( $email['abort_email'] ) ) {
			$reason = __( 'The notification was explicitly suppressed before sending.', 'gf-notification-guard' );
			if ( null !== self::$retry && self::$retry['entry_id'] === (int) $entry['id']
				&& self::$retry['notification_id'] === (string) $notification['id'] ) {
				self::$retry['success'] = false;
				self::$retry['reason'] = $reason;
				return $email;
			}
			$form = GFAPI::get_form( (int) rgar( $entry, 'form_id' ) );
			if ( is_array( $form ) && self::form_is_monitored( $form ) ) {
				self::write_attempt( $entry, $notification, GFNG_Ledger::STATUS_SKIPPED, $reason );
			}
			return $email;
		}

		// Keep the notification object from the documented pre-send hook.
		// The after-email hook does not supply it.
		$key = self::signature( rgar( $email, 'to' ), $entry );
		self::$current[ $key ][] = $notification;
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
	 * @param array    $entry          Entry.
	 * @return void
	 */
	public static function capture_gf_error( $error, $email, $entry ) {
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
	 * @return void
	 */
	public static function record_result( $is_success, $to, $subject, $message, $headers, $attachments, $message_format, $from, $from_name, $bcc, $reply_to, $entry ) {
		if ( ! is_array( $entry ) || empty( $entry['id'] ) ) {
			return;
		}

		$key = self::signature( $to, $entry );
		if ( empty( self::$current[ $key ] ) ) {
			return;
		}
		$notification = array_pop( self::$current[ $key ] );
		if ( empty( self::$current[ $key ] ) ) {
			unset( self::$current[ $key ] );
		}

		$reason = $is_success
			? __( 'Accepted by the mail transport.', 'gf-notification-guard' )
			: ( self::$last_mail_error ?: __( 'The mail transport reported a failure.', 'gf-notification-guard' ) );
		self::$last_mail_error = '';

		// A resend updates its original row, rather than creating a new
		// failure row that would schedule another independent retry chain.
		if ( null !== self::$retry && self::$retry['entry_id'] === (int) $entry['id']
			&& self::$retry['notification_id'] === (string) $notification['id'] ) {
			if ( false !== self::$retry['success'] ) {
				self::$retry['success'] = (bool) $is_success;
				self::$retry['reason'] = $reason;
			}
			return;
		}

		$form = GFAPI::get_form( (int) rgar( $entry, 'form_id' ) );
		if ( ! is_array( $form ) || ! self::form_is_monitored( $form ) ) {
			return;
		}

		$status = $is_success ? GFNG_Ledger::STATUS_SENT : GFNG_Ledger::STATUS_FAILED;
		self::write_attempt( $entry, $notification, $status, $reason, is_array( $to ) ? implode( ', ', $to ) : (string) $to );
	}

	/**
	 * Resend under a result-capture context so callers update the existing row.
	 * A send that never reports an outcome is not treated as successful.
	 *
	 * @return true|WP_Error
	 */
	public static function resend_notification( $notification, $form, $entry ) {
		$previous = self::$retry;
		self::$retry = array(
			'entry_id' => (int) $entry['id'],
			'notification_id' => (string) $notification['id'],
			'success' => null,
			'reason' => '',
		);
		try {
			GFCommon::send_notification( $notification, $form, $entry );
			if ( true === self::$retry['success'] ) {
				return true;
			}
			return new WP_Error( 'gfng_resend_failed', self::$retry['reason'] ?: __( 'No mail transport result was reported for this resend.', 'gf-notification-guard' ) );
		} catch ( Throwable $error ) {
			return new WP_Error( 'gfng_resend_failed', __( 'The notification could not be resent.', 'gf-notification-guard' ) );
		} finally {
			self::$retry = $previous;
		}
	}

	/**
	 * Reconciliation pass: flag expected notifications that were never
	 * attempted as silent failures.
	 *
	 * @param int $entry_id Entry ID.
	 * @param int $form_id  Form ID.
	 * @return void
	 */
	public static function reconcile( $entry_id, $form_id, array $processed_async = array() ) {
		$key = self::transient_key( $entry_id );
		$expected = get_transient( $key );

		if ( empty( $expected ) || ! is_array( $expected ) ) {
			return;
		}

		$next_check = null;
		foreach ( $expected as $note_id => $base ) {
			$deadline = isset( $base['_gfng_async_deadline'] ) ? (int) $base['_gfng_async_deadline'] : 0;
			if ( ! empty( $processed_async ) && ! in_array( (string) $note_id, $processed_async, true ) ) {
				continue;
			}
			if ( $deadline && ! in_array( (string) $note_id, $processed_async, true ) && time() < $deadline ) {
				$next_check = null === $next_check ? $deadline : min( $next_check, $deadline );
				continue;
			}

			$uncertain = $deadline || ! empty( $processed_async );
			unset( $base['_gfng_async_deadline'] );
			unset( $expected[ $note_id ] );
			$row_id = GFNG_Ledger::insert(
				$base + array(
					'status' => GFNG_Ledger::STATUS_FAILED,
					'reason' => $uncertain
						? __( 'Background notification outcome could not be verified. Review the queue before resending to avoid duplicate messages.', 'gf-notification-guard' )
						: __( 'A notification was expected for this entry but no send was ever attempted.', 'gf-notification-guard' ),
				)
			);
			if ( $row_id ) {
				// An unconfirmed background notification might still send.
				// Alert, but never automatically repeat an ambiguous send.
				do_action( $uncertain ? 'gfng_notification_unconfirmed' : 'gfng_notification_failed', $row_id, $base );
			}
		}

		if ( empty( $expected ) ) {
			delete_transient( $key );
		} else {
			set_transient( $key, $expected, self::EXPECTED_TTL );
			if ( null !== $next_check && ! wp_next_scheduled( 'gfng_reconcile', array( $entry_id, $form_id ) ) ) {
				wp_schedule_single_event( $next_check, 'gfng_reconcile', array( $entry_id, $form_id ) );
			}
		}
	}

	/**
	 * Observe (without changing) Gravity Forms' decision to queue notifications.
	 */
	public static function observe_async( $enabled, $event, $notification_ids, $form, $entry, $data ) {
		if ( ! $enabled || 'form_submission' !== $event || ! is_array( $entry ) || empty( $entry['id'] ) || ! is_array( $notification_ids ) ) {
			return $enabled;
		}
		$key = self::transient_key( $entry['id'] );
		$expected = get_transient( $key );
		if ( ! is_array( $expected ) ) {
			return $enabled;
		}
		foreach ( $notification_ids as $id ) {
			if ( isset( $expected[ (string) $id ] ) ) {
				$expected[ (string) $id ]['_gfng_async_deadline'] = time() + self::ASYNC_GRACE;
			}
		}
		set_transient( $key, $expected, self::EXPECTED_TTL );
		return $enabled;
	}

	/**
	 * Reconcile queued notifications only after the background worker finishes.
	 */
	public static function after_async( $event, $notification_ids, $form, $entry, $data ) {
		if ( 'form_submission' === $event && is_array( $entry ) && ! empty( $entry['id'] ) && is_array( $notification_ids ) && ! empty( $notification_ids ) ) {
			self::reconcile( (int) $entry['id'], (int) rgar( $form, 'id' ), array_map( 'strval', $notification_ids ) );
		}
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
			set_transient( self::transient_key( $entry_id ), $expected, self::EXPECTED_TTL );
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
				'attempts'          => ( GFNG_Ledger::STATUS_FAILED === $status ) ? 1 : 0,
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
		return ( empty( $event ) || 'form_submission' === $event );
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
	 * @param array  $entry Entry.
	 * @return string
	 */
	private static function signature( $to, $entry ) {
		$recipients = is_array( $to ) ? $to : explode( ',', (string) $to );
		$recipients = array_map( 'trim', $recipients );
		return md5( (string) rgar( $entry, 'id' ) . '|' . strtolower( implode( ',', $recipients ) ) );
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
