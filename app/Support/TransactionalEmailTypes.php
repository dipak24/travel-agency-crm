<?php

namespace App\Support;

/**
 * The code-owned catalog of transactional emails this app sends. Each entry is synced into
 * `email_template_types` and seeded as an editable `email_templates` row per tenant. The default
 * subject/body here is also the fallback whenever a tenant has no active template of its own.
 *
 * Merge tags are written as `{{ tag }}` in both subject and body.
 */
class TransactionalEmailTypes
{
    public const PORTAL_INVITE = 'portal_invite';

    public const BOOKING_CREATED_TO_STAFF = 'booking_created_to_staff';

    public const BOOKING_RECEIVED = 'booking_received';

    public const PAYMENT_TO_STAFF = 'payment_to_staff';

    public const INQUIRY_TO_STAFF = 'inquiry_to_staff';

    public const BOOKING_MESSAGE_TO_STAFF = 'booking_message_to_staff';

    public const BOOKING_MESSAGE_TO_CUSTOMER = 'booking_message_to_customer';

    public const BOOKING_STATUS_CHANGED = 'booking_status_changed';

    public const DOCUMENT_APPROVED = 'document_approved';

    public const DOCUMENT_REJECTED = 'document_rejected';

    public const INVOICE_EMAILED = 'invoice_emailed';

    public const INVOICE_PAYMENT_LINK = 'invoice_payment_link';

    public const MANUAL_PAYMENT_DETAILS = 'manual_payment_details';

    public const REVIEW_REQUEST = 'review_request';

    public const GIFT_VOUCHER_PURCHASED = 'gift_voucher_purchased';

    public const REMINDER_DOCUMENTS = 'reminder_documents';

    public const REMINDER_TRAVELER_INFO = 'reminder_traveler_info';

    public const REMINDER_BALANCE_DUE = 'reminder_balance_due';

    public const SPECIAL_DATE_REMINDER = 'special_date_reminder';

    public const WAITLIST_SEAT_AVAILABLE = 'waitlist_seat_available';

    public const CUSTOMER_PASSWORD_RESET = 'customer_password_reset';

    public const CUSTOMER_EMAIL_CHANGE_VERIFY = 'customer_email_change_verify';

    public const CUSTOMER_EMAIL_CHANGE_NOTICE = 'customer_email_change_notice';

    public const SUBSCRIPTION_CONFIRMATION = 'subscription_confirmation';

    public const SUBSCRIPTION_RECONFIRM = 'subscription_reconfirm';

    /**
     * @return array<string, array{name: string, description: string, subject: string, body: string, merge_tags: list<string>}>
     */
    public static function all(): array
    {
        return [
            self::PORTAL_INVITE => [
                'name' => 'Customer portal invitation',
                'description' => 'Sent when staff create a customer or send them a portal setup link. Opening the link verifies their email and activates the account.',
                'subject' => 'You\'re invited to your {{ tenant_name }} travel portal',
                'body' => '<p>Hello {{ customer_name }},</p><p>You can now set up your travel portal account to view your bookings, upload documents, and track your invoices.</p><p><a href="{{ action_url }}">Verify your email and set your password</a></p><p>This link will expire in {{ expire_minutes }} minutes and can only be used once. If you weren\'t expecting this invitation, you can ignore this email.</p>',
                'merge_tags' => ['customer_name', 'tenant_name', 'action_url', 'expire_minutes'],
            ],
            self::BOOKING_CREATED_TO_STAFF => [
                'name' => 'New booking (to staff)',
                'description' => 'Sent to the notification email in Settings when a booking is made on the website or added by staff.',
                'subject' => 'New booking {{ booking_number }} from {{ customer_name }}',
                'body' => '<p>A new booking was made.</p><p>Booking ID: {{ booking_number }}<br>Trip: {{ trip_name }}<br>Start date: {{ start_date }}<br>Travellers: {{ pax_count }}<br>Total: {{ booking_total }}<br>Made by: {{ booking_source }}</p><p>Customer: {{ customer_name }}<br>Email: {{ customer_email }}<br>Mobile: {{ customer_mobile }}</p><p><a href="{{ booking_url }}">Open the booking</a></p>',
                'merge_tags' => ['booking_number', 'trip_name', 'start_date', 'pax_count', 'booking_total', 'booking_source', 'customer_name', 'customer_email', 'customer_mobile', 'booking_url', 'tenant_name'],
            ],
            self::BOOKING_RECEIVED => [
                'name' => 'Booking received (to customer)',
                'description' => 'Sent to the customer who booked on the website. Other travellers on the booking are not emailed.',
                'subject' => 'We received your booking {{ booking_number }}',
                'body' => '<p>Hello {{ customer_name }},</p><p>Thank you for booking with {{ tenant_name }}. We have received your booking and will contact you to confirm it.</p><p>Booking ID: {{ booking_number }}<br>Trip: {{ trip_name }}<br>Start date: {{ start_date }}<br>Travellers: {{ pax_count }}<br>Total: {{ booking_total }}</p><p><a href="{{ action_url }}">View your invoice and payment options</a></p><p>No login is needed. This link will expire in 14 days.</p>',
                'merge_tags' => ['customer_name', 'booking_number', 'trip_name', 'start_date', 'pax_count', 'booking_total', 'action_url', 'tenant_name'],
            ],
            self::PAYMENT_TO_STAFF => [
                'name' => 'Online payment received (to staff)',
                'description' => 'Sent to the notification email in Settings when a customer pays online, including for gift vouchers.',
                'subject' => 'Payment received: {{ payment_amount }} from {{ customer_name }}',
                'body' => '<p>A customer paid online.</p><p>Amount: {{ payment_amount }}<br>For: {{ payment_for }}<br>Customer: {{ customer_name }}<br>Paid with: {{ payment_method }}<br>Reference: {{ transaction_ref }}</p><p>Invoice: {{ invoice_no }}<br>Still due: {{ balance_due }}</p><p><a href="{{ invoice_url }}">Open the invoice</a></p>',
                'merge_tags' => ['payment_amount', 'payment_for', 'customer_name', 'payment_method', 'transaction_ref', 'invoice_no', 'balance_due', 'invoice_url', 'tenant_name'],
            ],
            self::INQUIRY_TO_STAFF => [
                'name' => 'New website inquiry (to staff)',
                'description' => 'Sent to the notification email in Settings when someone sends an inquiry or joins a departure waitlist on the website.',
                'subject' => 'New inquiry from {{ lead_name }}',
                'body' => '<p>A new inquiry came in from your website.</p><p>Name: {{ lead_name }}<br>Email: {{ lead_email }}<br>Mobile: {{ lead_mobile }}</p><p>Form: {{ lead_source }}<br>Trip: {{ destination }}<br>Travellers: {{ pax_count }}</p><p><a href="{{ lead_url }}">Open the lead</a> to read the full message.</p>',
                'merge_tags' => ['lead_name', 'lead_email', 'lead_mobile', 'lead_source', 'destination', 'pax_count', 'lead_url', 'tenant_name'],
            ],
            self::BOOKING_MESSAGE_TO_STAFF => [
                'name' => 'New customer message (to staff)',
                'description' => 'Sent to the notification email in Settings when a customer writes about it. One email until the message is read.',
                'subject' => '{{ message_type }} on booking {{ booking_number }} from {{ sender_name }}',
                'body' => '<p>Hello {{ recipient_name }},</p><p>{{ sender_name }} wrote about "{{ trip_name }}" (Booking ID: {{ booking_number }}):</p><p>{{ message }}</p><p>Open the booking in your staff panel to reply.</p>',
                'merge_tags' => ['recipient_name', 'sender_name', 'message_type', 'message', 'trip_name', 'booking_number', 'tenant_name'],
            ],
            self::BOOKING_MESSAGE_TO_CUSTOMER => [
                'name' => 'New reply about a booking (to customer)',
                'description' => 'Sent to the customer when staff reply about their booking. One email until the reply is read.',
                'subject' => 'A reply about your booking {{ booking_number }}',
                'body' => '<p>Hello {{ recipient_name }},</p><p>{{ sender_name }} replied about "{{ trip_name }}" (Booking ID: {{ booking_number }}):</p><p>{{ message }}</p><p>Log in to your travel portal to answer.</p>',
                'merge_tags' => ['recipient_name', 'sender_name', 'message_type', 'message', 'trip_name', 'booking_number', 'tenant_name'],
            ],
            self::BOOKING_STATUS_CHANGED => [
                'name' => 'Booking status changed',
                'description' => 'Sent to the customer whenever a booking\'s status changes.',
                'subject' => 'Your booking "{{ trip_name }}" is now {{ booking_status }}',
                'body' => '<p>Hello {{ customer_name }},</p><p>Booking ID: {{ booking_number }}</p><p>The status of your booking "{{ trip_name }}" has changed to: <strong>{{ booking_status }}</strong>.</p><p>Log in to your travel portal to see the full booking details.</p>',
                'merge_tags' => ['customer_name', 'trip_name', 'booking_number', 'booking_status', 'tenant_name'],
            ],
            self::DOCUMENT_APPROVED => [
                'name' => 'Document approved',
                'description' => 'Sent when staff approve a travel document the customer uploaded.',
                'subject' => 'Your {{ document_type }} document was approved',
                'body' => '<p>Hello {{ customer_name }},</p><p>Booking ID: {{ booking_number }}</p><p>Your uploaded {{ document_type }} document for "{{ trip_name }}" was approved.</p>',
                'merge_tags' => ['customer_name', 'document_type', 'trip_name', 'booking_number', 'tenant_name'],
            ],
            self::DOCUMENT_REJECTED => [
                'name' => 'Document rejected',
                'description' => 'Sent when staff reject a travel document the customer uploaded.',
                'subject' => 'Your {{ document_type }} document was rejected',
                'body' => '<p>Hello {{ customer_name }},</p><p>Booking ID: {{ booking_number }}</p><p>Your uploaded {{ document_type }} document for "{{ trip_name }}" was rejected.</p><p>Reason: {{ rejection_reason }}</p><p>Please upload a corrected document from your travel portal.</p>',
                'merge_tags' => ['customer_name', 'document_type', 'trip_name', 'booking_number', 'rejection_reason', 'tenant_name'],
            ],
            self::INVOICE_EMAILED => [
                'name' => 'Invoice',
                'description' => 'Sent with the invoice PDF attached when staff email an invoice.',
                'subject' => 'Invoice {{ invoice_no }}',
                'body' => '<p>Hello {{ customer_name }},</p><p>Please find attached invoice {{ invoice_no }} for {{ invoice_total }}.</p>',
                'merge_tags' => ['customer_name', 'invoice_no', 'invoice_total', 'tenant_name'],
            ],
            self::INVOICE_PAYMENT_LINK => [
                'name' => 'Payment link',
                'description' => 'Sent when staff send a no-login payment link for an invoice.',
                'subject' => 'Payment requested — invoice {{ invoice_no }}',
                'body' => '<p>Hello {{ customer_name }},</p><p>You have an outstanding balance of {{ balance_due }} on invoice {{ invoice_no }}.</p><p><a href="{{ action_url }}">Pay invoice</a></p><p>No account or login is required — this link is unique to you and will expire in 14 days.</p>',
                'merge_tags' => ['customer_name', 'invoice_no', 'balance_due', 'action_url', 'tenant_name'],
            ],
            self::MANUAL_PAYMENT_DETAILS => [
                'name' => 'Bank and manual payment details',
                'description' => 'Sent when staff email the agency\'s manual payment details to a customer.',
                'subject' => 'Payment details from {{ tenant_name }}',
                'body' => '<p>Hello {{ customer_name }},</p><p>Here is how you can pay us by bank transfer, cheque or another manual method. {{ payment_summary }}</p><p><a href="{{ action_url }}">View payment details</a></p>',
                'merge_tags' => ['customer_name', 'payment_summary', 'action_url', 'tenant_name'],
            ],
            self::REVIEW_REQUEST => [
                'name' => 'Review request',
                'description' => 'Sent after a completed trip, by staff or automatically (see Reviews), asking the customer to review it.',
                'subject' => 'How was your trip with {{ tenant_name }}?',
                'body' => '<p>Hello {{ customer_name }},</p><p>Booking ID: {{ booking_number }}</p><p>Thank you for travelling with us on "{{ trip_name }}". We would love to hear how it went.</p><p><a href="{{ action_url }}">Leave a review</a></p>',
                'merge_tags' => ['customer_name', 'trip_name', 'booking_number', 'action_url', 'tenant_name'],
            ],
            self::GIFT_VOUCHER_PURCHASED => [
                'name' => 'Gift voucher purchased',
                'description' => 'Sent with the voucher code once a gift voucher purchase is paid.',
                'subject' => 'Your gift voucher is ready',
                'body' => '<p>Hello {{ recipient_name }},</p><p>Thanks for your purchase! Here is your gift voucher code, worth {{ voucher_value }}:</p><p><strong>{{ voucher_code }}</strong></p><p>Give this code to whoever will use it — it can be redeemed against any invoice with us.</p>',
                'merge_tags' => ['recipient_name', 'voucher_code', 'voucher_value', 'tenant_name'],
            ],
            self::REMINDER_DOCUMENTS => [
                'name' => 'Reminder: travel documents',
                'description' => 'Automated reminder when a booking still needs travel documents.',
                'subject' => 'Reminder: documents needed for "{{ trip_name }}"',
                'body' => '<p>Hello {{ customer_name }},</p><p>Booking ID: {{ booking_number }}</p><p>Your trip "{{ trip_name }}" starts on {{ start_date }} ({{ days_until }} days away), and we still need your travel documents.</p><p><a href="{{ portal_url }}">Upload them in your travel portal</a></p>',
                'merge_tags' => ['customer_name', 'trip_name', 'booking_number', 'start_date', 'days_until', 'portal_url', 'tenant_name'],
            ],
            self::REMINDER_TRAVELER_INFO => [
                'name' => 'Reminder: traveler details',
                'description' => 'Automated reminder when a booking is missing traveler names, dates of birth, or passport numbers.',
                'subject' => 'Reminder: traveler details needed for "{{ trip_name }}"',
                'body' => '<p>Hello {{ customer_name }},</p><p>Booking ID: {{ booking_number }}</p><p>Your trip "{{ trip_name }}" starts on {{ start_date }} ({{ days_until }} days away), and some traveler details are still missing.</p><p>Please reply to this email or contact us so we can complete your booking.</p>',
                'merge_tags' => ['customer_name', 'trip_name', 'booking_number', 'start_date', 'days_until', 'portal_url', 'tenant_name'],
            ],
            self::REMINDER_BALANCE_DUE => [
                'name' => 'Reminder: balance due',
                'description' => 'Automated payment reminder when a booking has an unpaid invoice balance.',
                'subject' => 'Payment reminder for "{{ trip_name }}"',
                'body' => '<p>Hello {{ customer_name }},</p><p>Booking ID: {{ booking_number }}</p><p>Your trip "{{ trip_name }}" starts on {{ start_date }} ({{ days_until }} days away). You have an outstanding balance of {{ balance_due }}.</p><p><a href="{{ portal_url }}">Pay from your travel portal</a></p>',
                'merge_tags' => ['customer_name', 'trip_name', 'booking_number', 'start_date', 'days_until', 'balance_due', 'portal_url', 'tenant_name'],
            ],
            self::SPECIAL_DATE_REMINDER => [
                'name' => 'Staff reminder: customer special date',
                'description' => 'Sent to the notification email in Settings before a customer\'s special date, when "Remind our team" is on.',
                'subject' => '{{ occasion }} coming up for {{ customer_name }}',
                'body' => '<p>Hello {{ user_name }},</p><p>{{ customer_name }} has a special date on {{ occasion_date }} ({{ days_until }} days away): <strong>{{ occasion }}</strong>.</p><p><a href="{{ customer_url }}">Open the customer</a></p>',
                'merge_tags' => ['user_name', 'customer_name', 'occasion', 'occasion_date', 'days_until', 'customer_url', 'tenant_name'],
            ],
            self::WAITLIST_SEAT_AVAILABLE => [
                'name' => 'Waitlist: seats available',
                'description' => 'Sent when staff notify a waitlisted customer that seats have opened up.',
                'subject' => 'Seats are available for {{ trip_name }}',
                'body' => '<p>Hello {{ customer_name }},</p><p>Good news — seats have opened up on {{ trip_name }} ({{ start_date }} to {{ end_date }}), which you were waitlisted for ({{ pax_requested }} traveler(s)).</p><p>Reply to this email or contact us soon to secure your place.</p>',
                'merge_tags' => ['customer_name', 'trip_name', 'start_date', 'end_date', 'pax_requested', 'tenant_name'],
            ],
            self::CUSTOMER_PASSWORD_RESET => [
                'name' => 'Portal password reset',
                'description' => 'Sent when a customer uses "Forgot password" on the travel portal login.',
                'subject' => 'Reset your {{ tenant_name }} travel portal password',
                'body' => '<p>Hello {{ customer_name }},</p><p>We received a request to reset the password for your {{ tenant_name }} travel portal account.</p><p><a href="{{ reset_url }}">Reset password</a></p><p>This link will expire in {{ expire_minutes }} minutes. If you did not request a password reset, no further action is required.</p>',
                'merge_tags' => ['customer_name', 'reset_url', 'expire_minutes', 'tenant_name'],
            ],
            self::CUSTOMER_EMAIL_CHANGE_VERIFY => [
                'name' => 'Email change: verify new address',
                'description' => 'Sent to the new address when a customer (or staff on their behalf) requests an email change. The change only happens once this link is opened.',
                'subject' => 'Confirm your new email for {{ tenant_name }}',
                'body' => '<p>Hello {{ customer_name }},</p><p>We received a request to change the email address on your {{ tenant_name }} travel portal account to this address.</p><p><a href="{{ verify_url }}">Confirm new email address</a></p><p>This link will expire in {{ expire_minutes }} minutes. If you did not request this change, you can ignore this email and nothing will change.</p>',
                'merge_tags' => ['customer_name', 'verify_url', 'expire_minutes', 'tenant_name'],
            ],
            self::CUSTOMER_EMAIL_CHANGE_NOTICE => [
                'name' => 'Email change: notice to current address',
                'description' => 'Sent to the customer\'s current address when a change to a new email address is requested.',
                'subject' => 'Email change requested on your {{ tenant_name }} account',
                'body' => '<p>Hello {{ customer_name }},</p><p>A request was made to change the email address on your {{ tenant_name }} travel portal account to {{ new_email }}. The change only takes effect once the new address is confirmed.</p><p>If you did not request this, please contact us right away.</p>',
                'merge_tags' => ['customer_name', 'new_email', 'tenant_name'],
            ],
            self::SUBSCRIPTION_CONFIRMATION => [
                'name' => 'Subscription thank-you',
                'description' => 'Sent when someone subscribes to your news and offers. An unsubscribe link is always added at the foot.',
                'subject' => 'Thank you for subscribing to {{ tenant_name }}',
                'body' => '<p>Hello {{ subscriber_name }},</p><p>Thank you for subscribing to {{ tenant_name }}. From now on we will email you our travel news, new trips and special offers.</p><p>You can <a href="{{ unsubscribe_url }}">unsubscribe</a> at any time.</p>',
                'merge_tags' => ['subscriber_name', 'unsubscribe_url', 'tenant_name'],
            ],
            self::SUBSCRIPTION_RECONFIRM => [
                'name' => 'Confirm resubscription',
                'description' => 'Sent when an unsubscribed address asks to subscribe again. Nothing changes until the link is opened and confirmed.',
                'subject' => 'Confirm your subscription to {{ tenant_name }}',
                'body' => '<p>Hello {{ subscriber_name }},</p><p>Someone asked to subscribe this address to news and offers from {{ tenant_name }} again. If that was you, confirm below.</p><p><a href="{{ action_url }}">Confirm my subscription</a></p><p>The link works for 7 days. If you did not ask for this, ignore this email and you will stay unsubscribed.</p>',
                'merge_tags' => ['subscriber_name', 'action_url', 'tenant_name'],
            ],
        ];
    }
}
