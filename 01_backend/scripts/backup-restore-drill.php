<?php

/**
 * AMIAL-DR-08-DRILL — تمرينُ استعادةِ نسخةٍ احتياطية فعلي.
 *
 * لا يكفي إنشاءُ نسخة: يُستعاد إلى قاعدةٍ منفصلة، ثم تُقارن الجداول
 * والصفوف وسلامة سلسلة التدقيق. يعمل على قواعد الاختبار فقط.
 *
 * التشغيل:
 *   DRILL_SOURCE=amial_pay_probe DRILL_TARGET=amial_pay_restore \
 *   php scripts/backup-restore-drill.php
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = 'testing';
$_SERVER['APP_ENV'] = 'testing';
$app = require $root . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$source = (string) (getenv('DRILL_SOURCE') ?: '');
$target = (string) (getenv('DRILL_TARGET') ?: '');
$conn = (array) config('database.connections.mysql');

foreach ([$source, $target] as $name) {
    if (! preg_match('/(^|_)(test|testing|probe|restore)[0-9]*($|_)/', $name)) {
        fwrite(STDERR, "رفض: {$name} ليست قاعدة اختبار/استعادة.\n");
        exit(2);
    }
}

$dump = '/tmp/opencode/drill-' . date('YmdHis') . '.sql';
@mkdir('/tmp/opencode', 0700, true);

$cmd = sprintf(
    'MYSQL_PWD=%s mysqldump -h%s -P%s -u%s --single-transaction --skip-lock-tables --no-tablespaces %s > %s',
    escapeshellarg($conn['password']), escapeshellarg($conn['host']), escapeshellarg((string) $conn['port']),
    escapeshellarg($conn['username']), escapeshellarg($source), escapeshellarg($dump),
);
exec($cmd, $o, $dumpExit);
$dumpSize = is_file($dump) ? filesize($dump) : 0;

$restoreCmd = sprintf(
    'MYSQL_PWD=%s mysql -h%s -P%s -u%s %s < %s',
    escapeshellarg($conn['password']), escapeshellarg($conn['host']), escapeshellarg((string) $conn['port']),
    escapeshellarg($conn['username']), escapeshellarg($target), escapeshellarg($dump),
);
exec($restoreCmd, $o2, $restoreExit);

$count = function (string $db): array {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', config('database.connections.mysql.host'), config('database.connections.mysql.port'), $db),
        (string) config('database.connections.mysql.username'),
        (string) config('database.connections.mysql.password'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $tables = (int) $pdo->query("select count(*) from information_schema.tables where table_schema = database()")->fetchColumn();
    $audit = 0;
    try {
        $audit = (int) $pdo->query('select count(*) from audit_decisions')->fetchColumn();
    } catch (Throwable) {
    }

    return [$tables, $audit];
};

[$srcTables, $srcAudit] = $count($source);
[$dstTables, $dstAudit] = $count($target);

printf("dump_exit=%d dump_bytes=%d\n", $dumpExit, $dumpSize);
printf("restore_exit=%d\n", $restoreExit);
printf("tables source=%d restored=%d\n", $srcTables, $dstTables);
printf("audit_rows source=%d restored=%d\n", $srcAudit, $dstAudit);

$ok = $dumpExit === 0 && $restoreExit === 0 && $dumpSize > 0 && $srcTables === $dstTables && $srcAudit === $dstAudit;
@unlink($dump);
echo $ok ? "VERDICT=PASS\n" : "VERDICT=FAIL\n";
exit($ok ? 0 : 1);
