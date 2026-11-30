<?php

/**
 * AMIAL-SMSGATE-LIVE-001 — اختبار إرسال حقيقي واحد إلى رقمٍ معتمد.
 *
 * لا يُفعّل المزوّد لأحد: يضبط الإعداد لهذه العمليّة وحدها، على قاعدة
 * اختبارية معزولة، ويرسل رمزاً واحداً ثم يقيس دورة حياته كاملة.
 *
 * التشغيل:
 *   DB_DATABASE=amial_pay_probe AMIAL_SMSGATE_ENABLED=true \
 *   AMIAL_SMSGATE_BASE_URL=https://smsgate.amialpay.com \
 *   AMIAL_SMSGATE_USERNAME=... AMIAL_SMSGATE_PASSWORD=... \
 *   php scripts/smsgate-real-send.php +9677XXXXXXXX
 */

use App\Services\Messaging\Providers\Sms\PrivateSmsGateProvider;
use App\Services\Otp\EmailOtpService;
use App\Services\Otp\PhoneVerificationCode;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = 'testing';
$_SERVER['APP_ENV'] = 'testing';
$app = require $root . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$phone = (string) ($argv[1] ?? '');
if (! preg_match('/^\+9677[0-9]{8}$/', $phone)) {
    fwrite(STDERR, "رقم غير صالح أو غير يمني.\n");
    exit(2);
}

$dbName = (string) config('database.connections.mysql.database');
$dbHost = (string) config('database.connections.mysql.host');
if (! preg_match('/(^|_)(test|testing|probe)[0-9]*($|_)/', $dbName) || ! in_array($dbHost, ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "رفض: القاعدة ليست اختبارية معزولة ({$dbHost}/{$dbName}).\n");
    exit(2);
}

$cfg = (array) config('services.smsgate');
if (($cfg['enabled'] ?? false) !== true || ! str_starts_with((string) ($cfg['base_url'] ?? ''), 'https://')) {
    fwrite(STDERR, "المزوّد غير مهيّأ لهذه العمليّة.\n");
    exit(2);
}

$code = (string) random_int(100000, 999999);
$masked = substr($phone, 0, 6) . '****' . substr($phone, -2);
$t = [];
$t['start'] = microtime(true);

// ١) قيدٌ مركزي حقيقي (ميزانية + تجزئة) على قاعدة الاختبار.
$challengeId = app(PhoneVerificationCode::class)->issue($phone, $code, PhoneVerificationCode::PURPOSE_PHONE_OWNERSHIP);
$t['issued'] = microtime(true);

// ٢) الإرسال الفعلي عبر البوابة (المزوّد يستقصي الحالة بنفسه).
$ok = app(PrivateSmsGateProvider::class)->sendOtp($phone, $code);
$t['send_returned'] = microtime(true);

// ٣) استقصاء حالة الرسالة الخارجي حتى التسليم.
$deadline = microtime(true) + 90;
$state = 'unknown';
$states = [];
try {
    DB::purge();
    $ch = curl_init(rtrim((string) $cfg['base_url'], '/') . '/api/3rdparty/v1/messages?limit=20');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
        CURLOPT_USERPWD => $cfg['username'] . ':' . $cfg['password'],
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    while (microtime(true) < $deadline) {
        curl_reset($ch);
        curl_setopt_array($ch, [
            CURLOPT_URL => rtrim((string) $cfg['base_url'], '/') . '/api/3rdparty/v1/messages?limit=20',
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
            CURLOPT_USERPWD => $cfg['username'] . ':' . $cfg['password'],
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $raw = curl_exec($ch);
        $list = json_decode((string) $raw, true);
        foreach ((array) $list as $m) {
            $recipients = $m['recipients'] ?? $m['phoneNumbers'] ?? [];
            $text = json_encode($recipients, JSON_UNESCAPED_UNICODE) . json_encode($m, JSON_UNESCAPED_UNICODE);
            if (str_contains($text, substr($phone, -9))) {
                $state = (string) ($m['state'] ?? $m['status'] ?? 'unknown');
                $states[$state] = microtime(true);
            }
        }
        if (in_array(strtolower($state), ['delivered', 'sent', 'failed', 'cancelled'], true)) {
            break;
        }
        usleep(1_500_000);
    }
} catch (Throwable) {
}

// ٤) التحقق من الرمز ثم منع إعادة استخدامه (مسار المسارات القديمة نفسه).
$codec = app(PhoneVerificationCode::class);
$row = $codec->find($phone, $code);
$verify1 = $row ? 'ok' : 'NOT_FOUND';
$codec->consume($phone);
$verify2 = $codec->find($phone, $code) ? 'ACCEPTED_TWICE' : 'REJECTED_AFTER_CONSUMPTION';
$t['verified'] = microtime(true);

$audit = DB::table('audit_decisions')->where('created_at', '>=', now()->subMinutes(10))->count();

printf("phone=%s code_len=%d\n", $masked, strlen($code));
printf("provider_send=%s\n", $ok ? 'true' : 'false');
printf("final_state=%s\n", $state);
foreach ($states as $s => $at) {
    printf("state_trace: %s @ +%.2fs\n", $s, $at - $t['start']);
}
printf("t_send=%.2fs t_state=%.2fs (total %.2fs)\n", $t['send_returned'] - $t['start'], end($states) - $t['start'], microtime(true) - $t['start']);
printf("verify_first=%s verify_replay=%s\n", $verify1, $verify2);
printf("audit_rows_10min=%d\n", $audit);
