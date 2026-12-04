<?php

namespace App\Services\Vault;

use App\Models\User;
use App\Services\PiiAccessAuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-VAULT-SEARCH-001 — البحث الموحّد وملف العميل/الوكيل الشامل وسجل الحسابات المغلقة.
 *
 * يقرأ من المصادر الأصلية دون نسخ البيانات الشخصية، ويطبّق إخفاء PII تلقائياً
 * ما لم يحمل الموظف صلاحية `platform.customers.pii.reveal`.
 */
class VaultArchiveSearchService
{
    public function __construct(
        private readonly PiiAccessAuditService $piiAudit,
    ) {}

    /** @return array<string,mixed> */
    public function dashboardMetrics(): array
    {
        return [
            'sealed_documents' => Schema::hasTable('archive_documents')
                ? (int) DB::table('archive_documents')->count() : 0,
            'active_legal_holds' => Schema::hasTable('archive_legal_holds')
                ? (int) DB::table('archive_legal_holds')->where('status', 'active')->count() : 0,
            'pending_legal_holds' => Schema::hasTable('archive_legal_holds')
                ? (int) DB::table('archive_legal_holds')->where('status', 'pending_approval')->count() : 0,
            'balance_snapshots' => Schema::hasTable('archive_balance_snapshots')
                ? (int) DB::table('archive_balance_snapshots')->count() : 0,
            'closed_accounts' => Schema::hasColumn('users', 'lifecycle_state')
                ? (int) DB::table('users')->where('lifecycle_state', 'closed')->count() : 0,
            'journal_entries' => Schema::hasTable('ledger_journal_entries')
                ? (int) DB::table('ledger_journal_entries')->count() : 0,
            'latest_integrity_run' => Schema::hasTable('archive_integrity_runs')
                ? DB::table('archive_integrity_runs')->orderByDesc('id')->first() : null,
            'retention_policies' => Schema::hasTable('archive_retention_policies')
                ? DB::table('archive_retention_policies')->where('is_active', true)->orderBy('id')->get()->all() : [],
        ];
    }

    /** @return array<string,mixed> */
    public function unifiedSearch(string $query, User $actor): array
    {
        $q = trim($query);
        if ($q === '') {
            return ['query' => '', 'accounts' => [], 'transactions' => [], 'journal_entries' => [], 'receipts' => [], 'documents' => []];
        }

        $revealPii = $actor->hasPlatformPermission('platform.customers.pii.reveal');

        $this->piiAudit->logAccess(
            actorUserId: (int) $actor->id,
            subjectType: 'vault_search',
            subjectId: 0,
            fieldName: 'vault:search',
            accessType: 'search',
            accessReason: 'بحث موحّد في الأرشيف المصرفي',
            requireRecorded: true,
        );

        // 1) الحسابات (العملاء والوكلاء فقط — التجار خارج نطاق المرحلة الحالية)
        $accounts = [];
        if (Schema::hasTable('users')) {
            $uq = DB::table('users')
                ->whereIn('type', [CUSTOMER_TYPE, AGENT_TYPE])
                ->where(function ($sub) use ($q): void {
                    if (ctype_digit($q)) {
                        $sub->orWhere('id', (int) $q);
                    }
                    $sub->orWhere('phone', 'like', '%' . $q . '%');
                    if (Schema::hasColumn('users', 'account_number')) {
                        $sub->orWhere('account_number', $q);
                    }
                })
                ->limit(15)
                ->get();

            foreach ($uq as $u) {
                $accounts[] = [
                    'id' => (int) $u->id,
                    'type_label' => (int) $u->type === AGENT_TYPE ? 'وكيل' : 'عميل',
                    'name' => trim(((string) ($u->f_name ?? '')) . ' ' . ((string) ($u->l_name ?? ''))) ?: '—',
                    'phone' => $revealPii ? (string) ($u->phone ?? '—') : $this->maskPhone($u->phone ?? null),
                    'account_number' => (string) ($u->account_number ?? '—'),
                    'lifecycle_state' => (string) ($u->lifecycle_state ?? 'active'),
                ];
            }
        }

        // 2) المعاملات
        $transactions = Schema::hasTable('transactions')
            ? DB::table('transactions')
                ->where('transaction_id', $q)
                ->limit(15)
                ->get(['id', 'transaction_id', 'transaction_type', 'user_id', 'debit', 'credit', 'created_at'])
                ->all()
            : [];

        // 3) القيود المحاسبية
        $journalEntries = Schema::hasTable('ledger_journal_entries')
            ? DB::table('ledger_journal_entries')
                ->where('entry_ulid', $q)
                ->orWhere('source_id', $q)
                ->limit(15)
                ->get(['id', 'entry_ulid', 'source_type', 'source_id', 'total_amount', 'status', 'posted_at'])
                ->all()
            : [];

        // 4) الإيصالات
        $receipts = Schema::hasTable('receipts')
            ? DB::table('receipts')
                ->where('receipt_number', $q)
                ->orWhere('verification_code', $q)
                ->orWhere('reference_transaction_id', $q)
                ->limit(15)
                ->get(['id', 'receipt_number', 'receipt_type', 'user_id', 'amount', 'fee', 'status', 'issued_at'])
                ->all()
            : [];

        // 5) وثائق الخزنة الرقمية
        $documents = Schema::hasTable('archive_documents')
            ? DB::table('archive_documents')
                ->where('vault_ulid', $q)
                ->orWhere('sha256_hash', $q)
                ->orWhere('title_ar', 'like', '%' . $q . '%')
                ->limit(15)
                ->get(['id', 'vault_ulid', 'document_category', 'title_ar', 'version', 'sha256_hash', 'retain_until', 'issued_at'])
                ->all()
            : [];

        return [
            'query' => $q,
            'accounts' => $accounts,
            'transactions' => $transactions,
            'journal_entries' => $journalEntries,
            'receipts' => $receipts,
            'documents' => $documents,
        ];
    }

    /**
     * أرشيف الوكيل (ملف الوكيل + الورديات + الحركات النقدية + التسويات).
     *
     * @return array<string,mixed>|null
     */
    public function agentArchiveSummary(int $agentUserId): ?array
    {
        $agent = DB::table('users')
            ->where('id', $agentUserId)
            ->where('type', AGENT_TYPE)
            ->first();

        if (! $agent) {
            return null;
        }

        $profile = Schema::hasTable('agent_profiles')
            ? DB::table('agent_profiles')->where('user_id', $agentUserId)->first()
            : null;

        $shiftsCount = Schema::hasTable('agent_shifts') && Schema::hasColumn('agent_shifts', 'agent_user_id')
            ? (int) DB::table('agent_shifts')->where('agent_user_id', $agentUserId)->count()
            : 0;

        $settlements = Schema::hasTable('agent_daily_settlements') && Schema::hasColumn('agent_daily_settlements', 'agent_user_id')
            ? DB::table('agent_daily_settlements')
                ->where('agent_user_id', $agentUserId)
                ->orderByDesc('id')
                ->limit(10)
                ->get()
                ->all()
            : [];

        $documents = Schema::hasTable('archive_documents')
            ? DB::table('archive_documents')
                ->whereIn('subject_type', ['agent', 'user'])
                ->where('subject_id', (string) $agentUserId)
                ->orderByDesc('id')
                ->limit(20)
                ->get()
                ->all()
            : [];

        return [
            'agent_user_id' => $agentUserId,
            'name' => trim(((string) ($agent->f_name ?? '')) . ' ' . ((string) ($agent->l_name ?? ''))) ?: '—',
            'profile' => $profile,
            'shifts_count' => $shiftsCount,
            'recent_settlements' => $settlements,
            'vault_documents' => $documents,
        ];
    }

    /** @return list<object> */
    public function closedAccountsList(int $limit = 25): array
    {
        if (! Schema::hasColumn('users', 'lifecycle_state')) {
            return [];
        }

        return DB::table('users')
            ->where('lifecycle_state', 'closed')
            ->whereIn('type', [CUSTOMER_TYPE, AGENT_TYPE])
            ->orderByDesc('lifecycle_changed_at')
            ->limit($limit)
            ->get(['id', 'f_name', 'l_name', 'type', 'lifecycle_changed_at', 'lifecycle_reason'])
            ->all();
    }

    private function maskPhone(?string $phone): string
    {
        $val = trim((string) $phone);
        if ($val === '' || mb_strlen($val) < 5) {
            return '—';
        }

        return mb_substr($val, 0, 3) . '••••' . mb_substr($val, -2);
    }
}
