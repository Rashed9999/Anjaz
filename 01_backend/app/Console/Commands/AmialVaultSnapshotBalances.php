<?php

namespace App\Console\Commands;

use App\Services\Vault\FinancialTimeMachineService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class AmialVaultSnapshotBalances extends Command
{
    protected $signature = 'amial:vault-snapshot-balances {--date= : تاريخ اللقطة بصيغة YYYY-MM-DD (الافتراضي: أمس)}';

    protected $description = 'بناء نقاط ارتكاز الأرصدة اليومية الموقّعة لآلة الزمن المالية في AMIAL VAULT';

    public function handle(FinancialTimeMachineService $timeMachine): int
    {
        $dateOpt = $this->option('date');
        $date = $dateOpt ? Carbon::parse((string) $dateOpt) : now()->subDay();

        $count = $timeMachine->buildDailySnapshots($date);
        $this->info(sprintf('تم حفظ %d نقطة رصيد موقّعة لتاريخ %s.', $count, $date->toDateString()));

        return self::SUCCESS;
    }
}
