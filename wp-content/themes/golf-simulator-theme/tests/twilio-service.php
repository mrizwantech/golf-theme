<?php

if (PHP_SAPI !== 'cli') {
    exit;
}
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('TTN_KISI_SMS_WEBHOOK_SECRET', str_repeat('secret', 6));
define('TTN_KISI_ORGANIZATION_ID', 3);
define('TTN_KISI_ENTRANCE_LOCK_ID', 4);

class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct($code, $message, $data = null) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
class Request {
    private $body;
    private $signature;
    public function __construct($event, $valid = true) {
        $this->body = json_encode($event);
        $this->signature = $valid ? hash_hmac('sha256', $this->body, TTN_KISI_SMS_WEBHOOK_SECRET) : 'bad';
    }
    public function get_body() { return $this->body; }
    public function get_header($name) { return $this->signature; }
}

$meta = array(7 => array('phone_number' => '9805550101', 'sms_opt_in' => '1', 'ttn_kisi_user_id' => '42'));
$options = array();
$bookings = array();
$events = array();
$sends = array();
$result = 'SM' . str_repeat('a', 32);
function check_service($ok, $message) { if (!$ok) throw new RuntimeException($message); }
function add_action($name, $callback, $priority = 10, $args = 1) {}
function add_filter($name, $callback, $priority = 10, $args = 1) {}
function is_wp_error($value) { return $value instanceof WP_Error; }
function get_userdata($id) { return isset($GLOBALS['meta'][$id]) ? (object) array('ID' => $id) : false; }
function get_user_meta($id, $key, $single = true) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function update_user_meta($id, $key, $value) {
    ttn_sms_service_bind_phone(null, $id, $key, $value);
    $GLOBALS['meta'][$id][$key] = $value;
}
function get_users($args) {
    return array_keys(array_filter($GLOBALS['meta'], function ($meta) use ($args) {
        return ($meta[$args['meta_key']] ?? '') === $args['meta_value'];
    }));
}
function get_option($key) { return $GLOBALS['options'][$key] ?? false; }
function add_option($key, $value, $deprecated = '', $autoload = false) {
    if (isset($GLOBALS['options'][$key])) return false;
    $GLOBALS['options'][$key] = $value;
    return true;
}
function update_option($key, $value, $autoload = false) {
    if (($GLOBALS['options'][$key] ?? null) === $value) return false;
    $GLOBALS['options'][$key] = $value;
    return true;
}
function ttn_sms_campaign_phone($value) {
    $digits = preg_replace('/[^0-9]/', '', $value);
    if (strlen($digits) === 10) $digits = '1' . $digits;
    return strlen($digits) === 11 ? '+' . $digits : '';
}
function ttn_twilio_send_message($phone, $message) {
    $GLOBALS['sends'][] = array($phone, $message);
    return $GLOBALS['result'];
}
function golf_simulator_theme_get_user_membership_record($id, $apply = true) { return $GLOBALS['membership']; }
function golf_simulator_theme_membership_period_end($membership) { return $membership->end; }
function get_post_status($id) { return $GLOBALS['bookings'][$id]['post_status'] ?? false; }
function get_post_meta($id, $key, $single) { return $GLOBALS['bookings'][$id][$key] ?? ''; }
function ttn_push_booking_snapshot($id) {
    $booking = $GLOBALS['bookings'][$id];
    return array('active' => $booking['active'], 'booking' => array(
        'booking_id' => $id, 'start_at' => gmdate(DATE_ATOM, $booking['start']), 'bay' => 'Bay 1',
    ));
}
function wp_timezone() { return new DateTimeZone('UTC'); }
function wp_next_scheduled($hook, $args = array()) { return $GLOBALS['events'][serialize(array($hook, $args))] ?? false; }
function wp_schedule_single_event($time, $hook, $args, $error) {
    $GLOBALS['events'][serialize(array($hook, $args))] = $time;
    return true;
}
function get_posts($args) { return array_keys($GLOBALS['bookings']); }
function rest_ensure_response($data) { return $data; }

$plugin = dirname(__DIR__, 3) . '/plugins/tee-time-nexus-bookings/inc/';
$membership = (object) array('status' => 'active', 'payment_status' => 'paid', 'end' => time() + HOUR_IN_SECONDS);
require $plugin . 'ttn-sms-messages.php';
require $plugin . 'class-ttn-sms-service.php';

ttn_sms_service_send(7, 'account:7', ttn_sms_text_account_confirmation());
ttn_sms_service_send(7, 'account:7', ttn_sms_text_account_confirmation());
check_service(count($sends) === 1 && strpos($sends[0][1], 'account has been created') !== false, 'Account events send once.');
update_user_meta(7, 'phone_number', '9805550102');
ttn_sms_service_send(7, 'changed-phone', 'Message');
check_service(count($sends) === 1, 'A changed phone cannot reuse the previous consent.');
update_user_meta(7, 'sms_opt_in', '0');
update_user_meta(7, 'sms_opt_in', '1');
ttn_sms_service_send(7, 'new-consent', 'Message');
check_service(count($sends) === 2 && $sends[1][0] === '+19805550102', 'Re-enrollment binds the new number.');
update_user_meta(7, 'sms_opt_in', '0');
ttn_sms_service_send(7, 'opted-out-event', 'Message');
update_user_meta(7, 'sms_opt_in', '1');
ttn_sms_service_send(7, 'opted-out-event', 'Message');
check_service(count($sends) === 2, 'An opted-out event cannot be replayed after opting in.');

$result = new WP_Error('ttn_twilio_request', 'network failure');
ttn_sms_service_send(7, 'uncertain', 'Message');
$result = 'SM' . str_repeat('a', 32);
ttn_sms_service_send(7, 'uncertain', 'Message');
check_service(count($sends) === 3 && $options['ttn_service_sms_' . hash('sha256', 'uncertain')]['status'] === 'unknown', 'Unknown outcomes are not retried.');

$start = time() + HOUR_IN_SECONDS + 120;
$bookings[10] = array('post_status' => 'publish', 'active' => true, 'start' => $start, 'ttn_booking_user_id' => 7, 'ttn_booking_phone' => '9805550102');
ttn_sms_service_confirm_booking(10);
ttn_sms_service_confirm_booking(10);
check_service(count($sends) === 4 && count($events) === 2, 'Confirmed booking sends once and schedules both reminders.');
ttn_sms_service_booking_reminder(10, $start, HOUR_IN_SECONDS);
check_service(count($sends) === 4, 'A reminder cannot be sent early.');
$due_start = time() + HOUR_IN_SECONDS;
$bookings[10]['start'] = $due_start;
ttn_sms_service_booking_reminder(10, $start, HOUR_IN_SECONDS);
check_service(count($sends) === 4, 'Rescheduled bookings reject stale reminders.');
ttn_sms_service_booking_reminder(10, $due_start, HOUR_IN_SECONDS);
ttn_sms_service_booking_reminder(10, $due_start, HOUR_IN_SECONDS);
check_service(count($sends) === 5 && strpos($sends[4][1], '1-hour reminder') !== false, 'Due reminders send once.');
$bookings[10]['active'] = false;
ttn_sms_service_booking_reminder(10, time() + 15 * MINUTE_IN_SECONDS, 15 * MINUTE_IN_SECONDS);
$bookings[10]['active'] = true;
$bookings[10]['post_status'] = 'trash';
ttn_sms_service_booking_reminder(10, $due_start, HOUR_IN_SECONDS);
check_service(count($sends) === 5, 'Cancelled and trashed bookings do not send.');
$bookings[10]['post_status'] = 'publish';
$bookings[10]['start'] = time() + HOUR_IN_SECONDS - 301;
ttn_sms_service_booking_reminder(10, $bookings[10]['start'], HOUR_IN_SECONDS);
check_service(count($sends) === 5, 'Reminders more than five minutes late are skipped.');
$bookings[10]['start'] = time() + 15 * MINUTE_IN_SECONDS;
ttn_sms_service_booking_reminder(10, $bookings[10]['start'], 15 * MINUTE_IN_SECONDS);
check_service(count($sends) === 6 && strpos($sends[5][1], '15-minute reminder') !== false, 'The 15-minute reminder sends when due.');
$bookings[11] = array('post_status' => 'publish', 'active' => true, 'start' => time() + 7200, 'ttn_booking_user_id' => 7, 'ttn_booking_phone' => '9805550102');
ttn_sms_service_scan_bookings();
check_service(wp_next_scheduled('ttn_sms_service_booking_reminder', array(11, $bookings[11]['start'], HOUR_IN_SECONDS)) !== false, 'Existing future bookings are scanned and scheduled.');

ttn_sms_service_membership(7, 'order:8', 'signup', 'PAR');
ttn_sms_service_membership(7, 'order:8', 'signup', 'PAR');
check_service(count($sends) === 7 && strpos($sends[6][1], 'PAR membership is confirmed') !== false, 'Membership confirmation is centralized and deduplicated.');
check_service(is_wp_error(ttn_sms_service_membership(7, 'bad', 'invalid')), 'Unknown membership messages fail explicitly.');

$event = array('uuid' => 'd7cf0237-a492-4e5d-b20c-f58fc3ef4eff', 'type' => 'lock.unlock', 'success' => true, 'actor_type' => 'User', 'actor_id' => 42, 'object_type' => 'Lock', 'object_id' => 4, 'organization_id' => 3, 'created_at' => gmdate(DATE_ATOM));
check_service(is_wp_error(ttn_sms_service_kisi_webhook(new Request($event, false))), 'Invalid signatures are rejected.');
ttn_sms_service_kisi_webhook(new Request($event));
ttn_sms_service_kisi_webhook(new Request($event));
check_service(count($sends) === 8 && strpos($sends[7][1], 'unlocked the entrance') !== false, 'Signed unlocks send exactly once.');
$event['uuid'] = 'a7cf0237-a492-4e5d-b20c-f58fc3ef4eff';
$event['object_id'] = 5;
ttn_sms_service_kisi_webhook(new Request($event));
$event['object_id'] = 4;
$event['created_at'] = gmdate(DATE_ATOM, time() - 301);
ttn_sms_service_kisi_webhook(new Request($event));
$event['created_at'] = gmdate(DATE_ATOM);
$membership->status = 'cancelled';
ttn_sms_service_kisi_webhook(new Request($event));
check_service(count($sends) === 8, 'Wrong doors, stale events, and nonmembers are ignored.');

echo "Twilio service tests passed.\n";
