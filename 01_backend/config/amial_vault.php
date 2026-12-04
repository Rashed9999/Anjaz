<?php

return [
    /*
     * AMIAL-VAULT-001 — إعدادات الخزنة الرقمية والأرشيف المصرفي المركزي.
     *
     * الافتراضي هو القرص المحلي المحمي `private`، ويمكن التبديل فوراً إلى
     * `s3_vault` المتوافق مع S3 Object Lock عبر متغير البيئة `AMIAL_VAULT_DISK`
     * دون تعديل سطر كود واحد.
     */
    'disk' => env('AMIAL_VAULT_DISK', 'private'),

    'root_prefix' => env('AMIAL_VAULT_PREFIX', 'vault'),

    'default_retention_years' => (int) env('AMIAL_VAULT_DEFAULT_RETENTION_YEARS', 10),
];
