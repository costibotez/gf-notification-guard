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
function gfng() { return $GLOBALS['test_addon'] ?? null; }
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
    public static function evaluate_conditional_logic( $logic, $form, $entry ) { return (bool) $logic['matches']; }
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


check( $hooks['gform_is_asynchronous_notifications_enabled'] === array( 'filter', 6 ), 'async decision filter' );
check( $hooks['gform_post_process_async_notifications'] === array( 'action', 5 ), 'async completion hook' );

// Explicit suppression is an intentional skip, not a missing/failed attempt.
$entry['id'] = 105;
GFNG_Capture::snapshot_expected( $entry, $form );
$before = count( GFNG_Ledger::$rows );
$abort = array( 'to' => $notification['to'], 'abort_email' => true );
check( GFNG_Capture::mark_attempted( $abort, 'html', $notification, $entry ) === $abort, 'does not alter the email filter' );
GFNG_Capture::reconcile( 105, 1 );
check( count( GFNG_Ledger::$rows ) === $before + 1 && end( GFNG_Ledger::$rows )['status'] === 'skipped', 'explicitly aborted send is skipped' );
check( count( $events ) === 2, 'suppression does not trigger retries' );

// Queued notifications are not retried just because background processing is slow.
$entry['id'] = 106;
GFNG_Capture::snapshot_expected( $entry, $form );
check( GFNG_Capture::observe_async( true, 'form_submission', array( 'n1' ), $form, $entry, array() ) === true, 'does not override async settings' );
$before = count( GFNG_Ledger::$rows );
GFNG_Capture::reconcile( 106, 1 );
check( count( GFNG_Ledger::$rows ) === $before, 'queued notification is not a false failure' );
simulate_send( $notification, $entry, true );
GFNG_Capture::after_async( 'form_submission', array( 'n1' ), $form, $entry, array() );
check( count( GFNG_Ledger::$rows ) === $before + 1 && end( GFNG_Ledger::$rows )['status'] === 'sent', 'async send produces one successful row' );
check( count( $events ) === 2, 'async success not retried' );

$entry['id'] = 107;
GFNG_Capture::snapshot_expected( $entry, $form );
GFNG_Capture::observe_async( true, 'form_submission', array( 'n1' ), $form, $entry, array() );
GFNG_Capture::after_async( 'form_submission', array( 'n1' ), $form, $entry, array() );
check( end( $events ) === 'gfng_notification_unconfirmed', 'unconfirmed background outcome alerts without triggering retry' );

$entry['id'] = 108;
GFNG_Capture::snapshot_expected( $entry, $form );
GFNG_Capture::observe_async( true, 'form_submission', array( 'n1' ), $form, $entry, array() );
$transients['gfng_expected_108']['n1']['_gfng_async_deadline'] = time() - 1;
GFNG_Capture::reconcile( 108, 1 );
check( end( $events ) === 'gfng_notification_unconfirmed', 'overdue background queue alerts without retry' );

// Conditional and disabled forms should never produce a synthetic failure.
$entry['id'] = 109;
$conditional = $notification + array( 'conditionalLogic' => array( 'matches' => false ) );
$conditional_form = array( 'id' => 1, 'notifications' => array( $conditional ) );
$before = count( $events );
GFNG_Capture::snapshot_expected( $entry, $conditional_form );
GFNG_Capture::reconcile( 109, 1 );
check( end( GFNG_Ledger::$rows )['status'] === 'skipped' && count( $events ) === $before, 'conditional skip not retried' );

$entry['id'] = 110;
$GLOBALS['test_addon'] = new class {
    public function get_form_settings( $form ) { return array( 'gfng_enabled' => '0' ); }
};
$before = count( GFNG_Ledger::$rows );
GFNG_Capture::snapshot_expected( $entry, $form );
simulate_send( $notification, $entry, true );
GFNG_Capture::reconcile( 110, 1 );
check( count( GFNG_Ledger::$rows ) === $before, 'unmonitored form does not create ledger rows' );
unset( $GLOBALS['test_addon'] );

echo "Notification lifecycle regression checks passed\n";
