<?php

/**
 * AMIAL-OTP-CONCURRENCY-001 — **قياسُ التزامن بعمليّاتٍ واتصالاتٍ مستقلة.**
 *
 * اختبارُ PHPUnit يعمل في عمليّةٍ واحدة، فلا يُثبت شيئاً عن التسابق. هذا
 * السكربت يُشغّل عمليّات PHP مستقلة (proc_open)، كلٌّ منها يفتح اتصال
 * MySQL خاصّاً به، ثم يقيس:
 *
 *   1) إصدار متزامن  → لا يتجاوز الحدّ (٣/١٥د) مهما كان عدد الطلبات
 *   2) تحقّق متزامن   → رمزٌ واحد يُستهلك مرّةً واحدة فقط
 *   3) صيغ الرقم     → العدّاد واحد
 *   4) القناة والغرض  → عدّاد الحساب واحد
 *   5) الجمود         → صفر Deadlock (الأقفال مرتّبة)
 *   6) إعادة التشغيل  → الحدود تبقى (مخزّنة في القاعدة)
 *
 * التشغيل: php scripts/otp-concurrency-probe.php
 * الأمان: يرفض العمل إن لم تكن القاعدة اختبارية.
 */

use App\Services\Otp\EmailOtpService;
use App\Services\Otp\OtpIssuanceBudget;
use App\Support\Phone;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

// يقرأ .env.testing حصراً — لا بيئة التطوير ولا الإنتاج.
putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = 'testing';
$_SERVER['APP_ENV'] = 'testing';

$app = require $root . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = $argv[1] ?? 'run';
$identifier = $argv[2] ?? '';
$purpose = $argv[3] ?? 'registration';
$userId = isset($argv[4]) && $argv[4] !== '' ? (int) $argv[4] : null;
$code = $argv[5] ?? '';
$challengeId = $argv[6] ?? '';

if ($mode === 'worker-issue') {
    // التطبيع كما تفعله الخدمة: الصيغ الأربع تصير مفتاحاً واحداً.
    $identifier = str_contains($identifier, '@') ? $identifier : '+' . Phone::canonical($identifier);
    $release = null;
    try {
        DB::transaction(function () use ($identifier, $purpose, $userId, &$release): void {
            $release = app(OtpIssuanceBudget::class)->check($identifier, $purpose, $userId);
            $now = now();
            DB::table('otp_challenges')->insert([
                'challenge_id' => (string) Str::ulid(),
                'user_id' => $userId,
                'identifier' => $identifier,
                'channel' => str_contains($identifier, '@') ? 'email' : 'sms',
                'purpose' => $purpose,
                'token_hash' => Hash::make((string) random_int(100000, 999999)),
                'expires_at' => $now->copy()->addSeconds(OtpIssuanceBudget::TTL_SECONDS),
                'resend_available_at' => $now->copy()->addSeconds(OtpIssuanceBudget::RESEND_SECONDS),
                'attempts' => 0,
                'max_attempts' => OtpIssuanceBudget::MAX_ATTEMPTS,
                'delivery_status' => 'pending',
                'requested_by_type' => 'probe',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
        echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_THROW_ON_ERROR);
    } finally {
        if ($release !== null) {
            $release();
        }
    }
    exit(0);
}

if ($mode === 'worker-verify') {
    try {
        app(EmailOtpService::class)->verify($challengeId, $identifier, $purpose, $code);
        echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_THROW_ON_ERROR);
    }
    exit(0);
}

// ── الحارس: لا عمل خارج قاعدةٍ اختبارية ─────────────────────────────
$connection = (string) config('database.default');
$dbName = (string) config("database.connections.{$connection}.database");
$dbHost = (string) config("database.connections.{$connection}.host");
$isTestDb = preg_match('/(^|_)(test|testing|probe)[0-9]*($|_)/', $dbName) === 1
    && in_array($dbHost, ['127.0.0.1', 'localhost'], true);

if (! $isTestDb) {
    fwrite(STDERR, "رفضُ التشغيل: القاعدة {$dbHost}/{$dbName} ليست اختبارية معزولة.\n");
    exit(2);
}

/** يُشغّل N عمليّة مستقلة بالتوازي ويعيد نتائجها. */
function parallel(int $n, array $args): array
{
    $procs = [];
    $cmd = PHP_BINARY . ' ' . escapeshellarg(__FILE__);
    for ($i = 0; $i < $n; $i++) {
        $full = $cmd;
        foreach ($args as $a) {
            $full .= ' ' . escapeshellarg((string) $a);
        }
        $p = proc_open($full, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $procs[] = [$p, $pipes];
    }

    $out = [];
    foreach ($procs as [$p, $pipes]) {
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($p);
        $decoded = json_decode(trim((string) $stdout), true);
        $out[] = is_array($decoded) ? $decoded : ['ok' => false, 'error' => trim((string) $stderr ?: $stdout)];
    }

    return $out;
}

function resetState(): void
{
    DB::table('otp_challenges')->delete();
    DB::table('otp_issuance_locks')->delete();
}

function report(string $name, array $rows, callable $assert, string $expectation): bool
{
    $ok = count(array_filter($rows, fn ($r) => $r['ok'] === true));
    $fail = count($rows) - $ok;
    $errors = array_values(array_unique(array_map(
        fn ($r) => preg_replace('/:\d+$/', '', (string) ($r['error'] ?? '')),
        array_filter($rows, fn ($r) => $r['ok'] !== true),
    )));
    $pass = $assert($ok, $fail, $errors);

    printf(
        "%-52s | ok=%-2d rejected=%-2d | %-34s | %s\n",
        $name,
        $ok,
        $fail,
        implode(',', array_slice($errors, 0, 2)) ?: '—',
        $pass ? 'PASS' : 'FAIL',
    );

    return $pass;
}

$identifier = '+967771234567';
$userId = 0;
$allPass = true;

// ── 1) إصدار متزامن: ١٢ طلباً في اللحظة نفسها ────────────────────────
resetState();
$rows = parallel(12, ['worker-issue', $identifier, 'registration', '']);
$allPass &= report(
    'إصدار متزامن ×12 (مهلة ٦٠ث تسمح بواحد)',
    $rows,
    fn ($ok) => $ok === 1,
    '1 allowed',
);

// ── 2) تحقّق متزامن: ١٢ محاولة للرمز نفسه ───────────────────────────
resetState();
$code = '777777';
$challengeId = (string) Str::ulid();
DB::table('otp_challenges')->insert([
    'challenge_id' => $challengeId, 'user_id' => null, 'identifier' => $identifier,
    'channel' => 'email', 'purpose' => 'registration', 'token_hash' => Hash::make($code),
    'expires_at' => now()->addMinutes(5), 'resend_available_at' => now()->addSeconds(60),
    'attempts' => 0, 'max_attempts' => 5, 'delivery_status' => 'sent',
    'requested_by_type' => 'probe', 'created_at' => now(), 'updated_at' => now(),
]);
$rows = parallel(12, ['worker-verify', $identifier, 'registration', '', $code, $challengeId]);
$allPass &= report(
    'تحقّق متزامن ×12 (استهلاك واحد)',
    $rows,
    fn ($ok) => $ok === 1,
    'exactly 1 success',
);

// ── 3) صيغ الرقم الأربع في اللحظة نفسها ─────────────────────────────
resetState();
$rows = [];
foreach (['771234567', '+967771234567', '00967771234567', '0771234567'] as $variant) {
    $rows = array_merge($rows, parallel(3, ['worker-issue', $variant, 'registration', '']));
}
$allPass &= report(
    'صيغ الرقم ×12 (عدّاد واحد)',
    $rows,
    fn ($ok) => $ok === 1,
    '1 allowed',
);

// ── 4) تبديل القناة والغرض لنفس الحساب ──────────────────────────────
resetState();
// طلبان سابقان لنفس الحساب (على الهاتف) أُبعدا زمنياً: العدّاد ٢.
foreach ([120, 60] as $ago) {
    DB::table('otp_challenges')->insert([
        'challenge_id' => (string) Str::ulid(), 'user_id' => 42, 'identifier' => $identifier,
        'channel' => 'sms', 'purpose' => 'registration', 'token_hash' => Hash::make('000000'),
        'expires_at' => now()->subSeconds($ago)->addMinutes(5), 'resend_available_at' => now()->subSeconds($ago),
        'attempts' => 0, 'max_attempts' => 5, 'delivery_status' => 'sent',
        'requested_by_type' => 'probe', 'created_at' => now()->subSeconds($ago), 'updated_at' => now()->subSeconds($ago),
    ]);
}
$rows = parallel(12, ['worker-issue', 'probe@example.test', 'password_reset', '42']);
$allPass &= report(
    'قناة/غرض مختلفان، حساب واحد',
    $rows,
    fn ($ok) => $ok === 1,
    '1 allowed (الثالث)',
);

// ── 5) الجمود: مفاتيح متشابكة ───────────────────────────────────────
resetState();
$rows = [];
for ($i = 0; $i < 6; $i++) {
    $rows = array_merge($rows, parallel(4, ['worker-issue', $identifier, 'registration', '42']));
    $rows = array_merge($rows, parallel(4, ['worker-issue', '+967779999999', 'registration', '42']));
}
$deadlocks = array_filter($rows, fn ($r) => stripos((string) ($r['error'] ?? ''), 'deadlock') !== false);
printf("%-52s | deadlocks=%-2d | %s\n", 'جمود تحت مفاتيح متشابكة (48 عمليّة)', count($deadlocks), count($deadlocks) === 0 ? 'PASS' : 'FAIL');
$allPass &= count($deadlocks) === 0;

// ── 6) إعادة التشغيل: القيود تبقى في القاعدة ────────────────────────
$countBefore = DB::table('otp_challenges')->count();
$fresh = parallel(2, ['worker-issue', $identifier, 'registration', '']);
$stillBlocked = count(array_filter($fresh, fn ($r) => $r['ok'] === false)) === 2;
printf("%-52s | rows=%-3d fresh-process-rejected=%d | %s\n", 'استمرار الحدود في عمليّة جديدة', $countBefore, $stillBlocked ? 2 : 0, $stillBlocked ? 'PASS' : 'FAIL');
$allPass &= $stillBlocked;

echo "\n", $allPass ? "النتيجة: كلّ السيناريوهات ناجحة.\n" : "النتيجة: يوجد فشل — راجع الأعلى.\n";
exit($allPass ? 0 : 1);
