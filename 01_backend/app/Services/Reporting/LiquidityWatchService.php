<?php

namespace App\Services\Reporting;

use App\Services\OpsAlertService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class LiquidityWatchService
{
    public function __construct(
        private readonly CashLiquidityReportService $reports,
        private readonly OpsAlertService $alerts,
    ) {}

    public function check(): void
    {
        if (! Schema::hasTable('liquidity_watches')) {
            return;
        }
        $watches = DB::table('liquidity_watches')->useWritePdo()->where('enabled', true)->get();
        if ($watches->isEmpty()) {
            return;
        }
        $rows = collect($this->reports->liquidityPosition()['by_currency'])->keyBy('currency');
        foreach ($watches as $watch) {
            $row = $rows->get($watch->currency);
            $ratio = $row['external_wallet_coverage_ratio'] ?? null;
            $level = match (true) {
                $row === null || ! array_key_exists('external_wallet_coverage_ratio', $row) => 'missing',
                $ratio === null => 'no_obligations',
                bccomp((string) $ratio, (string) $watch->critical_pct, 2) < 0 => 'critical',
                bccomp((string) $ratio, (string) $watch->warning_pct, 2) < 0 => 'warning',
                default => 'normal',
            };
            $query = DB::table('liquidity_watches')->where('currency', $watch->currency)
                ->where('enabled', true)->where('revision', $watch->revision);
            $changed = $watch->level !== $level;
            $alarm = in_array($level, ['critical', 'warning', 'missing'], true);
            $retry = $watch->external && ! $watch->delivered
                && (! $watch->attempted_at || now()->subHour()->gte($watch->attempted_at));
            $notify = $alarm && ($changed || $retry);
            $values = ['level' => $level, 'coverage' => $ratio, 'checked_at' => now()];
            if ($changed || $notify) {
                $values['delivered'] = null;
                $values['attempted_at'] = $notify ? now() : null;
            }
            if (! $query->update($values) || ! $notify) {
                continue;
            }

            $key = 'liquidity.coverage.'.$watch->currency;
            $title = 'مراقبة تغطية المحافظ '.$watch->currency;
            $message = match ($level) {
                'critical' => 'حرج، التغطية أقل من '.$watch->critical_pct.'%',
                'warning' => 'تحذير، التغطية أقل من '.$watch->warning_pct.'%',
                default => 'بيانات العملة غير متاحة. راجع تقرير السيولة.',
            };
            if ($watch->external) {
                $sent = $this->alerts->raise($key, $title, $message);
                $query->update(['delivered' => $sent]);
            } else {
                $this->alerts->note($key, $title, $message);
            }
        }
    }
}
