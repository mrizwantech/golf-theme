<?php
/**
 * Plugin Name: Tee Time Nexus Bookings
 * Description: Adds an hourly bay reservation workflow with availability checks, calendar visibility, and Stripe-ready checkout for Tee Time Nexus.
 * Version: 1.0.0
 * Author: Muhammad Rizwan
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/inc/class-ttn-jwt-auth.php';
require_once __DIR__ . '/inc/class-ttn-passkey-auth.php';
require_once __DIR__ . '/inc/class-ttn-mobile-booking-api.php';
require_once __DIR__ . '/inc/class-ttn-mobile-checkout-bridge.php';
require_once __DIR__ . '/inc/class-ttn-kisi-connection.php';
require_once __DIR__ . '/inc/class-ttn-kisi-access.php';
require_once __DIR__ . '/inc/class-ttn-push-notifications.php';
require_once __DIR__ . '/inc/class-ttn-twilio.php';
require_once __DIR__ . '/inc/class-ttn-sms-campaigns.php';
require_once __DIR__ . '/inc/ttn-sms-messages.php';
require_once __DIR__ . '/inc/class-ttn-sms-service.php';

// Block anonymous access to the users endpoint (used for enumeration attacks) while leaving other REST routes untouched.
add_filter('rest_endpoints', function ($endpoints) {
    if (!is_user_logged_in()) {
        unset($endpoints['/wp/v2/users']);
        unset($endpoints['/wp/v2/users/(?P<id>[\d]+)']);
    }
    return $endpoints;
});

function ttn_booking_send_mail($to, $subject, $message) {
    $sender_name = static function () {
        return 'Tee Time Nexus';
    };

    add_filter('wp_mail_from_name', $sender_name);
    $content_type = strpos($message, '<!doctype html>') === 0
        ? 'Content-Type: text/html; charset=UTF-8'
        : 'Content-Type: text/plain; charset=UTF-8';
    $sent = wp_mail($to, $subject, $message, array($content_type));
    remove_filter('wp_mail_from_name', $sender_name);

    return $sent;
}

function ttn_booking_get_notification_email() {
    $email = sanitize_email(get_option('ttn_booking_notification_email', 'sales@teetimenexus.com'));
    return is_email($email) ? $email : get_option('admin_email');
}

function ttn_booking_get_end_time_label($time_slots, $start_index, $duration) {
    $start_slot = isset($time_slots[$start_index]) ? $time_slots[$start_index] : null;
    if (!$start_slot) {
        return '';
    }

    $end_minutes = ((int) substr($start_slot['start'], 0, 2) * 60) + (int) substr($start_slot['start'], 3, 2) + ((int) $duration * 60);
    $end_hour = (int) floor($end_minutes / 60) % 24;
    $end_minute = $end_minutes % 60;
    return date('g:i A', mktime($end_hour, $end_minute));
}

function ttn_booking_get_account_login_url() {
    $account_page = get_page_by_path('my-account');
    $account_url = $account_page ? get_permalink($account_page) : home_url('/my-account/');

    if (function_exists('golf_simulator_theme_get_login_url')) {
        return golf_simulator_theme_get_login_url($account_url);
    }

    return wp_login_url($account_url);
}

function ttn_booking_user_can_make_reservations($user_id = null) {
    if (get_option('ttn_booking_test_mode', '1') !== '1') {
        return true;
    }

    if (current_user_can('manage_woocommerce')) {
        return true;
    }

    $user_id = null === $user_id ? get_current_user_id() : absint($user_id);
    $user = $user_id ? get_userdata($user_id) : false;
    if (!$user) {
        return false;
    }

    $allowed_testers = get_option('ttn_booking_testers', '');
    if (is_array($allowed_testers)) {
        // Migrate compatibility for lists saved by earlier versions as user IDs/emails.
        $allowed_testers = array_map(static function ($tester) {
            if (is_numeric($tester)) {
                $user = get_userdata($tester);
                return $user ? $user->user_email : '';
            }
            return (string) $tester;
        }, $allowed_testers);
    } elseif (is_string($allowed_testers)) {
        $allowed_testers = preg_split('/[\r\n,;]+/', $allowed_testers);
    } else {
        return false;
    }

    foreach ($allowed_testers as $allowed_email) {
        if (is_string($allowed_email) && strcasecmp(trim($allowed_email), $user->user_email) === 0) {
            return true;
        }
    }

    return false;
}

function ttn_booking_sanitize_test_emails($value) {
    $emails = preg_split('/[\r\n,;]+/', (string) $value);
    $allowed_emails = array();

    foreach ($emails as $raw_email) {
        $raw_email = trim($raw_email);
        $email = strtolower(sanitize_email($raw_email));
        if ($email && is_email($email)) {
            $allowed_emails[] = $email;
        } elseif ($raw_email !== '') {
            add_settings_error(
                'ttn_booking_testers',
                'invalid_test_email',
                __('One or more tester email addresses were invalid and have been ignored.', 'tee-time-nexus-bookings')
            );
        }
    }

    return implode("\n", array_values(array_unique($allowed_emails)));
}

function ttn_booking_register_access_settings() {
    add_filter('option_page_capability_ttn_booking_access', static function () {
        return 'manage_woocommerce';
    });

    register_setting('ttn_booking_access', 'ttn_booking_test_mode', array(
        'type' => 'string',
        'sanitize_callback' => static function ($value) {
            return '1' === $value ? '1' : '0';
        },
        'default' => '1',
    ));
    register_setting('ttn_booking_access', 'ttn_booking_testers', array(
        'type' => 'string',
        'sanitize_callback' => 'ttn_booking_sanitize_test_emails',
        'default' => '',
    ));

    add_settings_section(
        'ttn_booking_access_section',
        __('Booking access', 'tee-time-nexus-bookings'),
        static function () {
            echo '<p>' . esc_html__('When test mode is enabled, only store managers and signed-in users whose email addresses are listed below can start a booking. The restriction also applies to checkout and the mobile booking API.', 'tee-time-nexus-bookings') . '</p>';
        },
        'ttn-booking-access'
    );

    add_settings_field(
        'ttn_booking_test_mode',
        __('Testing mode', 'tee-time-nexus-bookings'),
        static function () {
            $enabled = get_option('ttn_booking_test_mode', '1') === '1';
            ?>
            <select name="ttn_booking_test_mode" id="ttn_booking_test_mode">
                <option value="0" <?php selected($enabled, false); ?>><?php esc_html_e('Off - bookings open to everyone', 'tee-time-nexus-bookings'); ?></option>
                <option value="1" <?php selected($enabled, true); ?>><?php esc_html_e('On - allow listed testers only', 'tee-time-nexus-bookings'); ?></option>
            </select>
            <?php
        },
        'ttn-booking-access',
        'ttn_booking_access_section'
    );

    add_settings_field(
        'ttn_booking_testers',
        __('Tester email addresses', 'tee-time-nexus-bookings'),
        static function () {
            $testers = get_option('ttn_booking_testers', '');
            if (is_array($testers)) {
                $emails = array();
                foreach ($testers as $tester) {
                    if (is_numeric($tester)) {
                        $user = get_userdata($tester);
                        if ($user) {
                            $emails[] = $user->user_email;
                        }
                    } elseif (is_string($tester)) {
                        $emails[] = $tester;
                    }
                }
                $testers = implode("\n", $emails);
            }
            ?>
            <textarea name="ttn_booking_testers" id="ttn_booking_testers" rows="8" cols="50" class="large-text code"><?php echo esc_textarea((string) $testers); ?></textarea>
            <p class="description"><?php esc_html_e('Enter tester email addresses separated by commas or new lines. An account does not need to exist yet; testers must create an account with the listed email and sign in before booking.', 'tee-time-nexus-bookings'); ?></p>
            <?php
        },
        'ttn-booking-access',
        'ttn_booking_access_section'
    );
}
add_action('admin_init', 'ttn_booking_register_access_settings');

function ttn_booking_get_account_management_cta($customer_email = '', $user_id = 0) {
    // Only treat as "their own account" if the logged-in user's email actually matches
    // the booking's customer email. Passing get_current_user_id() blindly (e.g. from an
    // admin resending a guest's email) previously made this always true for any logged-in user.
    if ($customer_email && is_user_logged_in()) {
        $current_user = wp_get_current_user();
        if ($current_user && strcasecmp($current_user->user_email, $customer_email) === 0) {
            return 'Manage your booking';
        }
    }

    if ($customer_email && is_email($customer_email) && email_exists($customer_email)) {
        return 'Login to manage your booking';
    }

    return 'Login to manage your booking';
}

function ttn_booking_get_account_management_url($customer_email = '', $redirect_to = '') {
    $account_url = $redirect_to ?: home_url('/my-account/');

    if (function_exists('golf_simulator_theme_get_login_url')) {
        return golf_simulator_theme_get_login_url($account_url, 'login');
    }

    $login_url = home_url('/login/');

    return add_query_arg(array(
        'redirect_to' => $account_url,
        'tab' => 'login',
    ), $login_url);
}

function ttn_booking_generate_unique_username($email) {
    if (function_exists('golf_simulator_theme_generate_unique_username')) {
        return golf_simulator_theme_generate_unique_username($email);
    }

    $base = sanitize_user(current(explode('@', $email)), true);
    if ($base === '') {
        $base = 'golfer';
    }

    $username = $base;
    $suffix = 1;
    while (username_exists($username)) {
        $suffix++;
        $username = $base . $suffix;
    }

    return $username;
}

/**
 * Logs the customer in or creates their account when they opted to set a
 * password during guest checkout. Returns true if the customer ends up
 * authenticated (existing session, fresh signup, or successful sign-in).
 */
function ttn_booking_maybe_create_account($email, $name, $password, $confirm_password) {
    if (is_user_logged_in()) {
        return true;
    }

    if ($password === '' || $password !== $confirm_password || !ttn_jwt_password_meets_policy($password)) {
        return false;
    }

    if (email_exists($email)) {
        $signon = wp_signon(array(
            'user_login' => $email,
            'user_password' => $password,
            'remember' => true,
        ), is_ssl());

        return !is_wp_error($signon);
    }

    $user_id = wp_insert_user(array(
        'user_login' => ttn_booking_generate_unique_username($email),
        'user_email' => $email,
        'user_pass' => $password,
        'display_name' => $name,
        'first_name' => ttn_split_full_name($name)[0],
        'last_name' => ttn_split_full_name($name)[1],
        'role' => 'subscriber',
    ));

    if (is_wp_error($user_id)) {
        return false;
    }

    wp_set_current_user($user_id);
    wp_set_auth_cookie($user_id, true);

    return true;
}

function ttn_booking_get_logo_url() {
    $logo_id = get_theme_mod('custom_logo');
    $logo_url = $logo_id ? wp_get_attachment_image_url($logo_id, 'full') : '';
    return $logo_url ? $logo_url : get_site_icon_url(96);
}

function ttn_booking_render_email($title, $intro, $rows, $account_url = '', $use_customer_template = true, $customer_email = '') {
    $customer_email = $customer_email ?: '';
    $account_url = $account_url ?: ttn_booking_get_account_management_url($customer_email);
    $cta_text = ttn_booking_get_account_management_cta($customer_email);
    $is_guest_email = $customer_email && is_email($customer_email) && !email_exists($customer_email);
    $guest_benefits_html = $is_guest_email ? ttn_booking_get_guest_benefits_html() : '';

    if (function_exists('golf_simulator_theme_render_email_template')) {
        $details_table = '<table style="width:100%;border-collapse:collapse;margin:0 0 22px;font-size:15px;color:#4b5563;">';
        foreach ($rows as $label => $value) {
            $details_table .= '<tr><td style="padding:6px 0;"><strong>' . esc_html($label) . '</strong></td><td style="padding:6px 0;text-align:right;">' . esc_html($value) . '</td></tr>';
        }
        $details_table .= '</table>';

        $body_html = '<p style="margin:0 0 16px;color:#4b5563;font-size:15px;line-height:1.6;">' . esc_html($intro) . '</p>' . $details_table . $guest_benefits_html;

        $message = golf_simulator_theme_render_email_template(
            'Reservation Confirmation',
            $title,
            $body_html,
            $cta_text,
            $account_url
        );

        return array(
            'subject' => $title . ' - Tee Time Nexus',
            'message' => $message,
        );
    }

    $logo_url = ttn_booking_get_logo_url();
    $details = array();

    foreach ($rows as $label => $value) {
        $details[] = $label . ': ' . $value;
    }

    $business_address = '2785 Charlotte Hwy Suites 11&12, Mooresville, NC 28117';
    $map_url = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($business_address);
    $business_phone = '+19805033288';
    $business_email = 'sales@teetimenexus.com';

    $cta_html = $account_url
        ? '<p style="margin:20px 0;text-align:center;"><a href="' . esc_url($account_url) . '" style="display:inline-block;padding:13px 22px;background:#a1e04c;color:#101010;text-decoration:none;border-radius:8px;font-weight:800;">' . esc_html($cta_text) . '</a></p>'
        : '';

    $body_html = '<p style="margin:0 0 16px;color:#4b5563;font-size:15px;line-height:1.6;">' . esc_html($intro) . '</p>'
        . '<table style="width:100%;border-collapse:collapse;margin:0 0 22px;font-size:15px;color:#4b5563;">';
    foreach ($rows as $label => $value) {
        $body_html .= '<tr><td style="padding:6px 0;"><strong>' . esc_html($label) . '</strong></td><td style="padding:6px 0;text-align:right;">' . esc_html($value) . '</td></tr>';
    }
    $body_html .= '</table>' . $guest_benefits_html . $cta_html
        . '<div style="margin:28px 0 0;padding:18px;background:#f3f4f6;border-radius:10px;color:#4b5563;font-size:14px;line-height:1.7;">'
        . '<strong style="color:#111827;">Tee Time Nexus</strong><br>'
        . '<a href="' . esc_url($map_url) . '" target="_blank" rel="noopener" style="color:#1769aa;text-decoration:underline;">2785 Charlotte Hwy, Suites 11 &amp; 12<br>Mooresville, NC 28117</a><br>'
        . '<a href="tel:' . esc_attr($business_phone) . '" style="color:#1769aa;text-decoration:underline;">+1 (980) 503-3288</a><br>'
        . '<a href="mailto:' . esc_attr($business_email) . '" style="color:#1769aa;text-decoration:underline;">' . esc_html($business_email) . '</a>'
        . '</div>'
        . '<p style="margin:28px 0 0;color:#4b5563;font-size:15px;line-height:1.6;"><strong>See you on the tee!</strong><br><strong>Tee Time Nexus</strong></p>';

    $logo_html = $logo_url ? '<img src="' . esc_url($logo_url) . '" alt="Tee Time Nexus" style="display:block;max-width:180px;max-height:56px;margin:0 auto 16px;">' : '<div style="font-size:24px;font-weight:800;letter-spacing:.02em;margin-bottom:16px;">Tee Time Nexus</div>';

    return array(
        'subject' => $title . ' - Tee Time Nexus',
        'message' => '<!doctype html><html><body style="margin:0;background:#f3f4f6;font-family:Arial,sans-serif;color:#111827;">'
            . '<div style="padding:32px 12px;"><div style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #e5e7eb;">'
            . '<div style="background:#07110b;padding:28px 24px;text-align:center;color:#ffffff;">' . $logo_html . '<div style="font-size:12px;letter-spacing:.14em;text-transform:uppercase;color:#a1e04c;font-weight:700;">Reservation Confirmation</div></div>'
            . '<div style="padding:28px 28px 32px;"><h1 style="margin:0 0 12px;font-size:24px;line-height:1.2;color:#111827;">' . esc_html($title) . '</h1>'
            . $body_html
            . '</div></div></div></body></html>',
    );
}

function ttn_booking_get_customer_email($title, $intro, $rows, $account_url = '', $customer_email = '') {
    $account_url = $account_url ?: ttn_booking_get_account_management_url($customer_email);
    $email = ttn_booking_render_email($title, $intro, $rows, $account_url, true, $customer_email);
    return $email;
}

function ttn_booking_get_guest_benefits_html() {
    return '<div style="margin:0 0 22px;padding:16px 18px;background:#f0f9e8;border:1px solid #cdeba3;border-radius:10px;">'
        . '<strong style="display:block;margin-bottom:8px;color:#3f6212;font-size:14px;">Create a free account to unlock:</strong>'
        . '<ul style="margin:0;padding-left:20px;color:#4b5563;font-size:14px;line-height:1.7;">'
        . '<li>Modify or reschedule this booking online anytime, without calling support</li>'
        . '<li>Your complete booking history in one place</li>'
        . '<li>Member perks and discounted rates</li>'
        . '<li>Faster checkout on future reservations</li>'
        . '</ul></div>';
}

function ttn_booking_email_template_page() {
    if (!ttn_booking_can_manage()) {
        wp_die('Unauthorized');
    }

    $default_subject = 'Your Tee Time Nexus booking details';
    $default_body = "Hi,\n\n{{intro}}\n\n{{booking_details}}\n\nView your bookings: {{account_url}}\n\nQuestions? Reply to this email and our team will help.\n\nTee Time Nexus";

    if (isset($_POST['ttn_booking_email_template_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ttn_booking_email_template_nonce'])), 'ttn_booking_email_template')) {
        update_option('ttn_booking_email_subject', sanitize_text_field(wp_unslash($_POST['ttn_booking_email_subject'] ?? $default_subject)));
        update_option('ttn_booking_email_body', sanitize_textarea_field(wp_unslash($_POST['ttn_booking_email_body'] ?? $default_body)));
        echo '<div class="notice notice-success is-dismissible"><p>Booking email template saved.</p></div>';
    }

    if (isset($_POST['ttn_send_test_email_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ttn_send_test_email_nonce'])), 'ttn_send_test_email')) {
        $test_email = sanitize_email(wp_unslash($_POST['ttn_test_email_address'] ?? ''));

        if (!is_email($test_email)) {
            echo '<div class="notice notice-error is-dismissible"><p>Please enter a valid email address.</p></div>';
        } else {
            $sample = ttn_booking_get_customer_email(
                'Booking Confirmed',
                'Hi there, this is a sample of the confirmation email your customers receive.',
                array(
                    'Booking reference' => 'TTN-000000',
                    'Bay' => 'Apex',
                    'Date' => date('Y-m-d', strtotime('+3 days')),
                    'Time' => '2:00 PM - 3:00 PM',
                    'Duration' => '1 hour',
                    'Players' => '2',
                    'Amount paid' => '$50.00',
                    'Payment status' => 'Paid',
                ),
                '',
                $test_email
            );

            $sent = ttn_booking_send_mail($test_email, '[TEST] ' . $sample['subject'], $sample['message']);

            echo $sent
                ? '<div class="notice notice-success is-dismissible"><p>Test email sent to ' . esc_html($test_email) . '.</p></div>'
                : '<div class="notice notice-error is-dismissible"><p>Failed to send test email. Check your site\'s mail/SMTP configuration.</p></div>';
        }
    }

    $subject = get_option('ttn_booking_email_subject', $default_subject);
    $body = get_option('ttn_booking_email_body', $default_body);
    ?>
    <div class="wrap">
        <h1>Booking Email Template</h1>

        <div style="background: #f8f9fa; padding: 20px; margin: 20px 0; border-radius: 5px; max-width: 500px;">
            <h2>Send Test Email</h2>
            <p>Send a sample booking confirmation (using the live template, including the guest sign-up benefits block) to any address.</p>
            <form method="post">
                <?php wp_nonce_field('ttn_send_test_email', 'ttn_send_test_email_nonce'); ?>
                <input type="email" name="ttn_test_email_address" placeholder="name@example.com" class="regular-text" required>
                <button type="submit" class="button button-primary">Send Test Email</button>
            </form>
        </div>

        <p>This template controls customer booking emails. Use these placeholders: <code>{{title}}</code>, <code>{{intro}}</code>, <code>{{booking_details}}</code>, and <code>{{account_url}}</code>.</p>
        <form method="post">
            <?php wp_nonce_field('ttn_booking_email_template', 'ttn_booking_email_template_nonce'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="ttn_booking_email_subject">Subject</label></th>
                    <td><input name="ttn_booking_email_subject" id="ttn_booking_email_subject" type="text" class="regular-text" value="<?php echo esc_attr($subject); ?>"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="ttn_booking_email_body">Message</label></th>
                    <td><textarea name="ttn_booking_email_body" id="ttn_booking_email_body" rows="16" class="large-text code"><?php echo esc_textarea($body); ?></textarea></td>
                </tr>
            </table>
            <p><button type="submit" class="button button-primary">Save Email Template</button></p>
        </form>
    </div>
    <?php
}

// ===== SECURE BOOKING DOCUMENT STORAGE =====

/**
 * Directory (outside direct web access) where signature images are stored.
 * Protected by .htaccess and served through the capability- and nonce-gated
 * ttn_booking_serve_secure_document() handler.
 */
function ttn_booking_get_secure_upload_dir() {
    $upload_dir = wp_upload_dir();
    $base_dir = trailingslashit($upload_dir['basedir']) . 'ttn-secure-documents';

    if (!file_exists($base_dir)) {
        wp_mkdir_p($base_dir);
    }

    $htaccess_path = $base_dir . '/.htaccess';
    if (!file_exists($htaccess_path)) {
        file_put_contents($htaccess_path, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
    }

    $index_path = $base_dir . '/index.php';
    if (!file_exists($index_path)) {
        file_put_contents($index_path, "<?php\n// Silence is golden.\n");
    }

    return $base_dir;
}

/**
 * Deletes signature uploads that were never attached to a paid booking (e.g. the
 * customer uploaded/signed but abandoned checkout). Only removes files older than 48
 * hours so an in-progress checkout is never touched.
 */
function ttn_booking_cleanup_orphaned_secure_documents() {
    global $wpdb;

    $secure_dir = ttn_booking_get_secure_upload_dir();
    $files = glob(trailingslashit($secure_dir) . '*');
    if (!$files) {
        return;
    }

    $referenced = $wpdb->get_col(
        "SELECT DISTINCT meta_value FROM {$wpdb->postmeta}
         WHERE meta_key = 'ttn_booking_signature_file'
         AND meta_value != ''"
    );
    $referenced = array_flip($referenced);
    $cutoff = time() - (48 * HOUR_IN_SECONDS);

    foreach ($files as $path) {
        $basename = basename($path);
        if (in_array($basename, array('.htaccess', 'index.php'), true)) {
            continue;
        }
        if (isset($referenced[$basename])) {
            continue;
        }
        if (filemtime($path) > $cutoff) {
            continue; // Still within the grace period; checkout may still be in progress.
        }
        @unlink($path);
    }
}
add_action('ttn_booking_cleanup_orphaned_documents_cron', 'ttn_booking_cleanup_orphaned_secure_documents');

function ttn_booking_schedule_document_cleanup() {
    if (!wp_next_scheduled('ttn_booking_cleanup_orphaned_documents_cron')) {
        wp_schedule_event(time(), 'daily', 'ttn_booking_cleanup_orphaned_documents_cron');
    }
}
add_action('init', 'ttn_booking_schedule_document_cleanup');

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('ttn_booking_cleanup_orphaned_documents_cron');
});

/**
 * Decodes and saves a base64 PNG signature (from the on-page signature pad) into
 * secure storage. Returns the stored (random) filename on success, or a WP_Error.
 */
function ttn_booking_store_signature_image($data_url) {
    if (empty($data_url) || strpos($data_url, 'data:image/png;base64,') !== 0) {
        return new WP_Error('ttn_signature_missing', __('Please sign to accept your reservation before continuing.', 'tee-time-nexus-bookings'));
    }

    $binary = base64_decode(substr($data_url, strlen('data:image/png;base64,')), true);
    if ($binary === false || strlen($binary) < 100) {
        return new WP_Error('ttn_signature_invalid', __('Your signature could not be read. Please sign again.', 'tee-time-nexus-bookings'));
    }

    if (strlen($binary) > 2 * MB_IN_BYTES) {
        return new WP_Error('ttn_signature_too_large', __('Your signature image is too large.', 'tee-time-nexus-bookings'));
    }

    $secure_dir = ttn_booking_get_secure_upload_dir();
    $random_name = 'sig-' . bin2hex(random_bytes(16)) . '.png';
    $destination = trailingslashit($secure_dir) . $random_name;

    if (file_put_contents($destination, $binary) === false) {
        return new WP_Error('ttn_signature_save_failed', __('We could not save your signature. Please try again.', 'tee-time-nexus-bookings'));
    }

    @chmod($destination, 0600);

    return $random_name;
}

/**
 * Streams a stored signature image to an authorized admin only.
 * Filenames are looked up from booking post meta, never accepted from the request,
 * and validated to stay inside the secure directory (defense against traversal).
 */
function ttn_booking_serve_secure_document() {
    if (!ttn_booking_can_manage()) {
        wp_die(__('Unauthorized', 'tee-time-nexus-bookings'));
    }

    $booking_id = intval($_GET['booking_id'] ?? 0);
    $nonce = sanitize_text_field(wp_unslash($_GET['nonce'] ?? ''));

    if (!wp_verify_nonce($nonce, 'ttn_view_secure_document_' . $booking_id)) {
        wp_die(__('Security check failed.', 'tee-time-nexus-bookings'));
    }

    $filename = get_post_meta($booking_id, 'ttn_booking_signature_file', true);

    if (!$filename || strpos($filename, '/') !== false || strpos($filename, '..') !== false) {
        wp_die(__('Document not found.', 'tee-time-nexus-bookings'));
    }

    $secure_dir = ttn_booking_get_secure_upload_dir();
    $path = realpath(trailingslashit($secure_dir) . $filename);

    if (!$path || strpos($path, realpath($secure_dir)) !== 0 || !file_exists($path)) {
        wp_die(__('Document not found.', 'tee-time-nexus-bookings'));
    }

    $filetype = wp_check_filetype($path);
    $mime = $filetype['type'] ?: 'application/octet-stream';

    nocache_headers();
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="' . basename($path) . '"');
    readfile($path);
    exit;
}
add_action('admin_post_ttn_view_secure_document', 'ttn_booking_serve_secure_document');

/**
 * Admin-managed Terms & Conditions content shown/agreed-to during booking.
 */
function ttn_booking_get_terms_content() {
    return get_option('ttn_booking_terms_content', 'By booking, you agree to arrive on time, treat the facility and equipment with care, and accept responsibility for any damage caused during your session.');
}

function ttn_booking_terms_admin_page() {
    if (!ttn_booking_can_manage()) {
        wp_die('Unauthorized');
    }

    if (isset($_POST['ttn_booking_terms_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ttn_booking_terms_nonce'])), 'ttn_booking_terms')) {
        update_option('ttn_booking_terms_content', wp_kses_post(wp_unslash($_POST['ttn_booking_terms_content'] ?? '')));
        echo '<div class="notice notice-success is-dismissible"><p>Terms &amp; Conditions saved.</p></div>';
    }

    $content = ttn_booking_get_terms_content();
    ?>
    <div class="wrap">
        <h1>Terms &amp; Conditions</h1>
        <p>This content is shown to customers during booking. They must check a box agreeing to it before they can pay.</p>
        <form method="post">
            <?php wp_nonce_field('ttn_booking_terms', 'ttn_booking_terms_nonce'); ?>
            <?php
            wp_editor($content, 'ttn_booking_terms_content', array(
                'textarea_name' => 'ttn_booking_terms_content',
                'media_buttons' => false,
                'textarea_rows' => 16,
            ));
            ?>
            <p><button type="submit" class="button button-primary">Save Terms &amp; Conditions</button></p>
        </form>
    </div>
    <?php
}

/**
 * Whether this logged-in user has signed and accepted the terms on a previous
 * booking, so we don't need to ask again on future bookings.
 */
function ttn_booking_user_has_verification_on_file($user_id) {
    if (!$user_id) {
        return false;
    }

    return (bool) get_user_meta($user_id, 'ttn_user_signature_file', true)
        && (bool) get_user_meta($user_id, 'ttn_user_terms_accepted_at', true);
}


function ttn_booking_register_cpt() {
    register_post_type('ttn_booking', array(
        'labels' => array(
            'name' => __('Bookings', 'tee-time-nexus-bookings'),
            'singular_name' => __('Booking', 'tee-time-nexus-bookings'),
        ),
        'public' => false,
        'show_ui' => true,
        'show_in_menu' => false,
        'menu_icon' => 'dashicons-calendar-alt',
        'supports' => array('title', 'editor'),
        'capability_type' => 'post',
    ));

    register_post_type('ttn_booking_feedback', array(
        'labels' => array(
            'name' => __('Cancellation Feedback', 'tee-time-nexus-bookings'),
            'singular_name' => __('Cancellation Feedback', 'tee-time-nexus-bookings'),
        ),
        'public' => false,
        'show_ui' => true,
        'show_in_menu' => false,
        'supports' => array('title', 'editor', 'author'),
        'capability_type' => 'post',
    ));
}
add_action('init', 'ttn_booking_register_cpt');

function ttn_booking_save_cancellation_feedback($booking_id, $user_id, $reason, $message) {
    $reason = is_string($reason) ? sanitize_text_field(wp_unslash($reason)) : '';
    $message = is_string($message) ? sanitize_textarea_field(wp_unslash($message)) : '';
    if ($reason === '' && $message === '') {
        return false;
    }

    $booking_reference = 'TTN-' . str_pad((string) absint($booking_id), 6, '0', STR_PAD_LEFT);
    $content = ($reason !== '' ? "Reason: {$reason}\n\n" : '') . ($message !== '' ? "Feedback:\n{$message}" : '');
    $feedback_id = wp_insert_post(wp_slash(array(
        'post_type' => 'ttn_booking_feedback',
        'post_status' => 'private',
        'post_author' => absint($user_id),
        'post_title' => sprintf('Cancellation feedback — %s', $booking_reference),
        'post_content' => $content,
    )), true);

    if (is_wp_error($feedback_id)) {
        return false;
    }

    update_post_meta($feedback_id, '_ttn_feedback_booking_id', absint($booking_id));
    update_post_meta($feedback_id, '_ttn_feedback_booking_reference', $booking_reference);
    update_post_meta($feedback_id, '_ttn_feedback_user_id', absint($user_id));
    update_post_meta($feedback_id, '_ttn_feedback_reason', $reason);
    update_post_meta($feedback_id, '_ttn_feedback_message', $message);

    return true;
}

// ===== HELPER FUNCTIONS =====

/**
 * Normalize a string by removing spaces and colons, convert to lowercase
 * Used for bay name comparison across the system
 */
function ttn_normalize_string($string) {
    return strtolower(str_replace(array(':', ' '), '', (string) $string));
}

/**
 * Normalize bay names to canonical values so old bookings remain compatible.
 */
function ttn_normalize_bay_name($bay_name) {
    $normalized = str_replace('-', '', ttn_normalize_string($bay_name));

    $mapping = array(
        'apex' => 'bay1',
        'apexbay' => 'bay1',
        'nexus' => 'bay2',
        'nexusbay' => 'bay2',
        'fairway' => 'bay3',
        'fairwaybay' => 'bay3',
        'pin' => 'bay4',
        'pinbay' => 'bay4',
        'tigerwoodsbay' => 'bay1',
        'jacknicklausbay' => 'bay2',
        'philmickelsonbay' => 'bay3',
        'rorymcilroybay' => 'bay4',
        'bay1' => 'bay1',
        'bay2' => 'bay2',
        'bay3' => 'bay3',
        'bay4' => 'bay4',
    );

    return isset($mapping[$normalized]) ? $mapping[$normalized] : $normalized;
}

function ttn_booking_get_default_bays() {
    return array(
        'bay-1' => array('name' => 'Apex', 'type' => 'dual', 'location' => 'front-right', 'premium' => false, 'thumbnail_id' => 0),
        'bay-2' => array('name' => 'Nexus', 'type' => 'dual', 'location' => 'front-left', 'premium' => false, 'thumbnail_id' => 0),
        'bay-3' => array('name' => 'Fairway', 'type' => 'right-handed', 'location' => 'back-right', 'premium' => false, 'thumbnail_id' => 0),
        'bay-4' => array('name' => 'Pin', 'type' => 'right-handed', 'location' => 'back-left', 'premium' => false, 'thumbnail_id' => 0),
    );
}

function ttn_booking_get_bay_configs() {
    $bays = get_option('ttn_bays', null);
    $needs_update = false;

    if (!is_array($bays) || empty($bays)) {
        $bays = ttn_booking_get_default_bays();
        $needs_update = true;
    } else {
        // Automatically upgrade legacy bay names (Bay 1, Bay 2, etc.) to new names
        $legacy_map = array(
            'bay-1' => 'Apex',
            'bay-2' => 'Nexus',
            'bay-3' => 'Fairway',
            'bay-4' => 'Pin',
        );
        $legacy_types = array(
            'bay-1' => 'dual',
            'bay-2' => 'dual',
            'bay-3' => 'right-handed',
            'bay-4' => 'right-handed',
        );
        foreach ($legacy_map as $k => $new_name) {
            if (isset($bays[$k]['name']) && preg_match('/^(Bay\s*[1-4]|tiger|jack|phil|rory)/i', $bays[$k]['name'])) {
                $bays[$k]['name'] = $new_name;
                $bays[$k]['type'] = $legacy_types[$k];
                $needs_update = true;
            }
        }
    }

    if ($needs_update) {
        update_option('ttn_bays', $bays);
        if (function_exists('ttn_booking_sync_bay_products')) {
            ttn_booking_sync_bay_products($bays);
        }
    }

    return $bays;
}

function ttn_booking_get_bay_config($bay_name) {
    $bays = ttn_booking_get_bay_configs();
    $normalized = ttn_normalize_bay_name($bay_name);

    foreach ($bays as $bay_key => $bay) {
        if ($normalized === ttn_normalize_bay_name($bay_key) || $normalized === ttn_normalize_bay_name($bay['name'])) {
            return array_merge(array('key' => $bay_key), $bay);
        }
    }

    return null;
}

function ttn_booking_get_bay_thumbnail_url($bay_name, $size = 'medium') {
    $bay = ttn_booking_get_bay_config($bay_name);
    $thumbnail_id = $bay ? absint($bay['thumbnail_id'] ?? 0) : 0;
    return $thumbnail_id ? (wp_get_attachment_image_url($thumbnail_id, $size) ?: '') : '';
}

function ttn_booking_get_hourly_price($bay_name = '') {
    $bay = $bay_name ? ttn_booking_get_bay_config($bay_name) : null;
    $standard_price = (float) get_option('ttn_standard_hourly_price', 50);
    $premium_price = (float) get_option('ttn_premium_hourly_price', 65);

    return $bay && !empty($bay['premium']) ? $premium_price : $standard_price;
}

function ttn_booking_sync_bay_products($bays) {
    if (!function_exists('wc_get_products') || !class_exists('WC_Product_Simple')) {
        return;
    }

    foreach ($bays as $bay_key => $bay) {
        $products = wc_get_products(array('sku' => $bay_key, 'limit' => 1, 'status' => 'any'));
        $product = !empty($products) ? $products[0] : new WC_Product_Simple();
        $product->set_name($bay['name'] . ' Rental');
        $product->set_sku($bay_key);
        $product->set_regular_price((string) ttn_booking_get_hourly_price($bay_key));
        $product->set_price((string) ttn_booking_get_hourly_price($bay_key));
        $product->set_status('publish');
        $product->set_catalog_visibility('hidden');
        $product->set_virtual(true);
        $product->set_image_id(absint($bay['thumbnail_id'] ?? 0));
        $product->save();
    }
}

/**
 * Convert any bay name format to the current display label.
 */
function ttn_get_bay_display_name($bay_name) {
    $bay = ttn_booking_get_bay_config($bay_name);
    return $bay ? $bay['name'] : (string) $bay_name;
}

function ttn_booking_get_order_payment_details($order_id) {
    if (!$order_id || !function_exists('wc_get_order')) {
        return array();
    }

    $order = wc_get_order($order_id);
    if (!$order) {
        return array();
    }

    $last_four = '';
    $card_brand = '';
    foreach ($order->get_meta_data() as $meta) {
        $meta_key = strtolower((string) $meta->key);
        $meta_value = is_scalar($meta->value) ? (string) $meta->value : '';

        if (!$last_four && preg_match('/(last4|last_4|last_four|card_number)/', $meta_key) && preg_match('/(\d{4})$/', $meta_value, $matches)) {
            $last_four = $matches[1];
        }

        if (!$card_brand && preg_match('/(card_type|card_brand|brand|source_type)/', $meta_key) && $meta_value !== '') {
            $card_brand = $meta_value;
        }
    }

    return array(
        'order_id' => $order->get_id(),
        'order_status' => wc_get_order_status_name($order->get_status()),
        'payment_method' => $order->get_payment_method_title(),
        'paid_at' => $order->get_date_paid() ? $order->get_date_paid()->date_i18n(get_option('date_format')) : '',
        'card_last_four' => $last_four,
        'card_brand' => $card_brand ? ucfirst($card_brand) : '',
    );
}

/**
 * Amounts actually charged for one booking order line (after coupons, including tax).
 */
function ttn_booking_get_item_charge_summary($item, $order) {
    $subtotal = (float) $item->get_subtotal() + (float) $item->get_subtotal_tax();
    $paid = (float) $item->get_total() + (float) $item->get_total_tax();
    $discount = max(0, round($subtotal - $paid, 2));

    return array(
        'paid' => round($paid, 2),
        'discount' => $discount,
        'coupons' => $discount > 0 ? array_values(array_map('strval', $order->get_coupon_codes())) : array(),
    );
}

/**
 * Charged amount, discount, and coupons for a booking. Falls back to the
 * WooCommerce order for bookings created before these values were stored.
 */
function ttn_booking_get_charge_summary($booking_id) {
    $paid = get_post_meta($booking_id, 'ttn_booking_amount_paid', true);
    if ($paid !== '') {
        $coupons = get_post_meta($booking_id, 'ttn_booking_coupon_codes', true);
        return array(
            'paid' => (float) $paid,
            'discount' => (float) get_post_meta($booking_id, 'ttn_booking_discount', true),
            'coupons' => is_array($coupons) ? $coupons : array(),
        );
    }

    $order_id = (int) get_post_meta($booking_id, 'ttn_booking_order_id', true);
    if (!$order_id || !function_exists('wc_get_order')) {
        return null;
    }
    $order = wc_get_order($order_id);
    if (!$order) {
        return null;
    }

    $bay = get_post_meta($booking_id, 'ttn_booking_bay', true);
    $date = get_post_meta($booking_id, 'ttn_booking_date', true);
    $time = get_post_meta($booking_id, 'ttn_booking_time', true);
    foreach ($order->get_items() as $item) {
        if ($item->get_meta('ttn_booking_bay') === $bay
            && $item->get_meta('ttn_booking_date') === $date
            && $item->get_meta('ttn_booking_time') === $time) {
            return ttn_booking_get_item_charge_summary($item, $order);
        }
    }

    return null;
}

function ttn_booking_belongs_to_user($booking_id, $email, $user_id = 0) {
    $owner_id = (int) get_post_meta($booking_id, 'ttn_booking_user_id', true);
    if ($owner_id) {
        if (!$user_id) {
            $user = get_user_by('email', $email);
            $user_id = $user ? (int) $user->ID : 0;
        }
        return $user_id > 0 && $owner_id === (int) $user_id;
    }
    $booking_email = (string) get_post_meta($booking_id, 'ttn_booking_email', true);
    return $email !== '' && strcasecmp($booking_email, $email) === 0;
}

/**
 * Get account-owned bookings, with an email fallback only for ownerless legacy records.
 */
function ttn_get_user_bookings($email, $user_id = 0) {
    if (!$user_id) {
        $user = get_user_by('email', $email);
        $user_id = $user ? (int) $user->ID : 0;
    }
    $user_bookings = array();
    $posts = get_posts(array(
        'post_type' => 'ttn_booking',
        'numberposts' => -1,
        'post_status' => 'publish',
        'fields' => 'ids',
    ));

    foreach ($posts as $post_id) {
        if (get_post_meta($post_id, 'ttn_booking_parent_id', true)) {
            continue;
        }
        if (ttn_booking_belongs_to_user($post_id, $email, $user_id)) {
            $user_bookings[] = array(
                'ID' => $post_id,
                'bay' => ttn_get_bay_display_name(get_post_meta($post_id, 'ttn_booking_bay', true)),
                'date' => get_post_meta($post_id, 'ttn_booking_date', true),
                'time' => get_post_meta($post_id, 'ttn_booking_time', true),
                'duration' => intval(get_post_meta($post_id, 'ttn_booking_duration', true) ?: 1),
                'players' => intval(get_post_meta($post_id, 'ttn_booking_players', true) ?: 1),
                'phone' => get_post_meta($post_id, 'ttn_booking_phone', true),
                'name' => get_post_meta($post_id, 'ttn_booking_name', true),
                'status' => get_post_meta($post_id, 'ttn_booking_status', true) ?: 'confirmed',
                'updated_at' => get_post_meta($post_id, 'ttn_booking_updated_at', true) ?: get_the_modified_date('Y-m-d H:i:s', $post_id),
                'payment_status' => get_post_meta($post_id, 'ttn_booking_payment_status', true),
                'member_free_hours' => intval(get_post_meta($post_id, 'ttn_booking_member_free_hours', true)),
                'payment' => ttn_booking_get_order_payment_details(get_post_meta($post_id, 'ttn_booking_order_id', true)),
                'booking_reference' => 'TTN-' . str_pad((string) $post_id, 6, '0', STR_PAD_LEFT),
            );
        }
    }

    return $user_bookings;
}

/**
 * Save booking metadata for a post
 * @param int $post_id
 * @param array $booking_data Associative array with keys: name, phone, email, bay, date, time, duration, total_price, payment_status, stripe_token, parent_id
 */
function ttn_save_booking_metadata($post_id, $booking_data) {
    if (isset($booking_data['name'])) {
        update_post_meta($post_id, 'ttn_booking_name', $booking_data['name']);
    }
    if (isset($booking_data['phone'])) {
        update_post_meta($post_id, 'ttn_booking_phone', $booking_data['phone']);
    }
    if (isset($booking_data['email'])) {
        update_post_meta($post_id, 'ttn_booking_email', $booking_data['email']);
    }
    if (isset($booking_data['bay'])) {
        update_post_meta($post_id, 'ttn_booking_bay', $booking_data['bay']);
    }
    if (isset($booking_data['date'])) {
        update_post_meta($post_id, 'ttn_booking_date', $booking_data['date']);
    }
    if (isset($booking_data['time'])) {
        update_post_meta($post_id, 'ttn_booking_time', $booking_data['time']);
    }
    if (isset($booking_data['duration'])) {
        update_post_meta($post_id, 'ttn_booking_duration', $booking_data['duration']);
    }
    if (isset($booking_data['players'])) {
        update_post_meta($post_id, 'ttn_booking_players', $booking_data['players']);
    }
    if (isset($booking_data['club_preference'])) {
        update_post_meta($post_id, 'ttn_booking_club_preference', $booking_data['club_preference']);
    }
    if (isset($booking_data['member_booking'])) {
        update_post_meta($post_id, 'ttn_booking_member_booking', $booking_data['member_booking']);
    }
    if (isset($booking_data['total_price'])) {
        update_post_meta($post_id, 'ttn_booking_total_price', $booking_data['total_price']);
    }
    if (isset($booking_data['guest_charge'])) {
        update_post_meta($post_id, 'ttn_booking_guest_charge', max(0, (float) $booking_data['guest_charge']));
    }
    if (isset($booking_data['member_free_hours'])) {
        update_post_meta($post_id, 'ttn_booking_member_free_hours', max(0, (int) $booking_data['member_free_hours']));
    }
    if (isset($booking_data['payment_status'])) {
        update_post_meta($post_id, 'ttn_booking_payment_status', $booking_data['payment_status']);
    }
    if (isset($booking_data['parent_id'])) {
        update_post_meta($post_id, 'ttn_booking_parent_id', $booking_data['parent_id']);
    }
    if (!empty($booking_data['user_id'])) {
        update_post_meta($post_id, 'ttn_booking_user_id', (int) $booking_data['user_id']);
    }
    if (isset($booking_data['status'])) {
        update_post_meta($post_id, 'ttn_booking_status', $booking_data['status']);
    }
    if (isset($booking_data['updated_at'])) {
        update_post_meta($post_id, 'ttn_booking_updated_at', $booking_data['updated_at']);
    }
}

function ttn_booking_get_public_time_slots() {
    return array(
        array('label' => '10:00 AM', 'start' => '10:00'),
        array('label' => '11:00 AM', 'start' => '11:00'),
        array('label' => '12:00 PM', 'start' => '12:00'),
        array('label' => '1:00 PM', 'start' => '13:00'),
        array('label' => '2:00 PM', 'start' => '14:00'),
        array('label' => '3:00 PM', 'start' => '15:00'),
        array('label' => '4:00 PM', 'start' => '16:00'),
        array('label' => '5:00 PM', 'start' => '17:00'),
        array('label' => '6:00 PM', 'start' => '18:00'),
        array('label' => '7:00 PM', 'start' => '19:00'),
        array('label' => '8:00 PM', 'start' => '20:00'),
        array('label' => '9:00 PM', 'start' => '21:00'),
    );
}

function ttn_booking_get_all_time_slots() {
    $slots = array();
    for ($hour = 0; $hour < 24; $hour++) {
        $display_hour = $hour % 12 ?: 12;
        $period = $hour < 12 ? 'AM' : 'PM';
        $slots[] = array(
            'label' => $display_hour . ':00 ' . $period,
            'start' => sprintf('%02d:00', $hour),
        );
    }

    return apply_filters('ttn_get_time_slots', $slots);
}

function ttn_booking_get_paid_membership_package_name($user_id) {
    if (!$user_id || !function_exists('golf_simulator_theme_get_user_membership_record')) {
        return '';
    }

    $membership = golf_simulator_theme_get_user_membership_record($user_id);
    if (!$membership || 'active' !== ($membership->status ?? '') || 'paid' !== ($membership->payment_status ?? '')) {
        return '';
    }

    $package_name = strtoupper((string) $membership->package_name);
    return 'EAGLE' === $package_name ? 'ALBATROSS' : $package_name;
}

function ttn_booking_get_time_slots($user_id = null) {
    $user_id = null === $user_id ? get_current_user_id() : absint($user_id);
    if (ttn_booking_get_paid_membership_package_name($user_id)) {
        return ttn_booking_get_all_time_slots();
    }

    return apply_filters('ttn_get_time_slots', ttn_booking_get_public_time_slots());
}

function ttn_booking_get_member_daily_free_hours($user_id) {
    $allowances = array('PAR' => 1, 'BIRDIE' => 1, 'ALBATROSS' => 2);
    $package_name = ttn_booking_get_paid_membership_package_name($user_id);
    return $allowances[$package_name] ?? 0;
}

function ttn_booking_get_member_included_guest_count($user_id) {
    $included_guests = array('PAR' => 0, 'BIRDIE' => 1, 'ALBATROSS' => 2);
    $package_name = ttn_booking_get_paid_membership_package_name($user_id);
    return $included_guests[$package_name] ?? 0;
}

function ttn_booking_get_membership_booking_window_days($user_id) {
    $package_name = ttn_booking_get_paid_membership_package_name($user_id);
    $windows = array('PAR' => 7, 'BIRDIE' => 14, 'ALBATROSS' => 21);
    return $windows[$package_name] ?? 7;
}

function ttn_booking_get_membership_max_booking_date($user_id) {
    $window_days = ttn_booking_get_membership_booking_window_days($user_id);
    if (!$window_days) {
        return '';
    }

    $timezone = wp_timezone();
    $today = new DateTimeImmutable(current_time('Y-m-d'), $timezone);
    return $today->modify('+' . $window_days . ' days')->format('Y-m-d');
}

function ttn_booking_is_date_within_membership_window($user_id, $date) {
    $window_days = ttn_booking_get_membership_booking_window_days($user_id);
    if (!$window_days) {
        return true;
    }

    $timezone = wp_timezone();
    $selected_date = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $date, $timezone);
    if (!$selected_date || $selected_date->format('Y-m-d') !== $date) {
        return false;
    }

    $today = new DateTimeImmutable(current_time('Y-m-d'), $timezone);
    return $selected_date >= $today && $selected_date <= $today->modify('+' . $window_days . ' days');
}

function ttn_booking_get_member_guest_charge($user_id, $players, $duration) {
    if (!ttn_booking_get_paid_membership_package_name($user_id)) {
        return 0.0;
    }

    $guest_count = min(3, max(0, absint($players) - 1));
    $chargeable_guests = max(0, $guest_count - ttn_booking_get_member_included_guest_count($user_id));
    return $chargeable_guests * 15 * max(1, min(8, absint($duration)));
}

function ttn_booking_get_bays() {
    $bays = array();
    foreach (ttn_booking_get_bay_configs() as $bay_key => $bay) {
        $bays[$bay_key] = $bay['name'];
    }
    return $bays;
}

function ttn_booking_can_manage() {
    return current_user_can('manage_options') || current_user_can('manage_woocommerce');
}

function ttn_booking_bays_admin_page() {
    if (!ttn_booking_can_manage()) {
        wp_die('Unauthorized');
    }

    if (isset($_POST['ttn_bays_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ttn_bays_nonce'])), 'ttn_save_bays')) {
        $posted_bays = isset($_POST['bays']) && is_array($_POST['bays']) ? $_POST['bays'] : array();
        $bays = array();
        foreach ($posted_bays as $bay_key => $posted_bay) {
            $bay_key = sanitize_key($bay_key);
            $name = sanitize_text_field(wp_unslash($posted_bay['name'] ?? ''));
            if (!$bay_key || !$name) {
                continue;
            }
            $existing_bays = get_option('ttn_bays', array());
            $existing_thumbnail_id = isset($existing_bays[$bay_key]['thumbnail_id']) ? absint($existing_bays[$bay_key]['thumbnail_id']) : 0;
            $bays[$bay_key] = array(
                'name' => $name,
                'type' => sanitize_key($posted_bay['type'] ?? 'right-handed'),
                'location' => sanitize_key($posted_bay['location'] ?? 'front-right'),
                'premium' => !empty($posted_bay['premium']),
                'thumbnail_id' => absint($posted_bay['thumbnail_id'] ?? $existing_thumbnail_id),
            );
        }

        if (isset($_POST['new_bay_name']) && trim(wp_unslash($_POST['new_bay_name'])) !== '') {
            $new_key = 'bay-' . wp_generate_password(8, false, false);
            $bays[$new_key] = array(
                'name' => sanitize_text_field(wp_unslash($_POST['new_bay_name'])),
                'type' => sanitize_key($_POST['new_bay_type'] ?? 'right-handed'),
                'location' => sanitize_key($_POST['new_bay_location'] ?? 'front-right'),
                'premium' => !empty($_POST['new_bay_premium']),
                'thumbnail_id' => 0,
            );
        }

        update_option('ttn_bays', $bays);
        update_option('ttn_standard_hourly_price', max(0, (float) ($_POST['standard_hourly_price'] ?? 50)));
        update_option('ttn_premium_hourly_price', max(0, (float) ($_POST['premium_hourly_price'] ?? 65)));
        update_option('ttn_booking_notification_email', sanitize_email(wp_unslash($_POST['booking_notification_email'] ?? 'sales@teetimenexus.com')));
        ttn_booking_sync_bay_products($bays);
        echo '<div class="notice notice-success is-dismissible"><p>Bay settings saved.</p></div>';
    }

    $bays = ttn_booking_get_bay_configs();
    wp_enqueue_media();
    $types = array('right-handed' => 'Right-handed', 'left-handed' => 'Left-handed', 'dual' => 'Dual');
    $locations = array('front-right' => 'Front right', 'front-left' => 'Front left', 'back-right' => 'Back right', 'back-left' => 'Back left');
    ?>
    <div class="wrap">
        <h1>Booking Bays</h1>
        <form method="post">
            <?php wp_nonce_field('ttn_save_bays', 'ttn_bays_nonce'); ?>
            <table class="widefat striped">
                <thead><tr><th>Name</th><th>Type</th><th>Location</th><th>Premium</th><th>Thumbnail</th></tr></thead>
                <tbody>
                <?php foreach ($bays as $bay_key => $bay) : ?>
                    <?php
                    $thumbnail_id = absint($bay['thumbnail_id'] ?? 0);
                    $thumbnail_url = $thumbnail_id ? wp_get_attachment_image_url($thumbnail_id, 'thumbnail') : '';
                    $thumbnail_field_id = 'ttn-bay-thumbnail-' . sanitize_html_class($bay_key);
                    $thumbnail_preview_id = 'ttn-bay-thumbnail-preview-' . sanitize_html_class($bay_key);
                    ?>
                    <tr>
                        <td><input class="regular-text" name="bays[<?php echo esc_attr($bay_key); ?>][name]" value="<?php echo esc_attr($bay['name']); ?>" required></td>
                        <td><select name="bays[<?php echo esc_attr($bay_key); ?>][type]"><?php foreach ($types as $value => $label) : ?><option value="<?php echo esc_attr($value); ?>" <?php selected($bay['type'], $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></td>
                        <td><select name="bays[<?php echo esc_attr($bay_key); ?>][location]"><?php foreach ($locations as $value => $label) : ?><option value="<?php echo esc_attr($value); ?>" <?php selected($bay['location'], $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></td>
                        <td><label><input type="checkbox" name="bays[<?php echo esc_attr($bay_key); ?>][premium]" value="1" <?php checked(!empty($bay['premium'])); ?>> Premium price</label></td>
                        <td class="ttn-bay-thumbnail-cell">
                            <input type="hidden" id="<?php echo esc_attr($thumbnail_field_id); ?>" name="bays[<?php echo esc_attr($bay_key); ?>][thumbnail_id]" value="<?php echo esc_attr($thumbnail_id); ?>">
                            <img id="<?php echo esc_attr($thumbnail_preview_id); ?>" src="<?php echo esc_url($thumbnail_url); ?>" alt="" <?php echo $thumbnail_url ? '' : 'hidden'; ?>>
                            <button type="button" class="button ttn-select-bay-thumbnail" data-field="<?php echo esc_attr($thumbnail_field_id); ?>" data-preview="<?php echo esc_attr($thumbnail_preview_id); ?>">Choose image</button>
                            <button type="button" class="button-link ttn-clear-bay-thumbnail" data-field="<?php echo esc_attr($thumbnail_field_id); ?>" data-preview="<?php echo esc_attr($thumbnail_preview_id); ?>">Remove</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <tr>
                    <td><input class="regular-text" name="new_bay_name" placeholder="New bay name"></td>
                    <td><select name="new_bay_type"><?php foreach ($types as $value => $label) : ?><option value="<?php echo esc_attr($value); ?>"><?php echo esc_html($label); ?></option><?php endforeach; ?></select></td>
                    <td><select name="new_bay_location"><?php foreach ($locations as $value => $label) : ?><option value="<?php echo esc_attr($value); ?>"><?php echo esc_html($label); ?></option><?php endforeach; ?></select></td>
                    <td><label><input type="checkbox" name="new_bay_premium" value="1"> Premium price</label></td>
                    <td><span class="description">Save the new bay first, then choose its thumbnail.</span></td>
                </tr>
                </tbody>
            </table>
            <h2>Hourly prices</h2>
            <p><label>Standard <input type="number" min="0" step="0.01" name="standard_hourly_price" value="<?php echo esc_attr(get_option('ttn_standard_hourly_price', 50)); ?>"></label>
            <label>Premium <input type="number" min="0" step="0.01" name="premium_hourly_price" value="<?php echo esc_attr(get_option('ttn_premium_hourly_price', 65)); ?>"></label></p>
            <h2>Booking notifications</h2>
            <p><label>Alert email <input type="email" class="regular-text" name="booking_notification_email" value="<?php echo esc_attr(ttn_booking_get_notification_email()); ?>"></label></p>
            <p><button type="submit" class="button button-primary">Save Bay Settings</button></p>
        </form>
    </div>
    <script>
    jQuery(function ($) {
        $(document).on('click', '.ttn-select-bay-thumbnail', function (event) {
            event.preventDefault();
            const button = $(this);
            const frame = wp.media({ title: 'Choose bay thumbnail', button: { text: 'Use this image' }, multiple: false, library: { type: 'image' } });
            frame.on('select', function () {
                const image = frame.state().get('selection').first().toJSON();
                const previewUrl = image.sizes && image.sizes.thumbnail ? image.sizes.thumbnail.url : image.url;
                $('#' + button.data('field')).val(image.id);
                $('#' + button.data('preview')).attr('src', previewUrl).prop('hidden', false);
            });
            frame.open();
        });
        $(document).on('click', '.ttn-clear-bay-thumbnail', function (event) {
            event.preventDefault();
            const button = $(this);
            $('#' + button.data('field')).val('0');
            $('#' + button.data('preview')).attr('src', '').prop('hidden', true);
        });
    });
    </script>
    <?php
}

function ttn_booking_get_booking_records() {
    $posts = get_posts(array(
        'post_type' => 'ttn_booking',
        'numberposts' => -1,
        'post_status' => 'publish',
        'fields' => 'ids',
    ));

    $records = array();

    foreach ($posts as $post_id) {
        // Exclude cancelled bookings from blocking calendar slots
        if (get_post_meta($post_id, 'ttn_booking_status', true) === 'cancelled') {
            continue;
        }

        $stored_bay = get_post_meta($post_id, 'ttn_booking_bay', true);
        $records[] = array(
            'id' => $post_id,
            'bay' => ttn_get_bay_display_name($stored_bay),
            'bay_key' => ttn_booking_get_bay_config($stored_bay) ? ttn_booking_get_bay_config($stored_bay)['key'] : $stored_bay,
            'date' => get_post_meta($post_id, 'ttn_booking_date', true),
            'time' => get_post_meta($post_id, 'ttn_booking_time', true),
        );
    }

    return $records;
}

function ttn_booking_get_booked_slots($bay, $date) {
    $bookings = ttn_booking_get_booking_records();
    $booked = array();
    
    // Normalize the incoming bay name
    $bay_normalized = ttn_normalize_bay_name($bay);

    foreach ($bookings as $booking) {
        // Normalize stored bay name for comparison
        $stored_bay = ttn_normalize_bay_name(isset($booking['bay_key']) ? $booking['bay_key'] : $booking['bay']);
        if ($stored_bay === $bay_normalized && $booking['date'] === $date) {
            $booked[] = $booking['time'];
        }
    }

    return array_values(array_unique($booked));
}

function ttn_booking_is_slot_in_past($date, $time_start) {
    $timezone = wp_timezone();
    $slot_datetime = new DateTime($date . ' ' . $time_start, $timezone);
    $now = new DateTime('now', $timezone);

    return $slot_datetime < $now;
}

/**
 * Hours remaining between now and a booking's scheduled start (negative if already started/past).
 */
function ttn_booking_hours_until_start($date, $time_label) {
    $time_slots = ttn_booking_get_all_time_slots();
    $slot_index = array_search(ttn_normalize_string($time_label), array_map('ttn_normalize_string', array_column($time_slots, 'label')), true);
    if ($slot_index === false) {
        return null;
    }

    $timezone = wp_timezone();
    $start_datetime = new DateTime($date . ' ' . $time_slots[$slot_index]['start'], $timezone);
    $now = new DateTime('now', $timezone);

    return ($start_datetime->getTimestamp() - $now->getTimestamp()) / HOUR_IN_SECONDS;
}

/**
 * Whether a booking is still eligible for self-service cancellation/modification (24hr cutoff).
 */
function ttn_booking_is_within_self_service_window($date, $time_label) {
    $hours_until = ttn_booking_hours_until_start($date, $time_label);
    return $hours_until !== null && $hours_until >= 24;
}

function ttn_booking_get_consecutive_slots($start_index, $duration, $time_slots) {
    // Get consecutive time slots starting from start_index
    $slots = array();
    for ($i = 0; $i < $duration; $i++) {
        if (isset($time_slots[$start_index + $i])) {
            $slots[] = $time_slots[$start_index + $i];
        }
    }
    return $slots;
}

function ttn_booking_check_availability_for_duration($bay, $date, $start_time_label, $duration, $time_slots, $bookings) {
    // Find the starting slot index
    $start_index = null;
    foreach ($time_slots as $index => $slot) {
        if ($slot['label'] === $start_time_label) {
            $start_index = $index;
            break;
        }
    }

    if ($start_index === null) {
        return false; // Invalid start time
    }

    $slot_count = count($time_slots);
    $allows_overnight = $slot_count === 24 && ($time_slots[0]['start'] ?? '') === '00:00';
    if (!$slot_count || (!$allows_overnight && $start_index + $duration > $slot_count)) {
        return false; // Not enough slots remaining
    }

    $booking_date = DateTimeImmutable::createFromFormat('!Y-m-d', $date, wp_timezone());
    if (!$booking_date) {
        return false;
    }

    // Normalize bay name for comparison
    $bay_normalized = ttn_normalize_bay_name($bay);

    // Check if ANY of the consecutive slots are booked
    for ($i = 0; $i < $duration; $i++) {
        $absolute_index = $start_index + $i;
        $day_offset = intdiv($absolute_index, $slot_count);
        $slot = $time_slots[$absolute_index % $slot_count];
        $slot_date = $booking_date->modify('+' . $day_offset . ' days')->format('Y-m-d');
        
        // Check if this slot is booked
        foreach ($bookings as $booking) {
            if ($booking['date'] === $slot_date) {
                $booking_bay = ttn_normalize_bay_name(isset($booking['bay_key']) ? $booking['bay_key'] : $booking['bay']);
                
                if ($booking_bay === $bay_normalized && $booking['time'] === $slot['label']) {
                    return false; // Slot is booked
                }
            }
        }
    }

    return true; // All slots are available
}

/**
 * Finds alternative slot suggestions when a requested tee time has been booked by another customer.
 * - Searches for other bays available at the exact same date and time.
 * - Searches for the next available time slots in the same bay on that date.
 */
function ttn_booking_find_alternative_slots($bay, $date, $time, $duration, $user_id = 0) {
    $alternatives = array(
        'bay_alternatives' => array(),
        'time_alternatives' => array(),
    );

    $user_id = $user_id ? (int) $user_id : get_current_user_id();
    $time_slots = ttn_booking_get_time_slots($user_id);
    $bookings = ttn_booking_get_booking_records();
    $bay_configs = ttn_booking_get_bay_configs();
    $requested_bay_norm = sanitize_key(ttn_normalize_bay_name($bay));

    // 1. Same time, other bays
    foreach ($bay_configs as $key => $config) {
        $other_bay_name = $config['name'] ?? $key;
        $other_bay_norm = sanitize_key(ttn_normalize_bay_name($other_bay_name));
        if ($other_bay_norm === $requested_bay_norm) {
            continue;
        }

        if (ttn_booking_check_availability_for_duration($other_bay_name, $date, $time, $duration, $time_slots, $bookings)) {
            $alternatives['bay_alternatives'][] = array(
                'bay' => $other_bay_name,
                'bay_key' => $key,
                'date' => $date,
                'time' => $time,
                'duration' => $duration,
            );
        }
    }

    // 2. Same bay, other time slots on the same date
    $current_slot_index = array_search($time, array_column($time_slots, 'label'), true);
    if ($current_slot_index !== false) {
        foreach ($time_slots as $idx => $slot) {
            if ($slot['label'] === $time) {
                continue;
            }
            if (ttn_booking_is_slot_in_past($date, $slot['start'])) {
                continue;
            }

            if (ttn_booking_check_availability_for_duration($bay, $date, $slot['label'], $duration, $time_slots, $bookings)) {
                $distance = abs($idx - $current_slot_index);
                $alternatives['time_alternatives'][] = array(
                    'bay' => $bay,
                    'date' => $date,
                    'time' => $slot['label'],
                    'duration' => $duration,
                    'distance' => $distance,
                );
            }
        }

        usort($alternatives['time_alternatives'], function ($a, $b) {
            return $a['distance'] <=> $b['distance'];
        });

        $alternatives['time_alternatives'] = array_slice($alternatives['time_alternatives'], 0, 3);
        foreach ($alternatives['time_alternatives'] as &$alt) {
            unset($alt['distance']);
        }
        unset($alt);
    }

    return $alternatives;
}

/**
 * Formats alternative slot suggestions as friendly user-facing text.
 */
function ttn_booking_format_alternatives_message($alternatives) {
    $parts = array();

    if (!empty($alternatives['bay_alternatives'])) {
        $bay_names = array();
        foreach ($alternatives['bay_alternatives'] as $alt) {
            $bay_names[] = ttn_get_bay_display_name($alt['bay']);
        }
        $parts[] = sprintf(
            __('Good news: %s %s available at the same time (%s)!', 'tee-time-nexus-bookings'),
            implode(' and ', array_slice($bay_names, 0, 2)),
            count($bay_names) > 1 ? __('are', 'tee-time-nexus-bookings') : __('is', 'tee-time-nexus-bookings'),
            $alternatives['bay_alternatives'][0]['time']
        );
    }

    if (!empty($alternatives['time_alternatives'])) {
        $times = array_column(array_slice($alternatives['time_alternatives'], 0, 2), 'time');
        $parts[] = sprintf(
            __('Or choose another time in %s: %s.', 'tee-time-nexus-bookings'),
            ttn_get_bay_display_name($alternatives['time_alternatives'][0]['bay']),
            implode(' or ', $times)
        );
    }

    return implode(' ', $parts);
}

/**
 * Concurrency control: Atomic execution locks for payment completion.
 */
function ttn_booking_acquire_slot_execution_lock($lock_key, $ttl = 25) {
    $token = wp_generate_password(24, false);
    $value = wp_json_encode(array('token' => $token, 'expires' => time() + $ttl));
    if (!add_option($lock_key, $value, '', false)) {
        $old = get_option($lock_key);
        $decoded = is_string($old) ? json_decode($old, true) : null;
        if (!is_array($decoded) || ($decoded['expires'] ?? PHP_INT_MAX) > time()) {
            return false;
        }
        global $wpdb;
        if ($wpdb) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $lock_key, $old));
        } else {
            delete_option($lock_key);
        }
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($lock_key, 'options');
        }
        if (!add_option($lock_key, $value, '', false)) {
            return false;
        }
    }
    $GLOBALS['ttn_slot_exec_locks'][$lock_key] = $value;
    return true;
}

function ttn_booking_release_slot_execution_lock($lock_key) {
    $value = $GLOBALS['ttn_slot_exec_locks'][$lock_key] ?? null;
    if ($value !== null && get_option($lock_key) === $value) {
        delete_option($lock_key);
    }
    unset($GLOBALS['ttn_slot_exec_locks'][$lock_key]);
}

function ttn_booking_get_calendar_html($bay = '') {
    $month = current_time('m');
    $year = current_time('Y');
    $date = new DateTime($year . '-' . $month . '-01');
    $days_in_month = (int) $date->format('t');
    $first_day_offset = (int) $date->format('w');
    $month_name = $date->format('F Y');
    $bookings = ttn_booking_get_booking_records();
    $booked_dates = array();

    foreach ($bookings as $booking) {
        if ($bay && ttn_normalize_bay_name(isset($booking['bay_key']) ? $booking['bay_key'] : $booking['bay']) !== ttn_normalize_bay_name($bay)) {
            continue;
        }

        if (!empty($booking['date']) && substr($booking['date'], 0, 7) === $date->format('Y-m')) {
            $booked_dates[] = $booking['date'];
        }
    }

    $calendar = '<div class="booking-calendar"><div class="calendar-title">' . esc_html($month_name) . '</div><div class="calendar-weekdays"><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span><span>Sun</span></div><div class="calendar-days">';

    $day_counter = 1;
    $offset = $first_day_offset === 0 ? 6 : $first_day_offset - 1;

    for ($i = 0; $i < $offset; $i++) {
        $calendar .= '<span class="calendar-day empty"></span>';
    }

    for ($day = 1; $day <= $days_in_month; $day++) {
        $day_date = $year . '-' . $month . '-' . str_pad((string) $day, 2, '0', STR_PAD_LEFT);
        $has_bookings = in_array($day_date, $booked_dates, true);
        $classes = 'calendar-day';

        if ($has_bookings) {
            $classes .= ' has-bookings';
        }

        $calendar .= '<span class="' . esc_attr($classes) . '"><strong>' . (int) $day . '</strong>' . ($has_bookings ? '<em>Booked</em>' : '') . '</span>';
        $day_counter++;
    }

    $calendar .= '</div></div>';

    return $calendar;
}

function ttn_booking_get_bay_product_id($bay_name) {
    if (!class_exists('WC_Product_Simple') || !function_exists('wc_get_products')) {
        return 0;
    }

    $bay_config = ttn_booking_get_bay_config($bay_name);
    $sku = $bay_config ? $bay_config['key'] : str_replace(' ', '-', strtolower($bay_name));
    $products = wc_get_products(array('sku' => $sku, 'limit' => 1, 'status' => 'any'));

    if (!empty($products) && isset($products[0])) {
        return $products[0]->get_id();
    }

    ttn_booking_sync_bay_products(ttn_booking_get_bay_configs());
    $products = wc_get_products(array('sku' => $sku, 'limit' => 1, 'status' => 'any'));
    if (!empty($products) && isset($products[0])) {
        return $products[0]->get_id();
    }

    return 0;
}

function ttn_booking_get_member_free_hours_used($user_id, $date) {
    $used_hours = 0;
    $bookings = get_posts(array(
        'post_type' => 'ttn_booking',
        'post_status' => 'publish',
        'numberposts' => -1,
        'meta_query' => array(
            array('key' => 'ttn_booking_user_id', 'value' => $user_id),
            array('key' => 'ttn_booking_date', 'value' => $date),
        ),
        'fields' => 'ids',
    ));
    foreach ($bookings as $booking_id) {
        if (get_post_meta($booking_id, 'ttn_booking_parent_id', true) || get_post_meta($booking_id, 'ttn_booking_status', true) === 'cancelled') {
            continue;
        }
        $free_hours = get_post_meta($booking_id, 'ttn_booking_member_free_hours', true);
        if ('' === $free_hours) {
            $free_hours = ttn_booking_backfill_member_free_hours($booking_id);
        }
        $used_hours += (int) $free_hours;
    }
    return $used_hours;
}

// Bookings created before free hours were persisted on the booking only have them on the WooCommerce order line.
function ttn_booking_backfill_member_free_hours($booking_id) {
    $order_id = absint(get_post_meta($booking_id, 'ttn_booking_order_id', true));
    $order = $order_id && function_exists('wc_get_order') ? wc_get_order($order_id) : null;
    if (!$order) {
        return 0;
    }
    $bay = (string) get_post_meta($booking_id, 'ttn_booking_bay', true);
    $date = (string) get_post_meta($booking_id, 'ttn_booking_date', true);
    $time = (string) get_post_meta($booking_id, 'ttn_booking_time', true);
    foreach ($order->get_items() as $item) {
        if ((string) $item->get_meta('ttn_booking_bay') === $bay && (string) $item->get_meta('ttn_booking_date') === $date
            && (string) $item->get_meta('ttn_booking_time') === $time) {
            $free_hours = max(0, (int) $item->get_meta('ttn_booking_member_free_hours'));
            update_post_meta($booking_id, 'ttn_booking_member_free_hours', $free_hours);
            return $free_hours;
        }
    }
    return 0;
}

function ttn_booking_get_member_free_hours($user_id, $date, $time, $duration) {
    if (!$user_id || !function_exists('golf_simulator_theme_get_user_membership_record')) {
        return 0;
    }

    $package_name = ttn_booking_get_paid_membership_package_name($user_id);
    $daily_allowance = ttn_booking_get_member_daily_free_hours($user_id);
    if (!$daily_allowance) {
        return 0;
    }

    $time_slots = ttn_booking_get_time_slots($user_id);
    $slot_index = array_search($time, array_column($time_slots, 'label'), true);
    if ($slot_index === false) {
        return 0;
    }

    $used_hours = ttn_booking_get_member_free_hours_used($user_id, $date);

    return max(0, min((int) $duration, $daily_allowance - $used_hours));
}

function ttn_booking_add_to_cart_and_redirect($bay_name, $booking_data = array()) {
    if (!class_exists('WC_Cart') || !function_exists('wc_get_checkout_url') || !function_exists('WC') || !function_exists('wc_load_cart')) {
        return false;
    }

    wc_load_cart();

    $product_id = ttn_booking_get_bay_product_id($bay_name);
    if (!$product_id) {
        return false;
    }

    $product = wc_get_product($product_id);
    if ($product && !$product->is_virtual()) {
        $product->set_virtual(true);
        $product->save();
    }

    try {
        $wc = WC();
        if (!$wc || !isset($wc->cart)) {
            return false;
        }

        $cart = $wc->cart;
        if (!$cart) {
            return false;
        }

        $cart->empty_cart();

        $cart_item_data = array();
        if (!empty($booking_data)) {
            $cart_item_data['ttn_booking'] = array(
                'bay' => isset($booking_data['bay']) ? $booking_data['bay'] : $bay_name,
                'date' => isset($booking_data['date']) ? $booking_data['date'] : '',
                'time' => isset($booking_data['time']) ? $booking_data['time'] : '',
                'duration' => isset($booking_data['duration']) ? max(1, min(8, intval($booking_data['duration']))) : 1,
                'players' => isset($booking_data['players']) ? max(1, min(4, intval($booking_data['players']))) : 1,
                'club_preference' => isset($booking_data['club_preference']) ? sanitize_key($booking_data['club_preference']) : 'own-clubs',
                'member_free_hours' => isset($booking_data['member_free_hours']) ? max(0, intval($booking_data['member_free_hours'])) : 0,
                'member_guest_charge' => isset($booking_data['member_guest_charge']) ? max(0, (float) $booking_data['member_guest_charge']) : 0,
                'member_overnight' => !empty($booking_data['member_overnight']),
                'signature' => isset($booking_data['signature']) ? sanitize_file_name($booking_data['signature']) : '',
                'terms_accepted_at' => isset($booking_data['terms_accepted_at']) ? $booking_data['terms_accepted_at'] : '',
            );
        }

        $cart->add_to_cart($product_id, 1, 0, array(), $cart_item_data);

        return wc_get_checkout_url();
    } catch (Exception $e) {
        return false;
    }
}

function ttn_booking_add_extension_to_cart_and_redirect($booking_id, $extension_data) {
    if (!class_exists('WC_Cart') || !function_exists('wc_get_checkout_url') || !function_exists('WC') || !function_exists('wc_load_cart')) {
        return false;
    }

    wc_load_cart();

    $wc = WC();
    if (!$wc || !isset($wc->cart)) {
        return false;
    }

    $bay_name = $extension_data['bay'];
    $product_id = ttn_booking_get_bay_product_id($bay_name);
    if (!$product_id) {
        return false;
    }

    $product = wc_get_product($product_id);
    if ($product && !$product->is_virtual()) {
        $product->set_virtual(true);
        $product->save();
    }

    $wc->cart->empty_cart();

    $cart_item_data = array(
        'ttn_booking_extension' => array(
            'booking_id' => $booking_id,
            'bay' => $extension_data['bay'],
            'date' => $extension_data['date'],
            'time' => $extension_data['time'],
            'duration' => $extension_data['duration'],
            'price_difference' => $extension_data['price_difference'],
            'new_total_price' => $extension_data['new_total_price'],
            'member_free_hours' => $extension_data['member_free_hours'] ?? null,
            'guest_charge' => $extension_data['guest_charge'] ?? null,
            'quote_id' => $extension_data['quote_id'] ?? '',
            'revision' => $extension_data['revision'] ?? '',
        ),
    );

    if (!$wc->cart->add_to_cart($product_id, 1, 0, array(), $cart_item_data)) {
        return false;
    }

    return wc_get_checkout_url();
}

function ttn_booking_set_cart_item_price($cart) {
    if (is_admin() && !defined('DOING_AJAX')) {
        return;
    }

    foreach ($cart->get_cart() as $cart_item) {
        if (!empty($cart_item['ttn_booking_extension']['price_difference']) && isset($cart_item['data'])) {
            $cart_item['data']->set_price((float) $cart_item['ttn_booking_extension']['price_difference']);
        } elseif (!empty($cart_item['ttn_booking']['bay']) && isset($cart_item['data'])) {
            $duration = max(1, min(8, intval($cart_item['ttn_booking']['duration'] ?? 1)));
            $free_hours = max(0, min($duration, intval($cart_item['ttn_booking']['member_free_hours'] ?? 0)));
            $guest_charge = max(0, (float) ($cart_item['ttn_booking']['member_guest_charge'] ?? 0));
            $cart_item['data']->set_price(ttn_booking_get_hourly_price($cart_item['ttn_booking']['bay']) * ($duration - $free_hours) + $guest_charge);
        }
    }
}
add_action('woocommerce_before_calculate_totals', 'ttn_booking_set_cart_item_price', 25);

function ttn_booking_render_cart_item_data($item_data, $cart_item) {
    if (!empty($cart_item['ttn_booking_extension'])) {
        $ext = $cart_item['ttn_booking_extension'];
        $summary = $ext['bay'] . ' • ' . $ext['date'] . ' • ' . $ext['time'] . ' (' . $ext['duration'] . 'h extension)';
        $item_data[] = array(
            'key' => __('Booking Extension', 'tee-time-nexus-bookings'),
            'value' => esc_html($summary),
        );
    } elseif (!empty($cart_item['ttn_booking'])) {
        $booking = $cart_item['ttn_booking'];
        $summary = $booking['bay'] . ' • ' . $booking['date'] . ' • ' . $booking['time'];

        $item_data[] = array(
            'key' => __('Reservation', 'tee-time-nexus-bookings'),
            'value' => esc_html($summary),
        );
        if (!empty($booking['member_free_hours'])) {
            $item_data[] = array(
                'key' => __('Member Credit', 'tee-time-nexus-bookings'),
                'value' => esc_html($booking['member_free_hours'] . ' free ' . ($booking['member_free_hours'] === 1 ? 'hour' : 'hours')),
            );
        }
        if (!empty($booking['member_guest_charge'])) {
            $item_data[] = array(
                'key' => __('Additional guest charge', 'tee-time-nexus-bookings'),
                'value' => wc_price((float) $booking['member_guest_charge']),
            );
        }
    }

    return $item_data;
}
add_filter('woocommerce_get_item_data', 'ttn_booking_render_cart_item_data', 10, 2);

function ttn_booking_store_order_line_data($item, $cart_item_key, $values, $order) {
    if (!empty($values['ttn_booking_extension'])) {
        $ext = $values['ttn_booking_extension'];
        $item->add_meta_data('_ttn_booking_extension_booking_id', $ext['booking_id']);
        $item->add_meta_data('_ttn_booking_extension_bay', $ext['bay']);
        $item->add_meta_data('_ttn_booking_extension_date', $ext['date']);
        $item->add_meta_data('_ttn_booking_extension_time', $ext['time']);
        $item->add_meta_data('_ttn_booking_extension_duration', $ext['duration']);
        $item->add_meta_data('_ttn_booking_extension_price_difference', $ext['price_difference']);
        $item->add_meta_data('_ttn_booking_extension_new_total_price', $ext['new_total_price']);
        foreach (array('member_free_hours', 'guest_charge', 'quote_id', 'revision') as $key) {
            if (isset($ext[$key])) {
                $item->add_meta_data('_ttn_booking_extension_' . $key, $ext[$key]);
            }
        }
    } elseif (!empty($values['ttn_booking'])) {
        $booking = $values['ttn_booking'];
        $item->add_meta_data('ttn_booking_bay', $booking['bay']);
        $item->add_meta_data('ttn_booking_date', $booking['date']);
        $item->add_meta_data('ttn_booking_time', $booking['time']);
        $item->add_meta_data('ttn_booking_duration', $booking['duration']);
        $item->add_meta_data('ttn_booking_players', $booking['players']);
        $item->add_meta_data('ttn_booking_club_preference', $booking['club_preference'] ?? 'own-clubs');
        $item->add_meta_data('ttn_booking_member_free_hours', $booking['member_free_hours'] ?? 0);
        $item->add_meta_data('_ttn_booking_member_guest_charge', $booking['member_guest_charge'] ?? 0);
        $item->add_meta_data('_ttn_booking_member_overnight', !empty($booking['member_overnight']) ? '1' : '0');
        // Underscore-prefixed so WooCommerce hides these from the customer-facing order view.
        if (!empty($booking['signature'])) {
            $item->add_meta_data('_ttn_booking_signature', $booking['signature']);
        }
        if (!empty($booking['terms_accepted_at'])) {
            $item->add_meta_data('_ttn_booking_terms_accepted_at', $booking['terms_accepted_at']);
        }
    }
}
add_action('woocommerce_checkout_create_order_line_item', 'ttn_booking_store_order_line_data', 10, 4);

// Stored keys stay unchanged (bookings are created from them); only the customer-facing labels/values change.
function ttn_booking_order_meta_labels() {
    return array(
        'ttn_booking_bay' => __('Bay', 'tee-time-nexus-bookings'),
        'ttn_booking_date' => __('Date', 'tee-time-nexus-bookings'),
        'ttn_booking_time' => __('Start time', 'tee-time-nexus-bookings'),
        'ttn_booking_duration' => __('Duration', 'tee-time-nexus-bookings'),
        'ttn_booking_players' => __('Players', 'tee-time-nexus-bookings'),
        'ttn_booking_club_preference' => __('Clubs', 'tee-time-nexus-bookings'),
        'ttn_booking_member_free_hours' => __('Free member hours', 'tee-time-nexus-bookings'),
    );
}

function ttn_booking_order_meta_display_key($display_key, $meta = null, $item = null) {
    $key = is_object($meta) && isset($meta->key) ? $meta->key : $display_key;
    $labels = ttn_booking_order_meta_labels();
    return $labels[$key] ?? $display_key;
}
add_filter('woocommerce_order_item_display_meta_key', 'ttn_booking_order_meta_display_key', 10, 3);

function ttn_booking_order_meta_display_value($display_value, $meta = null, $item = null) {
    $key = is_object($meta) && isset($meta->key) ? $meta->key : '';
    $value = is_object($meta) && isset($meta->value) ? (string) $meta->value : wp_strip_all_tags((string) $display_value);
    switch ($key) {
        case 'ttn_booking_date':
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, wp_timezone());
            return $date && $date->format('Y-m-d') === $value ? esc_html(wp_date('l, F j, Y', $date->getTimestamp(), wp_timezone())) : $display_value;
        case 'ttn_booking_duration':
            $hours = (int) $value;
            return esc_html(sprintf(_n('%d hour', '%d hours', $hours, 'tee-time-nexus-bookings'), $hours));
        case 'ttn_booking_club_preference':
            return esc_html('own-clubs' === $value ? __('Own clubs', 'tee-time-nexus-bookings') : ucwords(str_replace('-', ' ', $value)));
        case 'ttn_booking_member_free_hours':
            $hours = (int) $value;
            return esc_html(sprintf(_n('%d hour', '%d hours', $hours, 'tee-time-nexus-bookings'), $hours));
    }
    return $display_value;
}
add_filter('woocommerce_order_item_display_meta_value', 'ttn_booking_order_meta_display_value', 10, 3);

function ttn_booking_hide_zero_free_hours($formatted_meta, $item) {
    foreach ($formatted_meta as $id => $meta) {
        if ($meta->key === 'ttn_booking_member_free_hours' && (int) $meta->value < 1) {
            unset($formatted_meta[$id]);
        }
    }
    return $formatted_meta;
}
add_filter('woocommerce_order_item_get_formatted_meta_data', 'ttn_booking_hide_zero_free_hours', 10, 2);

function ttn_booking_order_has_booking($order) {
    if (!$order || !is_callable(array($order, 'get_items'))) {
        return false;
    }
    foreach ($order->get_items() as $item) {
        if ($item->get_meta('ttn_booking_bay') || $item->get_meta('_ttn_booking_extension_booking_id')) {
            return true;
        }
    }
    return false;
}

function ttn_booking_current_view_order_is_booking() {
    static $result = null;
    if (null !== $result) {
        return $result;
    }
    $result = false;
    if (!function_exists('wc_get_order') || !function_exists('is_wc_endpoint_url')) {
        return $result;
    }
    $order_id = 0;
    if (is_wc_endpoint_url('order-received')) {
        $order_id = absint(get_query_var('order-received'));
    } elseif (is_wc_endpoint_url('view-order')) {
        $order_id = absint(get_query_var('view-order'));
    }
    $result = $order_id ? ttn_booking_order_has_booking(wc_get_order($order_id)) : false;
    return $result;
}

function ttn_booking_order_page_text($translation, $text, $domain) {
    if ('woocommerce' !== $domain || !in_array($text, array('Order details', 'Product'), true) || is_admin()
        || !did_action('wp') || !ttn_booking_current_view_order_is_booking()) {
        return $translation;
    }
    return 'Order details' === $text ? __('Booking details', 'tee-time-nexus-bookings') : __('Booking', 'tee-time-nexus-bookings');
}
add_filter('gettext', 'ttn_booking_order_page_text', 10, 3);

function ttn_booking_start_woocommerce_checkout() {
    if (!ttn_booking_user_can_make_reservations()) {
        wp_die(
            esc_html__('Booking is currently limited to approved testers. Please sign in with an approved account.', 'tee-time-nexus-bookings'),
            esc_html__('Bookings unavailable', 'tee-time-nexus-bookings'),
            array('response' => 403)
        );
    }

    $nonce = sanitize_text_field(wp_unslash($_REQUEST['ttn_booking_checkout_nonce'] ?? ''));
    if (!wp_verify_nonce($nonce, 'ttn_booking_start_checkout')) {
        wp_die(__('Security check failed. Please try again.', 'tee-time-nexus-bookings'));
    }

    $bay = sanitize_text_field(wp_unslash($_REQUEST['bay'] ?? ''));
    $date = sanitize_text_field(wp_unslash($_REQUEST['date'] ?? ''));
    $time = sanitize_text_field(wp_unslash($_REQUEST['time'] ?? ''));
    $duration = max(1, min(8, intval($_REQUEST['duration'] ?? 0)));
    $players = max(1, min(4, intval($_REQUEST['players'] ?? 0)));
    $club_preference = sanitize_key(wp_unslash($_REQUEST['club_preference'] ?? 'own-clubs'));
    $club_preference = in_array($club_preference, array('own-clubs', 'rental-clubs'), true) ? $club_preference : 'own-clubs';

    if (!ttn_booking_get_bay_config($bay) || !$date || !$time) {
        wp_safe_redirect(add_query_arg(array(
            'booking_error' => 'invalid-selection',
            'booking_error_message' => rawurlencode(__('Your bay, date, or time selection was invalid or expired. Please choose your options again.', 'tee-time-nexus-bookings')),
        ), home_url('/book-a-bay/')));
        exit;
    }

    $current_user_id = get_current_user_id();
    $selected_date = DateTimeImmutable::createFromFormat('!Y-m-d', $date, wp_timezone());
    $today = new DateTimeImmutable(current_time('Y-m-d'), wp_timezone());
    $time_slots = ttn_booking_get_time_slots($current_user_id);
    $slot_index = array_search($time, array_column($time_slots, 'label'), true);
    if (
        !$selected_date
        || $selected_date->format('Y-m-d') !== $date
        || $selected_date < $today
        || !ttn_booking_is_date_within_membership_window($current_user_id, $date)
        || false === $slot_index
        || ttn_booking_is_slot_in_past($date, $time_slots[$slot_index]['start'])
        || !ttn_booking_check_availability_for_duration($bay, $date, $time, $duration, $time_slots, ttn_booking_get_booking_records())
    ) {
        wp_safe_redirect(add_query_arg(array(
            'booking_error' => 'invalid-selection',
            'booking_error_message' => rawurlencode(__('That date or time is unavailable for your membership. Please choose another reservation.', 'tee-time-nexus-bookings')),
        ), home_url('/book-a-bay/')));
        exit;
    }

    $reuse_verification_on_file = !empty($_POST['ttn_use_verification_on_file'])
        && ttn_booking_user_has_verification_on_file($current_user_id);

    if ($reuse_verification_on_file) {
        // Returning customer: reuse the signature and accepted terms already on file.
        $signature_filename = get_user_meta($current_user_id, 'ttn_user_signature_file', true);
        $terms_accepted_at = get_user_meta($current_user_id, 'ttn_user_terms_accepted_at', true);
    } else {
        if (empty($_POST['ttn_terms_accepted'])) {
            wp_safe_redirect(add_query_arg(array(
                'booking_error' => 'terms-required',
                'booking_error_message' => rawurlencode(__('Please check the box to agree to the Terms and Conditions before continuing.', 'tee-time-nexus-bookings')),
            ), home_url('/book-a-bay/')));
            exit;
        }

        $signature_filename = ttn_booking_store_signature_image(wp_unslash($_POST['ttn_signature_data'] ?? ''));
        if (is_wp_error($signature_filename)) {
            wp_safe_redirect(add_query_arg(array(
                'booking_error' => 'signature-required',
                'booking_error_message' => rawurlencode($signature_filename->get_error_message()),
            ), home_url('/book-a-bay/')));
            exit;
        }

        $terms_accepted_at = current_time('mysql');
        // Note: we intentionally do NOT save these to user meta yet — that only
        // happens once the booking is actually paid for (see ttn_booking_process_wc_order),
        // so someone who uploads/signs but abandons checkout isn't marked "verified".
    }

    $member_free_hours = ttn_booking_get_member_free_hours($current_user_id, $date, $time, $duration);
    $member_guest_charge = ttn_booking_get_member_guest_charge($current_user_id, $players, $duration);
    $member_overnight = (bool) $member_package_name;



    $checkout_url = ttn_booking_add_to_cart_and_redirect($bay, array(
        'bay' => $bay,
        'date' => $date,
        'time' => $time,
        'duration' => $duration,
        'players' => $players,
        'club_preference' => $club_preference,
        'member_free_hours' => $member_free_hours,
        'member_guest_charge' => $member_guest_charge,
        'member_overnight' => $member_overnight,
        'signature' => $signature_filename,
        'terms_accepted_at' => $terms_accepted_at,
    ));

    if (!$checkout_url) {
        wp_die(__('WooCommerce checkout is unavailable. Please contact us for assistance.', 'tee-time-nexus-bookings'));
    }

    wp_safe_redirect($checkout_url);
    exit;
}
add_action('admin_post_ttn_booking_start_woocommerce_checkout', 'ttn_booking_start_woocommerce_checkout');
add_action('admin_post_nopriv_ttn_booking_start_woocommerce_checkout', 'ttn_booking_start_woocommerce_checkout');

function ttn_booking_process_wc_order($order_id) {
    if (!function_exists('wc_get_order')) {
        return;
    }

    $order = wc_get_order($order_id);
    if (!$order || $order->get_meta('_ttn_booking_processed') === 'yes' || $order->get_meta('_ttn_booking_processed') === 'failed') {
        return;
    }

    $customer_name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
    $customer_name = $customer_name ?: $order->get_formatted_billing_full_name();
    $customer_email = $order->get_billing_email();
    $customer_phone = $order->get_billing_phone();
    $user_id = $order->get_customer_id();

    // If user is not logged in or checked out without an existing account, create account automatically
    $newly_created_user = false;
    if (!$user_id && $customer_email && is_email($customer_email)) {
        $existing_user = get_user_by('email', $customer_email);
        if ($existing_user) {
            $user_id = $existing_user->ID;
            $order->set_customer_id($user_id);
            $order->save();
        } else {
            $generated_username = ttn_booking_generate_unique_username($customer_email);
            $random_password = wp_generate_password(16, true, true);
            $new_user_id = wp_insert_user(array(
                'user_login' => $generated_username,
                'user_email' => $customer_email,
                'user_pass' => $random_password,
                'display_name' => $customer_name ?: $generated_username,
                'first_name' => $order->get_billing_first_name() ?: $customer_name,
                'last_name' => $order->get_billing_last_name() ?: '',
                'role' => 'subscriber',
            ));

            if (!is_wp_error($new_user_id)) {
                $user_id = $new_user_id;
                $newly_created_user = true;
                $order->set_customer_id($user_id);
                $order->save();

                if ($customer_phone) {
                    update_user_meta($user_id, 'phone_number', $customer_phone);
                    update_user_meta($user_id, 'billing_phone', $customer_phone);
                }

                // Send Account Creation / Welcome Email
                if (function_exists('golf_simulator_theme_send_account_welcome_email')) {
                    golf_simulator_theme_send_account_welcome_email($user_id);
                }
            }
        }
    }

    $created_booking = false;
    $confirmed_reservations = array();

    foreach ($order->get_items() as $item) {
        $bay = $item->get_meta('ttn_booking_bay');
        $date = $item->get_meta('ttn_booking_date');
        $time = $item->get_meta('ttn_booking_time');
        $duration = max(1, min(8, intval($item->get_meta('ttn_booking_duration'))));
        $players = max(1, min(4, intval($item->get_meta('ttn_booking_players'))));
        $club_preference = $item->get_meta('ttn_booking_club_preference') ?: 'own-clubs';
        $member_free_hours = max(0, min($duration, intval($item->get_meta('ttn_booking_member_free_hours'))));
        $member_guest_charge = max(0, (float) $item->get_meta('_ttn_booking_member_guest_charge'));
        $member_overnight = '1' === $item->get_meta('_ttn_booking_member_overnight');

        if (!$bay || !$date || !$time || !ttn_booking_get_bay_config($bay)) {
            continue;
        }

        $time_slots = $member_overnight ? ttn_booking_get_all_time_slots() : ttn_booking_get_public_time_slots();
        $start_index = array_search($time, array_column($time_slots, 'label'), true);
        if ($start_index === false || (!$member_overnight && $start_index + $duration > count($time_slots))) {
            $order->add_order_note(__('Booking was not created because its saved time selection is invalid.', 'tee-time-nexus-bookings'));
            continue;
        }

        $booking_start_date = DateTimeImmutable::createFromFormat('!Y-m-d', $date, wp_timezone());
        if (!$booking_start_date) {
            $order->add_order_note(__('Booking was not created because its saved date is invalid.', 'tee-time-nexus-bookings'));
            continue;
        }

        $bay_norm = sanitize_key(ttn_normalize_bay_name($bay));
        $exec_lock_key = "ttn_exec_lock_{$bay_norm}_{$date}_" . sanitize_key($time);
        if (!ttn_booking_acquire_slot_execution_lock($exec_lock_key, 25)) {
            if (function_exists('wp_schedule_single_event') && function_exists('wp_next_scheduled')) {
                if (!wp_next_scheduled('ttn_booking_retry_wc_order', array($order_id))) {
                    wp_schedule_single_event(time() + 15, 'ttn_booking_retry_wc_order', array($order_id));
                }
            }
            return;
        }

        try {
            $fresh_order = wc_get_order($order_id);
            if ($fresh_order && in_array($fresh_order->get_meta('_ttn_booking_processed'), array('yes', 'failed'), true)) {
                return;
            }

            // Fresh database availability re-check to detect if a competing checkout claimed the slot
            $current_bookings = ttn_booking_get_booking_records();
            if (!ttn_booking_check_availability_for_duration($bay, $date, $time, $duration, $time_slots, $current_bookings)) {
                $refund_note = '';
                if (function_exists('wc_create_refund') && $order->is_paid()) {
                    $refund_amount = $order->get_remaining_refund_amount();
                    if ($refund_amount > 0) {
                        $refund = wc_create_refund(array(
                            'amount' => $refund_amount,
                            'order_id' => $order->get_id(),
                            'reason' => __('Tee time already booked by a competing checkout; automatically refunded.', 'tee-time-nexus-bookings'),
                            'refund_payment' => true,
                            'restock_items' => false,
                        ));
                        $refund_note = is_wp_error($refund)
                            ? ' Automatic refund attempt failed: ' . $refund->get_error_message() . '. Please refund manually.'
                            : ' Full automatic refund of $' . number_format($refund_amount, 2) . ' was processed.';
                    }
                }
                $order->add_order_note(sprintf(
                    __('Booking collision: %s on %s at %s was already booked by another order.%s', 'tee-time-nexus-bookings'),
                    $bay, $date, $time, $refund_note
                ));
                $alts = ttn_booking_find_alternative_slots($bay, $date, $time, $duration, $user_id);
                $alt_msg = ttn_booking_format_alternatives_message($alts);
                $order->update_meta_data('_ttn_booking_failed', 'overbooked');
                $order->update_meta_data('_ttn_booking_alternatives', $alts);
                if ($alt_msg) {
                    $order->update_meta_data('_ttn_booking_alternatives_message', $alt_msg);
                }
                $order->update_meta_data('_ttn_booking_processed', 'failed');
                $order->save();
                return;
            }

            $total_price = (($duration - $member_free_hours) * ttn_booking_get_hourly_price($bay)) + $member_guest_charge;
            $charge = ttn_booking_get_item_charge_summary($item, $order);
            $parent_booking_id = 0;
            for ($index = 0; $index < $duration; $index++) {
                $absolute_slot_index = $start_index + $index;
                $slot = $time_slots[$absolute_slot_index % count($time_slots)];
                $slot_date = $booking_start_date->modify('+' . intdiv($absolute_slot_index, count($time_slots)) . ' days')->format('Y-m-d');
                $booking_id = wp_insert_post(array(
                    'post_type' => 'ttn_booking',
                    'post_status' => 'publish',
                    'post_title' => $customer_name . ' - ' . $bay . ' - ' . $slot_date,
                ), true);

                if (is_wp_error($booking_id)) {
                    continue;
                }

                ttn_save_booking_metadata($booking_id, array(
                    'name' => $customer_name,
                    'phone' => $customer_phone,
                    'email' => $customer_email,
                    'bay' => $bay,
                    'date' => $slot_date,
                    'time' => $slot['label'],
                    'duration' => $duration,
                    'players' => $players,
                    'club_preference' => $club_preference,
                    'member_free_hours' => $member_free_hours,
                    'guest_charge' => $member_guest_charge,
                    'member_booking' => function_exists('golf_simulator_theme_get_user_membership_record') && $user_id && ($membership = golf_simulator_theme_get_user_membership_record($user_id)) && $membership->status === 'active' ? '1' : '0',
                    'total_price' => $total_price,
                    'payment_status' => 'Paid',
                    'parent_id' => $index > 0 ? $parent_booking_id : null,
                    'user_id' => $user_id,
                    'status' => 'confirmed',
                    'updated_at' => current_time('mysql'),
                ));

                if ($index === 0) {
                    $parent_booking_id = $booking_id;
                    update_post_meta($booking_id, 'ttn_booking_order_id', $order->get_id());
                    update_post_meta($booking_id, 'ttn_booking_amount_paid', $charge['paid']);
                    update_post_meta($booking_id, 'ttn_booking_discount', $charge['discount']);
                    update_post_meta($booking_id, 'ttn_booking_coupon_codes', $charge['coupons']);
                    if ($charge['discount'] > 0) {
                        $order->add_order_note(sprintf(
                            'Booking %s: list price $%s, discount $%s (%s), charged $%s.',
                            'TTN-' . str_pad((string) $booking_id, 6, '0', STR_PAD_LEFT),
                            number_format($total_price, 2),
                            number_format($charge['discount'], 2),
                            $charge['coupons'] ? implode(', ', $charge['coupons']) : 'discount',
                            number_format($charge['paid'], 2)
                        ));
                    }

                    $signature = $item->get_meta('_ttn_booking_signature');
                    $terms_accepted_at = $item->get_meta('_ttn_booking_terms_accepted_at');
                    if ($signature) {
                        update_post_meta($booking_id, 'ttn_booking_signature_file', $signature);
                    }
                    if ($terms_accepted_at) {
                        update_post_meta($booking_id, 'ttn_booking_terms_accepted_at', $terms_accepted_at);
                    }

                    // Only now that payment is confirmed do we mark this user as "verified on file".
                    if ($user_id && $signature && $terms_accepted_at) {
                        update_user_meta($user_id, 'ttn_user_signature_file', $signature);
                        update_user_meta($user_id, 'ttn_user_terms_accepted_at', $terms_accepted_at);
                    }

                    $created_booking = true;
                    $confirmed_reservations[] = array(
                        'booking_id' => $booking_id,
                        'bay' => $bay,
                        'date' => $date,
                        'time' => $time,
                        'end_time' => ttn_booking_get_end_time_label($time_slots, $start_index, $duration),
                        'duration' => $duration,
                        'players' => $players,
                        'total_price' => $total_price,
                        'amount_paid' => $charge['paid'],
                        'discount' => $charge['discount'],
                        'coupons' => $charge['coupons'],
                        'member_free_hours' => $member_free_hours,
                    );
                }
            }
        } finally {
            ttn_booking_release_slot_execution_lock($exec_lock_key);
        }
    }

    if ($created_booking) {
        foreach ($confirmed_reservations as $reservation) {
            $booking_reference = 'TTN-' . str_pad((string) $reservation['booking_id'], 6, '0', STR_PAD_LEFT);
            $email_rows = array(
                'Booking reference' => $booking_reference,
                'Bay' => ttn_get_bay_display_name($reservation['bay']),
                'Date' => $reservation['date'],
                'Time' => $reservation['time'] . ' - ' . $reservation['end_time'],
                'Duration' => $reservation['duration'] . ($reservation['duration'] === 1 ? ' hour' : ' hours'),
                'Players' => (string) $reservation['players'],
            );
            if ($reservation['discount'] > 0) {
                $email_rows['Price'] = '$' . number_format($reservation['total_price'], 2);
                $email_rows['Discount'] = '-$' . number_format($reservation['discount'], 2)
                    . ($reservation['coupons'] ? ' (' . implode(', ', $reservation['coupons']) . ')' : '');
            }
            $email_rows['Amount paid'] = '$' . number_format($reservation['amount_paid'], 2);
            $email_rows['Payment status'] = 'Paid';

            if ($customer_email) {
                $customer_message = ttn_booking_render_email(
                    'Booking Confirmed',
                    'Hi ' . $customer_name . ', your payment was received and your reservation is confirmed.',
                    $email_rows,
                    ttn_booking_get_account_management_url($customer_email, home_url('/my-account/')),
                    false,
                    $customer_email
                );
                ttn_booking_send_mail($customer_email, $customer_message['subject'], $customer_message['message']);
            }

            $admin_message = ttn_booking_render_email(
                'New Booking Confirmed',
                'A booking payment was received through WooCommerce.',
                array_merge(array(
                    'Customer' => $customer_name,
                    'Email' => $customer_email,
                    'Phone' => $customer_phone,
                    'WooCommerce order' => '#' . $order->get_order_number(),
                ), $email_rows),
                home_url('/my-account/')
            );
            ttn_booking_send_mail(ttn_booking_get_notification_email(), 'Booking Confirmed: ' . $customer_name . ' - ' . $booking_reference, $admin_message['message']);
        }

        $order->update_meta_data('_ttn_booking_processed', 'yes');
        $order->save();
    }
}
add_action('woocommerce_order_status_completed', 'ttn_booking_process_wc_order');
add_action('woocommerce_order_status_processing', 'ttn_booking_process_wc_order');
add_action('woocommerce_payment_complete', 'ttn_booking_process_wc_order');
add_action('ttn_booking_retry_wc_order', 'ttn_booking_process_wc_order');

function ttn_booking_process_extension_wc_order($order_id) {
    if (!function_exists('wc_get_order')) {
        return;
    }

    $order = wc_get_order($order_id);
    if (!$order || !$order->is_paid() || $order->get_meta('_ttn_booking_extension_processed') === 'yes') {
        return;
    }

    foreach ($order->get_items() as $item) {
        $booking_id = intval($item->get_meta('_ttn_booking_extension_booking_id'));
        if ($booking_id) {
            $bay = $item->get_meta('_ttn_booking_extension_bay');
            $date = $item->get_meta('_ttn_booking_extension_date');
            $time = $item->get_meta('_ttn_booking_extension_time');
            $duration = intval($item->get_meta('_ttn_booking_extension_duration'));
            $price_diff = floatval($item->get_meta('_ttn_booking_extension_price_difference'));
            $new_total_price = floatval($item->get_meta('_ttn_booking_extension_new_total_price'));
            $data = array(
                'bay' => $bay,
                'date' => $date,
                'time' => $time,
                'duration' => $duration,
                'new_total_price' => $new_total_price,
                'difference' => $price_diff,
            );
            $quote_id = $item->get_meta('_ttn_booking_extension_quote_id');
            if ($quote_id) {
                if (!ttn_booking_acquire_change_lock($booking_id)) {
                    $order->add_order_note('Reservation change is busy; payment will be retried for processing.');
                    wp_schedule_single_event(time() + 30, 'ttn_booking_retry_extension_order', array($order_id));
                    return;
                }
                try {
                    $order = wc_get_order($order_id);
                    if ($order->get_meta('_ttn_booking_extension_processed') === 'yes') {
                        return;
                    }
                    $data = ttn_booking_prepare_schedule_change($booking_id, get_user_by('id', $order->get_customer_id()), $data);
                    if (!is_wp_error($data) && !hash_equals($data['quote_id'], (string) $quote_id)) {
                        $data = ttn_booking_management_error('The reservation or price changed before payment completed.');
                    }
                    $result = is_wp_error($data) ? $data : ttn_apply_booking_schedule_update($booking_id, $data);
                    if (is_wp_error($result) || empty($result['success'])) {
                        $message = is_wp_error($result) ? $result->get_error_message() : $result['message'];
                        $refund = wc_create_refund(array(
                            'amount' => $order->get_remaining_refund_amount(), 'order_id' => $order->get_id(),
                            'reason' => $message, 'refund_payment' => true, 'restock_items' => false,
                        ));
                        $order->add_order_note('Reservation unchanged: ' . $message . (is_wp_error($refund) ? ' Refund failed: ' . $refund->get_error_message() : ' Payment refunded.'));
                        $failure = $message . (is_wp_error($refund)
                            ? ' Payment refund failed: ' . $refund->get_error_message() . '. Please contact support.'
                            : ' The additional payment was refunded. Your original reservation is unchanged.');
                        $order->update_meta_data('_ttn_booking_extension_failed', $failure);
                        wc_add_notice($failure, 'error');
                        $order->update_meta_data('_ttn_booking_extension_processed', 'yes');
                        $order->save();
                        return;
                    }
                    ttn_booking_finish_extension_order($booking_id, $order);
                    return;
                } finally {
                    ttn_booking_release_change_lock($booking_id);
                }
            } else {
                ttn_apply_booking_schedule_update($booking_id, $data);
            }

            ttn_booking_finish_extension_order($booking_id, $order);
        }
    }
}
function ttn_booking_finish_extension_order($booking_id, $order) {
    $extension_order_ids = get_post_meta($booking_id, 'ttn_booking_extension_order_ids', true);
    $extension_order_ids = is_array($extension_order_ids) ? $extension_order_ids : array();
    $extension_order_ids[] = $order->get_id();
    update_post_meta($booking_id, 'ttn_booking_extension_order_ids', array_values(array_unique(array_map('intval', $extension_order_ids))));
    $order->update_meta_data('_ttn_booking_extension_processed', 'yes');
    $order->save();
}
add_action('woocommerce_order_status_completed', 'ttn_booking_process_extension_wc_order');
add_action('woocommerce_order_status_processing', 'ttn_booking_process_extension_wc_order');
add_action('woocommerce_payment_complete', 'ttn_booking_process_extension_wc_order');
add_action('ttn_booking_retry_extension_order', 'ttn_booking_process_extension_wc_order');

function ttn_booking_validate_cart_checkout($checkout_data, $errors) {
    if (!function_exists('WC') || !WC()->cart) {
        return;
    }

    foreach (WC()->cart->get_cart() as $cart_item) {
        $booking = $cart_item['ttn_booking'] ?? array();
        if (empty($booking['bay']) || empty($booking['date']) || empty($booking['time'])) {
            continue;
        }

        if (!ttn_booking_user_can_make_reservations()) {
            $errors->add('ttn_booking_test_mode', __('Booking is currently limited to approved testers. Please sign in with an approved account.', 'tee-time-nexus-bookings'));
            return;
        }

        $bay = $booking['bay'];
        $date = $booking['date'];
        $time = $booking['time'];
        $duration = max(1, min(8, intval($booking['duration'] ?? 1)));
        $member_overnight = !empty($booking['member_overnight']);

        $time_slots = $member_overnight ? ttn_booking_get_all_time_slots() : ttn_booking_get_public_time_slots();
        $slot_index = array_search($time, array_column($time_slots, 'label'), true);
        if ($slot_index === false || ttn_booking_is_slot_in_past($date, $time_slots[$slot_index]['start'])) {
            $errors->add('ttn_slot_past', __('That tee time has already passed. Please select another time.', 'tee-time-nexus-bookings'));
            return;
        }

        $bookings = ttn_booking_get_booking_records();
        if (!ttn_booking_check_availability_for_duration($bay, $date, $time, $duration, $time_slots, $bookings)) {
            $user_id = get_current_user_id();
            $alts = ttn_booking_find_alternative_slots($bay, $date, $time, $duration, $user_id);
            $alt_msg = ttn_booking_format_alternatives_message($alts);
            $base_msg = __('Someone was just a bit quicker than you to book this tee time.', 'tee-time-nexus-bookings');
            $full_msg = $alt_msg ? ($base_msg . ' ' . $alt_msg) : ($base_msg . ' ' . __('Please choose another date or time.', 'tee-time-nexus-bookings'));
            $errors->add('ttn_slot_unavailable', $full_msg);
            return;
        }


    }
}
add_action('woocommerce_after_checkout_validation', 'ttn_booking_validate_cart_checkout', 10, 2);



function ttn_booking_validate_reschedule_checkout($checkout_data, $errors) {
    if (!function_exists('WC') || !WC()->cart) {
        return;
    }
    foreach (WC()->cart->get_cart() as $cart_item) {
        $extension = $cart_item['ttn_booking_extension'] ?? array();
        if (empty($extension['quote_id'])) {
            continue;
        }
        $data = ttn_booking_prepare_schedule_change($extension['booking_id'], get_user_by('id', get_current_user_id()), $extension);
        if (is_wp_error($data) || !hash_equals($data['quote_id'], (string) $extension['quote_id'])) {
            $errors->add('ttn_reschedule_changed', is_wp_error($data) ? $data->get_error_message() : 'The price or reservation has changed. Return to the app and review the change again.');
        }
    }
}
add_action('woocommerce_after_checkout_validation', 'ttn_booking_validate_reschedule_checkout', 10, 2);

function ttn_booking_extension_return_url($return_url, $order) {
    if ($order instanceof WC_Order) {
        foreach ($order->get_items() as $item) {
            if ($item->get_meta('_ttn_booking_extension_booking_id')) {
                if ($order->get_meta('_ttn_booking_extension_failed')) {
                    return add_query_arg('booking_change_failed', '1', $return_url);
                }
                return $order->get_meta('_ttn_booking_extension_processed') === 'yes'
                    ? add_query_arg('booking_updated', '1', home_url('/my-account/')) : $return_url;
            }
        }

        if ($order->is_paid()) {
            foreach ($order->get_items() as $item) {
                if (!$item->get_meta('ttn_booking_bay')) {
                    continue;
                }

                if ($order->get_meta('_ttn_booking_failed')) {
                    $fail_args = array('booking_failed' => '1');
                    $alt_msg = (string) $order->get_meta('_ttn_booking_alternatives_message');
                    if ($alt_msg) {
                        $fail_args['alt_msg'] = rawurlencode($alt_msg);
                    }
                    return add_query_arg($fail_args, home_url('/book-a-bay/'));
                }

                $booking_ids = get_posts(array(
                    'post_type' => 'ttn_booking',
                    'post_status' => 'publish',
                    'posts_per_page' => 1,
                    'fields' => 'ids',
                    'meta_query' => array(
                        array('key' => 'ttn_booking_order_id', 'value' => $order->get_id()),
                    ),
                ));

                if (!empty($booking_ids)) {
                    return add_query_arg(array(
                        'booking' => 'confirmed',
                        'id' => (int) $booking_ids[0],
                        'key' => $order->get_order_key(),
                    ), home_url('/book-a-bay/'));
                }
            }
        }
    }
    return $return_url;
}
add_filter('woocommerce_get_return_url', 'ttn_booking_extension_return_url', 15, 2);

function ttn_booking_shortcode() {
    if (!ttn_booking_user_can_make_reservations()) {
        $login_url = ttn_booking_get_account_login_url();
        return '<div class="booking-card">'
            . '<h2>' . esc_html__('Bookings are not open yet', 'tee-time-nexus-bookings') . '</h2>'
            . '<p>' . esc_html__('Booking is currently limited to approved testers. Please sign in with an approved account.', 'tee-time-nexus-bookings') . '</p>'
            . '<p><a class="btn btn-primary" href="' . esc_url($login_url) . '">' . esc_html__('Sign in', 'tee-time-nexus-bookings') . '</a></p>'
            . '</div>';
    }

    $current_user_id = get_current_user_id();
    $member_package_name = ttn_booking_get_paid_membership_package_name($current_user_id);
    $is_paid_member = (bool) $member_package_name;
    $member_daily_free_hours = ttn_booking_get_member_daily_free_hours($current_user_id);
    $member_included_guest_count = ttn_booking_get_member_included_guest_count($current_user_id);
    $member_booking_window_days = ttn_booking_get_membership_booking_window_days($current_user_id);
    $member_guest_rule = $member_included_guest_count
        ? sprintf('%d guest%s included; additional guests are $15 per guest per hour', $member_included_guest_count, 1 === $member_included_guest_count ? '' : 's')
        : 'Guests are $15 per guest per hour';
    $member_max_booking_date = ttn_booking_get_membership_max_booking_date($current_user_id);
    $time_slots = ttn_booking_get_time_slots($current_user_id);
    $bays = ttn_booking_get_bays();
    $default_date = current_time('Y-m-d');
    $confirmed_id = isset($_GET['id']) ? absint($_GET['id']) : 0;
    $confirmation_key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
    $confirmed = false;
    $confirmed_booking = null;

    $booking_error_code = isset($_GET['booking_error']) ? sanitize_key($_GET['booking_error']) : '';
    $booking_error_fallbacks = array(
        'invalid-selection' => __('Your bay, date, or time selection was invalid or expired. Please choose your options again.', 'tee-time-nexus-bookings'),
        'terms-required' => __('Please check the box to agree to the Terms and Conditions before continuing.', 'tee-time-nexus-bookings'),
        'signature-required' => __('Please sign in the signature box to confirm your reservation before continuing.', 'tee-time-nexus-bookings'),
        'slot-held' => __('This tee time is currently being reserved by another customer. Please choose another time.', 'tee-time-nexus-bookings'),
    );
    $booking_error_message = '';
    if (isset($_GET['booking_failed'])) {
        $alt_hint = !empty($_GET['alt_msg']) ? sanitize_text_field(rawurldecode(wp_unslash($_GET['alt_msg']))) : '';
        $base_failed = __('Someone was just a bit quicker than you to book this tee time. If your payment was processed, a full refund has been automatically issued.', 'tee-time-nexus-bookings');
        $booking_error_message = $alt_hint ? ($base_failed . ' ' . $alt_hint) : ($base_failed . ' ' . __('Please choose another date or time.', 'tee-time-nexus-bookings'));
    } elseif ($booking_error_code) {
        $booking_error_message = isset($_GET['booking_error_message'])
            ? sanitize_text_field(rawurldecode(wp_unslash($_GET['booking_error_message'])))
            : '';
        if (!$booking_error_message) {
            $booking_error_message = $booking_error_fallbacks[$booking_error_code] ?? __('Something went wrong with your booking. Please try again.', 'tee-time-nexus-bookings');
        }
    }

    if (isset($_GET['booking']) && 'confirmed' === sanitize_key(wp_unslash($_GET['booking'])) && $confirmed_id && $confirmation_key) {
        $confirmed_post = get_post($confirmed_id);
        $order_id = $confirmed_post && 'ttn_booking' === $confirmed_post->post_type
            ? absint(get_post_meta($confirmed_id, 'ttn_booking_order_id', true))
            : 0;
        $order = $order_id && function_exists('wc_get_order') ? wc_get_order($order_id) : false;
        if (
            $order
            && $order->is_paid()
            && hash_equals((string) $order->get_order_key(), $confirmation_key)
        ) {
            $confirmed = true;
            $confirmed_booking = array(
                'id' => $confirmed_id,
                'reference' => 'TTN-' . str_pad((string) $confirmed_id, 6, '0', STR_PAD_LEFT),
                'name' => get_post_meta($confirmed_id, 'ttn_booking_name', true),
                'email' => get_post_meta($confirmed_id, 'ttn_booking_email', true),
                'phone' => get_post_meta($confirmed_id, 'ttn_booking_phone', true),
                'bay' => ttn_get_bay_display_name(get_post_meta($confirmed_id, 'ttn_booking_bay', true)),
                'date' => get_post_meta($confirmed_id, 'ttn_booking_date', true),
                'time' => get_post_meta($confirmed_id, 'ttn_booking_time', true),
                'duration' => intval(get_post_meta($confirmed_id, 'ttn_booking_duration', true) ?: 1),
                'players' => intval(get_post_meta($confirmed_id, 'ttn_booking_players', true) ?: 1),
                'total_price' => get_post_meta($confirmed_id, 'ttn_booking_total_price', true),
                'payment_status' => get_post_meta($confirmed_id, 'ttn_booking_payment_status', true),
            );
        }
    }

    // Get booking records using the centralized function
    $booking_records = ttn_booking_get_booking_records();
    $current_member = is_user_logged_in() && function_exists('golf_simulator_theme_get_user_membership_record')
        ? golf_simulator_theme_get_user_membership_record($current_user_id)
        : null;
    $has_active_membership = $current_member && ($current_member->status ?? '') === 'active' && ($current_member->payment_status ?? '') === 'paid';
    $skip_verification = is_user_logged_in() && ttn_booking_user_has_verification_on_file($current_user_id);

    ob_start();
    ?>
    <div class="booking-card">
        <?php if ($booking_error_message) : ?>
            <div class="booking-error-alert" style="margin: 0 0 20px; padding: 14px 18px; background: rgba(220, 38, 38, 0.1); border: 1px solid rgba(220, 38, 38, 0.4); border-radius: 12px; color: #fecaca; font-size: 0.92rem; line-height: 1.6;">
                <strong style="display: block; margin-bottom: 4px; color: #ff8585;">We couldn't complete your booking</strong>
                <?php echo esc_html($booking_error_message); ?>
            </div>
        <?php endif; ?>

        <?php if ($confirmed) : ?>
            <div class="booking-success-alert" id="successAlert">
                <div class="success-icon">✓</div>
                <div class="success-content">
                    <h2>Your Tee Time Is Locked In!</h2>
                    <p>Get ready to play! Your reservation is confirmed and paid. We can’t wait to see you.</p>

                    <?php if ($confirmed_booking) : ?>
                        <div class="success-booking-summary" style="margin: 18px 0; padding: 18px 20px; background: rgba(255,255,255,0.05); border: 1px solid var(--border-soft); border-radius: 14px;">
                            <?php $confirmed_bay_image = ttn_booking_get_bay_thumbnail_url($confirmed_booking['bay'], 'large'); ?>
                            <?php if ($confirmed_bay_image) : ?>
                                <img class="success-booking-bay-image" src="<?php echo esc_url($confirmed_bay_image); ?>" alt="<?php echo esc_attr($confirmed_booking['bay']); ?> bay">
                            <?php endif; ?>
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; border-bottom: 1px solid var(--border-soft); padding-bottom: 8px;">
                                <strong style="font-size: 1.15rem; color: var(--primary);">Booking Ref: <?php echo esc_html($confirmed_booking['reference']); ?></strong>
                                <span style="font-size: 0.85rem; color: var(--muted);"><?php echo esc_html($confirmed_booking['bay']); ?></span>
                            </div>
                            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 12px; font-size: 0.95rem;">
                                <div>
                                    <span style="display: block; font-size: 0.75rem; text-transform: uppercase; color: var(--muted); font-weight: 700;">Date</span>
                                    <strong><?php echo esc_html($confirmed_booking['date']); ?></strong>
                                </div>
                                <div>
                                    <span style="display: block; font-size: 0.75rem; text-transform: uppercase; color: var(--muted); font-weight: 700;">Time</span>
                                    <strong><?php echo esc_html($confirmed_booking['time']); ?></strong>
                                </div>
                                <div>
                                    <span style="display: block; font-size: 0.75rem; text-transform: uppercase; color: var(--muted); font-weight: 700;">Duration</span>
                                    <strong><?php echo esc_html($confirmed_booking['duration']); ?> <?php echo $confirmed_booking['duration'] === 1 ? 'Hour' : 'Hours'; ?></strong>
                                </div>
                                <div>
                                    <span style="display: block; font-size: 0.75rem; text-transform: uppercase; color: var(--muted); font-weight: 700;">Players</span>
                                    <strong><?php echo esc_html($confirmed_booking['players']); ?></strong>
                                </div>
                            </div>
                        </div>

                        <?php if (!is_user_logged_in()) : ?>
                            <div class="guest-booking-notice" style="margin: 16px 0; padding: 14px 18px; background: rgba(161, 224, 76, 0.08); border: 1px solid rgba(161, 224, 76, 0.3); border-radius: 12px; font-size: 0.92rem; line-height: 1.6;">
                                <strong style="color: var(--primary);">Account Ready:</strong>
                                <p style="margin: 6px 0 0; color: #ffffff;">An account has been created for <strong><?php echo esc_html($confirmed_booking['email']); ?></strong>. We've sent you two emails: your <strong>Booking Confirmation</strong> and an <strong>Account Welcome email</strong>. You can <a href="<?php echo esc_url(golf_simulator_theme_get_login_url(home_url('/my-account/'), 'login')); ?>" style="color: var(--primary); text-decoration: underline; font-weight: 700;">log in to manage your reservation</a> anytime.</p>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>

                    <div class="success-details">
                        <p>✓ Confirmation email sent to your inbox</p>
                        <p>✓ SMS notification if number provided</p>
                    </div>
                    <div class="success-actions">
                        <a href="<?php echo esc_url(home_url('/my-account/')); ?>" class="btn btn-small-white">View My Bookings</a>
                        <a href="<?php echo esc_url(home_url('/book-a-bay/')); ?>" class="btn btn-small-white">Book Another Bay</a>
                    </div>
                </div>
                <button class="success-close" onclick="document.getElementById('successAlert').style.display='none';">×</button>
            </div>
        <?php endif; ?>

        <p class="booking-note">Reserve your bay and enjoy an immersive indoor golf experience.</p>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="ttn-checkout-form">
            <input type="hidden" name="action" value="ttn_booking_start_woocommerce_checkout">
            <input type="hidden" name="ttn_booking_checkout_nonce" value="<?php echo esc_attr(wp_create_nonce('ttn_booking_start_checkout')); ?>">
            <input type="hidden" name="bay" id="ttn-hidden-bay">
            <input type="hidden" name="date" id="ttn-hidden-date">
            <input type="hidden" name="time" id="ttn-hidden-time">
            <input type="hidden" name="duration" id="ttn-hidden-duration">
            <input type="hidden" name="players" id="ttn-hidden-players">
            <input type="hidden" name="club_preference" id="ttn-hidden-club-preference">
            <input type="hidden" name="ttn_signature_data" id="ttn-hidden-signature">
            <input type="hidden" name="ttn_use_verification_on_file" id="ttn-hidden-use-verification-on-file" value="<?php echo $skip_verification ? '1' : '0'; ?>">

        <div class="booking-section">
            <h3>Select Bay Type</h3>
            <div class="bay-type-selector" id="ttn-bay-type-selector">
                <label class="bay-type-pill">
                    <input type="radio" name="bay_type" value="right-handed" />
                    <span>Right Handed</span>
                </label>
                <label class="bay-type-pill">
                    <input type="radio" name="bay_type" value="left-handed" />
                    <span>Left Handed</span>
                </label>
            </div>
        </div>

        <div class="booking-section" id="ttn-bay-section" hidden>
            <h3>Select Bay</h3>
            <div class="bay-selector" id="ttn-bay-selector">
                <?php foreach ($bays as $bay_key => $bay_label) : ?>
                    <?php $bay_config = ttn_booking_get_bay_config($bay_key); ?>
                        <?php $bay_thumbnail = ttn_booking_get_bay_thumbnail_url($bay_key, 'medium'); ?>
                        <label class="bay-pill<?php echo $bay_thumbnail ? ' has-bay-thumbnail' : ''; ?>" data-bay-type="<?php echo esc_attr($bay_config['type'] ?? 'right-handed'); ?>">
                        <input type="radio" name="bay" value="<?php echo esc_attr($bay_label); ?>" data-bay-key="<?php echo esc_attr($bay_key); ?>" data-bay-type="<?php echo esc_attr($bay_config['type'] ?? 'right-handed'); ?>" data-price="<?php echo esc_attr(ttn_booking_get_hourly_price($bay_key)); ?>" />
                            <?php if ($bay_thumbnail) : ?><img class="bay-pill-thumbnail" src="<?php echo esc_url($bay_thumbnail); ?>" alt=""><?php endif; ?>
                        <span><?php echo esc_html($bay_label); ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="booking-section" id="ttn-date-section" hidden>
            <h3>Select Date</h3>
            <input type="date" id="ttn-date" min="<?php echo esc_attr($default_date); ?>" <?php echo $member_max_booking_date ? 'max="' . esc_attr($member_max_booking_date) . '"' : ''; ?> required>
        </div>

        <div class="booking-section" id="ttn-duration-section" hidden>
            <h3>Duration (Hours)</h3>
            <div class="duration-selector" id="ttn-duration-selector">
                <?php for ($h = 1; $h <= 8; $h++) : ?>
                    <label class="duration-pill">
                        <input type="radio" name="duration" value="<?php echo esc_attr($h); ?>" data-duration="<?php echo esc_attr($h); ?>" />
                        <span><?php echo esc_html($h); ?> <?php echo $h === 1 ? 'Hour' : 'Hours'; ?></span>
                    </label>
                <?php endfor; ?>
            </div>
        </div>

        <div class="booking-section" id="ttn-players-section" hidden>
            <h3>Players</h3>
            <p class="booking-note">Includes the person booking and up to 3 guests (4 players total).</p>
            <div class="player-selector" id="ttn-player-selector">
                <?php for ($p = 1; $p <= 4; $p++) : ?>
                    <label class="player-pill">
                        <input type="radio" name="players" value="<?php echo esc_attr($p); ?>" data-players="<?php echo esc_attr($p); ?>" />
                        <span><?php echo esc_html($p); ?></span>
                    </label>
                <?php endfor; ?>
            </div>
            <?php if ($is_paid_member) : ?>
                <p class="booking-note">Members can book 24/7 up to <?php echo esc_html($member_booking_window_days); ?> days ahead and receive <?php echo esc_html($member_daily_free_hours); ?> free <?php echo $member_daily_free_hours === 1 ? 'hour' : 'hours'; ?> per day. <?php echo esc_html($member_guest_rule); ?>, up to 3 guests total.</p>
            <?php endif; ?>
        </div>

        <?php if ($has_active_membership) : ?>
        <div class="booking-section" id="ttn-club-section" hidden>
            <h3>Club Preference</h3>
            <div class="player-selector" id="ttn-club-selector">
                <label class="player-pill">
                    <input type="radio" name="club_preference" value="own-clubs" />
                    <span>Bring My Own Clubs</span>
                </label>
                <label class="player-pill">
                    <input type="radio" name="club_preference" value="rental-clubs" />
                    <span>Use Club Rental</span>
                </label>
            </div>
        </div>
        <?php endif; ?>

        <div class="booking-section" id="ttn-time-section" hidden>
            <h3>Select Start Time</h3>
            <div class="time-slots" id="ttn-time-slots">
                <?php foreach ($time_slots as $slot) : ?>
                    <button type="button" class="time-slot-pill" data-time="<?php echo esc_attr($slot['label']); ?>" data-start="<?php echo esc_attr($slot['start']); ?>">
                        <?php echo esc_html($slot['label']); ?>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="booking-summary" id="ttn-selection-summary" hidden>
            Complete each selection to continue.
        </div>

        <div class="booking-section" id="ttn-verification-section" hidden>
            <h3>Verify Your Reservation</h3>

            <?php if ($skip_verification) : ?>
                <div id="ttn-verification-on-file" style="margin-bottom: 12px; padding: 14px 16px; background: rgba(161, 224, 76, 0.08); border: 1px solid rgba(161, 224, 76, 0.3); border-radius: 12px; font-size: 0.9rem;">
                    ✓ Using the signature and accepted Terms &amp; Conditions already on file for your account.
                    <button type="button" class="btn btn-small-white" id="ttn-verification-update-toggle" style="margin-left: 8px;">Update instead</button>
                </div>
            <?php endif; ?>

            <div id="ttn-verification-fields" <?php echo $skip_verification ? 'hidden' : ''; ?>>
                <div style="margin-bottom: 20px;">
                    <label style="display: block; margin-bottom: 8px; font-weight: 600;">Sign to confirm your reservation</label>
                    <canvas id="ttn-signature-pad" width="500" height="160" style="width: 100%; max-width: 500px; height: 160px; background: #ffffff; border-radius: 10px; border: 2px solid #ffffff; touch-action: none; overscroll-behavior: contain; -webkit-user-select: none; user-select: none; -webkit-touch-callout: none; -webkit-tap-highlight-color: transparent; cursor: crosshair;"></canvas>
                    <p style="margin: 6px 0 0;">
                        <button type="button" class="btn btn-small-white" id="ttn-signature-clear">Clear Signature</button>
                    </p>
                </div>

                <div style="margin-bottom: 8px;">
                    <label style="display: flex; align-items: flex-start; gap: 10px; font-size: 0.9rem; cursor: pointer;">
                        <input type="checkbox" name="ttn_terms_accepted" id="ttn-terms-accepted" value="1" <?php echo $skip_verification ? '' : 'required'; ?> style="margin-top: 3px;">
                        <span>I have read and agree to the <a href="#" id="ttn-terms-open" style="color: #2563eb; text-decoration: underline; font-weight: 700;">Terms and Conditions</a> and <a href="<?php echo esc_url(home_url('/refund_cancellation/')); ?>" target="_blank" rel="noopener noreferrer" style="color: #2563eb; text-decoration: underline; font-weight: 700;">Cancellation and Refund Policy</a>, and acknowledge the <a href="<?php echo esc_url(function_exists('get_privacy_policy_url') && get_privacy_policy_url() ? get_privacy_policy_url() : home_url('/privacy-policy/')); ?>" target="_blank" rel="noopener noreferrer" style="color: #2563eb; text-decoration: underline; font-weight: 700;">Privacy Policy</a>.</span>
                    </label>
                </div>
            </div>
        </div>

        <button type="submit" class="btn btn-primary" id="ttn-proceed-to-payment" disabled>Proceed to Payment</button>
        </form>
    </div>

    <div id="ttn-terms-modal" style="display: none; position: fixed; inset: 0; z-index: 9999; background: rgba(0,0,0,0.7); align-items: center; justify-content: center; padding: 20px;">
        <div style="background: #101010; border: 1px solid var(--border-soft); border-radius: 14px; max-width: 560px; width: 100%; max-height: 80vh; overflow-y: auto; padding: 24px;">
            <h3 style="margin-top: 0;">Terms and Conditions</h3>
            <div style="color: #e5e7eb; font-size: 0.92rem; line-height: 1.7;"><?php echo wp_kses_post(wpautop(ttn_booking_get_terms_content())); ?></div>
            <p style="text-align: right; margin-bottom: 0;">
                <button type="button" class="btn btn-small-white" id="ttn-terms-close">Close</button>
            </p>
        </div>
    </div>

    <script>
    (function () {
        const bookingRecords = <?php echo wp_json_encode($booking_records); ?>;
        const timeSlots = <?php echo wp_json_encode($time_slots); ?>;
        const isPaidMember = <?php echo wp_json_encode($is_paid_member); ?>;
        const includedMemberGuests = <?php echo wp_json_encode($member_included_guest_count); ?>;
        const baySelector = document.getElementById('ttn-bay-selector');
        const baySection = document.getElementById('ttn-bay-section');
        const dateSection = document.getElementById('ttn-date-section');
        const durationSection = document.getElementById('ttn-duration-section');
        const playersSection = document.getElementById('ttn-players-section');
        const clubSection = document.getElementById('ttn-club-section');
        const timeSection = document.getElementById('ttn-time-section');
        const dateField = document.getElementById('ttn-date');
        const durationSelector = document.getElementById('ttn-duration-selector');
        const timeSlots_el = document.getElementById('ttn-time-slots');
        const summary = document.getElementById('ttn-selection-summary');
        const proceedBtn = document.getElementById('ttn-proceed-to-payment');
        const verificationSection = document.getElementById('ttn-verification-section');
        const checkoutForm = document.getElementById('ttn-checkout-form');

        let selectedBay = null;
        let selectedDate = null;
        let selectedTime = null;
        let selectedDuration = null;
        let selectedPlayers = null;
        let hasSignature = false;
        const supportsOvernightBookings = isPaidMember && timeSlots.length === 24 && timeSlots[0].start === '00:00';

        function dateAfterBookingHours(startDate, hours) {
            const parts = startDate.split('-').map(Number);
            const date = new Date(parts[0], parts[1] - 1, parts[2] + hours);
            return date.getFullYear() + '-' + String(date.getMonth() + 1).padStart(2, '0') + '-' + String(date.getDate()).padStart(2, '0');
        }

        function isBookingSlotTaken(bayValue, date, time) {
            const bayCanonical = (bayValue || '').toLowerCase().replace(/[\s-]+/g, '');
            return bookingRecords.some(function (item) {
                const itemBayName = (item.bay || '').toLowerCase().replace(/[\s-]+/g, '');
                const itemBayKey = (item.bay_key || '').toLowerCase().replace(/[\s-]+/g, '');
                const matchesBay = itemBayName === bayCanonical || itemBayKey === bayCanonical || item.bay === bayValue;
                return matchesBay && item.date === date && item.time === time;
            });
        }

        function hasRequiredVerification() {
            const useOnFile = document.getElementById('ttn-hidden-use-verification-on-file');
            if (useOnFile && useOnFile.value === '1') {
                return true;
            }
            const termsInput = document.getElementById('ttn-terms-accepted');
            const hasTerms = Boolean(termsInput && termsInput.checked);
            return hasTerms && hasSignature;
        }

        function updateWorkflowVisibility() {
            const hasType = Boolean(document.querySelector('input[name="bay_type"]:checked'));
            const hasBay = Boolean(document.querySelector('input[name="bay"]:checked'));
            const hasDate = Boolean(dateField.value);
            const hasDuration = Boolean(document.querySelector('input[name="duration"]:checked'));
            const hasPlayers = Boolean(document.querySelector('input[name="players"]:checked'));
            const hasClubPreference = !clubSection || Boolean(document.querySelector('input[name="club_preference"]:checked'));

            baySection.hidden = !hasType;
            dateSection.hidden = !hasBay;
            durationSection.hidden = !hasBay || !hasDate;
            playersSection.hidden = !hasBay || !hasDate || !hasDuration;
            if (clubSection) clubSection.hidden = !hasPlayers;
            timeSection.hidden = !hasBay || !hasDate || !hasDuration || !hasPlayers || !hasClubPreference;
            summary.hidden = !hasPlayers;
        }

        function resetSelectionsAfterTypeChange() {
            document.querySelectorAll('input[name="bay"], input[name="duration"], input[name="players"]').forEach(input => {
                input.checked = false;
            });
            dateField.value = '';
            selectedBay = null;
            selectedDate = null;
            selectedTime = null;
            selectedDuration = null;
            selectedPlayers = null;
            proceedBtn.disabled = true;
            updateBaySelectionUI();
            updateDurationSelectionUI();
            updatePlayersSelectionUI();
            updateSelectedTimeRangeUI();
        }

        function updateDurationAvailability() {
            const bay = document.querySelector('input[name="bay"]:checked');
            const durationInputs = document.querySelectorAll('input[name="duration"]');

            if (!bay || !dateField.value) {
                durationInputs.forEach(input => {
                    input.disabled = false;
                    input.closest('.duration-pill')?.classList.remove('disabled');
                });
                return;
            }

            const date = dateField.value;
            const today = new Date();
            durationInputs.forEach(input => {
                const duration = parseInt(input.value, 10);
                let hasAvailableSlot = false;

                for (let index = 0; index < timeSlots.length && !hasAvailableSlot; index++) {
                    if (!supportsOvernightBookings && index + duration > timeSlots.length) break;

                    let fits = true;
                    for (let i = 0; i < duration; i++) {
                        const absoluteIndex = index + i;
                        const checkSlot = timeSlots[absoluteIndex % timeSlots.length];
                        const checkDate = dateAfterBookingHours(date, Math.floor(absoluteIndex / timeSlots.length));
                        if (new Date(checkDate + 'T' + checkSlot.start) < today || isBookingSlotTaken(bay.value, checkDate, checkSlot.label)) {
                            fits = false;
                            break;
                        }
                    }
                    if (fits) hasAvailableSlot = true;
                }

                input.disabled = !hasAvailableSlot;
                input.closest('.duration-pill')?.classList.toggle('disabled', !hasAvailableSlot);

                if (!hasAvailableSlot && input.checked) {
                    input.checked = false;
                }
            });

            updateDurationSelectionUI();
        }

        function updateTimeSlots() {
            const bay = document.querySelector('input[name="bay"]:checked');
            const duration = document.querySelector('input[name="duration"]:checked');
            const players = document.querySelector('input[name="players"]:checked');
            if (!bay || !dateField.value || !duration || !players) {
                timeSection.hidden = true;
                return;
            }

            timeSection.hidden = false;
            selectedBay = bay.value;
            selectedDate = dateField.value;
            selectedDuration = parseInt(duration.value, 10);
            selectedPlayers = parseInt(players.value, 10);

            const today = new Date();
            let availableSlotCount = 0;
            document.querySelectorAll('.time-slot-pill').forEach((btn, index) => {
                let isAvailable = true;
                if (!supportsOvernightBookings && index + selectedDuration > timeSlots.length) {
                    isAvailable = false;
                } else {
                    for (let i = 0; i < selectedDuration; i++) {
                        const absoluteIndex = index + i;
                        const checkSlot = timeSlots[absoluteIndex % timeSlots.length];
                        const checkDate = dateAfterBookingHours(selectedDate, Math.floor(absoluteIndex / timeSlots.length));
                        if (new Date(checkDate + 'T' + checkSlot.start) < today || isBookingSlotTaken(selectedBay, checkDate, checkSlot.label)) {
                            isAvailable = false;
                            break;
                        }
                    }
                }

                btn.classList.remove('selected', 'disabled');
                if (!isAvailable) {
                    btn.classList.add('disabled');
                    btn.disabled = true;
                } else {
                    btn.disabled = false;
                    availableSlotCount++;
                }
            });

            // If previously selected time is no longer available for this duration, reset it
            if (selectedTime) {
                const selectedBtn = document.querySelector('.time-slot-pill[data-time="' + selectedTime + '"]');
                if (!selectedBtn || selectedBtn.disabled) {
                    selectedTime = null;
                }
            }

            updateSelectedTimeRangeUI();
            updateSummary(availableSlotCount);
        }

        function calculateEndTimeLabel(startLabel, durationHours) {
            const slot = timeSlots.find(s => s.label === startLabel);
            if (!slot || !slot.start) {
                return startLabel;
            }
            const parts = slot.start.split(':');
            const startMinutes = (parseInt(parts[0], 10) * 60) + parseInt(parts[1], 10);
            const endMinutes = startMinutes + (parseInt(durationHours, 10) * 60);
            let endHour = Math.floor(endMinutes / 60) % 24;
            const endMinute = endMinutes % 60;
            const period = endHour >= 12 ? 'PM' : 'AM';
            let displayHour = endHour % 12;
            if (displayHour === 0) displayHour = 12;
            const displayMinute = endMinute < 10 ? '0' + endMinute : endMinute;
            return displayHour + ':' + displayMinute + ' ' + period;
        }

        function updateSelectedTimeRangeUI() {
            document.querySelectorAll('.time-slot-pill').forEach(btn => {
                const btnTime = btn.getAttribute('data-time');
                btn.classList.toggle('selected', selectedTime && btnTime === selectedTime);
            });
        }

        function updateSummary(availableSlotCount) {
            const bayInput = document.querySelector('input[name="bay"]:checked');
            const bay = bayInput ? bayInput.value : 'No bay selected';
            const date = dateField.value;
            const duration = document.querySelector('input[name="duration"]:checked')?.value;
            const players = document.querySelector('input[name="players"]:checked')?.value;
            const time = selectedTime || 'No time selected';
            const hourlyPrice = parseFloat(bayInput?.getAttribute('data-price') || 0);
            const durationHours = parseInt(duration || '0', 10);
            const playerCount = parseInt(players || '0', 10);
            const guestCount = isPaidMember ? Math.min(3, Math.max(0, playerCount - 1)) : 0;
            const chargeableGuests = Math.max(0, guestCount - includedMemberGuests);
            const guestCharge = chargeableGuests * 15 * durationHours;
            const totalPrice = (durationHours * hourlyPrice) + guestCharge;
            const guestChargeLine = guestCharge > 0 ? `<br/>Additional guest charge: $${guestCharge.toFixed(2)}` : '';
            const creditNote = isPaidMember ? '<br/><small>Daily member credits are applied at checkout; guest charges are additional.</small>' : '';
            const totalLabel = isPaidMember ? 'Estimated total before member credit' : 'Estimated total';

            if (selectedBay && selectedDate && duration && players && selectedTime) {
                const endTime = calculateEndTimeLabel(selectedTime, duration);
                
                summary.innerHTML = `<strong>${bay}</strong><br/>${date} • ${time} - ${endTime} (${duration}h) • ${players} players${guestChargeLine}<br/><strong>${totalLabel}: $${totalPrice.toFixed(2)}</strong>${creditNote}`;
            } else {
                if (typeof availableSlotCount !== 'undefined' && availableSlotCount === 0) {
                    summary.innerHTML = `<strong>${bay}</strong><br/>${date} • No ${duration}-hour time blocks available on this date. Please choose another date or fewer hours.`;
                } else {
                    summary.innerHTML = '<strong>' + bay + '</strong><br/>' + date + ' • No time selected • ' + players + ' players' + guestChargeLine + '<br/><strong>' + totalLabel + ': $' + totalPrice.toFixed(2) + '</strong>' + creditNote;
                }
            }

            if (selectedBay && selectedDate && duration && players && selectedTime) {
                proceedBtn.disabled = !hasRequiredVerification();
            } else {
                proceedBtn.disabled = true;
            }
            if (verificationSection) verificationSection.hidden = !(selectedBay && selectedDate && duration && players && selectedTime);
        }

        function updateBayTypeSelectionUI() {
            document.querySelectorAll('.bay-type-pill').forEach(pill => {
                pill.classList.remove('selected');
            });

            const checkedType = document.querySelector('input[name="bay_type"]:checked');
            if (checkedType) {
                const selectedPill = checkedType.closest('.bay-type-pill');
                if (selectedPill) {
                    selectedPill.classList.add('selected');
                }
            }
        }

        function updateBaySelectionUI() {
            document.querySelectorAll('.bay-pill').forEach(pill => {
                pill.classList.remove('selected');
            });

            const checkedBay = document.querySelector('input[name="bay"]:checked');
            if (checkedBay) {
                const selectedPill = checkedBay.closest('.bay-pill');
                if (selectedPill) {
                    selectedPill.classList.add('selected');
                }
            }
        }

        function updateDurationSelectionUI() {
            document.querySelectorAll('.duration-pill').forEach(pill => {
                pill.classList.remove('selected');
            });

            const checkedDuration = document.querySelector('input[name="duration"]:checked');
            if (checkedDuration) {
                const selectedPill = checkedDuration.closest('.duration-pill');
                if (selectedPill) {
                    selectedPill.classList.add('selected');
                }
            }
        }

        function updatePlayersSelectionUI() {
            document.querySelectorAll('.player-pill').forEach(pill => {
                pill.classList.remove('selected');
            });

            const checkedPlayers = document.querySelector('input[name="players"]:checked');
            if (checkedPlayers) {
                const selectedPill = checkedPlayers.closest('.player-pill');
                if (selectedPill) {
                    selectedPill.classList.add('selected');
                }
            }
        }

        function filterBaysByType() {
            const checkedType = document.querySelector('input[name="bay_type"]:checked')?.value;
            const bayPills = document.querySelectorAll('.bay-pill');

            if (!checkedType) {
                bayPills.forEach(pill => {
                    pill.style.display = 'none';
                });
                return;
            }

            bayPills.forEach(pill => {
                const pillType = pill.getAttribute('data-bay-type');
                const isVisible = checkedType === 'right-handed' || pillType === 'dual';
                if (isVisible) {
                    pill.style.display = 'inline-flex';
                    const radio = pill.querySelector('input[name="bay"]');
                } else {
                    pill.style.display = 'none';
                    const radio = pill.querySelector('input[name="bay"]');
                    if (radio) {
                        radio.checked = false;
                    }
                }
            });

            updateBaySelectionUI();
            updateWorkflowVisibility();
            selectedTime = null;
            document.querySelectorAll('.time-slot-pill').forEach(btn => btn.classList.remove('selected'));
        }

        document.querySelectorAll('input[name="bay_type"]').forEach(radio => {
            radio.addEventListener('change', () => {
                resetSelectionsAfterTypeChange();
                updateBayTypeSelectionUI();
                filterBaysByType();
            });
        });

        document.querySelectorAll('input[name="bay"]').forEach(radio => {
            radio.addEventListener('change', () => {
                updateBaySelectionUI();
                selectedTime = null;
                proceedBtn.disabled = true;
                document.querySelectorAll('.time-slot-pill').forEach(btn => btn.classList.remove('selected'));
                updateWorkflowVisibility();
                updateDurationAvailability();
                updateTimeSlots();
            });

            // Clicking an already checked radio (common after browser back) won't fire change.
            // This ensures Bay 1 can be used immediately when state is restored.
            radio.addEventListener('click', () => {
                updateBaySelectionUI();
                updateWorkflowVisibility();
                updateDurationAvailability();
                updateTimeSlots();
            });
        });

        document.querySelectorAll('input[name="duration"]').forEach(radio => {
            radio.addEventListener('change', () => {
                updateDurationSelectionUI();
                const nextSelectedTime = selectedTime;
                if (nextSelectedTime) {
                    updateSelectedTimeRangeUI();
                } else {
                    document.querySelectorAll('.time-slot-pill').forEach(btn => btn.classList.remove('selected'));
                }
                updateWorkflowVisibility();
                updateTimeSlots();
            });
        });

        document.querySelectorAll('input[name="players"]').forEach(radio => {
            radio.addEventListener('change', () => {
                updatePlayersSelectionUI();
                selectedPlayers = parseInt(radio.value, 10) || 1;
                updateWorkflowVisibility();
                updateSummary();
                updateTimeSlots();
            });
        });

        document.querySelectorAll('input[name="club_preference"]').forEach(radio => {
            radio.addEventListener('change', () => {
                updateWorkflowVisibility();
                updateTimeSlots();
            });
        });

        dateField.addEventListener('click', function() {
            if (typeof this.showPicker === 'function') {
                try {
                    this.showPicker();
                } catch (err) {}
            }
        });

        dateField.addEventListener('change', () => {
            selectedTime = null;
            document.querySelectorAll('.time-slot-pill').forEach(btn => btn.classList.remove('selected'));
            updateWorkflowVisibility();
            updateDurationAvailability();
            updateTimeSlots();
        });

        document.querySelectorAll('.time-slot-pill').forEach(btn => {
            btn.addEventListener('click', (e) => {
                if (btn.disabled) return;
                selectedTime = btn.getAttribute('data-time');
                updateSelectedTimeRangeUI();
                updateSummary();
            });
        });

        proceedBtn.addEventListener('click', () => {
            document.getElementById('ttn-hidden-bay').value = selectedBay || '';
            document.getElementById('ttn-hidden-date').value = selectedDate || '';
            document.getElementById('ttn-hidden-time').value = selectedTime || '';
            document.getElementById('ttn-hidden-duration').value = document.querySelector('input[name="duration"]:checked')?.value || '';
            document.getElementById('ttn-hidden-players').value = document.querySelector('input[name="players"]:checked')?.value || '';
            const clubPreference = document.querySelector('input[name="club_preference"]:checked');
            document.getElementById('ttn-hidden-club-preference').value = clubPreference ? clubPreference.value : 'own-clubs';
        });

        // Signature pad
        (function () {
            const canvas = document.getElementById('ttn-signature-pad');
            if (!canvas) return;
            const ctx = canvas.getContext('2d');
            const signatureInput = document.getElementById('ttn-hidden-signature');
            const clearBtn = document.getElementById('ttn-signature-clear');
            let drawing = false;

            ctx.lineWidth = 2;
            ctx.lineCap = 'round';
            ctx.strokeStyle = '#101010';

            function getPos(e) {
                const rect = canvas.getBoundingClientRect();
                const scaleX = canvas.width / rect.width;
                const scaleY = canvas.height / rect.height;
                const point = e.touches && e.touches.length ? e.touches[0] : (e.changedTouches && e.changedTouches.length ? e.changedTouches[0] : e);
                return { x: (point.clientX - rect.left) * scaleX, y: (point.clientY - rect.top) * scaleY };
            }

            function start(e) {
                if (e.pointerType === 'mouse' && e.button !== 0) return;
                drawing = true;
                hasSignature = true;
                const pos = getPos(e);
                ctx.beginPath();
                ctx.moveTo(pos.x, pos.y);
                if (e.pointerId !== undefined && canvas.setPointerCapture) {
                    try { canvas.setPointerCapture(e.pointerId); } catch (err) {}
                }
                if (e.cancelable) e.preventDefault();
            }

            function move(e) {
                if (!drawing) return;
                const pos = getPos(e);
                ctx.lineTo(pos.x, pos.y);
                ctx.stroke();
                if (e.cancelable) e.preventDefault();
            }

            function end(e) {
                if (!drawing) return;
                drawing = false;
                if (e && e.pointerId !== undefined && canvas.releasePointerCapture) {
                    try { canvas.releasePointerCapture(e.pointerId); } catch (err) {}
                }
                signatureInput.value = canvas.toDataURL('image/png');
                updateSummary();
            }

            // Stop the page from scrolling under the finger while a stroke is in progress (iOS Safari).
            function blockScrollWhileDrawing(e) {
                if (e.target === canvas || drawing) {
                    if (e.cancelable) e.preventDefault();
                }
            }

            if (window.PointerEvent) {
                canvas.addEventListener('pointerdown', start);
                canvas.addEventListener('pointermove', move);
                canvas.addEventListener('pointerup', end);
                canvas.addEventListener('pointercancel', end);
                canvas.addEventListener('lostpointercapture', end);
            } else {
                canvas.addEventListener('mousedown', start);
                canvas.addEventListener('mousemove', move);
                window.addEventListener('mouseup', end);
            }
            canvas.addEventListener('touchstart', (e) => {
                if (e.cancelable) e.preventDefault();
                if (!window.PointerEvent) start(e);
            }, { passive: false });
            canvas.addEventListener('touchmove', (e) => {
                if (e.cancelable) e.preventDefault();
                if (!window.PointerEvent) move(e);
            }, { passive: false });
            canvas.addEventListener('touchend', (e) => {
                if (!window.PointerEvent) end(e);
            });
            canvas.addEventListener('touchcancel', (e) => {
                if (!window.PointerEvent) end(e);
            });
            document.addEventListener('touchmove', blockScrollWhileDrawing, { passive: false });

            if (clearBtn) {
                clearBtn.addEventListener('click', () => {
                    ctx.clearRect(0, 0, canvas.width, canvas.height);
                    hasSignature = false;
                    signatureInput.value = '';
                    updateSummary();
                });
            }

            const termsCheckbox = document.getElementById('ttn-terms-accepted');
            if (termsCheckbox) {
                termsCheckbox.addEventListener('change', () => updateSummary());
            }

            if (checkoutForm) {
                checkoutForm.addEventListener('submit', (e) => {
                    const useOnFile = document.getElementById('ttn-hidden-use-verification-on-file');
                    if (useOnFile && useOnFile.value === '1') {
                        return;
                    }
                    if (!hasSignature) {
                        e.preventDefault();
                        alert('Please sign in the box to confirm your reservation before continuing.');
                    }
                });
            }
        })();

        // Reuse-on-file toggle: lets a returning customer re-verify instead of reusing their saved signature.
        (function () {
            const toggleBtn = document.getElementById('ttn-verification-update-toggle');
            if (!toggleBtn) return;

            toggleBtn.addEventListener('click', () => {
                document.getElementById('ttn-verification-on-file').hidden = true;
                document.getElementById('ttn-verification-fields').hidden = false;
                document.getElementById('ttn-hidden-use-verification-on-file').value = '0';
                document.getElementById('ttn-terms-accepted').setAttribute('required', 'required');
                updateSummary();
            });
        })();

        // Terms & Conditions modal
        (function () {
            const modal = document.getElementById('ttn-terms-modal');
            const openLink = document.getElementById('ttn-terms-open');
            const closeBtn = document.getElementById('ttn-terms-close');
            if (!modal || !openLink) return;

            openLink.addEventListener('click', (e) => {
                e.preventDefault();
                modal.style.display = 'flex';
            });
            if (closeBtn) {
                closeBtn.addEventListener('click', () => { modal.style.display = 'none'; });
            }
            modal.addEventListener('click', (e) => {
                if (e.target === modal) modal.style.display = 'none';
            });
        })();

        updateBayTypeSelectionUI();
        updateBaySelectionUI();
        updateDurationAvailability();
        updateDurationSelectionUI();
        updatePlayersSelectionUI();
        updateWorkflowVisibility();
    })();
    </script>
    <?php if ($confirmed) : ?>
    <script>
    (function() {
        const successAlert = document.getElementById('successAlert');
        const countdownEl = document.getElementById('countdown');
        let seconds = 60;

        if (successAlert) {
            const timer = setInterval(() => {
                seconds--;
                if (countdownEl) {
                    countdownEl.textContent = seconds;
                }
                if (seconds <= 0) {
                    clearInterval(timer);
                    window.location.href = '<?php echo esc_url(home_url('/book-a-bay/')); ?>';
                }
            }, 1000);
        }
    })();
    </script>
    <?php endif; ?>
    <?php
    return ob_get_clean();
}
add_shortcode('ttn_booking_form', 'ttn_booking_shortcode');

function ttn_booking_submit() {
    if (!ttn_booking_user_can_make_reservations()) {
        wp_die(
            esc_html__('Booking is currently limited to approved testers. Please sign in with an approved account.', 'tee-time-nexus-bookings'),
            esc_html__('Bookings unavailable', 'tee-time-nexus-bookings'),
            array('response' => 403)
        );
    }

    if (!isset($_POST['ttn_booking_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ttn_booking_nonce'])), 'ttn_booking_submit')) {
        wp_die(__('Security check failed.', 'tee-time-nexus-bookings'));
    }

    $name = sanitize_text_field(wp_unslash($_POST['name']));
    $phone = sanitize_text_field(wp_unslash($_POST['phone']));
    $email = sanitize_email(wp_unslash($_POST['email']));
    $bay = sanitize_text_field(wp_unslash($_POST['bay']));
    $date = sanitize_text_field(wp_unslash($_POST['date']));
    $time = sanitize_text_field(wp_unslash($_POST['time']));
    $notes = sanitize_textarea_field(wp_unslash($_POST['notes']));
    $players = isset($_POST['players']) ? max(1, min(4, intval($_POST['players']))) : 1;
    $user_id = get_current_user_id();
    $duration = 1;

    if (!ttn_booking_get_bay_config($bay) || !ttn_booking_is_date_within_membership_window($user_id, $date)) {
        wp_die(__('Please choose a valid bay and a date within your membership reservation window.', 'tee-time-nexus-bookings'));
    }

    $time_slots = ttn_booking_get_time_slots($user_id);
    $selected_slot = null;
    foreach ($time_slots as $slot) {
        if ($slot['label'] === $time) {
            $selected_slot = $slot;
            break;
        }
    }

    if (!$selected_slot) {
        wp_die(__('Please choose a valid time slot.', 'tee-time-nexus-bookings'));
    }

    if (ttn_booking_is_slot_in_past($date, $selected_slot['start'])) {
        wp_die(__('Please choose a future time slot.', 'tee-time-nexus-bookings'));
    }

    if (!ttn_booking_check_availability_for_duration($bay, $date, $time, $duration, $time_slots, ttn_booking_get_booking_records())) {
        wp_die(__('That time slot is no longer available. Please choose another time.', 'tee-time-nexus-bookings'));
    }

    $member_free_hours = ttn_booking_get_member_free_hours($user_id, $date, $time, $duration);
    $member_guest_charge = ttn_booking_get_member_guest_charge($user_id, $players, $duration);
    $member_overnight = (bool) ttn_booking_get_paid_membership_package_name($user_id);

    $post_id = wp_insert_post(array(
        'post_type' => 'ttn_booking',
        'post_status' => 'publish',
        'post_title' => $name . ' - ' . $date,
        'post_content' => sprintf(
            "Bay: %s\nDate: %s\nTime: %s\nPhone: %s\nEmail: %s\nNotes: %s",
            $bay,
            $date,
            $time,
            $phone,
            $email,
            $notes
        ),
    ), true);

    if (!is_wp_error($post_id)) {
        update_post_meta($post_id, 'ttn_booking_name', $name);
        update_post_meta($post_id, 'ttn_booking_phone', $phone);
        update_post_meta($post_id, 'ttn_booking_email', $email);
        update_post_meta($post_id, 'ttn_booking_bay', $bay);
        update_post_meta($post_id, 'ttn_booking_date', $date);
        update_post_meta($post_id, 'ttn_booking_time', $time);
        update_post_meta($post_id, 'ttn_booking_players', $players);
        update_post_meta($post_id, 'ttn_booking_notes', $notes);

        $admin_email = get_option('admin_email');
        $subject = 'New Tee Time Nexus Booking Request';
        $message = sprintf(
            "New booking request from %s.\n\nBay: %s\nDate: %s\nTime: %s\nPhone: %s\nEmail: %s\nNotes: %s",
            $name,
            $bay,
            $date,
            $time,
            $phone,
            $email,
            $notes
        );

        ttn_booking_send_mail($admin_email, $subject, $message);
        $customer_email = ttn_booking_get_customer_email(
            'Reservation request received',
            'Hi ' . $name . ', we received your reservation request. Please complete checkout to secure your booking.',
            array(
                'Bay' => ttn_get_bay_display_name($bay),
                'Date' => $date,
                'Time' => $time,
                'Players' => (string) $players,
            ),
            ttn_booking_get_account_management_url($email, home_url('/my-account/')),
            $email
        );
        ttn_booking_send_mail($email, $customer_email['subject'], $customer_email['message']);
    }

    $checkout_url = ttn_booking_add_to_cart_and_redirect($bay, array(
        'bay' => $bay,
        'date' => $date,
        'time' => $time,
        'duration' => $duration,
        'players' => $players,
        'member_free_hours' => $member_free_hours,
        'member_guest_charge' => $member_guest_charge,
        'member_overnight' => $member_overnight,
        'name' => $name,
        'email' => $email,
    ));
    if ($checkout_url) {
        wp_safe_redirect($checkout_url);
        exit;
    }

    wp_safe_redirect(home_url('/book-a-bay/?booking=success'));
    exit;
}
add_action('admin_post_ttn_booking_submit', 'ttn_booking_submit');
add_action('admin_post_nopriv_ttn_booking_submit', 'ttn_booking_submit');


// ===== ADMIN BOOKING DASHBOARD =====

function ttn_add_admin_menu() {
    add_menu_page(
        'Booking Management',
        'Bookings Manager',
        'manage_woocommerce',
        'ttn-bookings-dashboard',
        'ttn_render_booking_dashboard',
        'dashicons-calendar-alt',
        25
    );

    add_submenu_page(
        'ttn-bookings-dashboard',
        'Bay Settings',
        'Bay Settings',
        'manage_woocommerce',
        'ttn-booking-bays',
        'ttn_booking_bays_admin_page'
    );

    add_submenu_page(
        'ttn-bookings-dashboard',
        'Email Template',
        'Email Template',
        'manage_woocommerce',
        'ttn-booking-email-template',
        'ttn_booking_email_template_page'
    );

    add_submenu_page(
        'ttn-bookings-dashboard',
        'Terms & Conditions',
        'Terms & Conditions',
        'manage_woocommerce',
        'ttn-booking-terms',
        'ttn_booking_terms_admin_page'
    );

    add_submenu_page(
        'ttn-bookings-dashboard',
        'Booking Access',
        'Booking Access',
        'manage_woocommerce',
        'ttn-booking-access',
        'ttn_booking_access_admin_page'
    );

    add_submenu_page(
        'ttn-bookings-dashboard',
        'Cancellation Feedback',
        'Cancellation Feedback',
        'manage_woocommerce',
        'edit.php?post_type=ttn_booking_feedback'
    );

    // Raw post list, kept accessible but no longer the top-level menu's default link.
    add_submenu_page(
        'ttn-bookings-dashboard',
        'All Booking Posts',
        'All Booking Posts',
        'manage_woocommerce',
        'edit.php?post_type=ttn_booking'
    );
}
add_action('admin_menu', 'ttn_add_admin_menu');

function ttn_booking_access_admin_page() {
    if (!current_user_can('manage_woocommerce')) {
        wp_die(esc_html__('You do not have permission to manage booking access.', 'tee-time-nexus-bookings'));
    }
    ?>
    <div class="wrap">
        <h1><?php esc_html_e('Booking Access', 'tee-time-nexus-bookings'); ?></h1>
        <?php settings_errors(); ?>
        <form action="options.php" method="post">
            <?php
            settings_fields('ttn_booking_access');
            do_settings_sections('ttn-booking-access');
            submit_button();
            ?>
        </form>
    </div>
    <?php
}

function ttn_render_booking_dashboard() {
    if (!ttn_booking_can_manage()) {
        wp_die('Unauthorized');
    }

    // Handle actions
    if (isset($_GET['action']) && isset($_GET['booking_id'])) {
        $booking_id = intval($_GET['booking_id']);
        $action = sanitize_text_field($_GET['action']);
        $nonce = isset($_GET['nonce']) ? sanitize_text_field($_GET['nonce']) : '';

        if (!wp_verify_nonce($nonce, 'ttn_booking_action')) {
            wp_die('Nonce verification failed');
        }

        if ($action === 'delete') {
            wp_delete_post($booking_id);
            echo '<div class="notice notice-success is-dismissible"><p>Booking deleted successfully.</p></div>';
        } elseif ($action === 'send_reminder') {
            ttn_send_booking_reminder($booking_id);
            echo '<div class="notice notice-success is-dismissible"><p>Reminder email sent to customer.</p></div>';
        } elseif ($action === 'resend_confirmation') {
            $resent = ttn_resend_booking_confirmation($booking_id);
            echo $resent
                ? '<div class="notice notice-success is-dismissible"><p>Confirmation email resent to customer.</p></div>'
                : '<div class="notice notice-error is-dismissible"><p>Could not resend confirmation email (missing customer email or booking data).</p></div>';
        }
    }

    // Handle edit/update
    if (isset($_POST['ttn_update_booking']) && check_admin_referer('ttn_update_booking_nonce')) {
        $booking_id = intval($_POST['booking_id']);
        $bay = sanitize_text_field($_POST['bay']);
        $date = sanitize_text_field($_POST['date']);
        $time = sanitize_text_field($_POST['time']);
        $name = sanitize_text_field($_POST['name']);
        $email = sanitize_email($_POST['email']);
        $phone = sanitize_text_field($_POST['phone']);

        ttn_save_booking_metadata($booking_id, array(
            'bay' => $bay,
            'date' => $date,
            'time' => $time,
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
        ));

        wp_update_post(array(
            'ID' => $booking_id,
            'post_title' => $name . ' - ' . $bay . ' - ' . $date,
        ));

        echo '<div class="notice notice-success is-dismissible"><p>Booking updated successfully.</p></div>';
    }

    // Check if editing
    $edit_id = isset($_GET['edit']) ? intval($_GET['edit']) : 0;
    $booking_to_edit = null;

    if ($edit_id) {
        $booking_to_edit = array(
            'ID' => $edit_id,
            'name' => get_post_meta($edit_id, 'ttn_booking_name', true),
            'email' => get_post_meta($edit_id, 'ttn_booking_email', true),
            'phone' => get_post_meta($edit_id, 'ttn_booking_phone', true),
            'bay' => ttn_get_bay_display_name(get_post_meta($edit_id, 'ttn_booking_bay', true)),
            'date' => get_post_meta($edit_id, 'ttn_booking_date', true),
            'time' => get_post_meta($edit_id, 'ttn_booking_time', true),
        );
    }

    $bays = ttn_booking_get_bays();
    $time_slots = ttn_booking_get_all_time_slots();

    $all_posts = get_posts(array(
        'post_type' => 'ttn_booking',
        'numberposts' => -1,
        'post_status' => 'publish',
        'orderby' => 'ID',
        'order' => 'DESC',
    ));

    $all_bookings_admin = array();
    foreach ($all_posts as $p) {
        if (get_post_meta($p->ID, 'ttn_booking_parent_id', true)) {
            continue; // Only show parent/main reservations
        }
        $stored_bay = get_post_meta($p->ID, 'ttn_booking_bay', true);
        $bay_config = ttn_booking_get_bay_config($stored_bay);
        $duration = intval(get_post_meta($p->ID, 'ttn_booking_duration', true) ?: 1);
        $time = get_post_meta($p->ID, 'ttn_booking_time', true);
        $start_index = array_search($time, array_column($time_slots, 'label'), true);
        $all_bookings_admin[] = array(
            'ID' => $p->ID,
            'reference' => 'TTN-' . str_pad((string) $p->ID, 6, '0', STR_PAD_LEFT),
            'name' => get_post_meta($p->ID, 'ttn_booking_name', true) ?: '—',
            'email' => get_post_meta($p->ID, 'ttn_booking_email', true) ?: '—',
            'phone' => get_post_meta($p->ID, 'ttn_booking_phone', true) ?: '—',
            'bay' => ttn_get_bay_display_name($stored_bay),
            'bay_type' => $bay_config ? ucwords(str_replace('-', ' ', $bay_config['type'] ?? '')) : '—',
            'date' => get_post_meta($p->ID, 'ttn_booking_date', true),
            'duration' => $duration,
            'time' => $time,
            'end_time' => $start_index !== false ? ttn_booking_get_end_time_label($time_slots, $start_index, $duration) : '',
            'club_preference' => get_post_meta($p->ID, 'ttn_booking_club_preference', true),
            'member_booking' => get_post_meta($p->ID, 'ttn_booking_member_booking', true) === '1',
            'status' => get_post_meta($p->ID, 'ttn_booking_status', true) ?: 'confirmed',
            'updated_at' => get_post_meta($p->ID, 'ttn_booking_updated_at', true) ?: '',
            'payment_status' => get_post_meta($p->ID, 'ttn_booking_payment_status', true) ?: '—',
            'total_price' => get_post_meta($p->ID, 'ttn_booking_total_price', true),
            'charge' => ttn_booking_get_charge_summary($p->ID),
            'payment' => ttn_booking_get_order_payment_details(get_post_meta($p->ID, 'ttn_booking_order_id', true)),
            'signature_file' => get_post_meta($p->ID, 'ttn_booking_signature_file', true),
            'terms_accepted_at' => get_post_meta($p->ID, 'ttn_booking_terms_accepted_at', true),
        );
    }
    ?>
    <div class="wrap">
        <h1>Booking Management Dashboard</h1>

        <?php if ($booking_to_edit) : ?>
        <div style="background: #f8f9fa; padding: 20px; margin-bottom: 20px; border-radius: 5px;">
            <h2>Edit Booking</h2>
            <form method="post">
                <?php wp_nonce_field('ttn_update_booking_nonce'); ?>
                <input type="hidden" name="ttn_update_booking" value="1">
                <input type="hidden" name="booking_id" value="<?php echo esc_attr($booking_to_edit['ID']); ?>">
                
                <table class="form-table">
                    <tr>
                        <th><label for="name">Customer Name</label></th>
                        <td><input type="text" id="name" name="name" value="<?php echo esc_attr($booking_to_edit['name']); ?>" required></td>
                    </tr>
                    <tr>
                        <th><label for="email">Email</label></th>
                        <td><input type="email" id="email" name="email" value="<?php echo esc_attr($booking_to_edit['email']); ?>" required></td>
                    </tr>
                    <tr>
                        <th><label for="phone">Phone</label></th>
                        <td><input type="tel" id="phone" name="phone" value="<?php echo esc_attr($booking_to_edit['phone']); ?>"></td>
                    </tr>
                    <tr>
                        <th><label>Bay</label></th>
                        <td>
                            <strong><?php echo esc_html($booking_to_edit['bay']); ?></strong>
                            <input type="hidden" name="bay" value="<?php echo esc_attr($booking_to_edit['bay']); ?>">
                        </td>
                    </tr>
                    <tr>
                        <th><label for="date">Date</label></th>
                        <td><input type="date" id="date" name="date" value="<?php echo esc_attr($booking_to_edit['date']); ?>" required></td>
                    </tr>
                    <tr>
                        <th><label for="time">Time</label></th>
                        <td>
                            <select id="time" name="time" required>
                                <?php foreach ($time_slots as $slot) : ?>
                                    <option value="<?php echo esc_attr($slot['label']); ?>" <?php selected($booking_to_edit['time'], $slot['label']); ?>>
                                        <?php echo esc_html($slot['label']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                </table>

                <p>
                    <button type="submit" class="button button-primary">Update Booking</button>
                    <a href="?page=ttn-bookings-dashboard" class="button">Cancel</a>
                </p>
            </form>
        </div>
        <?php endif; ?>

        <h2>All Bookings</h2>
        <table class="wp-list-table widefat striped">
            <thead>
                <tr>
                    <th>Ref</th>
                    <th>Customer Name</th>
                    <th>Email</th>
                    <th>Phone</th>
                    <th>Bay</th>
                    <th>Bay Type</th>
                    <th>Date</th>
                    <th>Duration</th>
                    <th>Time</th>
                    <th>Member / Clubs</th>
                    <th>Payment Status</th>
                    <th>Card</th>
                    <th>Documents</th>
                    <th>Status</th>
                    <th>Updated / Cancelled</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($all_bookings_admin)) : ?>
                    <?php foreach ($all_bookings_admin as $b_admin) : ?>
                        <tr<?php echo $b_admin['member_booking'] ? ' style="background: #e8f5e9;"' : ''; ?>>
                            <td><strong><?php echo esc_html($b_admin['reference']); ?></strong></td>
                            <td><?php echo esc_html($b_admin['name']); ?></td>
                            <td><?php echo esc_html($b_admin['email']); ?></td>
                            <td><?php echo esc_html($b_admin['phone']); ?></td>
                            <td><?php echo esc_html($b_admin['bay']); ?></td>
                            <td><?php echo esc_html($b_admin['bay_type']); ?></td>
                            <td><?php echo esc_html($b_admin['date']); ?></td>
                            <td><?php echo esc_html($b_admin['duration']); ?> <?php echo $b_admin['duration'] === 1 ? 'hr' : 'hrs'; ?></td>
                            <td>
                                <?php echo esc_html($b_admin['time']); ?>
                                <?php if (!empty($b_admin['end_time'])) : ?>
                                    &ndash; <?php echo esc_html($b_admin['end_time']); ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($b_admin['member_booking']) : ?>
                                    <strong style="color: #007017;">Member</strong><br>
                                    <small><?php echo esc_html($b_admin['club_preference'] === 'rental-clubs' ? 'Club rental requested' : 'Bringing own clubs'); ?></small>
                                <?php else : ?>
                                    <span>Guest</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php echo esc_html($b_admin['payment_status']); ?>
                                <?php if (!empty($b_admin['charge']) && $b_admin['charge']['discount'] > 0) : ?>
                                    <br><small><s>$<?php echo esc_html(number_format((float) $b_admin['total_price'], 2)); ?></s>
                                    <strong>$<?php echo esc_html(number_format($b_admin['charge']['paid'], 2)); ?></strong></small>
                                    <br><small style="color: #b45309;">Coupon<?php echo $b_admin['charge']['coupons'] ? ': ' . esc_html(strtoupper(implode(', ', $b_admin['charge']['coupons']))) : ''; ?>
                                    (-$<?php echo esc_html(number_format($b_admin['charge']['discount'], 2)); ?>)</small>
                                <?php elseif (!empty($b_admin['charge'])) : ?>
                                    <br><small>$<?php echo esc_html(number_format($b_admin['charge']['paid'], 2)); ?></small>
                                <?php elseif ($b_admin['total_price'] !== '' && $b_admin['total_price'] !== false) : ?>
                                    <br><small>$<?php echo esc_html(number_format((float) $b_admin['total_price'], 2)); ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($b_admin['payment']['card_last_four'])) : ?>
                                    <?php echo esc_html($b_admin['payment']['card_brand'] ?: 'Card'); ?> &bull;&bull;&bull;&bull; <?php echo esc_html($b_admin['payment']['card_last_four']); ?>
                                <?php elseif (!empty($b_admin['payment']['payment_method'])) : ?>
                                    <?php echo esc_html($b_admin['payment']['payment_method']); ?>
                                <?php else : ?>
                                    <span>—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php
                                $doc_nonce = wp_create_nonce('ttn_view_secure_document_' . $b_admin['ID']);
                                $sig_view_url = admin_url('admin-post.php?action=ttn_view_secure_document&booking_id=' . $b_admin['ID'] . '&nonce=' . $doc_nonce);
                                ?>
                                <?php if (!empty($b_admin['signature_file'])) : ?>
                                    <a href="<?php echo esc_url($sig_view_url); ?>" class="button button-small" target="_blank" rel="noopener">View Signature</a>
                                <?php endif; ?>
                                <?php if (empty($b_admin['signature_file'])) : ?>
                                    <span>—</span>
                                <?php endif; ?>
                                <?php if (!empty($b_admin['terms_accepted_at'])) : ?>
                                    <br><small style="color: #6b7280;">T&amp;C accepted <?php echo esc_html(mysql2date('M j, Y g:i A', $b_admin['terms_accepted_at'])); ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($b_admin['status'] === 'cancelled') : ?>
                                    <span style="color: #d63638; font-weight: 700;">Cancelled</span>
                                <?php elseif ($b_admin['status'] === 'updated') : ?>
                                    <span style="color: #007017; font-weight: 700;">Updated</span>
                                <?php else : ?>
                                    <span style="color: #2271b1; font-weight: 700;">Confirmed</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($b_admin['updated_at'])) : ?>
                                    <small><?php echo esc_html(mysql2date('M j, Y g:i A', $b_admin['updated_at'])); ?></small>
                                <?php else : ?>
                                    <small>—</small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php
                                $b_id = $b_admin['ID'];
                                $edit_url = wp_nonce_url(admin_url('admin.php?page=ttn-bookings-dashboard&edit=' . $b_id), 'ttn_booking_action', 'nonce');
                                $reminder_url = wp_nonce_url(admin_url('admin.php?page=ttn-bookings-dashboard&action=send_reminder&booking_id=' . $b_id), 'ttn_booking_action', 'nonce');
                                $resend_url = wp_nonce_url(admin_url('admin.php?page=ttn-bookings-dashboard&action=resend_confirmation&booking_id=' . $b_id), 'ttn_booking_action', 'nonce');
                                $delete_url = wp_nonce_url(admin_url('admin.php?page=ttn-bookings-dashboard&action=delete&booking_id=' . $b_id), 'ttn_booking_action', 'nonce');
                                ?>
                                <?php if ($b_admin['status'] !== 'cancelled') : ?>
                                    <a href="<?php echo esc_url($edit_url); ?>" class="button button-small">Edit</a>
                                    <a href="<?php echo esc_url($reminder_url); ?>" class="button button-small">Send Reminder</a>
                                    <a href="<?php echo esc_url($resend_url); ?>" class="button button-small">Resend Confirmation</a>
                                <?php endif; ?>
                                <a href="<?php echo esc_url($delete_url); ?>" class="button button-small button-link-delete" onclick="return confirm('Are you sure you want to permanently delete this record?');">Delete</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else : ?>
                    <tr>
                        <td colspan="15">No bookings found.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php
}

function ttn_send_booking_reminder($booking_id) {
    $name = get_post_meta($booking_id, 'ttn_booking_name', true);
    $email = get_post_meta($booking_id, 'ttn_booking_email', true);
    $bay = ttn_get_bay_display_name(get_post_meta($booking_id, 'ttn_booking_bay', true));
    $date = get_post_meta($booking_id, 'ttn_booking_date', true);
    $time = get_post_meta($booking_id, 'ttn_booking_time', true);

    $customer_email = ttn_booking_get_customer_email(
        'Upcoming reservation reminder',
        'Hi ' . $name . ', this is a friendly reminder about your upcoming reservation.',
        array(
            'Bay' => $bay,
            'Date' => $date,
            'Time' => $time,
        ),
        ttn_booking_get_account_management_url($email, home_url('/my-account/')),
        $email
    );

    ttn_booking_send_mail($email, $customer_email['subject'], $customer_email['message']);
}

function ttn_resend_booking_confirmation($booking_id) {
    $name = get_post_meta($booking_id, 'ttn_booking_name', true);
    $email = get_post_meta($booking_id, 'ttn_booking_email', true);

    if (!$email || !is_email($email)) {
        return false;
    }

    $bay = get_post_meta($booking_id, 'ttn_booking_bay', true);
    $date = get_post_meta($booking_id, 'ttn_booking_date', true);
    $time = get_post_meta($booking_id, 'ttn_booking_time', true);
    $duration = intval(get_post_meta($booking_id, 'ttn_booking_duration', true) ?: 1);
    $players = intval(get_post_meta($booking_id, 'ttn_booking_players', true) ?: 1);
    $total_price = get_post_meta($booking_id, 'ttn_booking_total_price', true);
    $payment_status = get_post_meta($booking_id, 'ttn_booking_payment_status', true) ?: 'Confirmed';
    $charge = ttn_booking_get_charge_summary($booking_id);
    if ($charge && $charge['discount'] > 0 && strpos($payment_status, 'Paid (') !== 0) {
        $total_price = $charge['paid'];
    }

    $customer_email = ttn_booking_get_customer_email(
        'Booking Confirmed',
        'Hi ' . $name . ', here is a copy of your reservation confirmation.',
        array(
            'Booking reference' => 'TTN-' . str_pad((string) $booking_id, 6, '0', STR_PAD_LEFT),
            'Bay' => ttn_get_bay_display_name($bay),
            'Date' => $date,
            'Time' => $time,
            'Duration' => $duration . ($duration === 1 ? ' hour' : ' hours'),
            'Players' => (string) $players,
            'Amount paid' => $total_price !== '' ? '$' . number_format((float) $total_price, 2) : 'N/A',
            'Payment status' => $payment_status,
        ),
        ttn_booking_get_account_management_url($email, home_url('/my-account/')),
        $email
    );

    return ttn_booking_send_mail($email, $customer_email['subject'], $customer_email['message']);
}

function ttn_booking_refund_woocommerce_partial($booking_id, $refund_amount) {
    if (!function_exists('wc_get_order') || !function_exists('wc_create_refund') || $refund_amount <= 0) {
        return array('issued' => false, 'amount' => 0.0);
    }

    $orders = ttn_booking_get_refundable_orders($booking_id);
    if (is_wp_error($orders)) {
        return array('issued' => false, 'amount' => 0.0, 'error' => $orders->get_error_message());
    }
    $remaining_amount = (float) $refund_amount;
    $refunded_amount = 0.0;

    foreach (array_reverse($orders) as $order) {
        if ($remaining_amount <= 0) {
            break;
        }

        $order_id = $order->get_id();

        $available_amount = method_exists($order, 'get_remaining_refund_amount')
            ? (float) $order->get_remaining_refund_amount()
            : max(0, (float) $order->get_total() - abs((float) $order->get_total_refunded()));
        $amount = min($remaining_amount, $available_amount);
        if ($amount <= 0) {
            continue;
        }

        $refund = wc_create_refund(array(
            'amount' => $amount,
            'reason' => sprintf('Booking duration reduction TTN-%06d', $booking_id),
            'order_id' => $order_id,
            'refund_payment' => true,
            'restock_items' => false,
        ));
        if (!is_wp_error($refund)) {
            $refunded_amount += $amount;
            $remaining_amount -= $amount;
        } else {
            $order->add_order_note('Reservation refund failed: ' . $refund->get_error_message());
            return array('issued' => false, 'amount' => $refunded_amount, 'error' => $refund->get_error_message());
        }
    }

    return array('issued' => $refunded_amount > 0, 'amount' => $refunded_amount);
}

function ttn_apply_booking_schedule_update($booking_id, $data) {
    $name = get_post_meta($booking_id, 'ttn_booking_name', true);
    $email = get_post_meta($booking_id, 'ttn_booking_email', true);
    $phone = get_post_meta($booking_id, 'ttn_booking_phone', true);
    $players = intval(get_post_meta($booking_id, 'ttn_booking_players', true) ?: 1);
    $user_id = get_post_meta($booking_id, 'ttn_booking_user_id', true);

    $bay = $data['bay'];
    $date = $data['date'];
    $time = $data['time'];
    $duration = intval($data['duration']);
    $new_total_price = floatval($data['new_total_price']);
    $difference = floatval($data['difference'] ?? 0);

    // Keep the old slots until any refund and replacement slots have succeeded.
    $child_posts = get_posts(array(
        'post_type' => 'ttn_booking',
        'meta_key' => 'ttn_booking_parent_id',
        'meta_value' => $booking_id,
        'numberposts' => -1,
        'fields' => 'ids',
    ));

    // 2. Handle refund if duration was reduced ($difference < 0)
    $refund_issued = false;
    $refund_amount = abs($difference);
    $refund_note = '';

    if ($difference < 0 && $refund_amount > 0) {
        $refund_result = ttn_booking_refund_woocommerce_partial($booking_id, $refund_amount);
        $refund_issued = $refund_result['issued'];
        $refund_note = $refund_issued
            ? sprintf('Refund of $%s issued.', number_format($refund_result['amount'], 2))
            : sprintf('Refund of $%s could not be processed automatically.', number_format($refund_amount, 2));
        if (!$refund_issued || round($refund_result['amount'], 2) < round($refund_amount, 2)) {
            return array('success' => false, 'message' => ($refund_result['error'] ?? $refund_note) . ' Your reservation has not been changed. Please contact support.');
        }
    }

    // 3. Create new consecutive child posts if duration > 1
    $time_slots = ttn_booking_get_all_time_slots();
    $start_index = 0;
    foreach ($time_slots as $idx => $slot) {
        if ($slot['label'] === $time) {
            $start_index = $idx;
            break;
        }
    }

    $created_children = array();
    for ($i = 1; $i < $duration; $i++) {
        $hour_slot = $time_slots[$start_index + $i] ?? null;
        if (!$hour_slot) {
            continue;
        }

        $child_id = wp_insert_post(array(
            'post_type' => 'ttn_booking',
            'post_status' => 'publish',
            'post_title' => $name . ' - ' . $bay . ' - ' . $date,
            'post_content' => sprintf("Bay: %s\nDate: %s\nTime: %s\nDuration: %d hours\nParent: %d", $bay, $date, $hour_slot['label'], $duration, $booking_id),
        ));

        if (!is_wp_error($child_id) && $child_id) {
            $created_children[] = $child_id;
            ttn_save_booking_metadata($child_id, array(
                'name' => $name,
                'phone' => $phone,
                'email' => $email,
                'bay' => $bay,
                'date' => $date,
                'time' => $hour_slot['label'],
                'duration' => $duration,
                'players' => $players,
                'total_price' => $new_total_price,
                'parent_id' => $booking_id,
                'user_id' => $user_id,
            ));
        } else {
            foreach ($created_children as $created_id) {
                wp_delete_post($created_id, true);
            }
            return array('success' => false, 'message' => 'Unable to save the new time slots. Your reservation was not changed.' . ($refund_issued ? ' ' . $refund_note : '') . ' Please contact support.');
        }
    }
    foreach ($child_posts as $child_id) {
        wp_delete_post($child_id, true);
    }

    // 4. Update parent post
    $payment_status = $difference < 0
        ? sprintf('Paid ($%s) - %s', number_format($new_total_price, 2), $refund_note)
        : sprintf('Paid ($%s)', number_format($new_total_price, 2));

    ttn_save_booking_metadata($booking_id, array(
        'bay' => $bay,
        'date' => $date,
        'time' => $time,
        'duration' => $duration,
        'total_price' => $new_total_price,
        'member_free_hours' => $data['member_free_hours'] ?? null,
        'guest_charge' => $data['guest_charge'] ?? null,
        'payment_status' => $payment_status,
        'status' => 'updated',
        'updated_at' => current_time('mysql'),
    ));

    wp_update_post(array(
        'ID' => $booking_id,
        'post_title' => $name . ' - ' . $bay . ' - ' . $date,
    ));

    // 5. Send updated confirmation email
    $end_time_label = ttn_booking_get_end_time_label($time_slots, $start_index, $duration);
    $booking_reference = 'TTN-' . str_pad((string) $booking_id, 6, '0', STR_PAD_LEFT);
    $email_rows = array(
        'Booking reference' => $booking_reference,
        'Bay' => ttn_get_bay_display_name($bay),
        'Date' => $date,
        'Time' => $time . ($end_time_label ? ' - ' . $end_time_label : ''),
        'Duration' => $duration . ($duration === 1 ? ' hour' : ' hours'),
        'Players' => (string) $players,
        'Updated Total' => '$' . number_format($new_total_price, 2),
    );
    if ($difference < 0) {
        $email_rows['Refund Credit'] = '$' . number_format($refund_amount, 2);
    }

    $customer_email = ttn_booking_render_email(
        'Reservation updated',
        'Hi ' . $name . ', your reservation has been updated successfully.' . ($difference < 0 ? ' ' . $refund_note : ''),
        $email_rows,
        ttn_booking_get_account_management_url($email, home_url('/my-account/')),
        false,
        $email
    );
    ttn_booking_send_mail($email, $customer_email['subject'], $customer_email['message']);

    // Admin notification
    $admin_email = ttn_booking_get_notification_email();
    $admin_email_message = ttn_booking_render_email(
        'Booking Modified',
        'A reservation was modified by the customer.' . ($difference < 0 ? ' ' . $refund_note : ''),
        array_merge(array('Customer' => $name, 'Email' => $email, 'Phone' => $phone), $email_rows),
        home_url('/my-account/')
    );
    ttn_booking_send_mail($admin_email, 'Booking Modified: ' . $name . ' - ' . $bay, $admin_email_message['message']);

    $msg = 'Booking updated successfully.';
    if ($difference < 0) {
        $msg = sprintf('Booking duration reduced to %d %s ($%s). %s', $duration, $duration === 1 ? 'hour' : 'hours', number_format($new_total_price, 2), $refund_note);
    } elseif ($difference > 0) {
        $msg = sprintf('Booking extended to %d %s ($%s). Payment confirmed.', $duration, $duration === 1 ? 'hour' : 'hours', number_format($new_total_price, 2));
    }

    return array('success' => true, 'message' => $msg);
}

// ===== USER-FACING CRUD HANDLERS (BUSINESS LOGIC) =====

/**
 * Update a user booking (CRUD: Update)
 * Returns: array with 'success' boolean and 'message' string
 */
function ttn_crud_update_user_booking($booking_id, $user_email, $booking_data) {
    // Verify booking belongs to user
    if (!ttn_booking_belongs_to_user($booking_id, $user_email)) {
        return array('success' => false, 'message' => 'You do not have permission to edit this booking.');
    }

    $user = get_user_by('email', $user_email);
    if (empty($booking_data['bay'])) {
        $booking_data['bay'] = get_post_meta($booking_id, 'ttn_booking_bay', true);
    }
    $data = ttn_booking_prepare_schedule_change($booking_id, $user, $booking_data);
    if (is_wp_error($data)) {
        return array('success' => false, 'message' => $data->get_error_message());
    }
    $difference = $data['difference'];

    // Case 1: Increase in Duration (Redirect to WooCommerce Checkout for remaining balance)
    if ($difference > 0) {
        $checkout_url = ttn_booking_add_extension_to_cart_and_redirect($booking_id, array_merge($data, array('price_difference' => $difference)));

        if ($checkout_url) {
            return array(
                'success' => true,
                'redirect' => $checkout_url,
                'message' => sprintf('Please complete checkout for the additional $%s balance.', number_format($difference, 2)),
            );
        }

        return array(
            'success' => false,
            'message' => 'Unable to start checkout for the additional balance. Your booking was not changed.',
        );
    }

    // Case 2 & 3: Decrease or Same Duration
    return ttn_apply_booking_schedule_update($booking_id, $data);
}

/**
 * Cancel a user booking (CRUD: Mark Cancelled)
 * Returns: array with 'success' boolean and 'message' string
 */
function ttn_booking_refund_woocommerce_orders($booking_id) {
    if (!function_exists('wc_get_order') || !function_exists('wc_create_refund')) {
        return array('issued' => false, 'amount' => 0.0);
    }

    $orders = ttn_booking_get_refundable_orders($booking_id);
    if (is_wp_error($orders)) {
        return array('issued' => false, 'amount' => 0.0, 'error' => $orders->get_error_message());
    }
    $refund_total = 0.0;

    foreach ($orders as $order) {
        $order_id = $order->get_id();
        $refundable_amount = method_exists($order, 'get_remaining_refund_amount')
            ? (float) $order->get_remaining_refund_amount()
            : max(0, (float) $order->get_total() - abs((float) $order->get_total_refunded()));
        if ($refundable_amount <= 0) {
            continue;
        }

        $refund = wc_create_refund(array(
            'amount' => $refundable_amount,
            'reason' => sprintf('Customer cancelled booking TTN-%06d', $booking_id),
            'order_id' => $order_id,
            'refund_payment' => true,
            'restock_items' => false,
        ));

        if (is_wp_error($refund)) {
            $order->add_order_note('Cancellation refund failed: ' . $refund->get_error_message());
            return array('issued' => false, 'amount' => $refund_total, 'error' => $refund->get_error_message());
        }
        $refund_total += $refundable_amount;
    }

    return array('issued' => $refund_total > 0, 'amount' => $refund_total);
}

function ttn_booking_get_refundable_orders($booking_id) {
    $order_ids = array_filter(array_merge(
        array(intval(get_post_meta($booking_id, 'ttn_booking_order_id', true))),
        (array) get_post_meta($booking_id, 'ttn_booking_extension_order_ids', true)
    ));
    $orders = array();
    foreach (array_unique(array_map('intval', $order_ids)) as $order_id) {
        $order = wc_get_order($order_id);
        if (!$order || count($order->get_items()) !== 1) {
            return ttn_booking_management_error('This order needs support to process its refund safely. Please call +1 (980) 503-3288.');
        }
        $orders[] = $order;
    }
    return $orders;
}

function ttn_crud_cancel_user_booking($booking_id, $user_email) {
    // Verify booking belongs to user
    if (!ttn_booking_belongs_to_user($booking_id, $user_email)) {
        return array('success' => false, 'message' => 'You do not have permission to cancel this booking.');
    }

    // Verify booking exists
    $booking = get_post($booking_id);
    if (!$booking || $booking->post_type !== 'ttn_booking') {
        return array('success' => false, 'message' => 'Booking not found.');
    }
    if (get_post_meta($booking_id, 'ttn_booking_status', true) === 'cancelled') {
        return array('success' => false, 'message' => 'This reservation is already cancelled.');
    }

    // Enforce 24-hour self-service cutoff; after that, customers must contact support.
    $existing_date = get_post_meta($booking_id, 'ttn_booking_date', true);
    $existing_time = get_post_meta($booking_id, 'ttn_booking_time', true);
    if (!ttn_booking_is_within_self_service_window($existing_date, $existing_time)) {
        return array(
            'success' => false,
            'message' => 'This reservation starts in less than 24 hours, so it can no longer be cancelled online. Please call us at +1 (980) 503-3288 for help.',
        );
    }

    // Delete child slot reservations so the time slots immediately open up on the calendar
    $child_posts = get_posts(array(
        'post_type' => 'ttn_booking',
        'meta_key' => 'ttn_booking_parent_id',
        'meta_value' => $booking_id,
        'numberposts' => -1,
        'fields' => 'ids',
    ));
    // Refund the linked WooCommerce order(s) through their active payment gateway.
    $refund_issued = false;
    $refund_total = 0.0;
    $woocommerce_refund = ttn_booking_refund_woocommerce_orders($booking_id);
    if (!empty($woocommerce_refund['error'])) {
        return array('success' => false, 'message' => 'Cancellation was not completed: ' . $woocommerce_refund['error'] . ' Your reservation is unchanged. Please contact support.');
    }
    if ($woocommerce_refund['issued']) {
        $refund_issued = true;
        $refund_total = $woocommerce_refund['amount'];
    }
    foreach ($child_posts as $child_id) {
        wp_delete_post($child_id, true);
    }

    $cancel_time = current_time('mysql');
    update_post_meta($booking_id, 'ttn_booking_status', 'cancelled');
    update_post_meta($booking_id, 'ttn_booking_updated_at', $cancel_time);
    update_post_meta($booking_id, 'ttn_booking_payment_status', $refund_issued ? 'Refunded' : 'Cancelled');

    // Notify Customer
    $name = get_post_meta($booking_id, 'ttn_booking_name', true);
    $booking_email = get_post_meta($booking_id, 'ttn_booking_email', true);
    $bay = get_post_meta($booking_id, 'ttn_booking_bay', true);
    $date = get_post_meta($booking_id, 'ttn_booking_date', true);
    $time = get_post_meta($booking_id, 'ttn_booking_time', true);
    $booking_reference = 'TTN-' . str_pad((string) $booking_id, 6, '0', STR_PAD_LEFT);

    $customer_email = ttn_booking_render_email(
        'Reservation Cancelled',
        'Hi ' . $name . ', your reservation (' . $booking_reference . ') has been cancelled.' . ($refund_issued ? ' A refund of $' . number_format($refund_total, 2) . ' has been processed.' : ''),
        array(
            'Booking reference' => $booking_reference,
            'Bay' => ttn_get_bay_display_name($bay),
            'Date' => $date,
            'Time' => $time,
            'Status' => 'Cancelled',
        ),
        home_url('/my-account/'),
        false
    );
    ttn_booking_send_mail($booking_email, $customer_email['subject'], $customer_email['message']);

    // Notify Admin
    $admin_email = ttn_booking_get_notification_email();
    $admin_email_message = ttn_booking_render_email(
        'Booking Cancelled by Customer',
        'Customer ' . $name . ' cancelled reservation ' . $booking_reference . '.' . ($refund_issued ? ' Refund processed.' : ''),
        array(
            'Customer' => $name,
            'Email' => $booking_email,
            'Booking reference' => $booking_reference,
            'Bay' => ttn_get_bay_display_name($bay),
            'Date' => $date,
            'Time' => $time,
            'Status' => 'Cancelled',
            'Refund' => $refund_issued ? '$' . number_format($refund_total, 2) : 'Not processed',
        ),
        home_url('/my-account/')
    );
    ttn_booking_send_mail($admin_email, 'Booking Cancelled: ' . $name . ' - ' . $booking_reference, $admin_email_message['message']);

    return array('success' => true, 'message' => 'Booking cancelled successfully.' . ($refund_issued ? ' Refund processed.' : ''));
}

/**
 * Handle user update booking via POST (calls CRUD function)
 */
function ttn_handle_user_update_booking() {
    if (!is_user_logged_in()) {
        wp_die('You must be logged in to update a booking.');
    }

    if (!isset($_POST['booking_id']) || !check_admin_referer('ttn_update_user_booking_nonce')) {
        wp_die('Security check failed.');
    }

    $current_user = wp_get_current_user();
    $booking_id = intval($_POST['booking_id']);
    $user_email = $current_user->user_email;
    $password = (string) ($_POST['account_password'] ?? '');

    // Security check: verify account password before applying update
    if (empty($password) || !wp_check_password($password, $current_user->user_pass, $current_user->ID)) {
        set_transient('ttn_user_booking_message_' . $user_email, array(
            'success' => false,
            'message' => __('Incorrect account password. Please enter your valid account password to confirm changes.', 'tee-time-nexus-bookings'),
        ), 30);
        wp_safe_redirect(home_url('/my-account/?action=edit&booking_id=' . $booking_id));
        exit;
    }
    
    $booking_data = array(
        'bay' => sanitize_text_field(wp_unslash($_POST['bay'] ?? '')),
        'date' => sanitize_text_field(wp_unslash($_POST['date'] ?? '')),
        'time' => sanitize_text_field(wp_unslash($_POST['time'] ?? '')),
        'duration' => intval($_POST['duration'] ?? 1),
    );

    $result = ttn_crud_update_user_booking($booking_id, $user_email, $booking_data);

    if (!empty($result['redirect'])) {
        wp_safe_redirect($result['redirect']);
        exit;
    }
    
    // Store result in transient for display on redirect
    set_transient('ttn_user_booking_message_' . $user_email, $result, 30);
    
    wp_safe_redirect(home_url('/my-account/'));
    exit;
}
add_action('admin_post_ttn_update_user_booking', 'ttn_handle_user_update_booking');
add_action('admin_post_nopriv_ttn_update_user_booking', 'ttn_handle_user_update_booking');

/**
 * Handle user cancel booking via GET/POST (calls CRUD function)
 */
function ttn_handle_user_cancel_booking() {
    if (!is_user_logged_in()) {
        wp_die('You must be logged in to cancel a booking.');
    }

    $nonce = $_POST['_wpnonce'] ?? $_POST['ttn_cancel_booking_nonce'] ?? $_GET['_wpnonce'] ?? '';
    if (!wp_verify_nonce($nonce, 'ttn_cancel_booking_nonce')) {
        wp_die('Security check failed.');
    }

    $current_user = wp_get_current_user();
    $booking_id = intval($_POST['ttn_cancel_booking_id'] ?? $_GET['ttn_cancel_booking_id'] ?? 0);
    $user_email = $current_user->user_email;
    $return_url = add_query_arg(array(
        'booking_id' => $booking_id,
        'view' => 'past',
    ), home_url('/my-bookings/'));
    $password = (string) ($_POST['account_password'] ?? $_GET['account_password'] ?? '');

    // Security check: verify account password before processing cancellation
    if (empty($password) || !wp_check_password($password, $current_user->user_pass, $current_user->ID)) {
        set_transient('ttn_user_booking_message_' . $user_email, array(
            'success' => false,
            'message' => __('Incorrect account password. Booking cancellation was not processed.', 'tee-time-nexus-bookings'),
        ), 30);
        wp_safe_redirect($return_url);
        exit;
    }

    $result = ttn_crud_cancel_user_booking($booking_id, $user_email);
    if (!empty($result['success'])) {
        $result['feedback_saved'] = ttn_booking_save_cancellation_feedback(
            $booking_id,
            $current_user->ID,
            $_POST['cancellation_reason'] ?? '',
            $_POST['cancellation_feedback'] ?? ''
        );
    }
    
    // Store result in transient for display on redirect
    set_transient('ttn_user_booking_message_' . $user_email, $result, 30);
    
    wp_safe_redirect($return_url);
    exit;
}
add_action('admin_post_ttn_cancel_user_booking', 'ttn_handle_user_cancel_booking');
add_action('admin_post_nopriv_ttn_cancel_user_booking', 'ttn_handle_user_cancel_booking');
