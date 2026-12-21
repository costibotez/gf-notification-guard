<?php
// Standalone hook-contract and reconciliation regression tests.
// Run: php tests/notification-lifecycle-test.php
define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
$transients = array();
$hooks = array();
$events = array();

function __( $message, $domain ) { return $message; }
function rgar( $array, $key ) { return $array[ $key ] ?? null; }
function sanitize_text_field( $value ) { return trim( $value ); }
function gfng() { return null; }
function add_action( $hook, $callback, $priority, $accepted_args ) { global $hooks; $hooks[ $hook ] = array( 'action', $accepted_args ); }
function add_filter( $hook, $callback, $priority, $accepted_args ) { global $hooks; $hooks[ $hook ] = array( 'filter', $accepted_args ); }
function set_transient( $key, $value, $expiry ) { global $transients; $transients[ $key ] = $value; }
function get_transient( $key ) { global $transients; return $transients[ $key ] ?? false; }
function delete_transient( $key ) { global $transients; unset( $transients[ $key ] ); }
function wp_next_scheduled( $hook, $args ) { return false; }
function wp_schedule_single_event( $when, $hook, $args ) { return true; }
function do_action( $name, ...$args ) { global $events; $events[] = $name; }

class WP_Error {
    private $message;
    public function __construct( $code, $message ) { $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }

class GFNG_Ledger {
    const STATUS_SENT = 'sent';
    const STATUS_FAILED = 'failed';
    const STATUS_SKIPPED = 'skipped';
    public static $rows = array();
    public static function insert( $row ) { self::$rows[] = $row; return count( self::$rows ); }
}
class GFAPI {
    public static $form;
    public static function get_form( $id ) { return self::$form; }
}
class GFCommon {
    public static $send_result = true;
    public static function send_notification( $notification, $form, $entry ) {
        if ( null === self::$send_result ) { return; }
        simulate_send( $notification, $entry, self::$send_result );
    }
}

require __DIR__ . '/../includes/class-gfng-capture.php';

function check( $condition, $label ) {
    if ( ! $condition ) {
        fwrite( STDERR, "Failed: " . $label . PHP_EOL );
        exit( 1 );
    }
}
function simulate_send( $notification, $entry, $success ) {
    $email = array( 'to' => $notification['to'], 'subject' => 'Lead' );
    GFNG_Capture::mark_attempted( $email, 'html', $notification, $entry );
    if ( ! $success ) {
        GFNG_Capture::capture_gf_error( new WP_Error( 'mail', 'Transport unavailable' ), $email, $entry );
    }
    GFNG_Capture::record_result( $success, $email['to'], 'Lead', '', array(), array(), 'html', '', '', '', '', $entry );
}

GFNG_Capture::init();
check( $hooks['gform_entry_post_save'] === array( 'filter', 2 ), 'pre-notification snapshot filter' );
check( $hooks['gform_after_email'] === array( 'action', 12 ), '12-argument completion hook' );
check( $hooks['gform_send_email_failed'] === array( 'action', 3 ), '3-argument failure hook' );

$notification = array( 'id' => 'n1', 'name' => 'New lead', 'to' => 'admin@example.org', 'event' => 'form_submission' );
$form = array( 'id' => 1, 'notifications' => array( $notification ) );
GFAPI::$form = $form;
$entry = array( 'id' => 101, 'form_id' => 1, 'status' => 'active' );

check( GFNG_Capture::snapshot_expected( $entry, $form ) === $entry, 'entry filter returns original entry' );
simulate_send( $notification, $entry, true );
GFNG_Capture::reconcile( 101, 1 );
check( count( GFNG_Ledger::$rows ) === 1, 'successful send produces one row only' );
check( GFNG_Ledger::$rows[0]['status'] === 'sent', 'successful send status' );
check( empty( $events ), 'successful send not retried' );

$entry['id'] = 102;
GFNG_Capture::snapshot_expected( $entry, $form );
simulate_send( $notification, $entry, false );
GFNG_Capture::reconcile( 102, 1 );
check( count( GFNG_Ledger::$rows ) === 2, 'failed send produces one row only' );
check( GFNG_Ledger::$rows[1]['status'] === 'failed', 'failed send status' );
check( count( $events ) === 1, 'failed send emits one failure event' );

$entry['id'] = 103;
GFNG_Capture::snapshot_expected( $entry, $form );
GFNG_Capture::reconcile( 103, 1 );
check( count( GFNG_Ledger::$rows ) === 3 && GFNG_Ledger::$rows[2]['status'] === 'failed', 'missing attempt detected' );

$entry['id'] = 104;
$entry['status'] = 'spam';
check( GFNG_Capture::snapshot_expected( $entry, $form ) === $entry, 'spam filter returns original entry' );
GFNG_Capture::reconcile( 104, 1 );
check( count( GFNG_Ledger::$rows ) === 3, 'spam is not scheduled for resend' );
$entry['status'] = 'active';

GFCommon::$send_result = true;
check( GFNG_Capture::resend_notification( $notification, $form, $entry ) === true, 'resend reports actual success' );
GFCommon::$send_result = false;
check( is_wp_error( GFNG_Capture::resend_notification( $notification, $form, $entry ) ), 'resend reports actual failure' );
GFCommon::$send_result = null;
check( is_wp_error( GFNG_Capture::resend_notification( $notification, $form, $entry ) ), 'missing resend result is not success' );
check( count( GFNG_Ledger::$rows ) === 3 && count( $events ) === 2, 'resends do not duplicate ledger rows or start new retry chains' );

echo "Notification lifecycle regression checks passed\n";
