<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application. Just store away!
    |
    */

    'default' => env('FILESYSTEM_DRIVER', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Here you may configure as many filesystem "disks" as you wish, and you
    | may even configure multiple disks of the same driver. Defaults have
    | been setup for each driver as an example of the required options.
    |
    | Supported Drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        // AMIAL-PRIVATE-DISK-001: قرص خاصّ لوثائق KYC والإيصالات وأدلّة
        // الدفع الآمن. كان .env.example يطلبه (AMIAL_RECEIPTS_DISK=private)
        // ويقول «يجب تعريفه في config/filesystems.php» — ولم يُعرَّف قطّ،
        // فأي كتابة عليه ترمي «Disk [private] does not have a configured
        // driver». لا رابط عامّ له: هذه ملفّات لا يجوز أن تُقرأ إلا عبر
        // نقطة تفحص الصلاحية.
        'private' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => false,
            'throw' => false,
        ],

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app'),
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
        ],

        // AMIAL-VAULT-001 — قرص S3 اختياري مخصّص للخزنة الرقمية (يدعم R2 / MinIO / AWS S3 Object Lock).
        's3_vault' => [
            'driver' => 's3',
            'key' => env('VAULT_S3_ACCESS_KEY_ID', env('AWS_ACCESS_KEY_ID')),
            'secret' => env('VAULT_S3_SECRET_ACCESS_KEY', env('AWS_SECRET_ACCESS_KEY')),
            'region' => env('VAULT_S3_DEFAULT_REGION', env('AWS_DEFAULT_REGION', 'auto')),
            'bucket' => env('VAULT_S3_BUCKET', env('AWS_BUCKET')),
            'endpoint' => env('VAULT_S3_ENDPOINT', env('AWS_ENDPOINT')),
            'use_path_style_endpoint' => env('VAULT_S3_USE_PATH_STYLE_ENDPOINT', false),
            'visibility' => 'private',
            'throw' => true,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
