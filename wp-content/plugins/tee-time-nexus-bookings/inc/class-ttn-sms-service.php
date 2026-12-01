<?php

if (!defined('ABSPATH')) {
    exit;
}

function ttn_sms_service_bind_phone($check, $user_id, $meta_key, $meta_value) {
    if ($check !== null) {
        return $check;
    }
    if ($meta_key === 'phone_number' && get_user_meta($user_id, 'sms_opt_in', true) === '1') {
        $previous = ttn_sms_campaign_phone((string) get_user_meta($user_id, 'phone_number', true));
        $next = ttn_sms_campaign_phone((string) $meta_value);
        if ($previous !== $next && get_user_meta($user_id, '_ttn_service_sms_phone', true) === '') {
            update_user_meta($user_id, '_ttn_service_sms_phone', $previous ?: 'unverified');
        }
    }
    if ($meta_key === 'sms_opt_in' && (string) $meta_value === '1'
        && get_user_meta($user_id, 'sms_opt_in', true) !== '1') {
        $phone = ttn_sms_campaign_phone((string) get_user_meta($user_id, 'phone_number', true));
        update_user_meta($user_id, '_ttn_service_sms_phone', $phone ?: 'unverified');
    }
    return $check;
}
add_filter('add_user_metadata', 'ttn_sms_service_bind_phone', 10, 4);
add_filter('update_user_metadata', 'ttn_sms_service_bind_phone', 10, 4);

function ttn_sms_service_error($event, $message) {
    $notice = array('event' => $event, 'message' => $message, 'time' => time());
    if (!update_option('ttn_sms_service_last_error', $notice, false) && get_option('ttn_sms_service_last_error') !== $notice) {
        error_log('[TTN SMS] Could not save the service SMS error notice.');
    }
    error_log('[TTN SMS] ' . $event . ': ' . $message);
}

function ttn_sms_service_recipient($user_id, $expected_phone = null) {
    if (!$user_id || !get_userdata($user_id) || get_user_meta($user_id, 'sms_opt_in', true) !== '1') {
        return '';
    }
    $phone = ttn_sms_campaign_phone((string) get_user_meta($user_id, 'phone_number', true));
    $bound = get_user_meta($user_id, '_ttn_service_sms_phone', true);
    if (!$phone || ($bound !== '' && $bound !== $phone)) {
        return new WP_Error('ttn_sms_service_phone', 'The opted-in account has an invalid or changed phone number.');
    }
    if ($expected_phone !== null && ttn_sms_campaign_phone((string) $expected_phone) !== $phone) {
        return new WP_Error('ttn_sms_service_booking_phone', 'The booking phone does not match the opted-in account phone.');
    }
    return $phone;
}

function ttn_sms_service_send($user_id, $event, $message, $expected_phone = null) {
    $key = 'ttn_service_sms_' . hash('sha256', $event);
    $record = array('status' => 'sending', 'time' => time());
    if (!add_option($key, $record, '', 'no')) {
        if (get_option($key) !== false) {
            return 'duplicate';
        }
        $error = new WP_Error('ttn_sms_service_storage', 'Could not record the SMS event; the message was not sent.');
        ttn_sms_service_error($event, $error->get_error_message());
        return $error;
    }

    $phone = ttn_sms_service_recipient($user_id, $expected_phone);
    if (is_wp_error($phone) || $phone === '') {
        $record['status'] = 'skipped';
        if (!update_option($key, $record, false)) {
            ttn_sms_service_error($event, 'Could not save the skipped SMS result.');
        }
        if (is_wp_error($phone)) {
            ttn_sms_service_error($event, $phone->get_error_message());
        }
        return is_wp_error($phone) ? $phone : 'not_opted_in';
    }
    $current = ttn_sms_service_recipient($user_id, $expected_phone);
    if (is_wp_error($current) || $current !== $phone) {
        $record['status'] = 'skipped';
        if (!update_option($key, $record, false)) {
            ttn_sms_service_error($event, 'Could not save the skipped SMS result.');
        }
        if (is_wp_error($current)) {
            ttn_sms_service_error($event, $current->get_error_message());
        }
        return 'skipped';
    }
    $result = ttn_twilio_send_message($phone, $message);
    if (is_wp_error($result)) {
        $data = $result->get_error_data();
        $status = is_array($data) && isset($data['http_status']) ? (int) $data['http_status'] : 0;
        $record['status'] = in_array($result->get_error_code(), array('ttn_twilio_request', 'ttn_twilio_response'), true)
            || ($result->get_error_code() === 'ttn_twilio_api' && ($status === 408 || $status >= 500)) ? 'unknown' : 'failed';
        $message = $result->get_error_code() === 'ttn_twilio_request'
            ? 'The Twilio request failed; its outcome is unknown. Check Twilio logs before retrying.'
            : $result->get_error_message();
        ttn_sms_service_error($event, $message);
    } else {
        $record['status'] = 'accepted';
        $record['sid'] = $result;
    }
    if (!update_option($key, $record, false)) {
        ttn_sms_service_error($event, 'Could not save the SMS result. Check Twilio message logs before retrying.');
    }
    return $result;
}

function ttn_sms_service_new_user($user_id) {
    $GLOBALS['ttn_sms_service_new_users'][(int) $user_id] = true;
}
add_action('user_register', 'ttn_sms_service_new_user', 20, 1);

function ttn_sms_service_confirm_new_users() {
    $users = $GLOBALS['ttn_sms_service_new_users'] ?? array();
    $GLOBALS['ttn_sms_service_new_users'] = array();
    foreach (array_keys($users) as $user_id) {
        ttn_sms_service_send($user_id, 'account:' . $user_id, ttn_sms_text_account_confirmation());
    }
}
add_action('shutdown', 'ttn_sms_service_confirm_new_users', 20);

function ttn_sms_service_booking($booking_id) {
    if (!function_exists('ttn_push_booking_snapshot') || get_post_status($booking_id) !== 'publish') {
        return false;
    }
    $snapshot = ttn_push_booking_snapshot($booking_id);
    if (empty($snapshot['active']) || empty($snapshot['booking'])) {
        return false;
    }
    $booking = $snapshot['booking'];
    $user_id = (int) get_post_meta($booking_id, 'ttn_booking_user_id', true);
    $phone = (string) get_post_meta($booking_id, 'ttn_booking_phone', true);
    if (!$user_id || !$phone) {
        return false;
    }
    $booking['customer_id'] = $user_id;
    $booking['phone'] = $phone;
    return $booking;
}

function ttn_sms_service_booking_details($booking) {
    $start = new DateTimeImmutable($booking['start_at']);
    $start = $start->setTimezone(wp_timezone());
    return array(
        'reference' => 'TTN-' . str_pad((string) $booking['booking_id'], 6, '0', STR_PAD_LEFT),
        'date' => $start->format('M j, Y'),
        'time' => $start->format('g:i A'),
        'bay' => $booking['bay'],
        'timestamp' => $start->getTimestamp(),
    );
}

function ttn_sms_service_confirm_booking($booking_id) {
    $booking = ttn_sms_service_booking($booking_id);
    if (!$booking) {
        return;
    }
    $details = ttn_sms_service_booking_details($booking);
    ttn_sms_service_send(
        $booking['customer_id'],
        'booking-confirmation:' . $booking_id,
        ttn_sms_text_booking_confirmation($details['reference'], $details['date'], $details['time'], $details['bay']),
        $booking['phone']
    );
    ttn_sms_service_schedule_booking($booking_id);
}

function ttn_sms_service_schedule_booking($booking_id) {
    $booking = ttn_sms_service_booking($booking_id);
    if (!$booking) {
        return;
    }
    $details = ttn_sms_service_booking_details($booking);
    foreach (array(HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS) as $lead) {
        $when = $details['timestamp'] - $lead;
        $args = array((int) $booking_id, $details['timestamp'], $lead);
        if ($when <= time() || wp_next_scheduled('ttn_sms_service_booking_reminder', $args)) {
            continue;
        }
        $scheduled = wp_schedule_single_event($when, 'ttn_sms_service_booking_reminder', $args, true);
        if (is_wp_error($scheduled) || $scheduled === false) {
            if (!wp_next_scheduled('ttn_sms_service_booking_reminder', $args)) {
                ttn_sms_service_error('booking-reminder:' . $booking_id, 'Could not schedule a booking reminder.');
            }
        }
    }
}

function ttn_sms_service_booking_reminder($booking_id, $start_timestamp, $lead) {
    if (!in_array((int) $lead, array(HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS), true)) {
        return;
    }
    $booking = ttn_sms_service_booking($booking_id);
    if (!$booking) {
        return;
    }
    $details = ttn_sms_service_booking_details($booking);
    $due = (int) $start_timestamp - (int) $lead;
    if ($details['timestamp'] !== (int) $start_timestamp || time() < $due || time() >= (int) $start_timestamp) {
        return;
    }
    if (time() > $due + 5 * MINUTE_IN_SECONDS) {
        ttn_sms_service_error('booking-reminder:' . $booking_id, 'A reminder was missed because WordPress cron ran late.');
        return;
    }
    ttn_sms_service_send(
        $booking['customer_id'],
        'booking-reminder:' . $booking_id . ':' . $start_timestamp . ':' . $lead,
        ttn_sms_text_booking_reminder($details['reference'], $details['date'], $details['time'], $details['bay'], $lead),
        $booking['phone']
    );
}
add_action('ttn_sms_service_booking_reminder', 'ttn_sms_service_booking_reminder', 10, 3);

function ttn_sms_service_scan_bookings() {
    $now = new DateTimeImmutable('now', wp_timezone());
    $ids = get_posts(array(
        'post_type' => 'ttn_booking',
        'post_status' => 'publish',
        'posts_per_page' => -1,
        'fields' => 'ids',
        'meta_query' => array(
            array('key' => 'ttn_booking_date', 'value' => $now->format('Y-m-d'), 'compare' => '>=', 'type' => 'DATE'),
            array('key' => 'ttn_booking_date', 'value' => $now->modify('+2 days')->format('Y-m-d'), 'compare' => '<=', 'type' => 'DATE'),
        ),
    ));
    foreach ($ids as $booking_id) {
        ttn_sms_service_schedule_booking((int) $booking_id);
    }
}
add_action('ttn_sms_service_scan_bookings', 'ttn_sms_service_scan_bookings');

function ttn_sms_service_setup_cron() {
    if (!wp_next_scheduled('ttn_sms_service_scan_bookings')) {
        $scheduled = wp_schedule_event(time() + MINUTE_IN_SECONDS, 'hourly', 'ttn_sms_service_scan_bookings', array(), true);
        if ((is_wp_error($scheduled) || $scheduled === false) && !wp_next_scheduled('ttn_sms_service_scan_bookings')) {
            ttn_sms_service_error('booking-reminders', 'Could not schedule the booking reminder scanner.');
        }
    }
}
add_action('init', 'ttn_sms_service_setup_cron', 20);

function ttn_sms_service_membership($user_id, $event, $type, $package = '', $date = '') {
    $message = ttn_sms_text_membership_update($type, $package, $date);
    if ($message === '') {
        $error = new WP_Error('ttn_sms_membership_type', 'Unknown membership SMS type.');
        ttn_sms_service_error('membership:' . $user_id, $error->get_error_message());
        return $error;
    }
    return ttn_sms_service_send((int) $user_id, 'membership:' . $user_id . ':' . $event, $message);
}

function ttn_sms_service_kisi_webhook($request) {
    if (!defined('TTN_KISI_SMS_WEBHOOK_SECRET') || !is_string(TTN_KISI_SMS_WEBHOOK_SECRET)
        || strlen(TTN_KISI_SMS_WEBHOOK_SECRET) < 32 || !defined('TTN_KISI_ENTRANCE_LOCK_ID')
        || !defined('TTN_KISI_ORGANIZATION_ID') || (int) TTN_KISI_ENTRANCE_LOCK_ID <= 0
        || (int) TTN_KISI_ORGANIZATION_ID <= 0) {
        return new WP_Error('ttn_sms_kisi_config', 'Kisi SMS webhook is not configured.', array('status' => 503));
    }
    $body = $request->get_body();
    $signature = (string) $request->get_header('x-signature');
    $hex = hash_hmac('sha256', $body, TTN_KISI_SMS_WEBHOOK_SECRET);
    $base64 = base64_encode(hash_hmac('sha256', $body, TTN_KISI_SMS_WEBHOOK_SECRET, true));
    if (!hash_equals($hex, $signature) && !hash_equals($base64, $signature)) {
        return new WP_Error('ttn_sms_kisi_signature', 'Invalid webhook signature.', array('status' => 403));
    }
    $event = json_decode($body, true);
    if (!is_array($event) || !isset($event['uuid'], $event['type'], $event['created_at'])
        || !is_string($event['uuid']) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $event['uuid'])) {
        return new WP_Error('ttn_sms_kisi_event', 'Invalid webhook event.', array('status' => 400));
    }
    if ($event['type'] !== 'lock.unlock' || ($event['success'] ?? null) !== true
        || ($event['actor_type'] ?? '') !== 'User' || ($event['object_type'] ?? '') !== 'Lock'
        || (int) ($event['object_id'] ?? 0) !== (int) TTN_KISI_ENTRANCE_LOCK_ID
        || (int) ($event['organization_id'] ?? 0) !== (int) TTN_KISI_ORGANIZATION_ID
        || (int) ($event['actor_id'] ?? 0) <= 0) {
        return rest_ensure_response(array('status' => 'ignored'));
    }
    $occurred = is_string($event['created_at']) ? strtotime($event['created_at']) : false;
    if (!$occurred || $occurred < time() - 5 * MINUTE_IN_SECONDS || $occurred > time() + MINUTE_IN_SECONDS) {
        ttn_sms_service_error('door-unlock:' . $event['uuid'], 'The Kisi unlock event arrived outside the allowed time window.');
        return rest_ensure_response(array('status' => 'ignored'));
    }
    $users = get_users(array(
        'meta_key' => 'ttn_kisi_user_id',
        'meta_value' => (string) (int) $event['actor_id'],
        'fields' => 'ID',
        'number' => 2,
    ));
    if (count($users) !== 1) {
        ttn_sms_service_error('door-unlock:' . $event['uuid'], 'The Kisi user did not map to exactly one account.');
        return rest_ensure_response(array('status' => 'ignored'));
    }
    if (!function_exists('golf_simulator_theme_get_user_membership_record') || !function_exists('golf_simulator_theme_membership_period_end')) {
        ttn_sms_service_error('door-unlock:' . $event['uuid'], 'Membership verification is unavailable.');
        return rest_ensure_response(array('status' => 'ignored'));
    }
    $membership = golf_simulator_theme_get_user_membership_record((int) $users[0], false);
    if (!$membership || $membership->status !== 'active' || $membership->payment_status !== 'paid'
        || golf_simulator_theme_membership_period_end($membership) <= time()) {
        return rest_ensure_response(array('status' => 'ignored'));
    }
    $result = ttn_sms_service_send((int) $users[0], 'door-unlock:' . strtolower($event['uuid']), ttn_sms_text_door_unlocked());
    return rest_ensure_response(array('status' => is_wp_error($result) ? 'failed' : 'processed'));
}

function ttn_sms_service_register_routes() {
    register_rest_route('ttn/v1', '/kisi-sms-unlock', array(
        'methods' => 'POST',
        'permission_callback' => '__return_true',
        'callback' => 'ttn_sms_service_kisi_webhook',
    ));
}
add_action('rest_api_init', 'ttn_sms_service_register_routes');
