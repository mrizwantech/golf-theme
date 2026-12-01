<?php

if (!defined('ABSPATH')) {
    exit;
}

function ttn_sms_text_account_confirmation() {
    return 'Tee Time Nexus: Your account has been created. Reply STOP to opt out.';
}

function ttn_sms_text_booking_confirmation($reference, $date, $time, $bay) {
    return sprintf('Tee Time Nexus: Booking %s confirmed for %s at %s, %s. Reply STOP to opt out.', $reference, $date, $time, $bay);
}

function ttn_sms_text_booking_reminder($reference, $date, $time, $bay, $lead) {
    $label = (int) $lead === HOUR_IN_SECONDS ? '1-hour reminder' : '15-minute reminder';
    return sprintf('Tee Time Nexus: Reminder: booking %s is %s at %s, %s (%s). Reply STOP to opt out.', $reference, $date, $time, $bay, $label);
}

function ttn_sms_text_membership_update($type, $package = '', $date = '') {
    $messages = array(
        'signup' => 'Your %s membership is confirmed.',
        'upgrade' => 'Your membership upgrade to %s is confirmed.',
        'cancel_scheduled' => 'Your membership cancellation is scheduled for %2$s.',
        'downgrade_scheduled' => 'Your change to %1$s is scheduled for %2$s. Payment is required to activate the new tier.',
        'change_removed' => 'Your scheduled membership change was removed.',
        'cancelled' => 'Your membership cancellation is effective.',
        'downgraded' => 'Your change to %s is effective. Payment is required to activate the new tier.',
        'paused' => 'Your membership is paused.',
    );
    if (!isset($messages[$type])) {
        return '';
    }
    return 'Tee Time Nexus: ' . sprintf($messages[$type], $package, $date) . ' Reply STOP to opt out.';
}

function ttn_sms_text_door_unlocked() {
    return 'Tee Time Nexus: Your member access unlocked the entrance. Reply STOP to opt out.';
}
