<?php

return [
    /*
     * AMIAL-EMAIL-OTP-001
     *
     * Pilot mode uses email for OTP while the existing SMS/WhatsApp stack stays
     * intact and can be re-enabled without changing controllers or database data.
     */
    'registration_channel' => env('REGISTRATION_OTP_CHANNEL', 'email'),
    'password_reset_channel' => env('PASSWORD_RESET_CHANNEL', 'email'),
    'pin_recovery_channel' => env('PIN_RECOVERY_CHANNEL', 'email'),
    // SMS first for account activation. Email is a fallback if SMS cannot be sent.
    'account_activation_channel' => env('ACCOUNT_ACTIVATION_CHANNEL', 'sms,email'),
    // رمزُ التفعيل المُرسَل بعد اعتماد موثّق رمزُ تهيئةٍ لا OTP تفاعلي:
    // يصل بالبريد وقد يُفتح بعد ساعات، فيُمنح ٣ أيام (٤٣٢٠ دقيقة) ويُستهلك
    // مرّةً واحدةً. أمّا الأغراض التفاعلية فمثبَّتة على ٥ دقائق في الكود.
    'activation_ttl_minutes' => (int) env('OTP_ACTIVATION_TTL_MINUTES', 4320),

    'ttl_minutes' => 5,
    'resend_seconds' => 60,
    'max_attempts' => 5,
    'verification_ttl_minutes' => (int) env('OTP_VERIFICATION_TTL_MINUTES', 10),

    // Explicit mailboxes for creating absent bootstrap phone accounts.
    // Existing recovery identities are never replaced by bootstrap commands.
    'bootstrap_emails' => json_decode((string) env('AMIAL_BOOTSTRAP_EMAILS', '{}'), true) ?: [],

    'resend' => [
        'api_key' => env('RESEND_API_KEY'),
        'api_url' => env('RESEND_API_URL', 'https://api.resend.com/emails'),
        'from_address' => env('MAIL_FROM_ADDRESS', 'verify@amialpay.com'),
        'from_name' => env('MAIL_FROM_NAME', 'Amial Pay'),
        'webhook_secret' => env('RESEND_WEBHOOK_SECRET'),
        // Keep the email logo absolute: mail clients cannot resolve Laravel's
        // relative asset() URLs after the message leaves the application.
        'brand_logo_url' => env(
            'MAIL_BRAND_LOGO_URL',
            rtrim((string) env('APP_URL', 'https://amialpay.com'), '/') . '/branding/logo.png'
        ),
        'website_url' => env('MAIL_WEBSITE_URL', 'https://amialpay.com'),
    ],
];
