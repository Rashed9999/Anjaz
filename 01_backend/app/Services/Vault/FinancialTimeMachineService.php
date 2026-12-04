<?php

namespace App\Services\Vault;

use App\Models\Vault\ArchiveBalanceSnapshot;
use App\Services\PiiAccessAuditService;
use App\Support\Money\Currencies;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-VAULT-TIME-MACHINE-001 — آلة الزمن المالية (Financial Time Machine).
 *
 * تسترجع الرصيد المحاسبي الدقيق (4 خانات عشرية — BCMath) لأي عميل أو وكيل
 * في أي لحظة زمنية سابقة ولكل عملة على حدة دون المساس بالرصيد الحالي، بالاعتماد
 * حصراً على الدفتر المحاسبي المزدوج (`ledger_entry_lines`) ونقاط الارتكاز الموقّعة
 * (`archive_balance_snapshots`).
 */
class FinancialTimeMachineService
{
    public function __construct(
        private readonly PiiAccessAuditService $piiAudit,
        private readonly DigitalVaultService $vault,
    ) {}

    /**
     * استرجاع الرصيد التاريخي في لحظة زمنية محددة، مع التغير مقارنة بنهاية اليوم السابق.
     *
     * @return array<string,mixed>
     */
    public function balanceAt(
        int $userId,
        Carbon|string $asOf,
        ?int $actorUserId = null,
        ?string $accessReason = null,
    ): array {
        $this->assertLedgerAvailable();
        $targetAt = $this->normalizeTimestamp($asOf);
        $previousDayEnd = $targetAt->copy()->subDay()->endOfDay();

        if ($actorUserId !== null) {
            $this->piiAudit->logAccess(
                actorUserId: $actorUserId,
                subjectType: 'user',
                subjectId: $userId,
                fieldName: 'vault:time_machine:' . $targetAt->toIso8601String(),
                accessType: 'view',
                accessReason: $accessReason ?: 'استعلام آلة الزمن المالية',
                requireRecorded: true,
            );
        }

        $accounts = DB::table('ledger_accounts')
            ->where('owner_user_id', $userId)
            ->orderBy('id')
            ->get(['id', 'account_code', 'name_ar', 'normal_balance', 'currency']);

        $byCurrency = [];
        $accountDetails = [];

        foreach ($accounts as $acc) {
            $ccy = (string) ($acc->currency ?: Currencies::BASE);
            $atBal = $this->accountBalanceAt((int) $acc->id, (string) $acc->normal_balance, $targetAt);
            $prevBal = $this->accountBalanceAt((int) $acc->id, (string) $acc->normal_balance, $previousDayEnd);
            $deltaPrev = bcsub($atBal['balance'], $prevBal['balance'], 4);

            $accountDetails[] = [
                'account_id' => (int) $acc->id,
                'account_code' => (string) $acc->account_code,
                'name_ar' => (string) $acc->name_ar,
                'currency' => $ccy,
                'balance_at' => $atBal['balance'],
                'previous_day_balance' => $prevBal['balance'],
                'delta_from_previous_day' => $deltaPrev,
                'used_snapshot_date' => $atBal['snapshot_date'],
            ];

            $byCurrency[$ccy] ??= [
                'currency' => $ccy,
                'balance_at' => '0.0000',
                'previous_day_balance' => '0.0000',
                'delta_from_previous_day' => '0.0000',
            ];
            $byCurrency[$ccy]['balance_at'] = bcadd($byCurrency[$ccy]['balance_at'], $atBal['balance'], 4);
            $byCurrency[$ccy]['previous_day_balance'] = bcadd(
                $byCurrency[$ccy]['previous_day_balance'],
                $prevBal['balance'],
                4
            );
            $byCurrency[$ccy]['delta_from_previous_day'] = bcsub(
                $byCurrency[$ccy]['balance_at'],
                $byCurrency[$ccy]['previous_day_balance'],
                4
            );
        }

        ksort($byCurrency);

        return [
            'user_id' => $userId,
            'as_of' => $targetAt->toIso8601String(),
            'basis' => 'double_entry_ledger_immutable',
            'by_currency' => array_values($byCurrency),
            'accounts' => $accountDetails,
        ];
    }

    /**
     * استخراج كشف حساب محاسبي تاريخي من الدفتر المركزي مع خيار ختمه في الخزنة الرقمية.
     *
     * @return array<string,mixed>
     */
    public function historicalStatement(
        int $userId,
        Carbon|string $from,
        Carbon|string $to,
        ?string $currency = null,
        bool $sealInVault = false,
        ?int $actorUserId = null,
    ): array {
        $this->assertLedgerAvailable();
        $fromAt = ($from instanceof Carbon ? $from->copy() : Carbon::parse($from))->startOfDay();
        $toAt = $this->normalizeTimestamp($to);

        if ($toAt->lt($fromAt)) {
            throw new DomainException('VAULT_INVALID_TIME_RANGE: تاريخ النهاية يسبق تاريخ البداية.');
        }

        $query = DB::table('ledger_accounts')->where('owner_user_id', $userId);
        if ($currency !== null && $currency !== '') {
            $query->where('currency', strtoupper(trim($currency)));
        }
        $accounts = $query->orderBy('id')->get(['id', 'account_code', 'normal_balance', 'currency']);

        $statements = [];

        foreach ($accounts->groupBy(fn ($a) => (string) ($a->currency ?: Currencies::BASE)) as $ccy => $ccyAccounts) {
            $accMap = $ccyAccounts->keyBy('id');
            $accIds = $ccyAccounts->pluck('id')->map(fn ($id) => (int) $id)->all();

            $openingMoment = $fromAt->copy()->subSecond();
            $openingBalance = '0.0000';
            foreach ($ccyAccounts as $a) {
                $ob = $this->accountBalanceAt((int) $a->id, (string) $a->normal_balance, $openingMoment);
                $openingBalance = bcadd($openingBalance, $ob['balance'], 4);
            }

            $lines = DB::table('ledger_entry_lines as l')
                ->join('ledger_journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->whereIn('l.account_id', $accIds)
                ->whereIn('e.status', ['posted', 'reversed'])
                ->where('e.posted_at', '>=', $fromAt->format('Y-m-d H:i:s'))
                ->where('e.posted_at', '<=', $toAt->format('Y-m-d H:i:s'))
                ->orderBy('e.posted_at')
                ->orderBy('e.id')
                ->orderBy('l.id')
                ->get([
                    'l.id as line_id',
                    'l.account_id',
                    'l.direction',
                    'l.amount',
                    'l.description_ar as line_description',
                    'e.entry_ulid',
                    'e.source_type',
                    'e.source_id',
                    'e.is_reversal',
                    'e.posted_at',
                    'e.description_ar as entry_description',
                ]);

            $running = $openingBalance;
            $totalIn = '0.0000';
            $totalOut = '0.0000';
            $rows = [];

            foreach ($lines as $line) {
                $acc = $accMap[(int) $line->account_id];
                $signed = $this->signedDelta(
                    (string) $acc->normal_balance,
                    (string) $line->direction,
                    (string) $line->amount
                );
                $running = bcadd($running, $signed, 4);
                if (bccomp($signed, '0', 4) >= 0) {
                    $totalIn = bcadd($totalIn, $signed, 4);
                } else {
                    $totalOut = bcadd($totalOut, bcmul($signed, '-1', 4), 4);
                }

                $rows[] = [
                    'line_id' => (int) $line->line_id,
                    'entry_ulid' => (string) $line->entry_ulid,
                    'posted_at' => (string) $line->posted_at,
                    'source_type' => (string) $line->source_type,
                    'source_id' => $line->source_id ? (string) $line->source_id : null,
                    'is_reversal' => (bool) $line->is_reversal,
                    'direction' => (string) $line->direction,
                    'amount' => bcadd((string) $line->amount, '0', 4),
                    'signed_effect' => $signed,
                    'running_balance' => $running,
                    'description_ar' => (string) ($line->line_description ?: $line->entry_description),
                ];
            }

            $statements[$ccy] = [
                'currency' => $ccy,
                'opening_balance' => $openingBalance,
                'total_inflows' => $totalIn,
                'total_outflows' => $totalOut,
                'closing_balance' => $running,
                'entries_count' => count($rows),
                'items' => $rows,
            ];
        }

        ksort($statements);

        $payload = [
            'user_id' => $userId,
            'from' => $fromAt->toIso8601String(),
            'to' => $toAt->toIso8601String(),
            'basis' => 'ledger_entry_lines',
            'statements' => array_values($statements),
            'generated_at' => now()->toIso8601String(),
        ];

        if ($sealInVault && Schema::hasTable('archive_documents')) {
            $jsonBytes = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            $doc = $this->vault->depositContent(
                category: 'statement',
                titleAr: sprintf('كشف حساب تاريخي (%s إلى %s) — مستخدم #%d', $fromAt->toDateString(), $toAt->toDateString(), $userId),
                subjectType: 'user',
                subjectId: $userId,
                sourceType: 'historical_statement',
                sourceId: sprintf('%d:%s:%s:%s', $userId, $fromAt->format('Ymd'), $toAt->format('Ymd'), $currency ?: 'ALL'),
                rawBytes: $jsonBytes,
                mimeType: 'application/json',
                extension: 'json',
                confidentiality: 'confidential',
                issuedByUserId: $actorUserId,
            );
            $payload['vault_ulid'] = $doc->vault_ulid;
            $payload['vault_sha256'] = $doc->sha256_hash;
        }

        return $payload;
    }

    /**
     * بناء نقاط ارتكاز يومية موقّعة بـ HMAC-SHA256 في `archive_balance_snapshots` لتسريع آلة الزمن.
     */
    public function buildDailySnapshots(Carbon|string $date): int
    {
        $this->assertLedgerAvailable();
        if (! Schema::hasTable('archive_balance_snapshots')) {
            return 0;
        }

        $day = ($date instanceof Carbon ? $date->copy() : Carbon::parse($date))->toDateString();
        $dayEnd = $day . ' 23:59:59';

        $accounts = DB::table('ledger_accounts')
            ->get(['id', 'owner_user_id', 'normal_balance', 'currency']);

        $count = 0;

        foreach ($accounts as $acc) {
            $agg = DB::table('ledger_entry_lines as l')
                ->join('ledger_journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->where('l.account_id', $acc->id)
                ->whereIn('e.status', ['posted', 'reversed'])
                ->where('e.posted_at', '<=', $dayEnd)
                ->selectRaw("
                    COALESCE(SUM(CASE WHEN l.direction='debit' THEN l.amount ELSE 0 END), 0) AS debit_total,
                    COALESCE(SUM(CASE WHEN l.direction='credit' THEN l.amount ELSE 0 END), 0) AS credit_total,
                    MAX(l.id) AS last_line_id,
                    COUNT(l.id) AS lines_count
                ")
                ->first();

            $debit = (string) ($agg->debit_total ?? '0');
            $credit = (string) ($agg->credit_total ?? '0');
            $closing = $acc->normal_balance === 'debit'
                ? bcsub($debit, $credit, 4)
                : bcsub($credit, $debit, 4);
            $lastLineId = $agg->last_line_id !== null ? (int) $agg->last_line_id : null;
            $linesCount = (int) ($agg->lines_count ?? 0);

            $hash = $this->computeSnapshotHash(
                (int) $acc->id,
                $day,
                $closing,
                $lastLineId,
                $linesCount
            );

            ArchiveBalanceSnapshot::updateOrCreate(
                [
                    'ledger_account_id' => (int) $acc->id,
                    'snapshot_date' => $day,
                ],
                [
                    'owner_user_id' => $acc->owner_user_id !== null ? (int) $acc->owner_user_id : null,
                    'currency' => (string) ($acc->currency ?: Currencies::BASE),
                    'closing_balance' => $closing,
                    'last_entry_line_id' => $lastLineId,
                    'entries_count' => $linesCount,
                    'snapshot_hash' => $hash,
                ]
            );
            $count++;
        }

        return $count;
    }

    public function verifySnapshot(ArchiveBalanceSnapshot $snapshot): bool
    {
        $expected = $this->computeSnapshotHash(
            (int) $snapshot->ledger_account_id,
            $snapshot->snapshot_date->toDateString(),
            bcadd((string) $snapshot->closing_balance, '0', 4),
            $snapshot->last_entry_line_id,
            (int) $snapshot->entries_count
        );

        return hash_equals($expected, (string) $snapshot->snapshot_hash);
    }

    /**
     * @return array{balance:string,snapshot_date:?string}
     */
    private function accountBalanceAt(int $accountId, string $normalBalance, Carbon $targetAt): array
    {
        $baseBalance = '0.0000';
        $afterTimestamp = null;
        $usedSnapshotDate = null;

        if (Schema::hasTable('archive_balance_snapshots')) {
            $snap = ArchiveBalanceSnapshot::query()
                ->where('ledger_account_id', $accountId)
                ->where('snapshot_date', '<', $targetAt->toDateString())
                ->orderByDesc('snapshot_date')
                ->first();

            if ($snap !== null && $this->verifySnapshot($snap)) {
                $baseBalance = bcadd((string) $snap->closing_balance, '0', 4);
                $usedSnapshotDate = $snap->snapshot_date->toDateString();
                $afterTimestamp = $usedSnapshotDate . ' 23:59:59';
            }
        }

        $q = DB::table('ledger_entry_lines as l')
            ->join('ledger_journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.account_id', $accountId)
            ->whereIn('e.status', ['posted', 'reversed'])
            ->where('e.posted_at', '<=', $targetAt->format('Y-m-d H:i:s'));

        if ($afterTimestamp !== null) {
            $q->where('e.posted_at', '>', $afterTimestamp);
        }

        $agg = $q->selectRaw("
            COALESCE(SUM(CASE WHEN l.direction='debit' THEN l.amount ELSE 0 END), 0) AS debit_total,
            COALESCE(SUM(CASE WHEN l.direction='credit' THEN l.amount ELSE 0 END), 0) AS credit_total
        ")->first();

        $debit = (string) ($agg->debit_total ?? '0');
        $credit = (string) ($agg->credit_total ?? '0');
        $delta = $normalBalance === 'debit'
            ? bcsub($debit, $credit, 4)
            : bcsub($credit, $debit, 4);

        return [
            'balance' => bcadd($baseBalance, $delta, 4),
            'snapshot_date' => $usedSnapshotDate,
        ];
    }

    private function signedDelta(string $normalBalance, string $direction, string $amount): string
    {
        $normalized = bcadd($amount, '0', 4);
        $increases = ($normalBalance === 'debit' && $direction === 'debit')
            || ($normalBalance === 'credit' && $direction === 'credit');

        return $increases ? $normalized : bcmul($normalized, '-1', 4);
    }

    private function normalizeTimestamp(Carbon|string $input): Carbon
    {
        if ($input instanceof Carbon) {
            return $input->copy();
        }
        $raw = trim($input);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
            return Carbon::parse($raw)->endOfDay();
        }

        return Carbon::parse($raw);
    }

    private function computeSnapshotHash(
        int $accountId,
        string $date,
        string $closingBalance,
        ?int $lastLineId,
        int $entriesCount,
    ): string {
        $canonical = implode('|', [
            $accountId,
            $date,
            bcadd($closingBalance, '0', 4),
            $lastLineId ?? 'none',
            $entriesCount,
        ]);

        return hash_hmac('sha256', $canonical, (string) config('app.key'));
    }

    private function assertLedgerAvailable(): void
    {
        foreach (['ledger_accounts', 'ledger_journal_entries', 'ledger_entry_lines'] as $t) {
            if (! Schema::hasTable($t)) {
                throw new DomainException("VAULT_LEDGER_UNAVAILABLE: جدول الدفتر ({$t}) غير متاح.");
            }
        }
    }
}
