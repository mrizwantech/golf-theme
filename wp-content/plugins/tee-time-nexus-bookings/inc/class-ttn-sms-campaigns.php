<?php

if (!defined('ABSPATH')) {
    exit;
}

function ttn_sms_campaign_terms_url() {
    $page = get_page_by_path('sms-terms');
    return $page && $page->post_status === 'publish' ? get_permalink($page) : '';
}

function ttn_sms_campaign_ensure_terms() {
    if (get_page_by_path('sms-terms')) {
        return ttn_sms_campaign_terms_url() ? true : new WP_Error('ttn_sms_terms', 'The existing SMS Terms page is not published.');
    }
    $content = '<h2>Account and booking text messages</h2>'
        . '<p>With your consent, Tee Time Nexus sends account, booking, membership, reminder and door-unlock texts. Message frequency varies. Message and data rates may apply.</p>'
        . '<h2>Promotional text messages</h2>'
        . '<p>With your consent, Tee Time Nexus sends promotional texts about offers and events. Consent is not a condition of purchase. Message frequency varies. Message and data rates may apply.</p>'
        . '<p>Reply STOP to unsubscribe or HELP for help. You can also update your communication preferences in your account, or contact sales@teetimenexus.com or +1 (980) 503-3288. If you previously replied STOP, reply START to the sending number to re-enable messages.</p>'
        . '<p>Carriers are not liable for delayed or undelivered messages. See our <a href="' . esc_url(home_url('/privacy-policy/')) . '">Privacy Policy</a> for information about our privacy practices.</p>';
    $page = wp_insert_post(array(
        'post_title' => 'SMS Terms',
        'post_name' => 'sms-terms',
        'post_status' => 'publish',
        'post_type' => 'page',
        'post_content' => $content,
    ), true);
    if (is_wp_error($page)) {
        return $page;
    }
    return $page ? true : new WP_Error('ttn_sms_terms', 'Could not create the SMS Terms page.');
}

function ttn_sms_campaign_phone($phone) {
    if (!is_string($phone) || !preg_match('/^\+?[0-9\s().-]+$/', trim($phone))) {
        return '';
    }
    $phone = trim($phone);
    $international = strpos($phone, '+') === 0;
    $digits = preg_replace('/[^0-9]/', '', $phone);
    if (!$international && strlen($digits) === 10) {
        $digits = '1' . $digits;
    } elseif (!$international && (strlen($digits) !== 11 || $digits[0] !== '1')) {
        return '';
    }
    return preg_match('/^[1-9][0-9]{1,14}$/', $digits) ? '+' . $digits : '';
}

function ttn_sms_campaign_phone_is_consented($user_id, $phone) {
    $bound_phone = get_user_meta($user_id, '_ttn_promo_sms_phone', true);
    return $bound_phone === '' || $bound_phone === $phone;
}

function ttn_sms_campaign_bind_phone($check, $user_id, $meta_key, $meta_value) {
    if ($check !== null) {
        return $check;
    }
    if ($meta_key === 'phone_number' && get_user_meta($user_id, 'promo_opt_in', true) === '1') {
        $previous = ttn_sms_campaign_phone((string) get_user_meta($user_id, 'phone_number', true));
        $next = ttn_sms_campaign_phone((string) $meta_value);
        if ($previous !== $next && get_user_meta($user_id, '_ttn_promo_sms_phone', true) === '') {
            update_user_meta($user_id, '_ttn_promo_sms_phone', $previous ?: 'unverified');
        }
    }
    if ($meta_key === 'promo_opt_in' && (string) $meta_value === '1'
        && get_user_meta($user_id, 'promo_opt_in', true) !== '1') {
        $phone = ttn_sms_campaign_phone((string) get_user_meta($user_id, 'phone_number', true));
        update_user_meta($user_id, '_ttn_promo_sms_phone', $phone ?: 'unverified');
    }
    return $check;
}
add_filter('add_user_metadata', 'ttn_sms_campaign_bind_phone', 10, 4);
add_filter('update_user_metadata', 'ttn_sms_campaign_bind_phone', 10, 4);

function ttn_sms_campaign_recipients() {
    $recipients = array();
    $invalid = 0;
    $opted_out = array();
    $users = get_users(array('meta_key' => 'promo_opt_in', 'meta_value' => '0', 'fields' => 'ID'));
    foreach ($users as $user_id) {
        $phone = ttn_sms_campaign_phone((string) get_user_meta($user_id, 'phone_number', true));
        if ($phone) {
            $opted_out[$phone] = true;
        }
    }
    $users = get_users(array('meta_key' => 'promo_opt_in', 'meta_value' => '1', 'fields' => 'ID'));
    foreach ($users as $user_id) {
        $phone = ttn_sms_campaign_phone((string) get_user_meta($user_id, 'phone_number', true));
        if (!$phone || !ttn_sms_campaign_phone_is_consented($user_id, $phone)) {
            $invalid++;
            continue;
        }
        $recipients[$phone][] = (int) $user_id;
    }
    $suppressed = 0;
    foreach ($recipients as $phone => $user_ids) {
        if (isset($opted_out[$phone])) {
            unset($recipients[$phone]);
            $suppressed++;
        }
    }
    return array('recipients' => $recipients, 'invalid' => $invalid, 'suppressed' => $suppressed);
}

function ttn_sms_campaign_select_audience($audience, $selected) {
    if (!is_array($selected) || !$selected) {
        return new WP_Error('ttn_sms_selection', 'Select at least one recipient before previewing the campaign.');
    }

    $recipients = array();
    foreach ($selected as $phone) {
        if (!is_string($phone) || !isset($audience['recipients'][$phone])) {
            return new WP_Error('ttn_sms_selection_changed', 'A selected number is no longer eligible. Refresh the page and review your selection.');
        }
        $recipients[$phone] = $audience['recipients'][$phone];
    }
    $audience['recipients'] = $recipients;
    return $audience;
}

function ttn_sms_campaign_requested_numbers($post) {
    if (!isset($post['recipient_submission_complete']) || $post['recipient_submission_complete'] !== '1') {
        return new WP_Error('ttn_sms_selection_incomplete', 'The recipient selection was incomplete. Please try again or select fewer recipients.');
    }
    if (isset($post['recipient_numbers_json']) && is_string($post['recipient_numbers_json']) && $post['recipient_numbers_json'] !== '') {
        $selected = json_decode($post['recipient_numbers_json']);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($selected)) {
            return new WP_Error('ttn_sms_selection_invalid', 'The recipient selection could not be read. Please try again.');
        }
        return $selected;
    }
    if (!isset($post['recipient_numbers'])) {
        return array();
    }
    return is_array($post['recipient_numbers'])
        ? $post['recipient_numbers']
        : new WP_Error('ttn_sms_selection_invalid', 'The recipient selection could not be read. Please try again.');
}

function ttn_sms_campaign_is_eligible($phone, $user_ids) {
    $opted_out = get_users(array('meta_key' => 'promo_opt_in', 'meta_value' => '0', 'fields' => 'ID'));
    foreach ($opted_out as $user_id) {
        if (ttn_sms_campaign_phone((string) get_user_meta($user_id, 'phone_number', true)) === $phone) {
            return false;
        }
    }
    foreach ($user_ids as $user_id) {
        if (get_userdata($user_id)
            && get_user_meta($user_id, 'promo_opt_in', true) === '1'
            && ttn_sms_campaign_phone((string) get_user_meta($user_id, 'phone_number', true)) === $phone
            && ttn_sms_campaign_phone_is_consented($user_id, $phone)) {
            return true;
        }
    }
    return false;
}

function ttn_sms_campaign_schedule() {
    if (wp_next_scheduled('ttn_sms_campaign_tick')) {
        return true;
    }
    $scheduled = wp_schedule_single_event(time() + 15, 'ttn_sms_campaign_tick', array(), true);
    if (is_wp_error($scheduled)) {
        return $scheduled;
    }
    return $scheduled ? true : new WP_Error('ttn_sms_schedule', 'Could not schedule the campaign. Check WordPress cron.');
}

function ttn_sms_campaign_lock() {
    $token = time() . ':' . wp_generate_uuid4();
    if (add_option('ttn_sms_campaign_lock', $token, '', 'no')) {
        return $token;
    }

    $existing = get_option('ttn_sms_campaign_lock');
    if (is_string($existing) && (int) $existing < time() - 300) {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
            'ttn_sms_campaign_lock',
            $existing
        ));
        wp_cache_delete('ttn_sms_campaign_lock', 'options');
        if (add_option('ttn_sms_campaign_lock', $token, '', 'no')) {
            return $token;
        }
    }
    return false;
}

function ttn_sms_campaign_unlock($token) {
    if (get_option('ttn_sms_campaign_lock') === $token) {
        delete_option('ttn_sms_campaign_lock');
    }
}

function ttn_sms_campaign_body($message) {
    $message = trim($message);
    $body = 'Tee Time Nexus: ' . $message . ' Reply STOP to opt out.';
    $length = preg_match_all('/./us', $body);
    if ($message === '' || $length === false || $length > 1600) {
        return new WP_Error('ttn_sms_message', 'Enter a message of at most 1,600 characters including the sender and opt-out text.');
    }
    return $body;
}

function ttn_sms_campaign_start($message, $audience) {
    $body = ttn_sms_campaign_body($message);
    if (is_wp_error($body)) {
        return $body;
    }
    if (!ttn_sms_campaign_terms_url()) {
        return new WP_Error('ttn_sms_terms', 'The SMS Terms page must be published before sending a campaign.');
    }
    $lock = ttn_sms_campaign_lock();
    if (!$lock) {
        return new WP_Error('ttn_sms_busy', 'A campaign is being processed. Please try again.');
    }
    try {
        $current = get_option('ttn_sms_campaign');
        if (is_array($current) && in_array($current['status'], array('running', 'paused'), true)) {
            return new WP_Error('ttn_sms_running', 'A campaign is already running or paused.');
        }
        $recipients = $audience['recipients'];
        if (!$recipients) {
            return new WP_Error('ttn_sms_audience', 'There are no opted-in accounts with valid phone numbers.');
        }
        $job = array(
            'status' => 'running',
            'body' => $body,
            'queue' => $recipients,
            'phones' => array_keys($recipients),
            'index' => 0,
            'total' => count($recipients),
            'invalid' => $audience['invalid'],
            'suppressed' => $audience['suppressed'],
            'accepted' => 0,
            'failed' => 0,
            'skipped' => 0,
            'unknown' => 0,
            'inflight' => false,
            'errors' => array(),
            'updated' => time(),
        );
        if (!update_option('ttn_sms_campaign', $job, false)) {
            return new WP_Error('ttn_sms_storage', 'Could not save the campaign. No messages were sent.');
        }
        $scheduled = ttn_sms_campaign_schedule();
        if (is_wp_error($scheduled)) {
            $job['status'] = 'paused';
            $job['errors'][] = $scheduled->get_error_message();
            if (!update_option('ttn_sms_campaign', $job, false)) {
                error_log('Tee Time Nexus could not save the paused SMS campaign.');
            }
            return $scheduled;
        }
        return count($recipients);
    } finally {
        ttn_sms_campaign_unlock($lock);
    }
}

function ttn_sms_campaign_tick() {
    $lock = ttn_sms_campaign_lock();
    if (!$lock) {
        $scheduled = ttn_sms_campaign_schedule();
        if (is_wp_error($scheduled)) {
            error_log('Tee Time Nexus SMS scheduling failed: ' . $scheduled->get_error_message());
        }
        return;
    }
    try {
        $job = get_option('ttn_sms_campaign');
        if (!is_array($job) || $job['status'] !== 'running') {
            return;
        }
        if (!ttn_sms_campaign_terms_url()) {
            $job['status'] = 'paused';
            $job['errors'][] = 'The SMS Terms page is no longer published.';
            $job['updated'] = time();
            if (!update_option('ttn_sms_campaign', $job, false)) {
                error_log('Tee Time Nexus could not pause the SMS campaign after the terms page became unavailable.');
            }
            return;
        }
        if ($job['inflight']) {
            $job['unknown']++;
            $job['errors'][] = 'A previous send was interrupted. Check Twilio message logs before retrying.';
            $job['inflight'] = false;
        }
        if ($job['index'] >= $job['total']) {
            $job['status'] = 'complete';
            unset($job['queue'], $job['phones']);
            $job['updated'] = time();
            update_option('ttn_sms_campaign', $job, false);
            return;
        }

        $scheduled = ttn_sms_campaign_schedule();
        if (is_wp_error($scheduled)) {
            $job['status'] = 'paused';
            $job['errors'][] = $scheduled->get_error_message();
            $job['updated'] = time();
            update_option('ttn_sms_campaign', $job, false);
            return;
        }

        $phone = $job['phones'][$job['index']];
        $job['index']++;
        $job['inflight'] = true;
        $job['updated'] = time();
        if (!update_option('ttn_sms_campaign', $job, false)) {
            error_log('Tee Time Nexus could not record SMS campaign progress; message was not sent.');
            return;
        }

        if (!ttn_sms_campaign_is_eligible($phone, $job['queue'][$phone])) {
            $job['skipped']++;
        } else {
            $result = ttn_twilio_send_message($phone, $job['body']);
            if (is_wp_error($result)) {
                $data = $result->get_error_data();
                $http_status = is_array($data) && isset($data['http_status']) ? (int) $data['http_status'] : 0;
                if (in_array($result->get_error_code(), array('ttn_twilio_request', 'ttn_twilio_response'), true)
                    || ($result->get_error_code() === 'ttn_twilio_api' && ($http_status === 408 || $http_status >= 500))) {
                    $job['unknown']++;
                } else {
                    $job['failed']++;
                }
                $job['errors'][] = $result->get_error_message();
                if ($result->get_error_code() === 'ttn_twilio_configuration') {
                    $job['index']--;
                    $job['failed']--;
                    $job['status'] = 'paused';
                }
            } else {
                $job['accepted']++;
            }
        }
        $job['inflight'] = false;
        $job['errors'] = array_slice($job['errors'], -10);
        $job['updated'] = time();
        if (!update_option('ttn_sms_campaign', $job, false)) {
            error_log('Tee Time Nexus could not save an SMS send result. Check Twilio message logs.');
        }
    } finally {
        ttn_sms_campaign_unlock($lock);
    }
}
add_action('ttn_sms_campaign_tick', 'ttn_sms_campaign_tick');

function ttn_sms_campaign_manage() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to manage SMS campaigns.', 'tee-time-nexus-bookings'));
    }
    check_admin_referer('ttn_sms_campaign_manage');
    $command = isset($_POST['command']) && is_string($_POST['command']) ? sanitize_key(wp_unslash($_POST['command'])) : '';
    $preview_key = 'ttn_sms_preview_' . get_current_user_id();
    $draft_key = 'ttn_sms_draft_' . get_current_user_id();
    if ($command === 'preview') {
        $message = isset($_POST['message']) && is_string($_POST['message']) ? sanitize_textarea_field(wp_unslash($_POST['message'])) : '';
        $body = ttn_sms_campaign_body($message);
        $selected = ttn_sms_campaign_requested_numbers(wp_unslash($_POST));
        $audience = is_wp_error($selected) ? $selected : ttn_sms_campaign_select_audience(ttn_sms_campaign_recipients(), $selected);
        delete_transient($preview_key);
        if (is_wp_error($body)) {
            $notice = $body->get_error_message();
        } elseif (is_wp_error($audience)) {
            $notice = $audience->get_error_message();
        } else {
            $saved = set_transient($preview_key, array('message' => $message, 'audience' => $audience), 10 * MINUTE_IN_SECONDS);
            $notice = $saved ? 'Review the message and audience below before confirming.' : 'Could not save the campaign preview. Please try again.';
        }
        if (is_wp_error($body) || is_wp_error($audience) || empty($saved)) {
            $draft_selected = is_array($selected) ? array_values(array_filter($selected, 'is_string')) : array();
            delete_transient($draft_key);
            if (!set_transient($draft_key, array('message' => $message, 'selected' => $draft_selected), 10 * MINUTE_IN_SECONDS)) {
                $notice .= ' The draft could not be saved; please re-enter your message and selection.';
            }
        } else {
            delete_transient($draft_key);
        }
    } elseif ($command === 'confirm') {
        $preview = get_transient($preview_key);
        if (!is_array($preview) || !isset($preview['message'], $preview['audience'])) {
            $notice = 'The preview expired. Please create it again.';
        } else {
            $result = ttn_sms_campaign_start($preview['message'], $preview['audience']);
            if (is_wp_error($result)) {
                $notice = $result->get_error_message();
            } else {
                delete_transient($preview_key);
                $notice = 'Campaign queued for ' . $result . ' opted-in number(s).';
            }
        }
    } elseif ($command === 'cancel_preview') {
        $preview = get_transient($preview_key);
        if (is_array($preview) && isset($preview['message'], $preview['audience']['recipients'])) {
            delete_transient($draft_key);
            $saved = set_transient($draft_key, array('message' => $preview['message'], 'selected' => array_keys($preview['audience']['recipients'])), 10 * MINUTE_IN_SECONDS);
            if ($saved) {
                delete_transient($preview_key);
                $notice = 'You can edit your message and recipient selection below.';
            } else {
                $notice = 'Could not save the draft. Your preview is still available; please try again.';
            }
        } else {
            delete_transient($preview_key);
            $notice = 'The preview expired. Please create the campaign again.';
        }
    } elseif (in_array($command, array('resume', 'stop'), true)) {
        $lock = ttn_sms_campaign_lock();
        if (!$lock) {
            $notice = 'A message is being processed. Please try again.';
        } else {
            try {
                $job = get_option('ttn_sms_campaign');
                if (!is_array($job) || !in_array($job['status'], array('running', 'paused'), true)) {
                    $notice = 'There is no active campaign.';
                } elseif ($command === 'stop') {
                    $job['status'] = 'stopped';
                    if ($job['inflight']) {
                        $job['unknown']++;
                        $job['inflight'] = false;
                        $job['errors'][] = 'A send was interrupted. Check Twilio message logs before retrying.';
                    }
                    unset($job['queue'], $job['phones']);
                    $job['updated'] = time();
                    $saved = update_option('ttn_sms_campaign', $job, false);
                    $notice = $saved ? 'Campaign stopped. Messages already accepted by Twilio cannot be recalled.' : 'Could not stop the campaign. Please try again.';
                } else {
                    $scheduled = ttn_sms_campaign_schedule();
                    if (is_wp_error($scheduled)) {
                        $notice = $scheduled->get_error_message();
                    } else {
                        $was_paused = $job['status'] === 'paused';
                        $job['status'] = 'running';
                        $job['updated'] = time();
                        $saved = update_option('ttn_sms_campaign', $job, false);
                        $notice = $saved || !$was_paused ? 'Campaign scheduled to resume.' : 'Could not resume the campaign. Please try again.';
                    }
                }
            } finally {
                ttn_sms_campaign_unlock($lock);
            }
        }
    } else {
        $notice = 'Unknown campaign action.';
    }
    set_transient('ttn_sms_campaign_notice_' . get_current_user_id(), $notice, 60);
    wp_safe_redirect(admin_url('options-general.php?page=ttn-twilio'));
    exit;
}
add_action('admin_post_ttn_sms_campaign_manage', 'ttn_sms_campaign_manage');

function ttn_sms_campaign_admin_assets($hook) {
    if ($hook !== 'settings_page_ttn-twilio') {
        return;
    }
    $plugin_file = dirname(__DIR__) . '/tee-time-nexus-bookings.php';
    $css = dirname(__DIR__) . '/assets/sms-campaign.css';
    $js = dirname(__DIR__) . '/assets/sms-campaign.js';
    wp_enqueue_style('ttn-sms-campaign', plugins_url('assets/sms-campaign.css', $plugin_file), array(), (string) filemtime($css));
    wp_enqueue_script('ttn-sms-campaign', plugins_url('assets/sms-campaign.js', $plugin_file), array(), (string) filemtime($js), true);
}
add_action('admin_enqueue_scripts', 'ttn_sms_campaign_admin_assets');

function ttn_sms_campaign_render_recipients($recipients, $selected, $selectable) {
    $ids = array();
    foreach ($recipients as $user_ids) {
        foreach ($user_ids as $user_id) {
            $ids[(int) $user_id] = (int) $user_id;
        }
    }
    $users_by_id = array();
    if ($ids) {
        $users = get_users(array('include' => array_values($ids), 'fields' => array('ID', 'display_name', 'user_email'), 'number' => count($ids)));
        foreach ($users as $user) {
            $users_by_id[(int) $user->ID] = $user;
        }
    }
    $selected_numbers = array_fill_keys($selected, true);
    echo '<div class="ttn-sms-table-wrap"><table class="widefat striped ttn-sms-table">';
    echo '<thead><tr>';
    if ($selectable) {
        echo '<th scope="col" class="ttn-sms-check-column">Select</th>';
    }
    echo '<th scope="col">Customer</th><th scope="col">Phone number</th><th scope="col">Email address</th></tr></thead><tbody>';
    if (!$recipients) {
        echo '<tr><td colspan="' . ($selectable ? '4' : '3') . '">No eligible recipients found.</td></tr>';
    }
    foreach ($recipients as $phone => $user_ids) {
        $names = array();
        $emails = array();
        foreach ($user_ids as $user_id) {
            $user = isset($users_by_id[$user_id]) ? $users_by_id[$user_id] : null;
            $names[] = $user && $user->display_name !== '' ? $user->display_name : 'Customer #' . $user_id;
            $emails[] = $user && $user->user_email !== '' ? $user->user_email : 'Not available';
        }
        echo '<tr class="ttn-sms-recipient">';
        if ($selectable) {
            echo '<td><input type="checkbox" class="ttn-sms-recipient-check" name="recipient_numbers[]" value="' . esc_attr($phone) . '" aria-label="' . esc_attr('Select ' . implode(', ', $names) . ', ' . $phone) . '"'
                . (isset($selected_numbers[$phone]) ? ' checked' : '') . '></td>';
        }
        echo '<td>';
        foreach ($names as $name) {
            echo '<span class="ttn-sms-recipient-line">' . esc_html($name) . '</span>';
        }
        echo '</td><td class="ttn-sms-phone">' . esc_html($phone) . '</td><td>';
        foreach ($emails as $email) {
            echo '<span class="ttn-sms-recipient-line">' . esc_html($email) . '</span>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div>';
}

function ttn_sms_render_campaign_page() {
    $notice = get_transient('ttn_sms_campaign_notice_' . get_current_user_id());
    delete_transient('ttn_sms_campaign_notice_' . get_current_user_id());
    if ($notice) {
        echo '<div class="notice notice-info"><p>' . esc_html($notice) . '</p></div>';
    }
    echo '<div class="ttn-sms-hero"><div><p class="ttn-sms-eyebrow">CUSTOMER MESSAGING</p><h2>Promotional SMS</h2>';
    echo '<p>Choose opted-in customers, write your message, and review it before sending.</p></div><span class="ttn-sms-badge">Twilio SMS</span></div>';
    $terms = ttn_sms_campaign_ensure_terms();
    if (is_wp_error($terms)) {
        echo '<div class="notice notice-error"><p>SMS Terms page: ' . esc_html($terms->get_error_message()) . '</p></div>';
    } else {
        echo '<p>Review the published <a href="' . esc_url(ttn_sms_campaign_terms_url()) . '">SMS terms</a> and ensure they match your approved Twilio campaign.</p>';
    }
    echo '<p>Campaigns use account phone numbers whose promotional preference is selected. Confirm that these numbers have valid promotional consent. Twilio STOP replies are not synced to this list; Twilio blocks opted-out numbers. Check its message logs for delivery and opt-outs.</p>';
    echo '<p>Messages are sent through WordPress cron. Twilio acceptance does not confirm delivery. Sending may incur charges.</p>';
    $job = get_option('ttn_sms_campaign');
    if (is_array($job)) {
        echo '<div class="ttn-sms-panel ttn-sms-history"><h3>Latest campaign</h3>';
        echo '<p>Status: <strong>' . esc_html($job['status']) . '</strong>. Total: ' . esc_html($job['total'])
            . '; accepted: ' . esc_html($job['accepted']) . '; failed: ' . esc_html($job['failed'])
            . '; skipped: ' . esc_html($job['skipped']) . '; unknown: ' . esc_html($job['unknown'])
            . '; missing, invalid, or changed numbers excluded: ' . esc_html($job['invalid'])
            . '; shared numbers with an opted-out account excluded: ' . esc_html($job['suppressed']) . '.</p>';
        if ($job['unknown']) {
            echo '<p>Unknown means the send result could not be confirmed. Check Twilio message logs before retrying.</p>';
        }
        if (!empty($job['errors'])) {
            echo '<ul>';
            foreach ($job['errors'] as $error) {
                echo '<li>' . esc_html($error) . '</li>';
            }
            echo '</ul>';
        }
        if (in_array($job['status'], array('running', 'paused'), true)) {
            if ($job['status'] === 'running' && time() - $job['updated'] > 300) {
                echo '<p>The campaign has not progressed recently. Check WordPress cron, then use Resume.</p>';
            }
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            echo '<input type="hidden" name="action" value="ttn_sms_campaign_manage">';
            wp_nonce_field('ttn_sms_campaign_manage');
            echo '<button class="button" type="submit" name="command" value="resume">Resume</button> ';
            echo '<button class="button" type="submit" name="command" value="stop">Stop campaign</button>';
            echo '</form></div>';
            return;
        }
        echo '</div>';
    }
    $preview = get_transient('ttn_sms_preview_' . get_current_user_id());
    if (is_array($preview) && isset($preview['message'], $preview['audience'])) {
        echo '<div class="ttn-sms-panel"><h3>Review your campaign</h3>';
        echo '<p>Recipients: <strong>' . esc_html(count($preview['audience']['recipients'])) . '</strong>. Missing, invalid, or changed numbers excluded: ' . esc_html($preview['audience']['invalid'])
            . '. Shared numbers with an opted-out account excluded: ' . esc_html($preview['audience']['suppressed']) . '.</p>';
        echo '<p>Message:</p><blockquote class="ttn-sms-preview-message">' . nl2br(esc_html(ttn_sms_campaign_body($preview['message']))) . '</blockquote>';
        echo '<h4>Selected recipients</h4>';
        ttn_sms_campaign_render_recipients($preview['audience']['recipients'], array(), false);
        echo '<p class="description">Preferences and phone numbers are checked again before each message is sent.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="ttn_sms_campaign_manage">';
        wp_nonce_field('ttn_sms_campaign_manage');
        echo '<button class="button button-primary" type="submit" name="command" value="confirm">Confirm and send</button> ';
        echo '<button class="button" type="submit" name="command" value="cancel_preview">Edit campaign</button>';
        echo '</form></div>';
        return;
    }
    $audience = ttn_sms_campaign_recipients();
    $draft = get_transient('ttn_sms_draft_' . get_current_user_id());
    $draft_message = is_array($draft) && isset($draft['message']) && is_string($draft['message']) ? $draft['message'] : '';
    $draft_selected = is_array($draft) && isset($draft['selected']) && is_array($draft['selected']) ? array_values(array_filter($draft['selected'], 'is_string')) : array();
    echo '<form id="ttn-sms-campaign-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    echo '<input type="hidden" name="action" value="ttn_sms_campaign_manage">';
    echo '<input type="hidden" name="command" value="preview">';
    echo '<input type="hidden" name="recipient_numbers_json" id="ttn-sms-recipient-json" value="">';
    wp_nonce_field('ttn_sms_campaign_manage');
    echo '<div class="ttn-sms-layout"><section class="ttn-sms-panel ttn-sms-compose"><h3>1. Write your message</h3>';
    echo '<label for="ttn-sms-message">Promotional message</label>';
    echo '<textarea id="ttn-sms-message" name="message" rows="7" required>' . esc_textarea($draft_message) . '</textarea>';
    echo '<p class="description">Every text starts with “Tee Time Nexus:” and ends with “Reply STOP to opt out.”</p></section>';
    echo '<section class="ttn-sms-panel ttn-sms-audience"><div class="ttn-sms-panel-heading"><div><h3>2. Choose recipients</h3>';
    echo '<p>' . esc_html(count($audience['recipients'])) . ' eligible phone numbers. Select the customers you want to message.</p></div>';
    echo '<span class="ttn-sms-count" id="ttn-sms-selected-count" aria-live="polite"></span></div>';
    echo '<p class="description">Invalid, missing, or changed numbers excluded: ' . esc_html($audience['invalid'])
        . '. Shared numbers with an opted-out account excluded: ' . esc_html($audience['suppressed']) . '.</p>';
    echo '<div class="ttn-sms-controls" id="ttn-sms-controls" hidden>';
    echo '<label class="screen-reader-text" for="ttn-sms-search">Search recipients</label><input type="search" id="ttn-sms-search" placeholder="Search name, phone, or email">';
    echo '<button type="button" class="button" id="ttn-sms-select-visible">Select shown</button> ';
    echo '<button type="button" class="button" id="ttn-sms-clear">Clear selection</button></div>';
    ttn_sms_campaign_render_recipients($audience['recipients'], $draft_selected, true);
    echo '<input type="hidden" name="recipient_submission_complete" value="1">';
    echo '<p class="description">A shared phone number receives one text. Twilio blocks numbers that have replied STOP.</p>';
    echo '<p class="ttn-sms-selection-error" id="ttn-sms-selection-error" role="alert"></p></section></div>';
    submit_button('Review campaign');
    echo '</form>';
}
