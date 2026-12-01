# Twilio SMS connection

Configure these values in the site's `wp-config.php`, before the line that says
`That's all, stop editing!`. Use the live Account SID and Auth Token from the
Twilio Console and the approved SMS-capable sending number in E.164 format.
Never commit credentials or post them in chat.

```php
define('TTN_TWILIO_ACCOUNT_SID', 'AC...');
define('TTN_TWILIO_AUTH_TOKEN', 'your-auth-token');
define('TTN_TWILIO_FROM_NUMBER', '+15551234567');
```

Upload both the updated booking plugin and theme. In WordPress, open
**Settings > Twilio SMS**. The first visit creates an SMS Terms page if one
does not already exist. Review that page and the signup disclosures against
your approved Twilio campaign before sending.
Review the existing SMS Terms page as well: the integration does not overwrite
an existing page. Update it to describe the service alerts and obtain any
additional consent required by your approved campaign.

The promotional campaign section lists eligible customers' names, phone
numbers, and email addresses. Select the phone numbers to message; none are
selected by default. Search and select all shown, or clear the selection.
Review the selected recipients and message before confirming. With JavaScript
disabled, select recipients individually; a selection exceeding the server's
form-field limit is rejected rather than sent partially. The list uses account
users whose existing `promo_opt_in` preference is enabled and whose
`phone_number` is valid. The launch-signup list is not included. Duplicate
numbers appear once with their associated accounts and receive one message; a
number associated with any account that opted out is excluded.
Consent is checked again before each send. Verify that legacy account numbers
have valid promotional consent: the old preference does not record the
consented number or date. After this update, changing an opted-in account's
phone prevents promotional SMS to the new number until the customer unchecks,
saves, then rechecks and saves the promotional preference.

Messages identify Tee Time Nexus and include STOP instructions. Twilio's
standard opt-out handling for the configured US long-code sender blocks texts
to numbers that reply STOP. Twilio opt-outs are not synced back to the
WordPress checkbox; check Twilio logs for rejections and delivery status, and
do not bypass an opt-out. Re-enrollment after STOP requires the subscriber to
reply START to the sender.

Campaigns run one recipient per WordPress cron event, approximately 15 seconds
apart when cron runs. WP-Cron depends on site traffic unless a server cron
invokes it; configure reliable cron on the host. The page shows progress,
failures, skipped recipients, and unknown outcomes. An unknown outcome is not
retried automatically; check Twilio logs before sending again. Administrators
can resume or stop an active campaign. A stopped message already accepted by
Twilio cannot be recalled. Messages may incur fees.

The same page retains the test-send option. Twilio acceptance is not proof of
delivery; check the Twilio message logs.

## Automatic service texts

The existing account `sms_opt_in` preference is used for account creation,
paid booking confirmation, booking reminders, membership signup and changes,
and Kisi entrance unlock alerts. Guest checkout does not grant consent. Booking
texts require a booking linked to the account and a booking phone matching the
account's opted-in phone. Message templates are in
`inc/ttn-sms-messages.php`. Existing opt-ins predate phone-specific tracking:
verify they cover these service alerts and the current phone number before
deployment. Review and update the mobile app's signup and settings disclosures
as well; the app is not part of this repository. If an opted-in customer changes their phone, they must uncheck and
save the service preference, then recheck and save it for the new number.
Twilio STOP applies to service and promotional texts from the same sender.

The reminder scanner schedules future paid confirmed parent bookings, including
existing bookings. It checks booking state, start time, consent, and phone again
before sending. Reminders are scheduled for one hour and 15 minutes before the
start; already-passed reminders are not backfilled, and reminders more than
five minutes late are skipped. WP-Cron requires traffic; configure a server
cron to invoke `wp-cron.php` at least once per minute for timely reminders.
Delivery time is not guaranteed. The latest automatic SMS error is shown on
Settings > Twilio SMS and recorded in the PHP error log. Each event is claimed
before sending to avoid duplicates; failed or uncertain sends are not
automatically retried. Check Twilio logs before sending a replacement.

## Kisi entrance unlocks

Create a separate Kisi **Event Webhook** integration for `lock.unlock` using the
site's HTTPS URL `/wp-json/ttn/v1/kisi-sms-unlock`. Configure a long random
signature key in Kisi and the same value in `wp-config.php`; set the numeric
Kisi organization and entrance lock IDs:

```php
define('TTN_KISI_SMS_WEBHOOK_SECRET', 'a-long-random-secret-at-least-32-characters');
define('TTN_KISI_ORGANIZATION_ID', 123);
define('TTN_KISI_ENTRANCE_LOCK_ID', 456);
```

Only signed, successful, recent unlocks by a Kisi user mapped to exactly one
WordPress account through `ttn_kisi_user_id` with an active paid membership are
eligible. The endpoint accepts
hex or base64 HMAC-SHA256 of the raw request body in `X-Signature`; verify
Kisi's actual signature format and test with your installation before relying
on this feature. Events arriving over five minutes late are ignored. Unlock
means Kisi reported a successful unlock, not that the door physically opened.
This is a new webhook and does not replace existing Kisi notifications.
