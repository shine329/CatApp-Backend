<?php

use App\Shared\Alerts\EmailChannel;

/*
 * CatApp application settings. Values that staff will edit at runtime move to
 * `system_settings` in a later milestone; these are the defaults.
 */
return [

    'blind_index_key' => env('BLIND_INDEX_KEY'),

    // `*` or comma-separated IPs/CIDRs of the proxy in front (Railway: `*`). Empty locally.
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    'sms' => [
        // `log` writes messages to the `sms` log channel (no SMS is sent); `msg91` sends them.
        'driver' => env('SMS_DRIVER', 'log'),

        // MSG91 Flow API with DLT-registered templates. `vars` maps CatApp's variable
        // names to the ones used in the MSG91 template (e.g. ##otp## → `otp`).
        'msg91' => [
            'auth_key' => env('MSG91_AUTH_KEY', ''),
            'endpoint' => env('MSG91_FLOW_URL', 'https://control.msg91.com/api/v5/flow'),
            'timeout_seconds' => 10,
            'templates' => [
                'otp' => [
                    'id' => env('MSG91_OTP_TEMPLATE_ID'),
                    'vars' => ['code' => env('MSG91_OTP_CODE_VAR', 'otp')],
                ],
            ],
        ],
    ],

    // Design § 6.1 and § 8.
    'otp' => [
        'length' => 6,
        'ttl_seconds' => 300,
        'resend_seconds' => 30,
        'max_attempts' => 5,
        'per_phone_10_min' => 3,
        'per_phone_day' => 10,
        'per_ip_hour' => (int) env('OTP_PER_IP_HOUR', 20),
        // Test servers: return the code as `devCode` so the app can show it. On by
        // default, but honoured only with SMS_DRIVER=log outside production, i.e.
        // while no real SMS is sent. Set OTP_SHOW_CODE=false to hide it.
        'show_code' => filter_var(env('OTP_SHOW_CODE', true), FILTER_VALIDATE_BOOL),
    ],

    // M2 sourcing & offers (spec § 8, decision 4): defaults = the console mock seed.
    // Money in paise, rates in basis points. A settings table replaces this later.
    'sourcing' => [
        'quotation' => [
            'default_validity_days' => (int) env('QUOTATION_DEFAULT_VALIDITY_DAYS', 30),
            'default_deadline_hours' => (int) env('QUOTATION_DEFAULT_DEADLINE_HOURS', 48),
        ],
        'invitation' => [
            // Invitations expire this long after their deadline (sourcing:expire-invitations).
            'expiry_grace_hours' => (int) env('INVITATION_EXPIRY_GRACE_HOURS', 72),
        ],
        'proposal' => [
            'default_validity_days' => (int) env('PROPOSAL_DEFAULT_VALIDITY_DAYS', 14),
            // A package total above this needs a second person's approval; 0 = always.
            'approval_threshold' => (int) env('PROPOSAL_APPROVAL_THRESHOLD', 50000000),
            'require_approval_for_overrides' => filter_var(env('PROPOSAL_REQUIRE_APPROVAL_FOR_OVERRIDES', true), FILTER_VALIDATE_BOOL),
            'payment_terms' => env('PROPOSAL_PAYMENT_TERMS', '30% advance to confirm the booking. Balance due 7 days before the event. Payments are verified manually by CatApp accounts.'),
        ],
        'payments' => [
            'default_advance_bp' => (int) env('PAYMENTS_DEFAULT_ADVANCE_BP', 3000),
            'advance_due_days' => (int) env('PAYMENTS_ADVANCE_DUE_DAYS', 3),
        ],
    ],

    // M3b § B1: partner alerts outside the console. Links point to the partner workspace
    // (defaults to the console URL). Channels: comma-separated names of `drivers`; empty = off.
    // Email only reaches partners once a Resend domain is verified (docs/DEPLOY_RAILWAY.md).
    'partner_portal_url' => rtrim((string) (env('PARTNER_PORTAL_URL') ?: env('CONSOLE_URL', 'http://localhost:4360')), '/'),

    'partner_alerts' => [
        'channels' => array_values(array_filter(array_map(
            fn (string $c): string => strtolower(trim($c)),
            explode(',', (string) env('PARTNER_ALERT_CHANNELS', 'email')),
        ), fn (string $c): bool => $c !== '')),
        'drivers' => [
            'email' => EmailChannel::class,
        ],
    ],

    // Phone alerts to the customer app: the Firebase service account key (JSON text or base64).
    // Empty = off. A secret: set it on the server only (docs/PHONE_ALERTS.md).
    'push' => [
        'firebase_service_account' => env('FIREBASE_SERVICE_ACCOUNT'),
    ],

    'customer_tokens' => [
        'ttl_days' => 60,
    ],

    'mfa' => [
        'issuer' => env('MFA_ISSUER', 'CatApp Console'),
        // Opt-in exception to § 15 #9, asked for by the owner on 16 Dec 2026: a Super
        // Admin who has NOT enrolled TOTP signs in with the password alone; since 22 Dec 2026
        // also an executive (customer_care only). Enrolled users and all other staff still
        // need a code. Off unless set to true.
        'skip_super_admin' => filter_var(env('MFA_SKIP_SUPER_ADMIN', false), FILTER_VALIDATE_BOOL),
    ],

    // Design § 8: type/size limits; signed URLs valid 5 minutes.
    'uploads' => [
        'disk' => env('UPLOADS_DISK', 's3_private'),
        'max_size_mb' => 10,
        'signed_url_minutes' => 5,
        // extension => accepted MIME types (checked against the sniffed content)
        'types' => [
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'webp' => ['image/webp'],
            'pdf' => ['application/pdf'],
        ],
        /*
         * purpose => surface => allowed visibilities (first one is the default).
         * Visibility: internal = staff only; customer = staff + that customer;
         * partner = staff + that partner; shared = everyone with access.
         */
        // Console upload purposes that are stored as another purpose.
        'purpose_aliases' => [
            'event_category' => 'content_image',
            'service_category' => 'content_image',
            'home_content' => 'content_image',
            'inspiration' => 'content_image',
            'message' => 'message_attachment',
            // M1 events (spec § 6.8): the mobile app sends camelCase purpose names today.
            'eventReference' => 'event_reference',
            'decorationReference' => 'decoration_reference',
            'menuReference' => 'menu_reference',
            'venuePhoto' => 'venue_photo',
            'supportingDocument' => 'supporting_document',
            'formField' => 'form_field',
        ],

        'purposes' => [
            'payment_proof' => ['app' => ['customer'], 'admin' => ['customer', 'internal']],
            'event_inspiration' => ['app' => ['customer'], 'admin' => ['customer', 'internal']],
            'support_attachment' => ['app' => ['customer'], 'admin' => ['customer', 'internal']],
            'message_attachment' => [
                'app' => ['customer'],
                'admin' => ['internal', 'customer', 'partner', 'shared'],
                'partner' => ['partner'],
            ],
            'avatar' => ['app' => ['customer'], 'admin' => ['shared'], 'partner' => ['shared']],
            'partner_document' => ['partner' => ['internal'], 'admin' => ['internal']],
            'partner_portfolio' => ['partner' => ['shared'], 'admin' => ['shared', 'internal']],
            'quotation_attachment' => ['partner' => ['partner'], 'admin' => ['partner', 'internal']],
            'content_image' => ['admin' => ['shared']],
            'general' => ['admin' => ['internal', 'customer', 'partner', 'shared']],
            // M1 events (spec § 6.8): wizard attachments and file/image answers.
            'event_reference' => ['app' => ['customer'], 'admin' => ['customer', 'internal']],
            'decoration_reference' => ['app' => ['customer'], 'admin' => ['customer', 'internal']],
            'menu_reference' => ['app' => ['customer'], 'admin' => ['customer', 'internal']],
            'venue_photo' => ['app' => ['customer'], 'admin' => ['customer', 'internal']],
            'supporting_document' => ['app' => ['customer'], 'admin' => ['customer', 'internal']],
            'form_field' => ['app' => ['customer'], 'admin' => ['customer', 'internal']],
            'event_document' => ['admin' => ['internal', 'customer', 'shared']],
            // The only purpose allowed without signing in (console API_CONTRACT.md).
            'partner_registration' => ['public' => ['internal']],
        ],
    ],

];
