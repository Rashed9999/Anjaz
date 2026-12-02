<?php

// Run with a quiescent, anonymised test source and a separate, empty target.
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$source = (string) getenv('DRILL_SOURCE');
$target = (string) getenv('DRILL_TARGET');
foreach ([$source, $target] as $name) {
    if (!preg_match('/^[A-Za-z0-9_]+$/D', $name)
        || !preg_match('/(^|_)(test|testing|probe|restore)[0-9]*($|_)/', $name)) {
        throw new RuntimeException('Only named test or restore databases are accepted.');
    }
}
if (!app()->environment('testing') || strcasecmp($source, $target) === 0) {
    throw new RuntimeException('Use APP_ENV=testing and separate source and target databases.');
}

$conn = config('database.connections.mysql');
$connect = static function (string $name) use ($conn): PDO {
    return new PDO("mysql:host={$conn['host']};port={$conn['port']};dbname={$name};charset=utf8mb4",
        $conn['username'], $conn['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
            PDO::ATTR_STRINGIFY_FETCHES => true,
        ]);
};
$src = $connect($source);
$dst = $connect($target);
$tables = static fn (PDO $db) => $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$sourceTables = $tables($src);
if (!$sourceTables || $tables($dst)) {
    throw new RuntimeException('Source must contain tables and restore target must be empty.');
}

$financeTables = ['e_money', 'ledger_accounts', 'ledger_journal_entries', 'ledger_entry_lines',
    'agent_shifts', 'agent_daily_settlements', 'platform_fee_entries', 'audit_decisions'];
$fingerprint = static function (PDO $db, string $table): array {
    $query = $db->query("SELECT * FROM `$table` ORDER BY id");
    $hash = hash_init('sha256');
    $count = 0;
    while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
        hash_update($hash, serialize($row));
        ++$count;
    }
    return [$count, hash_final($hash)];
};

$dump = tmpfile();
if (!$dump) {
    throw new RuntimeException('Cannot allocate a private temporary dump.');
}
$args = ['--protocol=tcp', '--host='.$conn['host'], '--port='.$conn['port'], '--user='.$conn['username']];
$env = ['MYSQL_PWD' => $conn['password']];
try {
    $backup = new Process(['mysqldump', ...$args, '--single-transaction', '--skip-lock-tables',
        '--no-tablespaces', '--hex-blob', $source], null, $env);
    $backup->setTimeout(null);
    // Stream directly to disk. Never retain dump contents in the process output buffer.
    $backup->start();
    foreach ($backup->getIterator() as $type => $chunk) {
        if ($type === Process::OUT && fwrite($dump, $chunk) !== strlen($chunk)) {
            throw new RuntimeException('Incomplete backup write.');
        }
    }
    if (!$backup->isSuccessful() || ftell($dump) === 0) {
        throw new RuntimeException('Backup failed. Restore was not attempted.');
    }
    $bytes = ftell($dump);
    rewind($dump);
    $restore = new Process(['mysql', ...$args, $target], null, $env, $dump);
    $start = hrtime(true);
    $restore->setTimeout(null);
    $restore->mustRun();
    $restoreSeconds = (hrtime(true) - $start) / 1e9;

    $targetTables = $tables($dst);
    sort($sourceTables);
    sort($targetTables);
    if ($sourceTables !== $targetTables) {
        throw new RuntimeException('Restored schema inventory differs.');
    }
    foreach ($financeTables as $table) {
        $expected = $fingerprint($src, $table);
        if ($fingerprint($dst, $table) !== $expected) {
            throw new RuntimeException("Restored rows differ in $table.");
        }
        printf("%s rows=%d matched\n", $table, $expected[0]);
    }
    printf("tables=%d dump_bytes=%d restore_seconds=%.2f restore_and_verify_seconds=%.2f VERDICT=PASS\n",
        count($sourceTables), $bytes, $restoreSeconds, (hrtime(true) - $start) / 1e9);
} finally {
    fclose($dump);
}
