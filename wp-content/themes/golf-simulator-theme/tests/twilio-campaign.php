<?php

if (PHP_SAPI !== 'cli') {
    exit;
}

define('ABSPATH', __DIR__);

class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct($code, $message, $data = null) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

$meta = array(
    1 => array('phone_number' => '(980) 555-0101', 'promo_opt_in' => '1'),
    2 => array('phone_number' => '+19805550101', 'promo_opt_in' => '1'),
    3 => array('phone_number' => '9805550102', 'promo_opt_in' => '1'),
    4 => array('phone_number' => 'invalid', 'promo_opt_in' => '1'),
    5 => array('phone_number' => '+19805550103', 'promo_opt_in' => '0'),
);
$options = array();
$scheduled = false;
$schedule_error = false;
$sends = array();
$send_result = 'SM' . str_repeat('a', 32);
$uuid = 0;

function is_wp_error($value) { return $value instanceof WP_Error; }
function add_action($hook, $callback) {}
function add_filter($hook, $callback, $priority = 10, $args = 1) {}
function get_page_by_path($slug) { return (object) array('post_status' => 'publish'); }
function get_permalink($page) { return 'https://example.test/sms-terms/'; }
function get_users($args) {
    if (isset($args['include'])) {
        return array_map(function ($id) {
            return (object) array(
                'ID' => $id,
                'display_name' => $id === 1 ? '<Customer One>' : 'Customer ' . $id,
                'user_email' => 'customer' . $id . '@example.test',
            );
        }, array_values(array_filter($args['include'], function ($id) { return isset($GLOBALS['meta'][$id]); })));
    }
    $users = array();
    foreach ($GLOBALS['meta'] as $id => $values) {
        if (($values[$args['meta_key']] ?? '') === $args['meta_value']) {
            $users[] = $id;
        }
    }
    return $users;
}
function get_userdata($id) { return isset($GLOBALS['meta'][$id]) ? (object) array('ID' => $id) : false; }
function get_user_meta($id, $key, $single) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function update_user_meta($id, $key, $value) {
    ttn_sms_campaign_bind_phone(null, $id, $key, $value);
    $GLOBALS['meta'][$id][$key] = $value;
}
function get_option($key) { return $GLOBALS['options'][$key] ?? false; }
function add_option($key, $value, $deprecated = '', $autoload = 'yes') {
    if (array_key_exists($key, $GLOBALS['options'])) { return false; }
    $GLOBALS['options'][$key] = $value;
    return true;
}
function update_option($key, $value, $autoload = null) {
    if (($GLOBALS['options'][$key] ?? null) === $value) { return false; }
    $GLOBALS['options'][$key] = $value;
    return true;
}
function delete_option($key) { unset($GLOBALS['options'][$key]); }
function wp_generate_uuid4() { return 'test-' . ++$GLOBALS['uuid']; }
function wp_next_scheduled($hook) { return $GLOBALS['scheduled']; }
function wp_schedule_single_event($timestamp, $hook, $args, $error) {
    if ($GLOBALS['schedule_error']) { return new WP_Error('cron', 'Cron unavailable.'); }
    $GLOBALS['scheduled'] = true;
    return true;
}
function ttn_twilio_send_message($phone, $body) {
    $GLOBALS['sends'][] = array($phone, $body);
    return $GLOBALS['send_result'];
}
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return esc_html($value); }

require dirname(__DIR__, 3) . '/plugins/tee-time-nexus-bookings/inc/class-ttn-sms-campaigns.php';

function check_campaign($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}
function run_campaign_tick() {
    $GLOBALS['scheduled'] = false;
    ttn_sms_campaign_tick();
}

$audience = ttn_sms_campaign_recipients();
check_campaign(count($audience['recipients']) === 2 && $audience['invalid'] === 1, 'Only opted-in valid unique numbers belong in the audience.');
check_campaign(count($audience['recipients']['+19805550101']) === 2, 'The same phone must receive only one message.');
$selected = ttn_sms_campaign_select_audience($audience, array('+19805550101', '+19805550101'));
check_campaign(count($selected['recipients']) === 1 && count($selected['recipients']['+19805550101']) === 2, 'Only selected phone numbers should enter the campaign, with duplicates grouped.');
check_campaign(is_wp_error(ttn_sms_campaign_select_audience($audience, array())), 'Empty selections must be rejected.');
check_campaign(is_wp_error(ttn_sms_campaign_select_audience($audience, array('+19805550103'))), 'Opted-out or stale numbers must be rejected, even if submitted directly.');
check_campaign(is_wp_error(ttn_sms_campaign_select_audience($audience, array(array('invalid')))), 'Malformed selections must be rejected.');
check_campaign(is_wp_error(ttn_sms_campaign_requested_numbers(array('recipient_numbers' => array('+19805550101')))), 'Truncated forms must be rejected.');
check_campaign(is_wp_error(ttn_sms_campaign_requested_numbers(array('recipient_submission_complete' => '1', 'recipient_numbers_json' => '{"phone":"+19805550101"}'))), 'JSON objects must not be accepted as selections.');
check_campaign(ttn_sms_campaign_requested_numbers(array('recipient_submission_complete' => '1', 'recipient_numbers_json' => '["+19805550101"]')) === array('+19805550101'), 'JavaScript selections must be read exactly.');
check_campaign(ttn_sms_campaign_requested_numbers(array('recipient_submission_complete' => '1', 'recipient_numbers' => array('+19805550102'))) === array('+19805550102'), 'The form must also work without JavaScript.');
$many_numbers = array_map(function ($number) { return '+1' . $number; }, range(1000000000, 1000001499));
check_campaign(ttn_sms_campaign_requested_numbers(array('recipient_submission_complete' => '1', 'recipient_numbers_json' => json_encode($many_numbers))) === $many_numbers, 'Large JavaScript selections must not be truncated by form-field limits.');
ob_start();
ttn_sms_campaign_render_recipients($audience['recipients'], array('+19805550101'), true);
$table = ob_get_clean();
check_campaign(strpos($table, '&lt;Customer One&gt;') !== false && strpos($table, '<Customer One>') === false, 'Customer names must be escaped in the list.');
check_campaign(strpos($table, 'customer1@example.test') !== false && strpos($table, '+19805550101') !== false && strpos($table, ' checked') !== false, 'Recipient rows must show email and phone and preserve selections.');
ob_start();
ttn_sms_campaign_render_recipients($selected['recipients'], array(), false);
$preview_table = ob_get_clean();
check_campaign(strpos($preview_table, 'customer1@example.test') !== false && strpos($preview_table, 'customer3@example.test') === false && strpos($preview_table, 'checkbox') === false, 'Preview must show only the selected recipients without editable checkboxes.');
$meta[6] = array('phone_number' => '9805550101', 'promo_opt_in' => '0');
$shared = ttn_sms_campaign_recipients();
check_campaign(!isset($shared['recipients']['+19805550101']) && $shared['suppressed'] === 1, 'A shared number must be suppressed when an account opts out.');
unset($meta[6]);
check_campaign(is_wp_error(ttn_sms_campaign_body(' ')), 'Empty campaigns must be rejected.');
check_campaign(is_wp_error(ttn_sms_campaign_body(str_repeat('x', 1600))), 'The full message must respect the Twilio length limit.');
check_campaign(ttn_sms_campaign_start('Weekend offer', $audience) === 2, 'The confirmed audience should be queued.');
run_campaign_tick();
check_campaign(count($sends) === 1 && $sends[0][0] === '+19805550101', 'A duplicate number should be sent once.');
check_campaign($sends[0][1] === 'Tee Time Nexus: Weekend offer Reply STOP to opt out.', 'Campaign messages must identify the sender and opt-out.');
$meta[3]['promo_opt_in'] = '0';
run_campaign_tick();
run_campaign_tick();
$job = get_option('ttn_sms_campaign');
check_campaign($job['status'] === 'complete' && $job['accepted'] === 1 && $job['skipped'] === 1, 'An opt-out after preview must be skipped before sending.');
check_campaign(!isset($job['queue']) && !isset($job['phones']), 'Completed campaigns must not retain the recipient queue.');

update_user_meta(1, 'phone_number', '9805550199');
check_campaign(get_user_meta(1, '_ttn_promo_sms_phone', true) === '+19805550101', 'Changing a legacy opted-in number must preserve the prior number.');
check_campaign(!ttn_sms_campaign_is_eligible('+19805550199', array(1)), 'A changed number must not inherit the previous number’s consent.');
update_user_meta(1, 'promo_opt_in', '0');
update_user_meta(1, 'promo_opt_in', '1');
check_campaign(ttn_sms_campaign_is_eligible('+19805550199', array(1)), 'A fresh opt-in must bind the current number.');

$meta[2]['promo_opt_in'] = '0';
$meta[4]['promo_opt_in'] = '0';
$send_result = new WP_Error('ttn_twilio_request', 'Connection failed.');
$audience = ttn_sms_campaign_recipients();
check_campaign(ttn_sms_campaign_start('Another offer', $audience) === 1, 'The next campaign should be queued.');
run_campaign_tick();
run_campaign_tick();
$job = get_option('ttn_sms_campaign');
check_campaign($job['unknown'] === 1 && $job['accepted'] === 0, 'Uncertain network results must be recorded as unknown.');
check_campaign(count($sends) === 2, 'An uncertain send must not be retried automatically.');

$send_result = new WP_Error('ttn_twilio_configuration', 'Missing credentials.');
$audience = ttn_sms_campaign_recipients();
check_campaign(ttn_sms_campaign_start('Configuration check', $audience) === 1, 'Another campaign should be queued.');
run_campaign_tick();
$job = get_option('ttn_sms_campaign');
check_campaign($job['status'] === 'paused' && $job['index'] === 0 && $job['failed'] === 0, 'A configuration error must pause without losing the recipient.');
$meta[6] = array('phone_number' => '+19805550199', 'promo_opt_in' => '0');
$job['status'] = 'running';
update_option('ttn_sms_campaign', $job, false);
$send_result = 'SM' . str_repeat('b', 32);
run_campaign_tick();
run_campaign_tick();
$job = get_option('ttn_sms_campaign');
check_campaign($job['skipped'] === 1 && count($sends) === 3, 'A new shared-number opt-out must prevent the queued send.');
unset($meta[6]);

$audience = ttn_sms_campaign_recipients();
check_campaign(ttn_sms_campaign_start('Interrupted send', $audience) === 1, 'An interrupted campaign should be queued.');
$job = get_option('ttn_sms_campaign');
$job['index'] = 1;
$job['inflight'] = true;
update_option('ttn_sms_campaign', $job, false);
run_campaign_tick();
$job = get_option('ttn_sms_campaign');
check_campaign($job['unknown'] === 1 && $job['status'] === 'complete' && count($sends) === 3, 'Interrupted sends must remain unknown and must not be retried.');

$send_result = new WP_Error('ttn_twilio_api', 'Twilio server error.', array('http_status' => 500));
check_campaign(ttn_sms_campaign_start('Server error', ttn_sms_campaign_recipients()) === 1, 'A server-error campaign should be queued.');
run_campaign_tick();
run_campaign_tick();
check_campaign(get_option('ttn_sms_campaign')['unknown'] === 1, 'Twilio server errors must be treated as uncertain outcomes.');

$send_result = new WP_Error('ttn_twilio_api', 'Opted out.', array('http_status' => 400, 'twilio_code' => 21610));
check_campaign(ttn_sms_campaign_start('Blocked number', ttn_sms_campaign_recipients()) === 1, 'A blocked-number campaign should be queued.');
run_campaign_tick();
run_campaign_tick();
check_campaign(get_option('ttn_sms_campaign')['failed'] === 1, 'Twilio opt-out rejections must be reported as failures.');

$meta[7] = array('phone_number' => '+19805550107', 'promo_opt_in' => '1');
$send_result = 'SM' . str_repeat('c', 32);
$audience = ttn_sms_campaign_recipients();
$chosen = ttn_sms_campaign_select_audience($audience, array('+19805550107'));
$send_count = count($sends);
check_campaign(ttn_sms_campaign_start('Selected recipient only', $chosen) === 1, 'Only the chosen recipient should be queued.');
run_campaign_tick();
run_campaign_tick();
check_campaign(count($sends) === $send_count + 1 && end($sends)[0] === '+19805550107', 'Unselected opted-in customers must not receive the campaign.');

$scheduled = false;
$schedule_error = true;
$result = ttn_sms_campaign_start('Cron failure', ttn_sms_campaign_recipients());
check_campaign(is_wp_error($result) && get_option('ttn_sms_campaign')['status'] === 'paused', 'A scheduling failure must pause and surface the error.');
echo "Twilio campaign tests passed.\n";
