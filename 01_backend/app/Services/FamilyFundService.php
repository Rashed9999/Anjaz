<?php

namespace App\Services;

use App\Models\FamilyFund;
use App\Models\FamilyFundMember;
use App\Models\FamilyFundTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * AMIAL-FUND-FAMILY-001 (v0.9-B)
 *
 * إدارة الصناديق العائلية / المشتركة.
 *
 * **مبادئ التصميم (قسم 18 من الوثيقة):**
 *   - رصيد الصندوق مستقل عن محافظ الأعضاء
 *   - حركات الصندوق append-only مع balance_before/balance_after
 *   - مساهمة عضو = تحويل من محفظته إلى الصندوق (DB transaction واحد)
 *   - الصرف يحتاج موافقة owner (configurable)
 *   - يلزم محل إقامة موثق؛ الصندوق حركة دفتر داخلية لا خدمة نقدية
 *   - إيصال PDF لكل مساهمة/صرف عبر ReceiptService
 */
class FamilyFundService
{
    // AMIAL-LEDGER-FAMILYFUND-001 — الحوضُ يدخل الدفتر. التفصيلُ فوق
    // `PostsToLedger::ledgerFamilyFundContribution`.
    use \App\Traits\PostsToLedger;

    public function __construct(
        private readonly FinancialGuardService $guard,
        private readonly AuditService $audit,
        private readonly ReceiptService $receipts,
        private readonly KycTierService $kyc,
    ) {}

    /**
     * إنشاء صندوق جديد. الـ creator يصبح owner ومضاف كعضو نشط تلقائياً.
     */
    public function create(
        User $owner,
        string $name,
        ?string $description = null,
        bool $requireOwnerApproval = true,
        ?string $targetAmount = null, // AMIAL-FUND-002: المبلغ المستهدف
    ): FamilyFund {
        $this->kyc->assertIndividualFeatureAllowed($owner, 'family_fund');

        app(ZonePolicyService::class)->assertAllowed($owner, 'family_fund_contribute');

        $maxFunds = (int) config('amial.family_fund.max_funds_per_user', 10);
        if ($maxFunds > 0) {
            $ownedCount = FamilyFund::where('owner_user_id', $owner->id)
                ->whereIn('status', ['active', 'frozen'])
                ->count();
            if ($ownedCount >= $maxFunds) {
                throw new \RuntimeException("Maximum number of family funds ({$maxFunds}) reached");
            }
        }

        return DB::transaction(function () use ($owner, $name, $description, $requireOwnerApproval, $targetAmount) {
            app(ServiceControlRegistry::class)->assertAdmissionOpen(
                ServiceControlRegistry::FAMILY_FUND,
                ServiceControlRegistry::SHARED,
            );
            $fund = FamilyFund::create([
                'fund_ulid' => (string) Str::ulid(),
                'name' => mb_substr($name, 0, 100),
                'description' => $description ? mb_substr($description, 0, 500) : null,
                'owner_user_id' => $owner->id,
                'balance' => '0.0000',
                'held_balance' => '0.0000',
                'zone_code' => 'SOUTH',
                'status' => 'active',
                'require_owner_approval_for_disbursement' => $requireOwnerApproval,
                'target_amount' => $targetAmount, // AMIAL-FUND-002
            ]);

            // الـ owner عضو نشط تلقائياً
            FamilyFundMember::create([
                'fund_id' => $fund->id,
                'user_id' => $owner->id,
                'role' => 'owner',
                'status' => 'active',
                'joined_at' => now(),
                'invited_by_user_id' => $owner->id,
            ]);

            $this->audit->record([
                'actor_type' => 'user',
                'actor_user_id' => $owner->id,
                'subject_type' => 'family_fund',
                'subject_id' => (string)$fund->id,
                'action' => 'FAMILY_FUND_CREATED',
                'decision_code' => 'FUND_CREATED',
                'reason' => "Fund '{$fund->name}' created",
                'severity' => 'info',
                'context' => ['fund_ulid' => $fund->fund_ulid],
            ]);

            return $fund;
        });
    }

    /**
     * دعوة عضو جديد. الـ user يجب أن يكون مسجلاً في النظام.
     */
    public function inviteMember(
        FamilyFund $fund,
        User $inviter,
        string $inviteePhone,
        string $role = 'member',
    ): FamilyFundMember {
        if ($fund->status !== 'active') {
            throw new \RuntimeException('Fund is not active');
        }

        if (!in_array($role, ['admin', 'member', 'viewer'], true)) {
            throw new \InvalidArgumentException('Invalid role for invitation');
        }

        $inviterRole = $fund->memberRole($inviter->id);
        if (!in_array($inviterRole, ['owner', 'admin'], true)) {
            throw new \RuntimeException('Only owner or admin can invite members');
        }

        // AMIAL-FIX: مطابقة صيغ الهاتف المكافئة (777… ↔ 967777…)
        $invitee = User::whereIn('phone', \App\Support\Phone::variants($inviteePhone))->first();
        if (!$invitee) {
            throw new \RuntimeException('User with this phone is not registered');
        }
        app(ZonePolicyService::class)->assertAllowed($invitee, 'family_fund_contribute');

        // لا يكفي أن يكون صاحب الصندوق Tier 2/3: المدعو نفسه عضو مالي
        // محتمل، لذلك يمرّ بالحارس قبل إنشاء سجل الدعوة.
        $this->kyc->assertIndividualFeatureAllowed($inviter, 'family_fund');
        $this->kyc->assertIndividualFeatureAllowed($invitee, 'family_fund');

        // فحص duplicate
        $existing = FamilyFundMember::where('fund_id', $fund->id)
            ->where('user_id', $invitee->id)
            ->first();
        if ($existing && $existing->status === 'active') {
            throw new \RuntimeException('User is already an active member');
        }

        $maxMembers = (int) config('amial.family_fund.max_members', 50);
        if ($maxMembers > 0) {
            $currentCount = FamilyFundMember::where('fund_id', $fund->id)
                ->whereIn('status', ['active', 'invited'])
                ->count();
            if ($currentCount >= $maxMembers && !($existing && $existing->status === 'invited')) {
                throw new \RuntimeException("Maximum number of fund members ({$maxMembers}) reached");
            }
        }

        if ($existing) {
            // re-invite
            $existing->update([
                'status' => 'invited',
                'role' => $role,
                'invited_at' => now(),
                'invited_by_user_id' => $inviter->id,
            ]);
            return $existing;
        }

        $member = FamilyFundMember::create([
            'fund_id' => $fund->id,
            'user_id' => $invitee->id,
            'role' => $role,
            'status' => 'invited',
            'invited_at' => now(),
            'invited_by_user_id' => $inviter->id,
        ]);

        $this->audit->record([
            'actor_type' => 'user',
            'actor_user_id' => $inviter->id,
            'subject_type' => 'family_fund_member',
            'subject_id' => (string)$member->id,
            'action' => 'FAMILY_FUND_INVITED',
            'decision_code' => 'INVITE_SENT',
            'reason' => "User {$invitee->id} invited as {$role}",
            'severity' => 'info',
            'context' => ['fund_id' => $fund->id, 'role' => $role],
        ]);

        $this->notifyFundUserSafe(
            $invitee,
            'family_fund_invited',
            'دعوة للانضمام إلى صندوق عائلي',
            "تمت دعوتك للانضمام إلى صندوق «{$fund->name}».",
            $fund,
        );

        return $member;
    }

    /**
     * الـ user يقبل الدعوة.
     */
    public function acceptInvitation(FamilyFundMember $member, User $user): bool
    {
        $this->kyc->assertIndividualFeatureAllowed($user, 'family_fund');

        if ($member->user_id !== $user->id) {
            throw new \RuntimeException('Cannot accept invitation for another user');
        }

        $fund = $member->fund;
        if (!$fund || $fund->status !== 'active') {
            throw new \RuntimeException('Fund is not active');
        }

        if ($member->status !== 'invited') {
            return false;
        }

        $member->update([
            'status' => 'active',
            'joined_at' => now(),
        ]);

        $this->audit->record([
            'actor_type' => 'user',
            'actor_user_id' => $user->id,
            'subject_type' => 'family_fund_member',
            'subject_id' => (string)$member->id,
            'action' => 'FAMILY_FUND_JOINED',
            'decision_code' => 'INVITE_ACCEPTED',
            'severity' => 'info',
        ]);

        return true;
    }

    /**
     * مساهمة عضو في الصندوق:
     *   1. خصم من محفظة العضو (مع lock + idempotency)
     *   2. إضافة لرصيد الصندوق (مع lock)
     *   3. تسجيل family_fund_transaction
     *   4. إصدار إيصال
     *
     * كله داخل DB::transaction واحد.
     */
    public function contribute(
        FamilyFund $fund,
        User $user,
        float|string $amount,
        ?string $note = null,
        ?string $idempotencyKey = null,
    ): FamilyFundTransaction {
        $this->guard->assertNotUnderSecurityHold($user);
        app(ZonePolicyService::class)->assertAllowed($user, 'family_fund_contribute');
        $amountNormalized = MoneyService::normalize($amount);

        if (bccomp($amountNormalized, '0', 4) <= 0) {
            throw new \RuntimeException('Amount must be positive');
        }

        $this->kyc->assertIndividualTransactionAllowed($user, $amountNormalized, 'family_fund');

        return DB::transaction(function () use ($fund, $user, $amountNormalized, $note) {
            OperationControl::check('contribute:'.$fund->id, $amountNormalized);
            $this->guard->assertNotUnderSecurityHold($user);
            app(ServiceControlRegistry::class)->assertAdmissionOpen(
                ServiceControlRegistry::FAMILY_FUND,
                ServiceControlRegistry::SHARED,
            );
            // PR #71: قفل الصندوق قبل فحص العضوية والحالة والحد اليومي.
            $lockedFund = FamilyFund::whereKey($fund->id)->lockForUpdate()->firstOrFail();
            if (!$lockedFund->canContribute($user->id)) {
                throw new \RuntimeException('User is not allowed to contribute to this fund');
            }
            if ($lockedFund->status !== 'active') {
                throw new \RuntimeException('Fund is not active');
            }
            if ($lockedFund->max_member_contribution_per_day) {
                $todayTotal = FamilyFundTransaction::where('fund_id', $lockedFund->id)
                    ->where('user_id', $user->id)
                    ->where('tx_type', 'contribute')
                    ->where('created_at', '>=', now()->startOfDay())
                    ->sum('amount');
                $newTotal = MoneyService::add((string) $todayTotal, $amountNormalized);
                if (bccomp($newTotal, (string) $lockedFund->max_member_contribution_per_day, 4) > 0) {
                    throw new \RuntimeException('Daily contribution limit exceeded');
                }
            }

            // 2) خصم من محفظة المستخدم (FinancialGuardService::debit يُعيد EMoney فقط بلا wallet_transaction_id)
            $this->guard->debit(
                userId: $user->id,
                amount: $amountNormalized,
                reason: 'family_fund_contribute',
            );

            // 3) إضافة الرصيد للصندوق
            $balanceBefore = (string)$lockedFund->balance;
            $balanceAfter = MoneyService::add($balanceBefore, $amountNormalized);
            $lockedFund->update(['balance' => $balanceAfter]);

            // 4) سجل الـ transaction
            $tx = FamilyFundTransaction::create([
                'tx_ulid' => (string) Str::ulid(),
                'fund_id' => $fund->id,
                'user_id' => $user->id,
                'tx_type' => 'contribute',
                'amount' => $amountNormalized,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'note' => $note ? mb_substr($note, 0, 500) : null,
                'status' => 'completed',
                'created_at' => now(),
            ]);

            // 5) تحديث إحصاءات العضو
            FamilyFundMember::where('fund_id', $fund->id)
                ->where('user_id', $user->id)
                ->increment('total_contributed', $amountNormalized);

            // **والدفترُ يرى المالَ يغادر إلى الحوض** — لا يراه يتبخّر.
            // ومرجعُ القيد `tx_ulid` لا رقمُ الصندوق: العضوُ يساهم مراراً،
            // ومفتاحٌ برقم الصندوق يبتلع كلَّ مساهمةٍ بعد الأولى صامتاً.
            $this->ledgerFamilyFundContribution(
                memberUserId: (int) $user->id,
                fundId: (int) $fund->id,
                amount: $amountNormalized,
                sourceId: (string) $tx->tx_ulid,
            );

            // 6) إيصال (خارج الـ transaction سيُستدعى ReceiptService::issueDebit
            //    لكن نسجله هنا داخل الـ tx — الـ Job يدفع للـ queue)
            $this->receipts->issueDebit([
                'user_id' => $user->id,
                'counterparty_user_id' => null,
                'reference_transaction_id' => $tx->tx_ulid,
                'receipt_type' => 'family_fund_contribute',
                'amount' => $amountNormalized,
                'fee' => '0',
                'reference_type' => 'family_fund',
                'reference_id' => $fund->id,
                'metadata' => [
                    'fund_name' => $fund->name,
                    'note' => $note,
                ],
                'zone_code' => 'SOUTH',
            ]);

            $this->audit->record([
                'actor_type' => 'user',
                'actor_user_id' => $user->id,
                'subject_type' => 'family_fund',
                'subject_id' => (string)$fund->id,
                'action' => 'FAMILY_FUND_CONTRIBUTE',
                'decision_code' => 'CONTRIBUTE_OK',
                'severity' => 'info',
                'context' => [
                    'amount' => $amountNormalized,
                    'balance_after' => $balanceAfter,
                ],
            ]);

            $amtFmt = \App\CentralLogics\Helpers::money($amountNormalized);
            $this->notifyFundUserSafe(
                $user,
                'family_fund_contributed',
                'تمت مساهمتك في صندوق العائلة',
                "تمت إضافة مساهمتك بمبلغ {$amtFmt} ر.ي إلى صندوق «{$lockedFund->name}».",
                $lockedFund,
                ['tx_ulid' => $tx->tx_ulid, 'amount' => $amountNormalized],
            );

            return $tx;
        });
    }

    /**
     * صرف من الصندوق لعضو (يحتاج موافقة owner إن configured).
     *
     * @return FamilyFundTransaction (status = completed أو pending_approval)
     */
    public function proposeDisbursement(
        FamilyFund $fund,
        User $proposer,
        User $beneficiary,
        float|string $amount,
        ?string $note = null,
    ): FamilyFundTransaction {
        app(ZonePolicyService::class)->assertAllowed($proposer, 'family_fund_disburse');

        $amountNormalized = MoneyService::normalize($amount);
        if (!MoneyService::isPositive($amountNormalized)) {
            throw new \RuntimeException('Amount must be positive');
        }

        return DB::transaction(function () use ($fund, $proposer, $beneficiary, $amountNormalized, $note) {
            app(ServiceControlRegistry::class)->assertAdmissionOpen(
                ServiceControlRegistry::FAMILY_FUND, ServiceControlRegistry::SHARED,
            );
            OperationControl::check('disburse:'.$fund->id, $amountNormalized);
            // PR #71: قفل الصندوق قبل فحص الحالة والعضوية وسياسة الموافقة وكفاية الرصيد.
            $lockedFund = FamilyFund::whereKey($fund->id)->lockForUpdate()->firstOrFail();
            if ($lockedFund->status !== 'active') {
                throw new \RuntimeException('Fund is not active');
            }
            if (!$lockedFund->canDisburse($proposer->id)) {
                throw new \RuntimeException('User cannot propose disbursement');
            }
            if (!$lockedFund->isMember($beneficiary->id)) {
                throw new \RuntimeException('Beneficiary must be an active member');
            }

            $this->kyc->assertIndividualFeatureAllowed($proposer, 'family_fund');
            $this->kyc->assertIndividualFeatureAllowed($beneficiary, 'family_fund');
            $this->kyc->assertIndividualCanReceive($beneficiary, $amountNormalized);

            if (bccomp($amountNormalized, (string) $lockedFund->balance, 4) > 0) {
                throw new \RuntimeException('Insufficient fund balance');
            }

            $needsApproval = $lockedFund->require_owner_approval_for_disbursement
                && $lockedFund->memberRole($proposer->id) !== 'owner';
            if (!$needsApproval) {
                return $this->executeDisbursement($lockedFund, $proposer, $beneficiary, $amountNormalized, $note, $proposer);
            }

            // مقترَح فقط — لا تحريك مال بعد
            $tx = FamilyFundTransaction::create([
                'tx_ulid' => (string) Str::ulid(),
                'fund_id' => $lockedFund->id,
                'user_id' => $proposer->id,
                'tx_type' => 'disburse_to_member',
                'amount' => $amountNormalized,
                'balance_before' => (string)$lockedFund->balance,
                'balance_after' => (string)$lockedFund->balance, // لم يتغير بعد
                'beneficiary_user_id' => $beneficiary->id,
                'note' => $note ? mb_substr($note, 0, 500) : null,
                'status' => 'pending_approval',
                'created_at' => now(),
            ]);

            $this->audit->record([
                'actor_type' => 'user',
                'actor_user_id' => $proposer->id,
                'subject_type' => 'family_fund',
                'subject_id' => (string)$lockedFund->id,
                'action' => 'FAMILY_FUND_DISBURSEMENT_PROPOSED',
                'decision_code' => 'DISBURSEMENT_PENDING',
                'severity' => 'notice',
                'context' => [
                    'beneficiary_id' => $beneficiary->id,
                    'amount' => $amountNormalized,
                ],
            ]);

            return $tx;
        });
    }

    /**
     * Owner يوافق على مقترح صرف.
     */
    public function approveDisbursement(FamilyFundTransaction $tx, User $approver): bool
    {
        app(ZonePolicyService::class)->assertAllowed($approver, 'family_fund_disburse');

        // نُعيد نتيجة من المعاملة بدلاً من رمي الاستثناء داخلها عند نقص الرصيد،
        // حتى تُحفظ حالة rejected فعلياً ولا يتراجع Laravel عنها.
        $outcome = DB::transaction(function () use ($tx, $approver): string {
            // قفل صف الحركة أولاً لمنع سباق الصرف المزدوج (Double-Spend)
            $lockedTx = FamilyFundTransaction::whereKey($tx->id)->lockForUpdate()->first();
            if (!$lockedTx || $lockedTx->status !== 'pending_approval') {
                return 'already_handled';
            }

            // قفل الصندوق وإعادة فحص الحالة والصلاحية والرصيد
            $lockedFund = FamilyFund::whereKey($lockedTx->fund_id)->lockForUpdate()->first();
            if (!$lockedFund || $lockedFund->status !== 'active') {
                throw new \RuntimeException('Fund is not active');
            }
            OperationControl::check('disburse:'.$lockedFund->id, (string) $lockedTx->amount);
            OperationControl::check('fund_tx:'.$lockedTx->id);
            if (!$lockedFund->canApproveDisbursement($approver->id)) {
                throw new \RuntimeException('Only owner can approve disbursement');
            }

            $beneficiary = $lockedTx->beneficiary;
            if (!$beneficiary) {
                throw new \RuntimeException('Beneficiary no longer exists');
            }

            $this->kyc->assertIndividualFeatureAllowed($approver, 'family_fund');
            $this->kyc->assertIndividualFeatureAllowed($beneficiary, 'family_fund');
            $this->kyc->assertIndividualCanReceive($beneficiary, (string) $lockedTx->amount);

            if (bccomp((string)$lockedTx->amount, (string)$lockedFund->balance, 4) > 0) {
                $lockedTx->update([
                    'status' => 'rejected',
                    'approved_by_user_id' => $approver->id,
                    'approved_at' => now(),
                ]);

                $this->audit->record([
                    'actor_type' => 'user',
                    'actor_user_id' => $approver->id,
                    'subject_type' => 'family_fund_transaction',
                    'subject_id' => (string)$lockedTx->id,
                    'action' => 'FAMILY_FUND_DISBURSEMENT_REJECTED',
                    'decision_code' => 'INSUFFICIENT_BALANCE_AT_APPROVAL',
                    'reason' => 'Fund balance insufficient at approval time',
                    'severity' => 'warning',
                    'context' => [
                        'fund_id' => $lockedFund->id,
                        'requested' => (string)$lockedTx->amount,
                        'available' => (string)$lockedFund->balance,
                    ],
                ]);

                return 'insufficient_balance';
            }

            // تنفيذ الصرف
            $this->executeDisbursementCore($lockedFund, $beneficiary, (string)$lockedTx->amount, $lockedTx);

            $lockedTx->update([
                'status' => 'completed',
                'approved_by_user_id' => $approver->id,
                'approved_at' => now(),
            ]);

            return 'completed';
        });

        if ($outcome === 'already_handled') {
            return false;
        }

        if ($outcome === 'insufficient_balance') {
            throw new \RuntimeException('Fund balance insufficient at approval time');
        }

        return true;
    }

    public function rejectDisbursement(FamilyFundTransaction $tx, User $approver, string $reason): bool
    {
        return DB::transaction(function () use ($tx, $approver, $reason) {
            $tx = FamilyFundTransaction::whereKey($tx->id)->lockForUpdate()->firstOrFail();
            if ($tx->status !== 'pending_approval') {
                return false;
            }
            $fund = $tx->fund;
            if (!$fund->canApproveDisbursement($approver->id)) {
                throw new \RuntimeException('Only owner can reject');
            }

            $tx->update([
                'status' => 'rejected',
                'approved_by_user_id' => $approver->id,
                'approved_at' => now(),
                // note عمداً غير قابلة للتعديل لكن نسجل الـ reason في audit
            ]);

            $this->audit->record([
                'actor_type' => 'user',
                'actor_user_id' => $approver->id,
                'subject_type' => 'family_fund_transaction',
                'subject_id' => (string)$tx->id,
                'action' => 'FAMILY_FUND_DISBURSEMENT_REJECTED',
                'decision_code' => 'DISBURSEMENT_REJECTED',
                'reason' => mb_substr($reason, 0, 255),
                'severity' => 'notice',
            ]);

            return true;
        });
    }

    /**
     * تجميد صندوق إدارياً (تستخدمه لوحة الإدارة مع التحقق من الحالة وتسجيل التدقيق).
     */
    public function freezeFund(FamilyFund $fund, ?User $admin = null, string $reason = '', ?string $reviewDate = null): FamilyFund
    {
        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 5) {
            throw new \InvalidArgumentException('يجب ذكر سبب للتجميد لا يقل عن 5 أحرف');
        }

        return DB::transaction(function () use ($fund, $admin, $cleanReason, $reviewDate): FamilyFund {
            $lockedFund = FamilyFund::where('id', $fund->id)->lockForUpdate()->firstOrFail();

            if ($lockedFund->status === 'frozen') {
                throw new \RuntimeException('الصندوق مجمّد بالفعل');
            }
            if ($lockedFund->status !== 'active') {
                throw new \RuntimeException('لا يمكن تجميد صندوق غير نشط');
            }

            $lockedFund->update(['status' => 'frozen']);

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $admin?->id,
                'subject_type' => 'family_fund',
                'subject_id' => (string) $lockedFund->id,
                'action' => 'FAMILY_FUND_FROZEN',
                'decision_code' => 'FUND_FROZEN',
                'reason' => mb_substr($cleanReason, 0, 255),
                'severity' => 'warning',
                'context' => ['fund_ulid' => $lockedFund->fund_ulid, 'review_date' => $reviewDate],
            ]);

            return $lockedFund;
        });
    }

    /**
     * فك تجميد صندوق إدارياً (تستخدمه لوحة الإدارة مع التحقق من الحالة وتسجيل التدقيق).
     */
    public function unfreezeFund(FamilyFund $fund, ?User $admin = null, string $reason = ''): FamilyFund
    {
        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 5) {
            throw new \InvalidArgumentException('يجب ذكر سبب لفك التجميد لا يقل عن 5 أحرف');
        }

        return DB::transaction(function () use ($fund, $admin, $cleanReason): FamilyFund {
            $lockedFund = FamilyFund::where('id', $fund->id)->lockForUpdate()->firstOrFail();

            if ($lockedFund->status !== 'frozen') {
                throw new \RuntimeException('الصندوق ليس مجمّداً حالياً');
            }

            $lockedFund->update(['status' => 'active']);

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $admin?->id,
                'subject_type' => 'family_fund',
                'subject_id' => (string) $lockedFund->id,
                'action' => 'FAMILY_FUND_UNFROZEN',
                'decision_code' => 'FUND_UNFROZEN',
                'reason' => mb_substr($cleanReason, 0, 255),
                'severity' => 'info',
                'context' => ['fund_ulid' => $lockedFund->fund_ulid],
            ]);

            return $lockedFund;
        });
    }

    /**
     * Helper: تنفيذ الـ disbursement (يفترض الفحوصات تمت، ويُعيد فحص الحالة والرصيد داخل القفل).
     */
    private function executeDisbursement(
        FamilyFund $fund,
        User $proposer,
        User $beneficiary,
        string $amount,
        ?string $note,
        User $approver,
    ): FamilyFundTransaction {
        $lockedFund = FamilyFund::where('id', $fund->id)->lockForUpdate()->first();
        if (!$lockedFund || $lockedFund->status !== 'active') {
            throw new \RuntimeException('Fund is not active');
        }

        $balanceBefore = (string)$lockedFund->balance;
        if (bccomp($amount, $balanceBefore, 4) > 0) {
            throw new \RuntimeException('Insufficient fund balance');
        }

        $balanceAfter = MoneyService::sub($balanceBefore, $amount);
        $lockedFund->update(['balance' => $balanceAfter]);

        // إضافة لمحفظة المستفيد (FinancialGuardService::credit يُعيد EMoney فقط بلا wallet_transaction_id)
        $this->guard->credit(
            userId: $beneficiary->id,
            amount: $amount,
            reason: 'family_fund_disburse',
        );

        $tx = FamilyFundTransaction::create([
            'tx_ulid' => (string) Str::ulid(),
            'fund_id' => $lockedFund->id,
            'user_id' => $proposer->id,
            'tx_type' => 'disburse_to_member',
            'amount' => $amount,
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceAfter,
            'beneficiary_user_id' => $beneficiary->id,
            'note' => $note ? mb_substr($note, 0, 500) : null,
            'status' => 'completed',
            'approved_by_user_id' => $approver->id,
            'approved_at' => now(),
            'created_at' => now(),
        ]);

        FamilyFundMember::where('fund_id', $lockedFund->id)
            ->where('user_id', $beneficiary->id)
            ->increment('total_disbursed', $amount);

        $this->ledgerFamilyFundDisbursement(
            beneficiaryUserId: (int) $beneficiary->id,
            fundId: (int) $lockedFund->id,
            amount: $amount,
            sourceId: (string) $tx->tx_ulid,
        );

        $this->receipts->issueCredit([
            'user_id' => $beneficiary->id,
            'counterparty_user_id' => $proposer->id,
            'reference_transaction_id' => $tx->tx_ulid,
            'receipt_type' => 'family_fund_disburse',
            'amount' => $amount,
            'fee' => '0',
            'reference_type' => 'family_fund',
            'reference_id' => $lockedFund->id,
            'metadata' => ['fund_name' => $lockedFund->name, 'note' => $note],
            'zone_code' => 'SOUTH',
        ]);

        $amtFmt = \App\CentralLogics\Helpers::money($amount);
        $this->notifyFundUserSafe(
            $beneficiary,
            'family_fund_disbursed',
            'وصلك صرف من صندوق العائلة',
            "تم صرف مبلغ {$amtFmt} ر.ي إلى محفظتك من صندوق «{$lockedFund->name}».",
            $lockedFund,
            ['tx_ulid' => $tx->tx_ulid, 'amount' => $amount],
        );

        return $tx;
    }

    private function executeDisbursementCore(FamilyFund $lockedFund, User $beneficiary, string $amount, FamilyFundTransaction $tx): void
    {
        $balanceBefore = (string)$lockedFund->balance;
        if (bccomp($amount, $balanceBefore, 4) > 0) {
            throw new \RuntimeException('Insufficient fund balance');
        }

        $balanceAfter = MoneyService::sub($balanceBefore, $amount);
        $lockedFund->update(['balance' => $balanceAfter]);

        $this->guard->credit(
            userId: $beneficiary->id,
            amount: $amount,
            reason: 'family_fund_disburse',
        );

        // تحديث الـ tx بالأرصدة الفعلية
        $tx->update(['status' => 'completed']);
        // ملاحظة: balance_before/after في الـ tx الأصلية كانتا snapshot المقترح،
        // لكن السياسة append-only لا تسمح بتغييرها — نسجل قيد adjustment إذا اختلفت.
        if ((string)$tx->balance_before !== $balanceBefore) {
            FamilyFundTransaction::create([
                'tx_ulid' => (string) Str::ulid(),
                'fund_id' => $lockedFund->id,
                'user_id' => $beneficiary->id,
                'tx_type' => 'adjustment',
                'amount' => '0',
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter,
                'note' => "Adjustment for tx {$tx->tx_ulid}: actual balances at execution time",
                'status' => 'completed',
                'created_at' => now(),
            ]);
        }

        FamilyFundMember::where('fund_id', $lockedFund->id)
            ->where('user_id', $beneficiary->id)
            ->increment('total_disbursed', $amount);

        // **المخرجُ الثاني من الحوض** — الموافقةُ الجماعيّة. وهو مسارٌ
        // مستقلٌّ عن `executeDisbursement`، ومن رحّل أحدَهما وحدَه ترك
        // نصفَ الصرف بلا قيد: حوضٌ ينزل في الجدول ولا ينزل في الدفتر.
        $this->ledgerFamilyFundDisbursement(
            beneficiaryUserId: (int) $beneficiary->id,
            fundId: (int) $lockedFund->id,
            amount: $amount,
            sourceId: (string) $tx->tx_ulid,
        );

        $this->receipts->issueCredit([
            'user_id' => $beneficiary->id,
            'counterparty_user_id' => $tx->user_id,
            'reference_transaction_id' => $tx->tx_ulid,
            'receipt_type' => 'family_fund_disburse',
            'amount' => $amount,
            'fee' => '0',
            'reference_type' => 'family_fund',
            'reference_id' => $lockedFund->id,
            'metadata' => ['fund_name' => $lockedFund->name],
            'zone_code' => 'SOUTH',
        ]);

        $amtFmt = \App\CentralLogics\Helpers::money($amount);
        $this->notifyFundUserSafe(
            $beneficiary,
            'family_fund_disbursed',
            'تم اعتماد وصرف مبلغ من صندوق العائلة',
            "تم اعتماد وصرف مبلغ {$amtFmt} ر.ي إلى محفظتك من صندوق «{$lockedFund->name}».",
            $lockedFund,
            ['tx_ulid' => $tx->tx_ulid, 'amount' => $amount],
        );
    }

    private function notifyFundUserSafe(
        User $user,
        string $type,
        string $title,
        string $body,
        FamilyFund $fund,
        array $extra = [],
    ): void {
        try {
            app(NotificationService::class)->dispatch(
                user: $user,
                type: $type,
                title: $title,
                body: $body,
                actionUrl: '/family-funds/' . $fund->fund_ulid,
                data: array_merge([
                    'fund_ulid' => $fund->fund_ulid,
                    'fund_name' => $fund->name,
                ], $extra),
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
