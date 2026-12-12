<?php

namespace App\Services\Reporting;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ReportDigestService
{
    public function next(string $frequency, string $time): ?Carbon
    {
        if ($frequency === 'off') {
            return null;
        }
        $local = now('Asia/Aden');
        $date = match ($frequency) {
            'weekly' => $local->copy()->startOfWeek(Carbon::MONDAY),
            'monthly' => $local->copy()->startOfMonth(),
            default => $local->copy(),
        };
        $date->setTimeFromTimeString($time.':00');
        if ($date->lte($local)) {
            match ($frequency) {
                'weekly' => $date->addWeek(),
                'monthly' => $date->addMonth(),
                default => $date->addDay(),
            };
        }

        return $date->setTimezone(config('app.timezone'));
    }

    public function generate(string $frequency): array
    {
        $end = now('Asia/Aden')->startOfDay();
        if ($frequency === 'monthly') {
            $end->startOfMonth();
        } elseif ($frequency === 'weekly') {
            $end->startOfWeek(Carbon::MONDAY);
        }
        $start = match ($frequency) {
            'monthly' => $end->copy()->subMonth(),
            'weekly' => $end->copy()->subWeek(),
            default => $end->copy()->subDay(),
        };
        $from = $start->toDateString();
        $to = $end->subDay()->toDateString();
        $transactions = app(TransactionMonitoringReportService::class);
        $volume = $transactions->volume($from, $to);
        $exceptions = $transactions->exceptions($from, $to, 1);
        $liquidity = app(CashLiquidityReportService::class)->liquidityPosition($to);
        if (! isset($volume['by_currency'])) {
            throw new \RuntimeException('Transaction volume missing');
        }
        $rows = [];
        foreach ($liquidity['by_currency'] as $row) {
            $rows[] = ['السيولة', $row['currency'], $row['liquid_assets']];
            $rows[] = ['فائض أو عجز تغطية المحافظ', $row['currency'], $row['liquid_surplus_after_external_wallets']];
        }
        foreach ($volume['by_currency'] as $row) {
            $rows[] = ['عدد القيود الأصلية', $row['currency'], $row['original_entries']];
            $rows[] = ['الصافي بعد العكس', $row['currency'], $row['net_after_reversals']];
        }
        $rows[] = ['معلقة متأخرة وقت الإعداد', '', $exceptions['pending_transfers']['overdue_holding'] ?? 'غير متاح'];
        $rows[] = ['مرفوضة', '', $exceptions['rejections']['count'] ?? 'غير متاح'];

        return compact('from', 'to', 'rows');
    }

    public function runDue(): void
    {
        if (! Schema::hasTable('report_digests')) {
            return;
        }
        $due = DB::table('report_digests')->where('next_run', '<=', now())->orderBy('next_run')->limit(50)->get();
        foreach ($due as $item) {
            $query = DB::table('report_digests')->where('user_id', $item->user_id)
                ->where('next_run', $item->next_run)->where('frequency', $item->frequency);
            try {
                $user = User::find($item->user_id);
                if (! $user?->is_active || ! $user->hasPlatformPermission('platform.reports.view')
                    || ! $user->hasPlatformPermission('platform.reports.export')) {
                    $query->update(['frequency' => 'off', 'next_run' => null, 'summary' => null]);
                    continue;
                }
                $summary = $this->generate($item->frequency);
                $query->update([
                    'summary' => encrypt($summary), 'generated_at' => now(), 'failed_at' => null,
                    'next_run' => $this->next($item->frequency, $item->local_time), 'updated_at' => now(),
                ]);
            } catch (\Throwable $error) {
                report($error);
                $query->update(['failed_at' => now(), 'next_run' => now()->addMinutes(30)]);
            }
        }
    }
}
