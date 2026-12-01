<?php

if (PHP_SAPI !== 'cli') {
    exit;
}

define('ABSPATH', __DIR__);
define('TTN_TWILIO_ACCOUNT_SID', 'AC' . str_repeat('a', 32));
define('TTN_TWILIO_AUTH_TOKEN', 'test-token');
define('TTN_TWILIO_FROM_NUMBER', '+15555550123');

class WP_Error {
    public $code;
    private $message;
    public function __construct($code, $message) {
        $this->code = $code;
        $this->message = $message;
    }
    public function get_error_message() {
        return $this->message;
    }
}

function is_wp_error($value) { return $value instanceof WP_Error; }
function add_action($hook, $callback) {}
function wp_remote_post($url, $args) {
    $GLOBALS['request'] = array($url, $args);
    return $GLOBALS['response'];
}
function wp_remote_retrieve_response_code($response) { return $response['status']; }
function wp_remote_retrieve_body($response) { return $response['body']; }

require dirname(__DIR__, 3) . '/plugins/tee-time-nexus-bookings/inc/class-ttn-twilio.php';

function check_twilio($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$response = array('status' => 201, 'body' => json_encode(array('sid' => 'SM' . str_repeat('b', 32))));
$request = null;
check_twilio(is_wp_error(ttn_twilio_send_test_message('555-1234')), 'Invalid numbers must be rejected.');
check_twilio($request === null, 'Invalid numbers must not be sent.');
check_twilio(ttn_twilio_send_test_message('+15555550124') === 'SM' . str_repeat('b', 32), 'Accepted message should return its SID.');
check_twilio($request[1]['body']['From'] === TTN_TWILIO_FROM_NUMBER && $request[1]['body']['To'] === '+15555550124', 'Sender and destination must be passed to Twilio.');
check_twilio($request[1]['headers']['Authorization'] === 'Basic ' . base64_encode(TTN_TWILIO_ACCOUNT_SID . ':' . TTN_TWILIO_AUTH_TOKEN), 'Request must authenticate with configured credentials.');

$response = array('status' => 400, 'body' => '{"code":21610,"message":"blocked"}');
$result = ttn_twilio_send_test_message('+15555550124');
check_twilio(is_wp_error($result) && strpos($result->get_error_message(), '21610') !== false, 'Twilio errors must be surfaced.');
$response = array('status' => 201, 'body' => '{}');
check_twilio(is_wp_error(ttn_twilio_send_test_message('+15555550124')), 'Unexpected success responses must not be reported as accepted.');
$response = new WP_Error('network', 'connection failed');
check_twilio(is_wp_error(ttn_twilio_send_test_message('+15555550124')), 'Network errors must be surfaced.');
echo "Twilio connection tests passed.\n";
