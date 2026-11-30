<?php

/**
 * AMIAL-AUDIT-CONCURRENCY-001 — سلسلة التدقيق تحت كتابة متزامنة حقيقية.
 *
 * كل عمليّة تفتح اتصالها الخاص وتكتب أحداثاً. يُثبت:
 *   1) لا شوكة في السلسلة (كل سجل يشير إلى سابقه الصحيح).
 *   2) `amial:audit-verify` يمرّ.
 *   3) العبث بسجلٍ واحد يكسر السلسلة ويكشفه المُتحقِّق.
 *
 * التشغيل: DB_DATABASE=amial_pay_probe php scripts/audit-chain-probe.php
 */

use App\Services\AuditService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = 'testing';
$_SERVER['APP_ENV'] = 'testing';
$app = require $root . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = $argv[1] ?? 'run';

if ($mode === 'worker') {
    $n = (int) ($argv[2] ?? 5);
    $tag = (string) ($argv[3] ?? 'probe');
    for ($i = 1; $i <= $n; $i++) {
        app(AuditService::class)->record([
            'actor_type' => 'system', 'subject_type' => 'probe', 'subject_id' => $tag,
            'action' => 'PROBE_EVENT', 'decision_code' => 'PROBE', 'severity' => 'info',
            'context' => ['worker' => $tag, 'seq' => $i],
        ]);
    }
    echo json_encode(['ok' => true]);
    exit(0);
}

$db = (string) config('database.connections.mysql.database');
$host = (string) config('database.connections.mysql.host');
if (! preg_match('/(^|_)(test|testing|probe)[0-9]*($|_)/', $db) || ! in_array($host, ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "رفض: قاعدة غير اختبارية ({$host}/{$db}).\n");
    exit(2);
}

DB::table('audit_decisions')->where('action', 'PROBE_EVENT')->delete();

$workers = 8;
$per = 5;
$handles = [];
for ($w = 0; $w < $workers; $w++) {
    $cmd = PHP_BINARY . ' ' . escapeshellarg(__FILE__) . ' worker ' . $per . ' w' . $w;
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
    $handles[] = [$p, $pp];
}
$okWorkers = 0;
foreach ($handles as [$p, $pp]) {
    $out = stream_get_contents($pp[1]);
    stream_get_contents($pp[2]);
    fclose($pp[1]);
    fclose($pp[2]);
    proc_close($p);
    if (str_contains((string) $out, '"ok":true')) {
        $okWorkers++;
    }
}

$rows = DB::table('audit_decisions')->where('action', 'PROBE_EVENT')->orderBy('id')->get();
$count = $rows->count();
$expected = $workers * $per;

// فحص ارتباط كل سجل بسابقه مباشرةً.
$ordered = DB::table('audit_decisions')->orderBy('id')->get(['id', 'prev_hash', 'entry_hash']);
$prev = hash('sha256', 'AMIAL-AUDIT-CHAIN-GENESIS');
$broken = 0;
foreach ($ordered as $r) {
    if ($r->prev_hash !== $prev) {
        $broken++;
    }
    $prev = $r->entry_hash;
}

$verify = shell_exec('cd ' . escapeshellarg($root) . ' && php artisan amial:audit-verify 2>&1');
$verifyOk = is_string($verify) && preg_match('/سليمة|OK|passed|no.*(break|fork)/iu', $verify) === 1
    && ! preg_match('/مكسور|broken|tamper/iu', $verify);

// عبث: تعديل سجل ثم التحقق يجب أن يكشفه.
$victim = $rows->first();
DB::table('audit_decisions')->where('id', $victim->id)->update(['action' => 'PROBE_TAMPERED']);
$after = shell_exec('cd ' . escapeshellarg($root) . ' && php artisan amial:audit-verify 2>&1');
$tamperDetected = is_string($after) && preg_match('/مكسور|broken|tamper|اختلاف/iu', $after) === 1;
DB::table('audit_decisions')->where('id', $victim->id)->update(['action' => 'PROBE_EVENT']);

printf("workers_ok=%d/%d rows=%d/%d chain_breaks=%d verify_ok=%s tamper_detected=%s\n",
    $okWorkers, $workers, $count, $expected, $broken,
    $verifyOk ? 'yes' : 'NO', $tamperDetected ? 'yes' : 'NO');

$pass = $okWorkers === $workers && $count === $expected && $broken === 0 && $verifyOk && $tamperDetected;
echo $pass ? "VERDICT=PASS\n" : "VERDICT=FAIL\n";
exit($pass ? 0 : 1);
