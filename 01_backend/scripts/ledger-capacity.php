<?php

// Operates only on the disposable MySQL instance in the financial capacity workflow.
use App\Models\Ledger\LedgerAccount;
use App\Models\Ledger\LedgerEntryLine;
use App\Models\Ledger\LedgerJournalEntry;
use App\Services\LedgerService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Laravel's CLI exception renderer can finish a standalone script with exit code zero.
set_exception_handler(static function (Throwable $e): void {
    if ($e instanceof PDOException) {
        $info = $e->errorInfo ?? [];
        fprintf(STDERR, "SQLSTATE=%s driver=%d\n", $info[0] ?? $e->getCode(), $info[1] ?? 0);
        if ($e instanceof QueryException) {
            // Only the SQL verb and table are needed to locate the failing operation.
            if (preg_match('/^\\s*(select|insert into|update|delete from)\\s+.*?\x60([a-z_]+)\x60/i', $e->getSql(), $match)) {
                fprintf(STDERR, "statement=%s identifier=%s\n", $match[1], $match[2]);
            }
        }
    }
    fwrite(STDERR, get_class($e)." at ".$e->getFile().":".$e->getLine()."\n");
    exit(1);
});
$conn = DB::connection();
if (!app()->environment('testing') || $conn->getDriverName() !== 'mysql'
    || $conn->getConfig('host') !== '127.0.0.1' || $conn->getDatabaseName() !== 'amial_capacity_test') {
    throw new RuntimeException('A dedicated local MySQL test database is required.');
}
const WALLETS = 2000;
const WORKERS = 8;
const TRANSFERS = 1000000;
const OPENING = '1000000';
$ledger = app(LedgerService::class);
$phase = $argv[1] ?? '';
if ($phase === 'prepare') {
    if (LedgerJournalEntry::exists()) {
        throw new RuntimeException('Expected a fresh ledger.');
    }
    $capital = $ledger->getOrCreateSystemAccount('CAPACITY_CAPITAL', 'equity', 'Test capital', 'debit');
    for ($i = 1; $i <= WALLETS; $i++) {
        $wallet = $ledger->getOrCreateUserWallet($i);
        $ledger->post('capacity_open', (string) $i, 'Synthetic opening balance', [
            ['account' => $capital->account_code, 'direction' => 'debit', 'amount' => OPENING],
            ['account' => $wallet->account_code, 'direction' => 'credit', 'amount' => OPENING],
        ]);
    }
} elseif ($phase === 'worker') {
    $worker = filter_var($argv[2] ?? '', FILTER_VALIDATE_INT);
    if ($worker === false || $worker < 0 || $worker >= WORKERS) {
        throw new RuntimeException('Invalid worker.');
    }
    for ($i = $worker; $i < TRANSFERS; $i += WORKERS) {
        $sender = $i % WALLETS;
        // Adjacent wallets send in opposite directions. Each complete round has zero net change.
        $receiver = $sender ^ 1;
        $lines = [
            ['account' => 'USER_WALLET_'.($sender + 1), 'direction' => 'debit', 'amount' => '1'],
            ['account' => 'USER_WALLET_'.($receiver + 1), 'direction' => 'credit', 'amount' => '1'],
        ];
        $key = 'capacity-'.$i;
        $entry = $ledger->post('capacity_transfer', (string) $i, 'Synthetic transfer', $lines, $key);
        if ($i % 10000 < WORKERS) {
            $retry = $ledger->post('capacity_transfer', (string) $i, 'Synthetic transfer', $lines, $key);
            if ($retry->id !== $entry->id) {
                throw new RuntimeException('Replay created another journal entry.');
            }
        }
    }
} elseif ($phase === 'verify') {
    $entries = LedgerJournalEntry::where('source_type', 'capacity_transfer')->count();
    $lines = LedgerEntryLine::count();
    if ($entries !== TRANSFERS || $lines !== 2 * (TRANSFERS + WALLETS)) {
        throw new RuntimeException("Unexpected totals: transfers=$entries lines=$lines");
    }
    foreach (['debit', 'credit'] as $direction) {
        $amount = (string) LedgerEntryLine::where('direction', $direction)->sum('amount');
        if (bccomp($amount, (string) (WALLETS * (int) OPENING + TRANSFERS), 4) !== 0) {
            throw new RuntimeException("Unexpected $direction total.");
        }
    }
    $wallets = LedgerAccount::where('owner_type', 'user')->get();
    if ($wallets->count() !== WALLETS) {
        throw new RuntimeException('Unexpected wallet count.');
    }
    foreach ($wallets as $wallet) {
        if (bccomp($wallet->current_balance, OPENING, 4) !== 0
            || bccomp($ledger->computeBalanceFromLines($wallet->id), OPENING, 4) !== 0) {
            throw new RuntimeException('Wallet reconciliation failed.');
        }
    }
    printf("Verified %d committed transfers, %d wallets, %d ledger lines.\n", $entries, WALLETS, $lines);
} else {
    throw new RuntimeException('Expected prepare, worker or verify.');
}
