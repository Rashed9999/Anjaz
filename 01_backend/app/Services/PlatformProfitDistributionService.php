<?php

namespace App\Services;

use App\CentralLogics\Helpers;
use App\Models\ApprovalRequest;
use App\Models\EMoney;
use App\Models\PlatformFeeEntry;
use App\Models\Ledger\LedgerAccount;
use App\Models\Ledger\LedgerJournalEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use DomainException;

/**
 * Conservative YER-only distribution workflow. An approved allocation creates
 * a payable, not a cash transfer. Payment confirmation records independently
 * verified external settlement; it never calls a bank or sends cash.
 */
class PlatformProfitDistributionService
{
    public const ALLOCATE = 'profit_distribution';
    public const PAID = 'profit_distribution_paid';
    private const EQUITY = 'PLATFORM_PROFIT_DISTRIBUTIONS';
    private const PAYABLE = 'PLATFORM_PROFIT_PAYABLE';
    private const CASH = ['TREASURY_CASH_RESERVE', 'TREASURY_BANK'];

    public function __construct(private readonly LedgerService $ledger) {}

    public function settings(): \App\Services\Treasury\ProfitDistributionSettings
    {
        return app(\App\Services\Treasury\ProfitDistributionSettings::class);
    }

    /** اللوحةُ تقرأ هذا لعرض «ما ينقص» بدل رسالةِ خطأٍ غامضة. */
    public function readiness(): array
    {
        return $this->settings()->readiness();
    }

    public function assessment(): array
    {
        return $this->assess(LedgerAccount::where('currency', 'YER')->orderBy('id')->get());
    }

    private function assess($accounts): array
    {
        $rows = DB::table('ledger_entry_lines as l')
            ->join('ledger_journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->whereIn('j.status', ['posted', 'reversed'])
            ->whereIn('l.account_id', $accounts->pluck('id'))
            ->groupBy('l.account_id')
            ->selectRaw("l.account_id, SUM(CASE WHEN l.direction = 'debit' THEN l.amount ELSE -l.amount END) AS dr")
            ->get()->keyBy('account_id');

        $cash = $liabilities = $earnings = $fee = $distributed = $payable = $trial = '0.0000';
        $reasons = [];
        foreach ($accounts as $account) {
            $dr = MoneyService::normalize((string) ($rows[$account->id]->dr ?? '0'));
            $balance = $account->normal_balance === 'debit' ? $dr : MoneyService::sub('0', $dr);
            $trial = MoneyService::add($trial, $dr);
            if (MoneyService::compare($balance, (string) $account->current_balance) !== 0) {
                $reasons[] = 'LEDGER_CACHE_MISMATCH';
            }
            if (in_array($account->account_type, ['asset', 'liability'], true)
                && MoneyService::compare($balance, '0') < 0) {
                $reasons[] = 'NEGATIVE_ASSET_OR_LIABILITY';
            }
            if (in_array($account->account_code, self::CASH, true) && $account->account_type === 'asset' && $account->normal_balance === 'debit') {
                $cash = MoneyService::add($cash, $balance);
            }
            if ($account->account_type === 'liability') {
                $liabilities = MoneyService::add($liabilities, $balance);
            }
            if ($account->account_type === 'revenue') {
                $earnings = MoneyService::sub($earnings, $dr);
            } elseif ($account->account_type === 'expense') {
                $earnings = MoneyService::sub($earnings, $dr);
            }
            if ($account->account_code === 'PLATFORM_FEE') $fee = $balance;
            if ($account->account_code === self::EQUITY) $distributed = $dr;
            if ($account->account_code === self::PAYABLE) $payable = $balance;
        }

        // A balanced ledger alone does not prove wallet coverage if a legacy
        // path modified an operational wallet without a journal entry.
        $walletAccounts = $accounts->filter(fn ($a) => str_starts_with($a->account_code, 'USER_WALLET_'))
            ->keyBy('account_code');
        $wallets = EMoney::query()->get(['user_id', 'current_balance']);
        foreach ($wallets as $wallet) {
            $code = 'USER_WALLET_'.$wallet->user_id;
            $account = $walletAccounts->get($code);
            if (MoneyService::compare((string) $wallet->current_balance, (string) ($account?->current_balance ?? '0')) !== 0) {
                $reasons[] = 'OPERATIONAL_WALLET_MISMATCH';
            }
        }
        $walletIds = $wallets->pluck('user_id')->map(fn ($id) => (int) $id)->flip();
        foreach ($walletAccounts as $account) {
            if (!$walletIds->has((int) $account->owner_user_id)
                && MoneyService::compare((string) $account->current_balance, '0') !== 0) {
                $reasons[] = 'OPERATIONAL_WALLET_MISMATCH';
            }
        }
        $unbalanced = DB::table('ledger_entry_lines as l')
            ->join('ledger_journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->where('j.currency', 'YER')->whereIn('j.status', ['posted', 'reversed'])
            ->select('j.id')
            ->groupBy('j.id')
            ->havingRaw("SUM(CASE WHEN l.direction = 'debit' THEN l.amount ELSE -l.amount END) <> 0")
            ->exists();
        if ($unbalanced) $reasons[] = 'UNBALANCED_JOURNAL';

        $fees = app(FeeProfitReportService::class)->lifetimeNet();
        $register = PlatformFeeEntry::query()->where('admin_user_id', (int) Helpers::get_admin_id())
            ->selectRaw('COALESCE(SUM(amount),0) AS total')
            ->selectRaw('COALESCE(SUM(CASE WHEN reconciled = 1 THEN amount ELSE 0 END),0) AS settled')
            ->first();
        if (MoneyService::compare((string) $register->total, $fees['total']) !== 0
            || MoneyService::compare((string) $register->settled, $fees['reconciled']) !== 0) {
            $reasons[] = 'FEE_REGISTER_MISMATCH';
        }
        $gap = MoneyService::sub($fees['total'], $fee);
        if (MoneyService::compare($gap, '0') !== 0) $reasons[] = 'FEE_LEDGER_MISMATCH';
        if (MoneyService::compare($trial, '0') !== 0) $reasons[] = 'TRIAL_BALANCE_MISMATCH';
        if (MoneyService::compare($distributed, '0') < 0
            || MoneyService::compare($payable, '0') < 0
            || MoneyService::compare($payable, $distributed) > 0) $reasons[] = 'DISTRIBUTION_LEDGER_MISMATCH';

        // AMIAL-OWNER-CONTROL-360 — الإعدادُ من اللوحة أولًا (operational_settings)
        // ثم من config كخلفيّةٍ متوافقة. فلا يبقى «مفتاحٌ بيئيّ يمنع الزرّ».
        $policy = $this->settings()->current();
        $buffer = $policy['reserve'];
        $reserve = preg_match('/^\d{1,16}(\.\d{1,4})?$/', (string) $buffer)
            ? MoneyService::normalize((string) $buffer) : null;
        if ($reserve === null || MoneyService::compare($reserve, '0') <= 0) $reasons[] = 'RESERVE_NOT_CONFIGURED';
        if ($policy['beneficiary'] === '') $reasons[] = 'BENEFICIARY_NOT_CONFIGURED';
        $surplus = MoneyService::sub($cash, $liabilities);
        $available = '0.0000';
        if (!$reasons) {
            $available = MoneyService::sub($fees['reconciled'], $distributed);
            foreach ([MoneyService::sub($earnings, $distributed), MoneyService::sub($surplus, $reserve)] as $cap) {
                if (MoneyService::compare($cap, $available) < 0) $available = $cap;
            }
            if (MoneyService::compare($available, '0') < 0) $available = '0.0000';
        }

        return [
            'currency' => 'YER', 'fee_ledger' => $fee, 'fee_register' => $fees['total'],
            'fee_gap' => $gap, 'settled_fees' => $fees['reconciled'], 'pending_fees' => $fees['pending'],
            'net_earnings' => $earnings, 'cash' => $cash, 'liabilities' => $liabilities,
            'surplus' => $surplus, 'reserve' => $reserve, 'distributed' => $distributed,
            'payable' => $payable, 'available' => $available,
            'blockers' => array_values(array_unique($reasons)),
            'enabled' => $policy['enabled'],
            'policy_source' => $policy['source'],
            'policy_revision' => $policy['revision'],
        ];
    }

    private function assertActor(User $actor, bool $checker = false, bool $requireEnabled = true): void
    {
        $fresh = User::find($actor->id);
        if (!$fresh || (int) $fresh->type !== ADMIN_TYPE || !(int) $fresh->is_active
            || !$fresh->hasPlatformPermission('platform.treasury.issue')
            || ($checker && !$fresh->hasPlatformPermission('platform.approvals.decide'))) {
            throw new DomainException('PROFIT_PERMISSION_DENIED');
        }
        if ($requireEnabled && ! $this->settings()->current()['enabled']) {
            throw new DomainException(
                'PROFIT_DISTRIBUTION_DISABLED: توزيعُ الأرباح غيرُ مُفعَّل. افتح «أرباح المنصة» وفعّله '
                .'بعد ضبط المستفيد والاحتياطي الأدنى — لا مفتاحَ بيئةٍ مطلوبٌ الآن.'
            );
        }
    }

    public function requestAllocation(User $maker, string $amount, string $reason, string $reference): ApprovalRequest
    {
        $this->assertActor($maker);
        $amount = MoneyService::normalize($amount);
        $reference = trim($reference);
        if (!MoneyService::isPositive($amount) || $reference === '' || trim($reason) === '') {
            throw new DomainException('PROFIT_INVALID_REQUEST');
        }
        $position = $this->assessment();
        if ($position['blockers'] || MoneyService::compare($amount, $position['available']) > 0) {
            throw new DomainException('PROFIT_INSUFFICIENT_AVAILABLE');
        }
        return app(ApprovalService::class)->submit($maker, self::ALLOCATE, (int) Helpers::get_admin_id(), $reason, [
            'amount' => $amount, 'reference' => $reference, 'currency' => 'YER',
            'beneficiary' => $this->beneficiary(),
            'preview' => ['debit' => self::EQUITY, 'credit' => self::PAYABLE, 'amount' => $amount],
        ]);
    }

    public function requestPaymentRecord(User $maker, int $allocationId, string $cashAccount, string $proof, string $reason): ApprovalRequest
    {
        // Disabling new profit allocations must not strand an already approved payable.
        $this->assertActor($maker, false, false);
        $allocation = ApprovalRequest::whereKey($allocationId)->where('action_type', self::ALLOCATE)
            ->where('status', 'approved')->firstOrFail();
        $settings = $this->settings()->current();
        if (($settings['beneficiary'] ?? '') === ''
            || ($allocation->payload['beneficiary'] ?? null) !== $settings['beneficiary']) {
            throw new DomainException('PROFIT_BENEFICIARY_NOT_CONFIGURED');
        }
        if (MoneyService::compare((string) ($settings['reserve'] ?? '0'), '0') <= 0) {
            throw new DomainException('PROFIT_RESERVE_NOT_CONFIGURED');
        }
        if (!in_array($cashAccount, self::CASH, true) || trim($proof) === '' || trim($reason) === '') {
            throw new DomainException('PROFIT_INVALID_PAYMENT_PROOF');
        }
        return app(ApprovalService::class)->submit($maker, self::PAID, (int) Helpers::get_admin_id(), $reason, [
            'allocation_id' => $allocationId, 'cash_account' => $cashAccount, 'proof' => trim($proof),
            'amount' => (string) $allocation->payload['amount'], 'currency' => 'YER',
            'beneficiary' => $allocation->payload['beneficiary'],
            'preview' => ['debit' => self::PAYABLE, 'credit' => $cashAccount, 'amount' => $allocation->payload['amount']],
        ]);
    }

    private function beneficiary(): string
    {
        $beneficiary = $this->settings()->current()['beneficiary'];
        if ($beneficiary === '') {
            throw new DomainException(
                'PROFIT_BENEFICIARY_NOT_CONFIGURED: لم يُضبط مرجعُ المستفيد. اضبطه من «أرباح المنصة».'
            );
        }
        return $beneficiary;
    }

    /** Called only inside ApprovalService's locked approval transaction. */
    public function execute(
        ApprovalRequest $request,
        User $checker,
        bool $ownerSoloApproval = false,
        ?string $ownerProof = null,
        ?string $ownerReason = null,
        ?array $ownerContext = null
    ): void {
        $requireEnabled = $request->action_type === self::ALLOCATE;
        $this->assertActor($checker, true, $requireEnabled);
        $maker = User::findOrFail($request->maker_admin_id);
        $this->assertActor($maker, false, $requireEnabled);

        $ownerSolo = $ownerSoloApproval
            && $checker->isPlatformOwner()
            && app(OwnerGovernanceService::class)->state(true)['mode'] === 'solo';
        if ($ownerSoloApproval && (
            !$ownerSolo
            || !OwnerActionPolicy::supportsGuardedSoloApproval((string) $request->action_type)
            || $ownerProof === null
            || $ownerReason === null
            || $ownerContext === null
        )) {
            throw new DomainException('PROFIT_OWNER_SOLO_FORBIDDEN');
        }
        if ($ownerSoloApproval) {
            app(OwnerDirectiveService::class)->assertProfitDistributionApprovalCurrent(
                $checker, $request, $ownerReason, $ownerProof, $ownerContext
            );
        }

        if (!DB::transactionLevel() || $request->status !== 'pending'
            || ((int) $request->maker_admin_id === (int) $checker->id
                && (!$ownerSolo || !$maker->isPlatformOwner()))
            || (int) $request->subject_user_id !== (int) Helpers::get_admin_id()
            || ($request->expires_at && $request->expires_at->isPast())) {
            throw new DomainException('PROFIT_APPROVAL_REQUIRED');
        }
        // Use only the persisted, locked approval, never caller-supplied model attributes.
        $persisted = ApprovalRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
        if ($persisted->status !== 'pending' || $persisted->action_type !== $request->action_type
            || (int) $persisted->maker_admin_id !== (int) $request->maker_admin_id
            || (int) $persisted->subject_user_id !== (int) $request->subject_user_id
            || $persisted->payload !== $request->payload
            || ($persisted->expires_at && $persisted->expires_at->isPast())) {
            throw new DomainException('PROFIT_APPROVAL_REQUIRED');
        }
        $payload = $persisted->payload ?? [];
        $amount = MoneyService::normalize((string) ($payload['amount'] ?? '0'));
        if (!MoneyService::isPositive($amount) || ($payload['currency'] ?? null) !== 'YER'
            || ($payload['beneficiary'] ?? null) !== $this->beneficiary()) {
            throw new DomainException('PROFIT_INVALID_REQUEST');
        }

        // Create control accounts, then lock the base-currency ledger in a
        // consistent order. No customer or agent wallet is credited/debited.
        // Serialize distribution with the fee reconciliation wallet update.
        EMoney::where('user_id', (int) Helpers::get_admin_id())->lockForUpdate()->firstOrFail();
        $this->ledger->getOrCreateSystemAccount(self::EQUITY, 'equity', 'توزيعات أرباح المنصة', 'credit');
        $this->ledger->getOrCreateSystemAccount(self::PAYABLE, 'liability', 'أرباح معتمدة مستحقة للمالك', 'credit');
        $accounts = LedgerAccount::where('currency', 'YER')->orderBy('id')->lockForUpdate()->get();
        $position = $this->assess($accounts);
        if ($position['blockers']) throw new DomainException('PROFIT_RECONCILIATION_REQUIRED');

        if ($request->action_type === self::ALLOCATE) {
            $reference = trim((string) ($payload['reference'] ?? ''));
            if ($reference === '' || MoneyService::compare($amount, $position['available']) > 0) {
                throw new DomainException('PROFIT_INSUFFICIENT_AVAILABLE');
            }
            $key = 'profit-allocate:'.hash('sha256', strtoupper($reference));
            if (LedgerJournalEntry::where('idempotency_key', $key)->lockForUpdate()->exists()) {
                throw new DomainException('PROFIT_DUPLICATE_REFERENCE');
            }
            $debit = self::EQUITY;
            $credit = self::PAYABLE;
        } elseif ($request->action_type === self::PAID) {
            $allocationId = (int) ($payload['allocation_id'] ?? 0);
            $allocation = ApprovalRequest::whereKey($allocationId)->where('action_type', self::ALLOCATE)
                ->where('status', 'approved')->lockForUpdate()->first();
            $credit = (string) ($payload['cash_account'] ?? '');
            $proof = trim((string) ($payload['proof'] ?? ''));
            if (!$allocation || !in_array($credit, self::CASH, true) || $proof === ''
                || ($allocation->payload['beneficiary'] ?? null) !== $payload['beneficiary']
                || MoneyService::compare($amount, (string) $allocation->payload['amount']) !== 0) {
                throw new DomainException('PROFIT_INVALID_PAYMENT_PROOF');
            }
            $allocationEntry = LedgerJournalEntry::where('source_type', self::ALLOCATE)
                ->where('source_id', (string) $allocationId)->where('status', 'posted')->lockForUpdate()->first();
            $key = 'profit-paid:'.hash('sha256', strtoupper($proof));
            if (!$allocationEntry || LedgerJournalEntry::where('source_type', self::PAID)
                ->where('source_id', (string) $allocationId)->lockForUpdate()->exists()
                || LedgerJournalEntry::where('idempotency_key', $key)->lockForUpdate()->exists()) {
                throw new DomainException('PROFIT_DUPLICATE_OR_MISSING_ALLOCATION');
            }
            $cashAccount = $accounts->firstWhere('account_code', $credit);
            if (MoneyService::compare($position['reserve'], '0') <= 0
                || !$cashAccount || $cashAccount->account_type !== 'asset'
                || MoneyService::compare((string) $cashAccount->current_balance, $amount) < 0
                || MoneyService::compare($position['payable'], $amount) < 0
                || MoneyService::compare($position['surplus'], $position['reserve']) < 0) {
                throw new DomainException('PROFIT_INSUFFICIENT_CASH');
            }
            $debit = self::PAYABLE;
        } else {
            throw new DomainException('PROFIT_INVALID_ACTION');
        }

        $entry = $this->ledger->post(
            sourceType: $request->action_type,
            sourceId: (string) ($request->action_type === self::PAID ? $allocationId : $request->id),
            description: $request->action_type === self::PAID ? 'إثبات صرف أرباح خارجي موثق' : 'اعتماد توزيع أرباح',
            lines: [
                ['account' => $debit, 'direction' => 'debit', 'amount' => $amount],
                ['account' => $credit, 'direction' => 'credit', 'amount' => $amount],
            ],
            idempotencyKey: $key, createdByUserId: (int) $checker->id,
            metadata: ['approval_request_id' => $request->id, 'maker_admin_id' => $maker->id,
                'beneficiary' => $payload['beneficiary'], 'reference' => $payload['reference'] ?? $payload['proof'] ?? null],
        );

        app(AuditService::class)->recordCritical([
            'actor_type' => 'admin', 'actor_user_id' => $checker->id,
            'subject_type' => 'approval_request', 'subject_id' => (string) $request->id,
            'action' => 'APPROVAL_GRANTED', 'decision_code' => strtoupper($request->action_type),
            'reason' => (string) $request->reason, 'severity' => 'critical',
            'context' => ['ledger_entry_ulid' => $entry->entry_ulid, 'amount' => $amount,
                'currency' => 'YER', 'maker_admin_id' => $maker->id],
        ]);

        $request->payload = array_merge($payload, ['ledger_entry_ulid' => $entry->entry_ulid]);
        $request->save();
    }
}
