<?php

/**
 * AMIAL-SMSGATE-DR-01 — تمرين فشل المزوّد والاستعادة (بلا إرسال رسالة).
 *
 * يثبت أن انقطاع المزوّد يُعلَن فشلاً صريحاً (لا نجاح كاذب)، وأن العودة
 * تُكتشف بفحص حقيقي. لا يرسل أي SMS.
 */

use App\Services\Messaging\Providers\Sms\PrivateSmsGateProvider;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = 'testing';
$_SERVER['APP_ENV'] = 'testing';
$app = require $root . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$cfg = (array) config('services.smsgate');
$base = (string) ($cfg['base_url'] ?? '');
if (! str_starts_with($base, 'https://')) {
    fwrite(STDERR, "المزوّد غير مهيّأ.\n");
    exit(2);
}

// ١) انقطاع: مضيف غير قابل للوصول — يجب ألا يُعلَن النجاح أبداً.
config(['services.smsgate.base_url' => 'https://smsgate-unreachable.invalid']);
$t0 = microtime(true);
$ok = app(PrivateSmsGateProvider::class)->sendOtp('+967783545525', '000000');
$t1 = microtime(true);
printf("outage_send_result=%s elapsed=%.2fs\n", $ok ? 'TRUE(FAIL)' : 'false(ok)', $t1 - $t0);

// ٢) استعادة: فحص مصادقة حقيقي على البوابة (بلا إرسال).
config(['services.smsgate.base_url' => $base]);
$t2 = microtime(true);
$res = Http::withBasicAuth((string) $cfg['username'], (string) $cfg['password'])
    ->acceptJson()->connectTimeout(3)->timeout(8)
    ->get(rtrim($base, '/') . '/api/3rdparty/v1/devices');
$t3 = microtime(true);
printf("recovery_http=%d elapsed=%.2fs\n", $res->status(), $t3 - $t2);
printf("verdict=%s\n", (! $ok && $res->successful()) ? 'FAIL-CLOSED-AND-RECOVERED' : 'CHECK');
