<?php
/**
 * Weekly Lead Delivery Report: a per-form HTML summary emailed on a schedule.
 *
 * @package GF_Notification_Guard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds and sends the weekly delivery report and owns its cron schedule.
 *
 * The report is the trust artifact agencies forward to clients, so the Agency
 * tier can inject a white-label logo and footer.
 */
class GFNG_Report {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'gfng_weekly_report', array( __CLASS__, 'send' ) );
		add_action( 'gfng_daily_prune', array( __CLASS__, 'run_prune' ) );
	}

	/**
	 * Schedule the weekly report if enabled and not already scheduled.
	 *
	 * Called on activation and whenever settings are saved so schedule changes
	 * take effect without reactivation.
	 *
	 * @return void
	 */
	public static function maybe_schedule() {
		$addon   = gfng();
		$enabled = $addon ? '0' !== (string) $addon->get_plugin_setting( 'enable_report' ) : true;

		if ( ! $enabled ) {
			wp_clear_scheduled_hook( 'gfng_weekly_report' );
			return;
		}

		if ( ! wp_next_scheduled( 'gfng_weekly_report' ) ) {
			wp_schedule_event( self::next_monday_9am(), 'weekly', 'gfng_weekly_report' );
		}
	}

	/**
	 * Compose and send the report to the configured recipient.
	 *
	 * @return void
	 */
	public static function send() {
		$addon = gfng();

		$recipient = $addon ? trim( (string) $addon->get_plugin_setting( 'report_email' ) ) : '';
		if ( '' === $recipient || ! is_email( $recipient ) ) {
			$recipient = get_option( 'admin_email' );
		}

		$stats = GFNG_Ledger::stats_by_form( 7 );
		$html  = self::render( $stats );

		$subject = sprintf(
			/* translators: %s: site name. */
			__( 'Weekly Lead Delivery Report — %s', 'gf-notification-guard' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);

		add_filter( 'wp_mail_content_type', array( __CLASS__, 'html_content_type' ) );
		wp_mail( $recipient, $subject, $html );
		remove_filter( 'wp_mail_content_type', array( __CLASS__, 'html_content_type' ) );
	}

	/**
	 * Daily retention prune callback.
	 *
	 * @return void
	 */
	public static function run_prune() {
		$addon     = gfng();
		$retention = $addon ? (int) $addon->get_plugin_setting( 'retention_days' ) : 90;
		if ( $retention <= 0 ) {
			$retention = 90;
		}

		GFNG_Ledger::prune( $retention );
	}

	/**
	 * Render the report HTML.
	 *
	 * @param array $stats Per-form stats from GFNG_Ledger::stats_by_form().
	 * @return string
	 */
	private static function render( array $stats ) {
		$addon     = gfng();
		$is_agency = $addon && 'agency' === (string) $addon->get_plugin_setting( 'license_tier' );
		$logo      = $is_agency ? esc_url( (string) $addon->get_plugin_setting( 'report_logo' ) ) : '';
		$footer    = $is_agency ? wp_kses_post( (string) $addon->get_plugin_setting( 'report_footer' ) ) : '';

		ob_start();
		?>
		<div style="font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;max-width:640px;margin:0 auto;color:#0F172A;">
			<?php if ( $logo ) : ?>
				<p style="margin:0 0 16px;"><img src="<?php echo esc_url( $logo ); ?>" alt="" style="max-height:48px;"></p>
			<?php endif; ?>
			<h1 style="font-size:20px;margin:0 0 4px;"><?php esc_html_e( 'Weekly Lead Delivery Report', 'gf-notification-guard' ); ?></h1>
			<p style="color:#64748B;margin:0 0 20px;font-size:13px;">
				<?php
				printf(
					/* translators: 1: start date, 2: end date. */
					esc_html__( '%1$s to %2$s', 'gf-notification-guard' ),
					esc_html( gmdate( 'j M Y', time() - ( 7 * DAY_IN_SECONDS ) ) ),
					esc_html( gmdate( 'j M Y', time() ) )
				);
				?>
			</p>

			<?php if ( empty( $stats ) ) : ?>
				<p style="padding:16px;background:#F8FAFC;border-radius:8px;">
					<?php esc_html_e( 'No notification activity was recorded in the last 7 days.', 'gf-notification-guard' ); ?>
				</p>
			<?php else : ?>
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:14px;">
					<thead>
						<tr style="text-align:left;border-bottom:2px solid #E2E8F0;">
							<th style="padding:8px 6px;"><?php esc_html_e( 'Form', 'gf-notification-guard' ); ?></th>
							<th style="padding:8px 6px;text-align:right;"><?php esc_html_e( 'Sent', 'gf-notification-guard' ); ?></th>
							<th style="padding:8px 6px;text-align:right;"><?php esc_html_e( 'Failed', 'gf-notification-guard' ); ?></th>
							<th style="padding:8px 6px;text-align:right;"><?php esc_html_e( 'Skipped', 'gf-notification-guard' ); ?></th>
							<th style="padding:8px 6px;text-align:right;"><?php esc_html_e( 'Rate', 'gf-notification-guard' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $stats as $form_id => $row ) : ?>
							<?php
							$attempted = (int) $row['sent'] + (int) $row['failed'];
							$rate      = $attempted > 0 ? round( ( $row['sent'] / $attempted ) * 100 ) : 100;
							$rate_col  = $rate >= 95 ? '#10B981' : ( $rate >= 80 ? '#F59E0B' : '#EF4444' );
							?>
							<tr style="border-bottom:1px solid #E2E8F0;">
								<td style="padding:8px 6px;"><?php echo esc_html( self::form_title( (int) $form_id ) ); ?></td>
								<td style="padding:8px 6px;text-align:right;color:#10B981;"><?php echo esc_html( (string) $row['sent'] ); ?></td>
								<td style="padding:8px 6px;text-align:right;color:#EF4444;"><?php echo esc_html( (string) $row['failed'] ); ?></td>
								<td style="padding:8px 6px;text-align:right;color:#F59E0B;"><?php echo esc_html( (string) $row['skipped'] ); ?></td>
								<td style="padding:8px 6px;text-align:right;font-weight:600;color:<?php echo esc_attr( $rate_col ); ?>;"><?php echo esc_html( $rate . '%' ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<p style="margin:24px 0 0;font-size:12px;color:#94A3B8;">
				<?php
				printf(
					/* translators: %s: site name. */
					esc_html__( 'Sent by Gravity Forms Notification Guard on %s.', 'gf-notification-guard' ),
					esc_html( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) )
				);
				?>
			</p>
			<?php if ( $footer ) : ?>
				<div style="margin-top:12px;font-size:12px;color:#94A3B8;"><?php echo wp_kses_post( $footer ); ?></div>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Resolve a form title for the report table.
	 *
	 * @param int $form_id Form ID.
	 * @return string
	 */
	private static function form_title( $form_id ) {
		if ( class_exists( 'GFAPI' ) ) {
			$form = GFAPI::get_form( $form_id );
			if ( $form && ! empty( $form['title'] ) ) {
				return (string) $form['title'];
			}
		}

		/* translators: %d: form ID. */
		return sprintf( __( 'Form #%d', 'gf-notification-guard' ), $form_id );
	}

	/**
	 * Content type filter for the HTML report email.
	 *
	 * @return string
	 */
	public static function html_content_type() {
		return 'text/html';
	}

	/**
	 * Timestamp for the next Monday at 09:00 site time.
	 *
	 * @return int
	 */
	private static function next_monday_9am() {
		$tz   = wp_timezone();
		$now  = new DateTime( 'now', $tz );
		$next = new DateTime( 'next monday 09:00', $tz );

		// If we are before this coming Monday 09:00, DateTime already handled it.
		if ( $next <= $now ) {
			$next->modify( '+1 week' );
		}

		return $next->getTimestamp();
	}
}
