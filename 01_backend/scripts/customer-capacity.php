<?php
// Seed an ephemeral database and export only short-lived synthetic credentials to the runner.
use App\Models\EMoney;
use App\Models\User;
use App\Services\AccountNumberService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Laravel's CLI exception renderer can finish a standalone script with exit code zero.
set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, get_class($e)." at ".$e->getFile().":".$e->getLine()."\n");
    exit(1);
});
$conn = DB::connection();
if (!app()->environment('testing') || $conn->getDriverName() !== 'mysql'
    || $conn->getConfig('host') !== '127.0.0.1' || $conn->getDatabaseName() !== 'amial_http_test') {
    throw new RuntimeException('Expected isolated MySQL.');
}
$path = getenv('RUNNER_TEMP').'/capacity-customers.json';
if (($argv[1] ?? '') === 'verify') {
    $pairs = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $debits = DB::table('ledger_entry_lines')->where('direction', 'debit')->sum('amount');
    $credits = DB::table('ledger_entry_lines')->where('direction', 'credit')->sum('amount');
    if (bccomp($debits, $credits, 4) !== 0 || bccomp($debits, '0', 4) <= 0) {
        throw new RuntimeException('Unbalanced or empty ledger.');
    }
    foreach ($pairs as $pair) {
        $recipient = EMoney::where('user_id', $pair['recipient'])->firstOrFail();
        $sender = EMoney::where('user_id', $pair['sender'])->firstOrFail();
        if (bccomp($recipient->current_balance, '100', 4) !== 0
            || bccomp($sender->current_balance, bcsub('10000', $pair['total'], 4), 4) !== 0
            || bccomp($sender->held_balance ?? '0', '0', 4) !== 0) {
            throw new RuntimeException('Completed transfer did not reconcile.');
        }
    }
    echo "Customer balances, holds and journal totals reconciled.\n";
    exit;
}
$base = User::factory()->raw();
$pin = Hash::make('739582');
$pairs = [];
$batch = [];
for ($i = 0; $i < 50000; $i++) {
    $attrs = array_merge($base, [
        'phone' => '+96777'.str_pad((string) $i, 7, '0', STR_PAD_LEFT),
        'email' => "capacity-$i@example.test",
        'unique_id' => (string) Illuminate\Support\Str::uuid(),
        'remember_token' => null,
        'kyc_tier' => 3, 'sanction_status' => 'clear', 'sanction_checked' => true,
        'transaction_pin' => $pin, 'transaction_pin_set_at' => now(),
        'email_verified_at' => now(),
    ]);
    if ($i >= 7200) {
        $batch[] = $attrs;
        if (count($batch) === 200 || $i === 49999) {
            DB::table('users')->insert($batch);
            $batch = [];
        }
        continue;
    }
    $user = User::factory()->create($attrs);
    $sender = $i % 2 === 0;
    EMoney::updateOrCreate(['user_id' => $user->id], [
        'current_balance' => $sender ? '10000' : '0', 'held_balance' => '0',
        'pending_balance' => '0', 'charge_earned' => '0', 'zone_code' => 'SOUTH',
    ]);
    if ($sender) {
        $pair = ['sender' => $user->id, 'token' => $user->createToken('isolated-capacity')->accessToken];
    } else {
        $pair['recipient'] = $user->id;
        $pair['account'] = app(AccountNumberService::class)->assign($user);
        $pairs[] = $pair;
    }
}
if (User::where('email', 'like', 'capacity-%@example.test')->count() !== 50000) {
    throw new RuntimeException('Synthetic population incomplete.');
}
umask(0077);
file_put_contents($path, json_encode($pairs, JSON_THROW_ON_ERROR));
