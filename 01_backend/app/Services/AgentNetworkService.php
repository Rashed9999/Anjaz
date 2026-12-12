<?php

namespace App\Services;

use App\CentralLogics\Helpers;

use App\Models\AgentFloatLog;
use App\Models\AgentProfile;
use App\Models\AgentSettlement;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * AMIAL-AGENT-NETWORK-001 (v2.3)
 *
 * AgentNetworkService — إدارة شبكة الوكلاء (الصرّافين).
 *
 * **الوظائف:**
 *   1. assertCashInAllowed: فحص حدود الوكيل قبل cash-in
 *   2. recordFloatMovement: تتبع السيولة اليومية
 *   3. requestTopup: الوكيل يطلب شراء رصيد (settlement)
 *   4. approveSettlement: الإدارة/الموزّع تؤكد التسوية + قيد ledger
 *   5. getFloatDashboard: لوحة سيولة الوكيل
 *
 * **نموذج السيولة (M-Pesa-style):**
 *   الوكيل يملك "float" = رصيد رقمي يبيعه كاش-إن.
 *   عند نفاده → topup من الموزّع/الإدارة (يدفع كاش، يأخذ رصيد).
 */
class AgentNetworkService
{
    use \App\Traits\PostsToLedger;

    public function __construct(
        private readonly LedgerService $ledger,
        private readonly FinancialGuardService $guard,
        private readonly AuditService $audit,
    ) {}

    /**
     * AMIAL-FUNDING-HIERARCHY-001 — المنصّة طرفُ الوكيل الأمّ وحده.
     *
     * ══════════════════════════════════════════════════════════════════
     *      المنصّة ──topup/payout──► الوكيل الأمّ ──fundBranch──► الفرع
     * ══════════════════════════════════════════════════════════════════
     *
     * فللتمويل طبقتان: تسويةٌ بين المنصّة والوكيل، وتوزيعٌ بين الوكيل
     * وفروعه. وطريقٌ مباشرٌ من المنصّة إلى الفرع يقطع الوكيل عن مسؤوليّة
     * فرعه — فلا يعرف كم أُعطي، ولا يُسأل عنه.
     *
     * **وهو قبل ذلك خطأٌ حسابيّ يُفسد التسوية:**
     *
     * محرّك التسوية يقرأ الوكيل وفروعه كتلةً واحدة — محافظُ الفروع ضمن
     * «الفعليّ» عند الأمّ لأنّ ما بينهما نقلٌ داخليّ. أمّا «المتوقَّع»
     * فيُبنى من تسويات الأمّ وحده. فتمويلٌ مباشرٌ للفرع يرفع الفعليّ ولا
     * يرفع المتوقَّع ⇒ **فائضٌ وهميّ دائم** عند الأمّ لا يُفسَّر. وأسوأ
     * منه أنّ المسح الشبكيّ يستثني حسابات الفروع، فالتسوية نفسها لا تظهر
     * في أيّ شاشة: مالٌ خرج ولا سطر يحمله.
     *
     * والرفض هنا — في الخدمة — لا في الشاشة: معرّفٌ يأتي من المتصفّح
     * يمكن تغييره، وما لا يُقبل في الخدمة لا يحتاج إخفاءً في الواجهة.
     */
    public function assertNotBranchAccount(User $agent, string $operation): void
    {
        $parentId = (int) (AgentProfile::where('user_id', $agent->id)
            ->value('parent_agent_id') ?? 0);

        if ($parentId === 0) {
            return;
        }

        $parent = User::find($parentId);
        $parentName = $parent
            ? (trim(($parent->f_name ?? '') . ' ' . ($parent->l_name ?? '')) ?: "#{$parentId}")
            : "#{$parentId}";

        // الرفض يسمّي الوجهة البديلة: رفضٌ بلا بديلٍ يُوقف العمل ولا يصحّحه.
        throw new RuntimeException(
            "هذا حسابُ فرعٍ تابعٍ لـ«{$parentName}» — و{$operation} يكون مع الوكيل الأمّ وحده. "
            . "موّل «{$parentName}» من هنا، ثمّ يوزّع هو على فروعه من بوّابته."
        );
    }

    // ============================================================
    // 1. فحص الحدود قبل cash-in
    // ============================================================

    /**
     * يتحقق أن الوكيل لم يتجاوز حدوده اليومية.
     *
     * @throws RuntimeException
     */
    public function assertCashInAllowed(int $agentUserId, string $amount): void
    {
        $additional = OperationControl::check('deposit:'.$agentUserId, $amount);
        $profile = AgentProfile::where('user_id', $agentUserId)->lockForUpdate()->first();
        if (!$profile && isset($additional['daily'])) {
            throw new RuntimeException('يلزم ملف وكيل نشط لتطبيق الحد اليومي.');
        }
        if (!$profile) {
            // SECURITY (AUDIT): سابقاً كانت تُرجِع بلا حدود (fail-open) — ثغرة إيداع
            // غير محدود لأي وكيل بلا profile. الآن fail-safe: نفرض سقفاً افتراضياً
            // من config (للتوافق مع الوكلاء القدامى ضمن حدّ آمن لا "بلا حدود").
            $defaultSingle = (string) config('amial.agent.default_single_transaction_limit', '100000');
            if (bccomp($amount, $defaultSingle, 4) > 0) {
                throw new RuntimeException(
                    "المبلغ يتجاوز الحد الافتراضي للعملية (" . Helpers::money($defaultSingle) . " ر.ي). يلزم تفعيل ملف الوكيل."
                );
            }
            return;
        }

        if (!$profile->isActive()) {
            throw new RuntimeException('حساب الوكيل غير نشط');
        }

        // حد العملية الواحدة
        if (bccomp($amount, (string)$profile->single_transaction_limit, 4) > 0) {
            throw new RuntimeException(
                "المبلغ يتجاوز حد العملية الواحدة (" . Helpers::money($profile->single_transaction_limit) . " ر.ي)"
            );
        }

        // الحد اليومي
        $todayLog = $this->getTodayFloatLog($agentUserId);
        $newDailyTotal = bcadd((string)$todayLog->cash_in_total, $amount, 4);
        if (isset($additional['daily']) && bccomp($newDailyTotal, $additional['daily'], 4) > 0) {
            throw new RuntimeException('تجاوز الحد اليومي الإضافي للوكيل.');
        }
        if (bccomp($newDailyTotal, (string)$profile->daily_cash_in_limit, 4) > 0) {
            throw new RuntimeException(
                "هذه العملية ستتجاوز حدك اليومي للإيداع (" . Helpers::money($profile->daily_cash_in_limit) . " ر.ي)"
            );
        }
    }

    /**
     * فحص صرف النقد من درج الوكيل (cash-out) قبل تنفيذ سحب العميل.
     *
     * لا نستعمل حدّ الإيداع هنا: العمليتان متعاكستان في النقد والفلوت،
     * وخلطهما يجعل رقمَ `daily_cash_out_limit` معروضاً في الإدارة بلا أثر.
     */
    public function assertCashOutAllowed(int $agentUserId, string $amount): void
    {
        // يُستدعى من داخل معاملة تنفيذ السحب؛ القفل يمنع تجاوز الحد بسباق.
        $additional = OperationControl::check('cashout:'.$agentUserId, $amount);
        $profile = AgentProfile::where('user_id', $agentUserId)->lockForUpdate()->first();
        if (!$profile && isset($additional['daily'])) {
            throw new RuntimeException('يلزم ملف وكيل نشط لتطبيق الحد اليومي.');
        }
        if (!$profile) {
            $defaultSingle = (string) config('amial.agent.default_single_transaction_limit', '100000');
            if (bccomp($amount, $defaultSingle, 4) > 0) {
                throw new RuntimeException(
                    "مبلغ السحب يتجاوز الحد الافتراضي للعملية (" . Helpers::money($defaultSingle) . " ر.ي). يلزم تفعيل ملف الوكيل."
                );
            }
            return;
        }

        if (!$profile->isActive()) {
            throw new RuntimeException('حساب الوكيل غير نشط');
        }

        if (bccomp($amount, (string) $profile->single_transaction_limit, 4) > 0) {
            throw new RuntimeException(
                "مبلغ السحب يتجاوز حد العملية الواحدة (" . Helpers::money($profile->single_transaction_limit) . " ر.ي)"
            );
        }

        $todayLog = $this->getTodayFloatLog($agentUserId);
        $newDailyTotal = bcadd((string) $todayLog->cash_out_total, $amount, 4);
        if (isset($additional['daily']) && bccomp($newDailyTotal, $additional['daily'], 4) > 0) {
            throw new RuntimeException('تجاوز الحد اليومي الإضافي للوكيل.');
        }
        if (bccomp($newDailyTotal, (string) $profile->daily_cash_out_limit, 4) > 0) {
            throw new RuntimeException(
                "هذه العملية ستتجاوز حدك اليومي للسحب النقدي (" . Helpers::money($profile->daily_cash_out_limit) . " ر.ي)"
            );
        }
    }

    // ============================================================
    // 2. تتبع السيولة
    // ============================================================

    /**
     * تسجيل حركة في سجل السيولة اليومي.
     * يُستدعى بعد كل cash-in/cash-out/topup.
     */
    public function recordFloatMovement(
        int $agentUserId,
        string $type, // cash_in, cash_out, topup
        string $amount,
        string $commission = '0',
    ): void {
        $log = $this->getTodayFloatLog($agentUserId);

        switch ($type) {
            case 'cash_in':
                $log->cash_in_total = bcadd((string)$log->cash_in_total, $amount, 4);
                break;
            case 'cash_out':
                $log->cash_out_total = bcadd((string)$log->cash_out_total, $amount, 4);
                break;
            case 'topup':
                $log->topup_total = bcadd((string)$log->topup_total, $amount, 4);
                break;
        }

        $log->commission_earned = bcadd((string)$log->commission_earned, $commission, 4);
        $log->transaction_count += 1;

        // closing float = الرصيد الحالي الفعلي
        $wallet = $this->guard->getWallet($agentUserId);
        $log->closing_float = (string)($wallet?->current_balance ?? '0');

        $log->save();
    }

    /**
     * تعديل حدود التشغيل لوكيل من مركز الحدود.
     * لا يحرّك رصيداً ولا ينشئ تسوية؛ هو قرار صلاحيات موثّق فقط.
     */
    public function updateOperationalLimits(User $agent, User $actor, array $limits, string $reason): AgentProfile
    {
        $profile = AgentProfile::where('user_id', $agent->id)->lockForUpdate()->first();
        if (!$profile) {
            throw new RuntimeException('ملف الوكيل غير موجود');
        }

        foreach (['daily_cash_in_limit', 'daily_cash_out_limit', 'single_transaction_limit'] as $key) {
            if (isset($limits[$key]) && bccomp((string) $limits[$key], '0', 4) < 0) {
                throw new RuntimeException('لا يمكن أن يكون الحد سالباً');
            }
        }

        $before = $profile->only(['daily_cash_in_limit', 'daily_cash_out_limit', 'single_transaction_limit']);
        $profile->fill($limits);
        if (bccomp((string) $profile->single_transaction_limit, (string) $profile->daily_cash_in_limit, 4) > 0
            || bccomp((string) $profile->single_transaction_limit, (string) $profile->daily_cash_out_limit, 4) > 0) {
            throw new RuntimeException('حد العملية الواحدة لا يجوز أن يتجاوز الحد اليومي');
        }
        $profile->save();

        $auditId = $this->audit->record([
            'actor_type' => 'admin', 'actor_user_id' => $actor->id,
            'subject_type' => 'agent_profile', 'subject_id' => (string) $profile->id,
            'action' => 'AGENT_OPERATIONAL_LIMITS_UPDATED', 'decision_code' => 'OK',
            'reason' => $reason, 'severity' => 'warning',
            'context' => ['agent_user_id' => $agent->id, 'before' => $before,
                'after' => $profile->only(['daily_cash_in_limit', 'daily_cash_out_limit', 'single_transaction_limit'])],
        ]);
        if ($auditId === null) {
            throw new RuntimeException('تعذر حفظ سجل التدقيق؛ لم يتم اعتماد تعديل الحدود');
        }

        return $profile;
    }

    private function getTodayFloatLog(int $agentUserId): AgentFloatLog
    {
        $today = Carbon::today()->toDateString();

        $log = AgentFloatLog::lockForUpdate()->firstOrNew([
            'agent_user_id' => $agentUserId,
            'log_date' => $today,
        ]);

        if (!$log->exists) {
            // opening = الرصيد الحالي
            $wallet = $this->guard->getWallet($agentUserId);
            $log->opening_float = (string)($wallet?->current_balance ?? '0');
            $log->closing_float = $log->opening_float;
            $log->save();
            $log->refresh(); // MERGE-FIX: حمّل defaults الأعمدة العشرية (تفادي null في bcmath)
        }

        return $log;
    }

    // ============================================================
    // 3. طلب topup (شراء رصيد)
    // ============================================================


    /**
     * طلب صرف: الوكيل يُعيد رصيداً إلكترونياً ويستلم مالاً حقيقياً.
     *
     * **الاتّجاه المعاكس للشحن، وكان غائباً بالكامل.**
     *
     * وكيلٌ يخدم سحوبات العملاء طول اليوم يدفع نقداً ورقيّاً ويستقبل رصيداً
     * إلكترونيّاً. فيمتلئ رصيدُه ويفرغ درجُه — وهما القيدان المتعاكسان
     * نفسُهما. وبلا هذا الطلب يقف عاجزاً: عنده رصيدٌ لا يستطيع صرفه، ولا
     * نقدٌ يخدم به. فيتوقّف عن السحب، ثمّ يتوقّف عن العمل معنا.
     *
     * **والرصيد يُحجز عند الطلب لا عند الاعتماد.** ولو تُرك طليقاً لأنفقه
     * الوكيل في إيداعاتٍ بين الطلب والاعتماد، فتُعتمد تسويةٌ لا غطاء لها
     * وتصير المحفظة سالبة.
     */
    public function requestPayout(
        User $agent,
        string $amount,
        ?string $paymentMethod = 'cash',
        ?string $note = null,
    ): AgentSettlement {
        $this->assertNotBranchAccount($agent, 'صرفُ الرصيد');

        $normalized = MoneyService::normalize($amount);

        if (bccomp($normalized, '0', 4) <= 0) {
            throw new RuntimeException('المبلغ يجب أن يكون موجباً');
        }

        $balance = (string) (\App\Models\EMoney::where('user_id', $agent->id)
            ->value('current_balance') ?? '0');

        if (bccomp($balance, $normalized, 4) < 0) {
            throw new RuntimeException(
                "رصيدك الإلكترونيّ {$balance} ولا يكفي لطلب صرف {$normalized}",
            );
        }

        return DB::transaction(function () use ($agent, $normalized, $paymentMethod, $note, $balance) {
            // الحجز أوّلاً — قبل إنشاء الصفّ. ولو أُنشئ الصفّ ثمّ فشل الحجز
            // لبقي طلبٌ معلَّقٌ بلا غطاء ينتظر اعتماداً يُنشئ مالاً من العدم.
            $this->guard->hold($agent->id, $normalized, 'agent_payout_hold');

            $settlement = AgentSettlement::create([
                'settlement_ulid' => (string) Str::ulid(),
                'agent_user_id' => $agent->id,
                'settled_with_id' => 0,   // 0 = الإدارة
                'settlement_type' => 'payout',
                'amount' => $normalized,
                'status' => 'pending',
                'payment_method' => $paymentMethod,
                'note' => $note,
            ]);

            $agentWallet = $this->ledger->getOrCreateUserWallet($agent->id);
            $holdAccount = $this->ledger->getOrCreateSystemAccount(
                'AGENT_PAYOUT_HOLD', 'liability', 'حجز مستحقات صرف الوكلاء قيد الاعتماد', 'credit'
            );
            $this->ledger->post(
                sourceType: 'agent_payout_hold',
                sourceId: $settlement->settlement_ulid,
                description: 'حجز رصيد الوكيل عند طلب الصرف النقدي',
                lines: [
                    ['account' => $agentWallet->account_code, 'direction' => 'debit', 'amount' => $normalized],
                    ['account' => $holdAccount->account_code, 'direction' => 'credit', 'amount' => $normalized],
                ],
                idempotencyKey: "agent_payout_hold_{$settlement->settlement_ulid}",
                createdByUserId: $agent->id,
            );

            $this->audit->record([
                'actor_type' => 'agent',
                'actor_user_id' => $agent->id,
                'action' => 'agent.payout.request',
                'subject_type' => 'agent_settlement',
                'subject_id' => $settlement->id,
                'metadata' => ['amount' => $normalized, 'balance_before' => (string) $balance],
            ]);

            return $settlement;
        });
    }

    /**
     * الوكيل يطلب شراء رصيد رقمي (يدفع كاش للموزّع/الإدارة).
     */
    public function requestTopup(
        User $agent,
        string $amount,
        ?int $settledWithId = null,
        ?string $paymentMethod = 'cash',
        ?string $paymentReference = null,
    ): AgentSettlement {
        $this->assertNotBranchAccount($agent, 'شحنُ الرصيد من المنصّة');

        $normalized = MoneyService::normalize($amount);
        if (bccomp($normalized, '0', 4) <= 0) {
            throw new RuntimeException('المبلغ يجب أن يكون موجباً');
        }
        // AMIAL-FIX(H2): سقف عقلاني لمبلغ الشحن — يمنع الأخطاء الجسيمة/الإساءة
        // (خلق رصيد ضخم بضغطة). قابل للضبط عبر الإعداد.
        $maxTopup = (string) config('amial.agent.max_topup', '100000000');
        if (bccomp($normalized, $maxTopup, 4) > 0) {
            throw new RuntimeException("مبلغ الشحن يتجاوز الحدّ الأقصى المسموح ({$maxTopup})");
        }

        $profile = AgentProfile::where('user_id', $agent->id)->first();
        $settledWith = $settledWithId ?? ($profile?->parent_agent_id);

        return DB::transaction(function () use ($agent, $normalized, $settledWith, $paymentMethod, $paymentReference) {
            $settlement = AgentSettlement::create([
                'settlement_ulid' => (string) Str::ulid(),
                'agent_user_id' => $agent->id,
                'settled_with_id' => $settledWith ?? 0, // 0 = الإدارة
                'settlement_type' => 'topup',
                'amount' => $normalized,
                'status' => 'pending',
                'payment_method' => $paymentMethod,
                'payment_reference' => $paymentReference,
                'zone_code' => 'SOUTH',
            ]);

            $this->audit->record([
                'actor_type' => 'agent',
                'actor_user_id' => $agent->id,
                'subject_type' => 'agent_settlement',
                'subject_id' => $settlement->settlement_ulid,
                'action' => 'TOPUP_REQUESTED',
                'decision_code' => 'PENDING',
                'severity' => 'info',
                'context' => ['amount' => $normalized],
            ]);

            return $settlement;
        });
    }

    // ============================================================
    // 4. الموافقة على التسوية + إضافة الرصيد
    // ============================================================

    /**
     * الإدارة/الموزّع يؤكد topup → يُضاف الرصيد للوكيل + قيد ledger.
     */
    public function approveSettlement(AgentSettlement $settlement, User $approver): AgentSettlement
    {
        // AMIAL-FIX(H1): من يعتمد؟ الأدمن، أو الموزّع المُسوّى معه فقط — لا أيّ مستخدم.
        $this->assertCanApprove($settlement, $approver);

        return DB::transaction(function () use ($settlement, $approver) {
            // AMIAL-FIX(C4): أعد تحميل التسوية بقفل صفّي ثم افحص الحالة *داخل*
            // المعاملة — يمنع سباق الاعتماد المزدوج (طلبان يضيفان الرصيد مرّتين).
            $settlement = AgentSettlement::whereKey($settlement->getKey())
                ->lockForUpdate()->firstOrFail();

            if ($settlement->status !== 'pending') {
                throw new RuntimeException('التسوية ليست قيد الانتظار');
            }

            OperationControl::check('agent:'.$settlement->agent_user_id, (string) $settlement->amount);
            $amount = (string) $settlement->amount;

            if ($settlement->settlement_type === 'topup') {
                // الوكيل يستلم رصيد رقمي
                $this->guard->credit($settlement->agent_user_id, $amount,
                    "agent_topup:{$settlement->settlement_ulid}");

                // قيد ledger: CASH_RESERVE → agent wallet
                $reserve = $this->ledger->getOrCreateSystemAccount(
                    'CASH_RESERVE', 'asset', 'احتياطي النقد', 'debit'
                );
                $agentWallet = $this->ledger->getOrCreateUserWallet($settlement->agent_user_id);

                $journal = $this->ledger->post(
                    sourceType: 'agent_topup',
                    sourceId: $settlement->settlement_ulid,
                    description: 'شراء رصيد رقمي للوكيل',
                    lines: [
                        ['account' => $reserve->account_code, 'direction' => 'debit', 'amount' => $amount],
                        ['account' => $agentWallet->account_code, 'direction' => 'credit', 'amount' => $amount],
                    ],
                    idempotencyKey: "agent_topup_{$settlement->settlement_ulid}",
                    createdByUserId: $approver->id,
                    // AMIAL-FIX(H2): أُزيل allowNegative — قيد الشحن يزيد الاحتياطي
                    // (مدين لأصل) فلا يصير سالباً؛ إبقاؤه كان يسمح بخلق رصيد بلا غطاء.
                );

                $settlement->ledger_entry_ulid = $journal->entry_ulid;
                $this->recordFloatMovement($settlement->agent_user_id, 'topup', $amount);
            } elseif ($settlement->settlement_type === 'payout') {
                // الرصيد محجوزٌ منذ الطلب — هنا يُصرَف فعلاً.
                $this->guard->captureHold($settlement->agent_user_id, $amount,
                    "agent_payout:{$settlement->settlement_ulid}");

                // قيدٌ معاكسٌ لقيد الشحن: من حساب الحجز (أو محفظة الوكيل للطلبات القديمة) → احتياطي النقد.
                $reserve = $this->ledger->getOrCreateSystemAccount(
                    'CASH_RESERVE', 'asset', 'احتياطي النقد', 'debit'
                );
                $hasHoldEntry = \App\Models\Ledger\LedgerJournalEntry::where('idempotency_key', "agent_payout_hold_{$settlement->settlement_ulid}")->exists();
                $debitAccount = $hasHoldEntry
                    ? $this->ledger->getOrCreateSystemAccount(
                        'AGENT_PAYOUT_HOLD', 'liability', 'حجز مستحقات صرف الوكلاء قيد الاعتماد', 'credit'
                    )
                    : $this->ledger->getOrCreateUserWallet($settlement->agent_user_id);

                $this->ledger->post(
                    sourceType: 'agent_payout',
                    sourceId: $settlement->settlement_ulid,
                    description: 'صرف رصيد الوكيل نقداً',
                    lines: [
                        ['account' => $debitAccount->account_code, 'direction' => 'debit', 'amount' => $amount],
                        ['account' => $reserve->account_code, 'direction' => 'credit', 'amount' => $amount],
                    ],
                    idempotencyKey: "agent_payout_{$settlement->settlement_ulid}",
                    createdByUserId: $approver->id,
                );
            } else {
                // **لا نوعَ يمرّ بلا معالجة.**
                //
                // كان `payout` يصل إلى هنا فيُعلَّم «مكتملاً» بلا تحريك ريالٍ
                // واحد: الوكيل يرى تسويةً معتمدة ولا يستلم شيئاً، والمنصّة
                // تظنّ أنّها دفعت. وصمتٌ كهذا أسوأ من خطأ — لأنّه يُغلق
                // الملفّ على مالٍ لم ينتقل.
                throw new RuntimeException(
                    "نوع تسويةٍ غير معالَج: {$settlement->settlement_type}",
                );
            }

            $settlement->status = 'completed';
            $settlement->approved_by_id = $approver->id;
            $settlement->completed_at = now();
            $settlement->save();

            // AMIAL-CASH-HANDOVER-001 — **الساقُ الورقيّةُ تُفتَح مع الرقميّة.**
            //
            // ══════════════════════════════════════════════════════════
            // اعتمادُ التسوية يُحرّك **الرصيدَ الرقميَّ فوراً**، أمّا النقدُ
            // الورقيُّ فينتقل في حقيبةٍ مع سائق. وكان الدليلُ على انتقاله
            // سطراً نصّيّاً في `note` يكتبه طرفٌ واحد — **وهو ما تنهى عنه
            // الوثيقةُ صراحةً**.
            //
            // فيُفتح سجلُّ تسليمٍ **معلّق** لحظةَ الاعتماد. ولا يُغلق إلّا
            // بتأكيد **الطرف المستلِم**. فرصيدٌ رقميٌّ سُلّم مقابل نقدٍ لم
            // يؤكّد أحدٌ استلامَه هو **مالٌ في الطريق** — وقد يكون في جيب.
            //
            // **ولا يُحجَب الاعتماد على التأكيد** — وذلك قرارُ سياسةٍ لا
            // قرارُ شيفرة: حجبُه يوقف شبكةَ الوكلاء على سرعة سائق. فيُفتح
            // السجلُّ ويُعرَض غيرُ المؤكَّد، ويبقى الحجبُ قراراً مكتوباً
            // لصاحب المشروع.
            try {
                app(\App\Services\CashHandoverService::class)->open(
                    direction: $settlement->settlement_type === 'topup'
                        ? 'agent_to_platform'    // شحن: الوكيل يسلّم ورقاً ويأخذ رصيداً
                        : 'platform_to_agent',   // صرف: أميال تسلّم ورقاً وتستردّ رصيداً
                    amount: $amount,
                    from: $settlement->settlement_type === 'topup'
                        ? \App\Models\User::find($settlement->agent_user_id) : null,
                    to: $settlement->settlement_type === 'topup'
                        ? null : \App\Models\User::find($settlement->agent_user_id),
                    deliveredBy: $approver,
                    meta: [
                        'settlement_ulid' => $settlement->settlement_ulid,
                        'reference' => $settlement->payment_reference,
                        'note' => $settlement->note,
                    ],
                );
            } catch (\Throwable $e) {
                // **ولا يُسقَط اعتمادٌ ماليٌّ تمّ لأجل سجلٍّ ورقيّ.** لكنّه
                // يُرفَع عطلاً: تسويةٌ بلا سجلّ تسليمٍ ثغرةٌ في الأثر.
                app(\App\Services\OpsAlertService::class)->note(
                    'cash_handover.open_failed',
                    'تعذّر فتحُ سجلّ تسليم نقد',
                    'التسوية '.$settlement->settlement_ulid.' اكتملت رقميّاً '
                        .'ولا سجلَّ تسليمٍ ورقيٍّ لها — '.$e->getMessage(),
                );
            }

            $this->audit->record([
                'actor_type' => 'admin',
                'actor_user_id' => $approver->id,
                'subject_type' => 'agent_settlement',
                'subject_id' => $settlement->settlement_ulid,
                'action' => 'SETTLEMENT_APPROVED',
                'decision_code' => 'OK',
                'severity' => 'info',
                'context' => ['amount' => $amount, 'type' => $settlement->settlement_type],
            ]);

            return $settlement->fresh();
        });
    }

    /**
     * AMIAL-FIX(H1): من يحقّ له اعتماد تسوية وكيل؟
     *   - الأدمن (النوع 0 أو دور admin/super_admin)، أو
     *   - الموزّع المُسوّى معه تحديداً (settled_with_id === المعتمِد).
     * أيّ مستخدم آخر (وكيل عادي، عميل) يُرفَض.
     */
    private function assertCanApprove(AgentSettlement $settlement, User $approver): void
    {
        $isAdmin = (int) ($approver->type ?? -1) === 0
            || in_array($approver->role ?? null, ['admin', 'super_admin'], true);

        $isSettledDistributor = (int) ($settlement->settled_with_id ?? 0) !== 0
            && (int) $settlement->settled_with_id === (int) $approver->id;

        if (!$isAdmin && !$isSettledDistributor) {
            throw new RuntimeException('لا تملك صلاحية اعتماد هذه التسوية');
        }
    }

    /**
     * AMIAL-ADMIN-AGENT-CREDIT-001 — رفض تسوية وكيل قيد الانتظار.
     * لا يُحرَّك أيّ رصيد؛ يُغلَق الطلب فقط مع سبب.
     */
    public function rejectSettlement(AgentSettlement $settlement, User $approver, ?string $reason = null): AgentSettlement
    {
        $this->assertCanApprove($settlement, $approver);

        return DB::transaction(function () use ($settlement, $approver, $reason) {
            $settlement = AgentSettlement::whereKey($settlement->getKey())
                ->lockForUpdate()->firstOrFail();

            if ($settlement->status !== 'pending') {
                throw new RuntimeException('التسوية ليست قيد الانتظار');
            }

            // **الرفض يفكّ الحجز.** طلبُ صرفٍ يحجز رصيد الوكيل عند إنشائه.
            // ولو رُفض بلا فكّ لبقي المبلغ مجمَّداً في محفظته إلى الأبد: لا
            // هو صُرف، ولا هو عاد إليه — ويكتشفه بعد أسبوعٍ حين يعجز عن
            // إيداعٍ ورصيدُه يقول إنّه يستطيع.
            if ($settlement->settlement_type === 'payout') {
                $released = $this->guard->releaseHoldUpTo(
                    $settlement->agent_user_id, (string) $settlement->amount,
                    "agent_payout_rejected:{$settlement->settlement_ulid}",
                );
                if (MoneyService::isPositive($released)
                    && \App\Models\Ledger\LedgerJournalEntry::where('idempotency_key', "agent_payout_hold_{$settlement->settlement_ulid}")->exists()) {
                    $agentWallet = $this->ledger->getOrCreateUserWallet($settlement->agent_user_id);
                    $holdAccount = $this->ledger->getOrCreateSystemAccount(
                        'AGENT_PAYOUT_HOLD', 'liability', 'حجز مستحقات صرف الوكلاء قيد الاعتماد', 'credit'
                    );
                    $this->ledger->post(
                        sourceType: 'agent_payout_rejected',
                        sourceId: $settlement->settlement_ulid,
                        description: 'فكّ حجز رصيد الوكيل بعد رفض طلب الصرف',
                        lines: [
                            ['account' => $holdAccount->account_code, 'direction' => 'debit', 'amount' => $released],
                            ['account' => $agentWallet->account_code, 'direction' => 'credit', 'amount' => $released],
                        ],
                        idempotencyKey: "agent_payout_reject_{$settlement->settlement_ulid}",
                        createdByUserId: $approver->id,
                    );
                }
            }

            $settlement->status = 'rejected';
            $settlement->approved_by_id = $approver->id;
            $settlement->completed_at = now();
            $settlement->save();

            $this->audit->record([
                'actor_type' => 'admin',
                'actor_user_id' => $approver->id,
                'subject_type' => 'agent_settlement',
                'subject_id' => $settlement->settlement_ulid,
                'action' => 'SETTLEMENT_REJECTED',
                'decision_code' => 'REJECTED',
                'severity' => 'warning',
                'context' => ['amount' => (string) $settlement->amount, 'reason' => $reason],
            ]);

            return $settlement->fresh();
        });
    }

    /**
     * AMIAL-ADMIN-AGENT-CREDIT-001 — تحويل رصيد مباشر من الإدارة إلى الوكيل.
     * يُنشئ تسوية topup داخلية ويعتمدها فوراً (خطوة واحدة) → يُضاف الرصيد للوكيل
     * مع قيد ledger كامل. تُستخدم عندما تُموّل الإدارة الوكيل مباشرةً.
     */
    public function adminCreditAgent(User $agent, string $amount, User $admin, ?string $reference = null): AgentSettlement
    {
        $settlement = $this->requestTopup($agent, $amount, 0, 'internal', $reference);
        return $this->approveSettlement($settlement, $admin);
    }

    // ============================================================
    // 5. لوحة السيولة
    // ============================================================

    /**
     * AMIAL-AGENT-PORTAL-001 — كشف حركة الرصيد (السيولة) عبر فترة.
     *
     * يعيد صفوف agent_float_logs اليومية (افتتاحي/إيداعات/سحوبات/شحن/عمولة/ختامي/عدد)
     * + إجماليات الفترة. يصلح لجدول «كشف حركة الرصيد» في لوحة الوكيل.
     */
    public function getFloatStatement(int $agentUserId, ?string $from = null, ?string $to = null): array
    {
        $fromDate = $from ? Carbon::parse($from)->startOfDay() : Carbon::now()->subDays(30)->startOfDay();
        $toDate = $to ? Carbon::parse($to)->endOfDay() : Carbon::now()->endOfDay();

        $logs = AgentFloatLog::where('agent_user_id', $agentUserId)
            ->whereBetween('log_date', [$fromDate->toDateString(), $toDate->toDateString()])
            ->orderByDesc('log_date')
            ->get();

        $rows = $logs->map(fn ($l) => [
            'date' => Carbon::parse($l->log_date)->toDateString(),
            'opening_float' => (string) $l->opening_float,
            'cash_in_total' => (string) $l->cash_in_total,       // إيداعات للعملاء (خصم سيولة)
            'cash_out_total' => (string) $l->cash_out_total,     // سحوبات من العملاء (إضافة سيولة)
            'topup_total' => (string) $l->topup_total,           // شحن رصيد
            'commission_earned' => (string) $l->commission_earned,
            'closing_float' => (string) $l->closing_float,
            'transaction_count' => (int) $l->transaction_count,
        ])->values()->all();

        $sum = fn (string $col) => (string) $logs->reduce(
            fn ($carry, $l) => bcadd($carry, (string) $l->{$col}, 4), '0'
        );

        return [
            'from' => $fromDate->toDateString(),
            'to' => $toDate->toDateString(),
            'rows' => $rows,
            'totals' => [
                'cash_in_total' => $sum('cash_in_total'),
                'cash_out_total' => $sum('cash_out_total'),
                'topup_total' => $sum('topup_total'),
                'commission_earned' => $sum('commission_earned'),
                'transaction_count' => (int) $logs->sum('transaction_count'),
            ],
        ];
    }

    public function getFloatDashboard(int $agentUserId): array
    {
        $profile = AgentProfile::where('user_id', $agentUserId)->first();
        $todayLog = $this->getTodayFloatLog($agentUserId);
        $wallet = $this->guard->getWallet($agentUserId);
        $currentFloat = (string)($wallet?->current_balance ?? '0');

        // تنبيه السيولة المنخفضة
        $lowFloat = $profile && bccomp($currentFloat, (string)$profile->min_float_balance, 4) <= 0;

        return [
            'current_float' => $currentFloat,
            'today' => [
                'opening_float' => (string)$todayLog->opening_float,
                'cash_in_total' => (string)$todayLog->cash_in_total,
                'cash_out_total' => (string)$todayLog->cash_out_total,
                'topup_total' => (string)$todayLog->topup_total,
                'commission_earned' => (string)$todayLog->commission_earned,
                'transaction_count' => $todayLog->transaction_count,
            ],
            'limits' => $profile ? [
                'daily_cash_in_limit' => (string)$profile->daily_cash_in_limit,
                'daily_cash_in_remaining' => bcsub(
                    (string)$profile->daily_cash_in_limit,
                    (string)$todayLog->cash_in_total, 4
                ),
                'single_transaction_limit' => (string)$profile->single_transaction_limit,
            ] : null,
            'low_float_warning' => $lowFloat,
            'agent_level' => $profile?->agent_level,
        ];
    }

    /**
     * إحصاءات شبكة الموزّع (الصرّافون تحته).
     */
    public function getDistributorNetwork(int $distributorUserId): array
    {
        $distributor = AgentProfile::where('user_id', $distributorUserId)->first();
        if (!$distributor || !$distributor->isDistributor()) {
            throw new RuntimeException('ليس موزّعاً');
        }

        $subAgents = AgentProfile::where('parent_agent_id', $distributor->id)
            ->with('user:id,f_name,l_name,phone')
            ->get()
            ->map(fn($sub) => [
                'user_id' => $sub->user_id,
                'business_name' => $sub->business_name,
                'city' => $sub->location_city,
                'status' => $sub->status,
                'float' => (string)($this->guard->getWallet($sub->user_id)?->current_balance ?? '0'),
            ]);

        return [
            'distributor_id' => $distributorUserId,
            'sub_agents_count' => $subAgents->count(),
            'sub_agents' => $subAgents,
        ];
    }
}
