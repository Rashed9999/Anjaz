<?php

namespace App\Console\Commands;

use App\Models\EMoney;
use App\Models\PlatformFeeEntry;
use App\Services\MoneyService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * AMIAL-SCALE-FEES-001 — تسوية رسوم المنصّة إلى رصيد الأدمن.
 *
 * يجمع القيود غير المسوّاة لكل أدمن، ويضيفها إلى charge_earned بقفل واحد فقط،
 * ثم يعلّمها مسوّاة. يُجدوَل كل دقيقة. هذا ينقل التنافس من «كل عملية» إلى «دورة تسوية».
 */
class ReconcilePlatformFeesCommand extends Command
{
    protected $signature = 'amial:reconcile-fees {--limit=5000}';
    protected $description = 'تسوية قيود رسوم المنصّة إلى رصيد الأدمن (AMIAL-SCALE-FEES-001)';

    public function handle(): int
    {
        $limit = (int) $this->option('limit');

        // اجمع حسب الأدمن
        $totals = PlatformFeeEntry::where('reconciled', false)
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'admin_user_id'])
            ->groupBy('admin_user_id');

        if ($totals->isEmpty()) {
            $this->info('لا توجد رسوم للتسوية.');
            return self::SUCCESS;
        }

        foreach ($totals as $adminId => $entries) {
            $ids = $entries->pluck('id')->all();

            $result = DB::transaction(function () use ($adminId, $ids) {
                // The initial scan is only a candidate list. Another worker may
                // have reconciled some or all of it while we waited for this lock.
                /** @var EMoney|null $wallet */
                $wallet = EMoney::where('user_id', $adminId)->lockForUpdate()->first();

                $pending = PlatformFeeEntry::where('admin_user_id', $adminId)
                    ->whereIn('id', $ids)
                    ->where('reconciled', false)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($pending->isEmpty()) {
                    return ['sum' => '0', 'count' => 0];
                }

                if (!$wallet) {
                    $wallet = EMoney::create([
                        'user_id' => $adminId, 'current_balance' => '0.0000',
                        'charge_earned' => '0.0000', 'pending_balance' => '0.0000',
                        'held_balance' => '0.0000', 'zone_code' => 'SOUTH', 'version' => 0,
                    ]);
                }

                $sum = '0';
                foreach ($pending as $entry) {
                    $sum = MoneyService::add($sum, (string) $entry->amount);
                }

                $wallet->charge_earned = MoneyService::add((string) $wallet->charge_earned, $sum);
                $wallet->version = $wallet->version + 1;
                $wallet->save();

                $updated = PlatformFeeEntry::where('admin_user_id', $adminId)
                    ->whereIn('id', $pending->pluck('id')->all())
                    ->where('reconciled', false)
                    ->update(['reconciled' => true, 'reconciled_at' => now()]);

                if ($updated !== $pending->count()) {
                    throw new \RuntimeException('Platform fee reconciliation changed unexpectedly');
                }

                return ['sum' => $sum, 'count' => $updated];
            }, 3);

            if ($result['count'] > 0) {
                $this->info("أدمن {$adminId}: سُوّي " . MoneyService::display($result['sum']) . " (" . $result['count'] . " قيد).");
            }
        }

        return self::SUCCESS;
    }
}
