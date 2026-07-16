<?php
/**
 * Uninstall handler.
 *
 * Runs when the plugin is deleted from the WordPress admin. Removes the ledger
 * table, plugin options and any scheduled events. Per-form settings stored in
 * Gravity Forms form meta are cleaned up by the GF Add-On Framework's own
 * uninstall routine; this file handles everything the framework does not.
 *
 * @package GF_Notification_Guard
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once plugin_dir_path( __FILE__ ) . 'includes/class-gfng-ledger.php';

// Drop the custom ledger table.
GFNG_Ledger::drop();

// Remove plugin options.
delete_option( 'gfng_db_version' );
delete_option( 'gravityformsaddon_gf-notification-guard_settings' );
delete_option( 'gravityformsaddon_gf-notification-guard_version' );

// Clear recurring cron events.
wp_clear_scheduled_hook( 'gfng_daily_prune' );
wp_clear_scheduled_hook( 'gfng_weekly_report' );

// Best-effort cleanup of any queued single events.
foreach ( array( 'gfng_reconcile', 'gfng_retry', 'gfng_alert_flush' ) as $hook ) {
	$timestamp = wp_next_scheduled( $hook );
	while ( $timestamp ) {
		wp_unschedule_event( $timestamp, $hook );
		$timestamp = wp_next_scheduled( $hook );
	}
}
