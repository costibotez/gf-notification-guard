<?php
/**
 * Plugin Name:       Gravity Forms Notification Guard
 * Plugin URI:        https://www.nomad-developer.co.uk/plugins/gravity-forms-notification-guard
 * Description:       Watches every Gravity Forms entry, verifies the notifications that should have fired actually did, retries failures automatically, and alerts you through an independent channel the moment a lead exists but no email went out.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            Nomad Developer
 * Author URI:        https://www.nomad-developer.co.uk/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       gf-notification-guard
 * Domain Path:       /languages
 *
 * @package GF_Notification_Guard
 */

defined( 'ABSPATH' ) || exit;

define( 'GFNG_VERSION', '1.0.0' );
define( 'GFNG_PLUGIN_FILE', __FILE__ );
define( 'GFNG_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'GFNG_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'GFNG_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

define( 'GFNG_MIN_GF_VERSION', '2.7' );
define( 'GFNG_MIN_PHP_VERSION', '8.0' );

/**
 * Register the add-on with the Gravity Forms Add-On Framework.
 *
 * Fires on `gform_loaded` so we know the framework is available before we
 * reference GFAddOn. If Gravity Forms is inactive this callback never runs,
 * and gfng_admin_notice_no_gf() handles the graceful-degradation notice.
 *
 * @return void
 */
function gfng_load_addon() {
	if ( ! method_exists( 'GFForms', 'include_addon_framework' ) ) {
		return;
	}

	GFForms::include_addon_framework();

	require_once GFNG_PLUGIN_DIR . 'includes/class-gfng-ledger.php';
	require_once GFNG_PLUGIN_DIR . 'includes/class-gfng-capture.php';
	require_once GFNG_PLUGIN_DIR . 'includes/class-gfng-retry.php';
	require_once GFNG_PLUGIN_DIR . 'includes/class-gfng-alerts.php';
	require_once GFNG_PLUGIN_DIR . 'includes/class-gfng-report.php';
	require_once GFNG_PLUGIN_DIR . 'includes/class-gfng-addon.php';

	GFAddOn::register( 'GFNG_Addon' );
}
add_action( 'gform_loaded', 'gfng_load_addon', 5 );

/**
 * Convenience accessor for the singleton add-on instance.
 *
 * @return GFNG_Addon|null
 */
function gfng() {
	if ( ! class_exists( 'GFNG_Addon' ) ) {
		return null;
	}

	return GFNG_Addon::get_instance();
}

/**
 * Admin notice shown when Gravity Forms is not active.
 *
 * @return void
 */
function gfng_admin_notice_no_gf() {
	if ( class_exists( 'GFForms' ) ) {
		return;
	}

	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	echo '<div class="notice notice-error"><p>';
	echo esc_html__( 'Gravity Forms Notification Guard requires Gravity Forms 2.7 or newer to be installed and active.', 'gf-notification-guard' );
	echo '</p></div>';
}
add_action( 'admin_notices', 'gfng_admin_notice_no_gf' );

/**
 * Activation handler: create the ledger table and seed cron schedules.
 *
 * The heavy lifting lives in the ledger and report classes so the same code
 * runs on activation and on upgrade. We load them defensively because the
 * add-on framework may not be booted at activation time.
 *
 * @return void
 */
function gfng_activate() {
	require_once GFNG_PLUGIN_DIR . 'includes/class-gfng-ledger.php';
	require_once GFNG_PLUGIN_DIR . 'includes/class-gfng-report.php';

	GFNG_Ledger::install();

	if ( ! wp_next_scheduled( 'gfng_daily_prune' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'gfng_daily_prune' );
	}

	GFNG_Report::maybe_schedule();
}
register_activation_hook( __FILE__, 'gfng_activate' );

/**
 * Deactivation handler: clear our recurring cron events.
 *
 * Single retry/reconcile events are left to expire; they are cheap no-ops if
 * the plugin is inactive. The ledger table is preserved on deactivation and
 * only removed via uninstall.php.
 *
 * @return void
 */
function gfng_deactivate() {
	wp_clear_scheduled_hook( 'gfng_daily_prune' );
	wp_clear_scheduled_hook( 'gfng_weekly_report' );
	wp_clear_scheduled_hook( 'gfng_alert_flush' );
}
register_deactivation_hook( __FILE__, 'gfng_deactivate' );
