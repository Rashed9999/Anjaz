<?php

namespace App\Services\Vault;

use App\Models\Vault\ArchiveBalanceSnapshot;
use App\Models\Vault\ArchiveDocument;
use App\Models\Vault\ArchiveIntegrityRun;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * AMIAL-VAULT-INTEGRITY-001 — فحص سلامة السجلات والأدلة الرقمية في الأرشيف.
 *
 * يفحص أربعة محاور مستقلة دون تعديل أي رصيد أو قيد:
 * 1) `audit_chain`         : سلامة سلسلة بصمات قرارات التدقيق (`amial:audit-verify`).
 * 2) `ledger_zero_sum`     : توازن المدين والدائن لكل قيد ولكل عملة بدقة 0.0001.
 * 3) `vault_hashes`        : تطابق بصمة SHA-256 وحجم كل وثيقة على القرص مع سجل الخزنة.
 * 4) `time_machine_parity` : سلامة تواقيع HMAC لنقاط ارتكاز آلة الزمن المالية.
 */
class VaultIntegrityService
{
    public function __construct(
        private readonly DigitalVaultService $vault,
        private readonly FinancialTimeMachineService $timeMachine,
    ) {}

    public function run(string $scope = 'full', ?int $triggeredByUserId = null): ArchiveIntegrityRun
    {
        $normalizedScope = in_array($scope, ['full', 'audit_chain', 'ledger_zero_sum', 'vault_hashes', 'time_machine_parity'], true)
            ? $scope
            : 'full';

        $record = ArchiveIntegrityRun::create([
            'run_ulid' => (string) Str::ulid(),
            'scope' => $normalizedScope,
            'status' => 'running',
            'triggered_by_user_id' => $triggeredByUserId,
            'started_at' => now(),
        ]);

        $checked = 0;
        $mismatches = 0;
        $findings = [];

        if (in_array($normalizedScope, ['full', 'audit_chain'], true)) {
            $auditRes = $this->checkAuditChain();
            $checked += $auditRes['checked'];
            $mismatches += $auditRes['mismatches'];
            if ($auditRes['findings'] !== []) {
                $findings['audit_chain'] = $auditRes['findings'];
            }
        }

        if (in_array($normalizedScope, ['full', 'ledger_zero_sum'], true)) {
            $ledgerRes = $this->checkLedgerZeroSum();
            $checked += $ledgerRes['checked'];
            $mismatches += $ledgerRes['mismatches'];
            if ($ledgerRes['findings'] !== []) {
                $findings['ledger_zero_sum'] = $ledgerRes['findings'];
            }
        }

        if (in_array($normalizedScope, ['full', 'vault_hashes'], true)) {
            $vaultRes = $this->checkVaultDocuments();
            $checked += $vaultRes['checked'];
            $mismatches += $vaultRes['mismatches'];
            if ($vaultRes['findings'] !== []) {
                $findings['vault_hashes'] = $vaultRes['findings'];
            }
        }

        if (in_array($normalizedScope, ['full', 'time_machine_parity'], true)) {
            $snapRes = $this->checkBalanceSnapshots();
            $checked += $snapRes['checked'];
            $mismatches += $snapRes['mismatches'];
            if ($snapRes['findings'] !== []) {
                $findings['time_machine_parity'] = $snapRes['findings'];
            }
        }

        $manifestPayload = json_encode([
            'run_ulid' => $record->run_ulid,
            'scope' => $normalizedScope,
            'checked' => $checked,
            'mismatches' => $mismatches,
            'findings' => $findings,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $record->update([
            'status' => $mismatches === 0 ? 'passed' : 'diverged',
            'checked_count' => $checked,
            'mismatch_count' => $mismatches,
            'manifest_sha256' => hash('sha256', $manifestPayload),
            'findings' => $findings ?: null,
            'completed_at' => now(),
        ]);

        return $record->fresh();
    }

    /** @return array{checked:int,mismatches:int,findings:list<string>} */
    private function checkAuditChain(): array
    {
        if (! Schema::hasTable('audit_decisions')) {
            return ['checked' => 0, 'mismatches' => 0, 'findings' => []];
        }

        $total = (int) DB::table('audit_decisions')->whereNotNull('entry_hash')->count();
        $exitCode = Artisan::call('amial:audit-verify', ['--last' => 500]);

        return [
            'checked' => min($total, 500),
            'mismatches' => $exitCode === 0 ? 0 : 1,
            'findings' => $exitCode === 0 ? [] : ['AUDIT_CHAIN_BROKEN_EXIT_' . $exitCode],
        ];
    }

    /** @return array{checked:int,mismatches:int,findings:list<array<string,mixed>>} */
    private function checkLedgerZeroSum(): array
    {
        if (! Schema::hasTable('ledger_journal_entries') || ! Schema::hasTable('ledger_entry_lines')) {
            return ['checked' => 0, 'mismatches' => 0, 'findings' => []];
        }

        $checked = (int) DB::table('ledger_journal_entries')->count();
        $findings = [];

        $unbalancedEntries = DB::table('ledger_entry_lines as l')
            ->join('ledger_journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->groupBy('e.id', 'e.entry_ulid')
            ->selectRaw("
                e.id,
                e.entry_ulid,
                COALESCE(SUM(CASE WHEN l.direction='debit' THEN l.amount ELSE 0 END), 0) AS d,
                COALESCE(SUM(CASE WHEN l.direction='credit' THEN l.amount ELSE 0 END), 0) AS c
            ")
            ->havingRaw('d != c')
            ->limit(50)
            ->get();

        foreach ($unbalancedEntries as $row) {
            $findings[] = [
                'type' => 'UNBALANCED_JOURNAL_ENTRY',
                'entry_ulid' => (string) $row->entry_ulid,
                'debit' => bcadd((string) $row->d, '0', 4),
                'credit' => bcadd((string) $row->c, '0', 4),
            ];
        }

        if (Schema::hasTable('ledger_accounts')) {
            $byCurrency = DB::table('ledger_entry_lines as l')
                ->join('ledger_accounts as a', 'a.id', '=', 'l.account_id')
                ->groupBy('a.currency')
                ->selectRaw("
                    a.currency,
                    COALESCE(SUM(CASE WHEN l.direction='debit' THEN l.amount ELSE 0 END), 0) AS d,
                    COALESCE(SUM(CASE WHEN l.direction='credit' THEN l.amount ELSE 0 END), 0) AS c
                ")
                ->get();

            foreach ($byCurrency as $ccyRow) {
                if (bccomp((string) $ccyRow->d, (string) $ccyRow->c, 4) !== 0) {
                    $findings[] = [
                        'type' => 'CURRENCY_TRIAL_BALANCE_MISMATCH',
                        'currency' => (string) $ccyRow->currency,
                        'debit' => bcadd((string) $ccyRow->d, '0', 4),
                        'credit' => bcadd((string) $ccyRow->c, '0', 4),
                    ];
                }
            }
        }

        return [
            'checked' => $checked,
            'mismatches' => count($findings),
            'findings' => $findings,
        ];
    }

    /** @return array{checked:int,mismatches:int,findings:list<array<string,mixed>>} */
    private function checkVaultDocuments(): array
    {
        if (! Schema::hasTable('archive_documents')) {
            return ['checked' => 0, 'mismatches' => 0, 'findings' => []];
        }

        $checked = 0;
        $findings = [];

        foreach (ArchiveDocument::query()->orderBy('id')->cursor() as $doc) {
            $checked++;
            $res = $this->vault->verifyIntegrity($doc);
            if (! $res['valid']) {
                $findings[] = [
                    'vault_ulid' => $doc->vault_ulid,
                    'reason' => $res['reason'],
                    'expected_sha256' => $res['expected_sha256'],
                    'actual_sha256' => $res['actual_sha256'],
                ];
            }
        }

        return [
            'checked' => $checked,
            'mismatches' => count($findings),
            'findings' => $findings,
        ];
    }

    /** @return array{checked:int,mismatches:int,findings:list<array<string,mixed>>} */
    private function checkBalanceSnapshots(): array
    {
        if (! Schema::hasTable('archive_balance_snapshots')) {
            return ['checked' => 0, 'mismatches' => 0, 'findings' => []];
        }

        $checked = 0;
        $findings = [];

        foreach (ArchiveBalanceSnapshot::query()->orderBy('id')->cursor() as $snap) {
            $checked++;
            if (! $this->timeMachine->verifySnapshot($snap)) {
                $findings[] = [
                    'snapshot_id' => $snap->id,
                    'ledger_account_id' => $snap->ledger_account_id,
                    'snapshot_date' => $snap->snapshot_date?->toDateString(),
                    'reason' => 'SNAPSHOT_HMAC_MISMATCH',
                ];
            }
        }

        return [
            'checked' => $checked,
            'mismatches' => count($findings),
            'findings' => $findings,
        ];
    }
}
