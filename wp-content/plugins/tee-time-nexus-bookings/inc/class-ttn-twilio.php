<?php

if (!defined('ABSPATH')) {
    exit;
}

function ttn_twilio_send_test_message($to) {
    return ttn_twilio_send_message($to, 'Tee Time Nexus: This is a test message.');
}

function ttn_twilio_send_message($to, $message) {
    if (!defined('TTN_TWILIO_ACCOUNT_SID') || !defined('TTN_TWILIO_AUTH_TOKEN') || !defined('TTN_TWILIO_FROM_NUMBER')
        || !is_string(TTN_TWILIO_ACCOUNT_SID) || !preg_match('/^AC[0-9a-f]{32}$/i', TTN_TWILIO_ACCOUNT_SID)
        || !is_string(TTN_TWILIO_AUTH_TOKEN) || TTN_TWILIO_AUTH_TOKEN === ''
        || !is_string(TTN_TWILIO_FROM_NUMBER) || !preg_match('/^\+[1-9][0-9]{1,14}$/', TTN_TWILIO_FROM_NUMBER)) {
        return new WP_Error('ttn_twilio_configuration', 'Twilio credentials or sender number are missing or invalid.');
    }

    if (!is_string($to) || !preg_match('/^\+[1-9][0-9]{1,14}$/', $to)) {
        return new WP_Error('ttn_twilio_phone', 'Enter a destination number in international format, such as +15551234567.');
    }

    $response = wp_remote_post(
        'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode(TTN_TWILIO_ACCOUNT_SID) . '/Messages.json',
        array(
            'timeout' => 15,
            'headers' => array(
                'Authorization' => 'Basic ' . base64_encode(TTN_TWILIO_ACCOUNT_SID . ':' . TTN_TWILIO_AUTH_TOKEN),
            ),
            'body' => array(
                'From' => TTN_TWILIO_FROM_NUMBER,
                'To' => $to,
                'Body' => $message,
            ),
        )
    );

    if (is_wp_error($response)) {
        return new WP_Error('ttn_twilio_request', 'The Twilio request failed: ' . $response->get_error_message());
    }

    $status = wp_remote_retrieve_response_code($response);
    $body = json_decode(wp_remote_retrieve_body($response), true);
    if ($status < 200 || $status >= 300) {
        $code = is_array($body) && isset($body['code']) && is_numeric($body['code']) ? ' Twilio error code: ' . (int) $body['code'] . '.' : '';
        $twilio_code = is_array($body) && isset($body['code']) && is_numeric($body['code']) ? (int) $body['code'] : 0;
        return new WP_Error('ttn_twilio_api', 'Twilio returned HTTP ' . (int) $status . '.' . $code, array('twilio_code' => $twilio_code, 'http_status' => (int) $status));
    }

    if (!is_array($body) || empty($body['sid']) || !is_string($body['sid']) || !preg_match('/^SM[0-9a-f]{32}$/i', $body['sid'])) {
        return new WP_Error('ttn_twilio_response', 'Twilio returned an unexpected response. Check the Twilio message logs before retrying.');
    }

    return $body['sid'];
}

function ttn_twilio_admin_menu() {
    add_options_page('Twilio SMS', 'Twilio SMS', 'manage_options', 'ttn-twilio', 'ttn_twilio_admin_page');
}
add_action('admin_menu', 'ttn_twilio_admin_menu');

function ttn_twilio_admin_page() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to manage Twilio SMS.', 'tee-time-nexus-bookings'));
    }

    $result = get_transient('ttn_twilio_test_' . get_current_user_id());
    delete_transient('ttn_twilio_test_' . get_current_user_id());
    echo '<div class="wrap ttn-sms-admin"><h1>Twilio SMS</h1>';
    if (is_array($result) && isset($result['message'], $result['success'])) {
        echo '<div class="notice ' . ($result['success'] ? 'notice-success' : 'notice-error') . '"><p>' . esc_html($result['message']) . '</p></div>';
    }
    $service_error = get_option('ttn_sms_service_last_error');
    if (is_array($service_error) && isset($service_error['event'], $service_error['message'], $service_error['time'])) {
        echo '<div class="notice notice-warning"><p>' . esc_html('Latest automatic SMS issue (' . wp_date('Y-m-d H:i:s', (int) $service_error['time']) . '): ' . $service_error['event'] . ' — ' . $service_error['message']) . '</p></div>';
    }
    ttn_sms_render_campaign_page();
    echo '<h2>Send a test</h2>';
    echo '<p>Send a test only to a number you own or have permission to contact.</p>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    echo '<input type="hidden" name="action" value="ttn_twilio_send_test">';
    wp_nonce_field('ttn_twilio_send_test');
    echo '<label for="ttn-twilio-to">Destination number (international format)</label> ';
    echo '<input id="ttn-twilio-to" type="tel" name="to" placeholder="+15551234567" required> ';
    submit_button('Send test SMS', 'primary', 'submit', false);
    echo '</form></div>';
}

function ttn_twilio_handle_test() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to send a test message.', 'tee-time-nexus-bookings'));
    }
    check_admin_referer('ttn_twilio_send_test');

    $to = isset($_POST['to']) && is_string($_POST['to']) ? trim(wp_unslash($_POST['to'])) : '';
    $result = ttn_twilio_send_test_message($to);
    $message = is_wp_error($result)
        ? $result->get_error_message()
        : 'Twilio accepted the test message (' . $result . '). Delivery is not yet confirmed; check Twilio message logs.';
    set_transient('ttn_twilio_test_' . get_current_user_id(), array('success' => !is_wp_error($result), 'message' => $message), 60);
    wp_safe_redirect(admin_url('options-general.php?page=ttn-twilio'));
    exit;
}
add_action('admin_post_ttn_twilio_send_test', 'ttn_twilio_handle_test');
