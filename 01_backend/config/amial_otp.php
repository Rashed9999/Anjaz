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
    // **نافذة دعوة التفعيل** لا صلاحية الرمز: الحساب المعتمد من موثّق
    // يبقى قابلاً للتفعيل ٧٢ ساعة، ويُطلب داخلها رمزٌ جديد (٥ دقائق)
    // متى شاء العميل — بلا إعادة تسجيلٍ ولا إعادة اعتماد.
    'activation_invitation_hours' => (int) env('OTP_ACTIVATION_INVITATION_HOURS', 72),

    'ttl_minutes' => 5,
    'resend_seconds' => 60,
    'max_attempts' => 3,
    'verification_ttl_minutes' => (int) env('OTP_VERIFICATION_TTL_MINUTES', 10),

    // AMIAL-STOLEN-PHONE-SHIELD-001 — حماية استعادة PIN من سارق الهاتف المفتوح:
    // 1) اشتراط كلمة مرور الدخول عند الاستعادة الذاتية لرمز PIN بالبريد.
    // 2) حجز مالي احترازي للصادر (24 ساعة افتراضياً) إذا استُعيدت كلمة المرور ثم PIN متتابعين.
    // 3) حجز مالي اختياري على كل استعادة ذاتية لرمز PIN (0 = فوري لمن يعرف كلمة المرور).
    'pin_recovery_require_password' => (bool) env('OTP_PIN_RECOVERY_REQUIRE_PASSWORD', true),
    'pin_recovery_anti_chain_hold_hours' => (int) env('OTP_PIN_RECOVERY_ANTI_CHAIN_HOLD_HOURS', 24),
    'pin_recovery_always_hold_hours' => (int) env('OTP_PIN_RECOVERY_ALWAYS_HOLD_HOURS', 0),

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
