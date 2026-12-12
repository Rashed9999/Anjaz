<?php

namespace App\Services;

use App\Support\Agent\AgentCompanyStatus;
use App\CentralLogics\Helpers;

use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\NotificationService;
use App\Traits\TransactionTrait;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * AMIAL-CUSTOMER-WITHDRAW-001 — السحب المبدوء من العميل.
 *
 * التدفّق:
 *   1) request(): العميل يطلب → حجز (amount+fee) فوراً → عملية pending برقم ومؤقّت.
 *   2) cancel(): العميل يلغي قبل التنفيذ → فكّ الحجز.
 *   3) execute(): الوكيل يُدخل رقم العملية + معرّف العميل → صرف المحجوز،
 *      إضافة للوكيل (amount + عمولة)، ربح المنصّة، حالة completed.
 *   4) expireStale(): فكّ حجز العمليات المنتهية.
 *
 * لا SMS OTP: موافقة العميل مثبتة لأنه أنشأ الطلب بنفسه على جهازه.
 */
class CustomerWithdrawService
{
    use TransactionTrait;

    public function request(User $customer, string $amount): WithdrawalRequest
    {
        $amount = MoneyService::normalize($amount);
        if (!MoneyService::isPositive($amount)) {
            throw new InvalidArgumentException('مبلغ السحب يجب أن يكون موجباً');
        }
        // AMIAL-MERCHANT-CASHOUT-001 — حساب التاجر يسحب من بابه هو (PIN وحدود
        // وتحقّق إلزامي عند الوكيل)، لا من باب العميل الذي لا يطبّق شيئاً منها عليه.
        if ((int) $customer->type === MERCHANT_TYPE) {
            throw new RuntimeException('حساب التاجر يسحب من «سحب نقدي عبر وكيل» في لوحة التاجر.');
        }
        // السحب النقدي خدمة Tier 1+ للعميل الفردي. لا يمتد هذا الفحص إلى
        // الوكيل الذي ينفذ الصرف لاحقاً؛ له حدود وسياسات وكالة مستقلة.
        $this->assertIndividualCustomerTransactionAllowed($customer->id, $amount, 'cash_out');
        $this->assertFinancialEligibility($customer->id, 'cash_out');
        // AMIAL-BUSINESS-AML-001 — الطلب هو لحظة القرار (التنفيذ عند الوكيل صرفٌ لحجزٍ
        // قائم)، فيُفحص هنا قبل الحجز. كان يمرّ بلا فحص.
        $this->screenAml($customer->id, null, 'cash_out', $amount);

        $breakdown = app(FeeService::class)->calculate('CASH_OUT', $amount, ['applies_to' => 'customer']);

        return $this->createRequest($customer, $amount, $breakdown, 'customer', (int) config('amial.withdraw.expiry_minutes', 45));
    }

    /**
     * AMIAL-MERCHANT-CASHOUT-001 — مالك المنشأة يحوّل رصيد محفظته نقداً عند أي وكيل.
     *
     * الآلية نفسها (حجز · رقم عملية · صرف الوكيل · عمولته · القيود)، بسياسة التاجر:
     *   - المالك الموثّق وحده (المتحكّم يتحقّق من PIN).
     *   - حدٌّ للطلب وحدٌّ يومي؛ ما فوقهما عبر طلب المستحقات الإداري.
     *   - رسم سحب التاجر إن عرّفته الإدارة، وإلا رسم سحب العميل نفسه.
     *   - التنفيذ يشترط تحقّق الوكيل من هاتف المالك أو رقم حسابه.
     */
    public function requestAsMerchant(User $merchant, string $amount): WithdrawalRequest
    {
        $amount = MoneyService::normalize($amount);
        if (!MoneyService::isPositive($amount)) {
            throw new InvalidArgumentException('مبلغ السحب يجب أن يكون موجباً');
        }
        $profile = \App\Models\MerchantProfile::where('user_id', $merchant->id)->first();
        if ((int) $merchant->type !== MERCHANT_TYPE || !$profile) {
            throw new RuntimeException('سحب التاجر متاح لمالك المنشأة فقط');
        }
        if ($profile->verification_status !== 'verified' || !(bool) $merchant->is_active) {
            throw new RuntimeException('أكمل توثيق المنشأة لتفعيل السحب النقدي');
        }
        $this->assertFinancialEligibility($merchant->id, 'cash_out');

        $max = MoneyService::normalize((string) config('amial.merchant_cash_out.max_per_request', '500000'));
        if (MoneyService::compare($amount, $max) > 0) {
            throw new RuntimeException('المبلغ أكبر من حدّ السحب عبر الوكيل ('.$max.' ر.ي). للمبالغ الأكبر اطلب سحب المستحقات من الإدارة.');
        }
        $today = (string) WithdrawalRequest::where('customer_user_id', $merchant->id)->where('requester_type', 'merchant')
            ->whereIn('status', ['pending', 'completed'])->where('created_at', '>=', today())->sum('amount');
        $daily = MoneyService::normalize((string) config('amial.merchant_cash_out.daily_limit', '2000000'));
        if (MoneyService::compare(MoneyService::add(MoneyService::normalize($today ?: '0'), $amount), $daily) > 0) {
            throw new RuntimeException('يتجاوز حدّ السحب اليومي عبر الوكلاء ('.$daily.' ر.ي).');
        }

        $breakdown = $this->merchantCashOutFee($merchant, $amount);

        $this->screenAml($merchant->id, null, 'merchant_cash_out', $amount);

        return $this->createRequest($merchant, $amount, $breakdown, 'merchant', (int) config('amial.merchant_cash_out.expiry_minutes', 60));
    }

    /** رسم سحب التاجر: رسم التاجر إن عرّفته الإدارة، وإلا رسم العميل. مصدرٌ واحد للطلب والعرض. */
    public function merchantCashOutFee(User $merchant, string $amount): array
    {
        $fees = app(FeeService::class);
        $zone = $merchant->zone_code ?? 'SOUTH';

        return $fees->activeScheme('CASH_OUT', $zone, 'merchant')
            ? $fees->calculate('CASH_OUT', $amount, ['applies_to' => 'merchant', 'zone_code' => $zone])
            : $fees->calculate('CASH_OUT', $amount, ['applies_to' => 'customer']);
    }

    private function createRequest(User $customer, string $amount, array $breakdown, string $requesterType, int $expiryMinutes): WithdrawalRequest
    {
        $fee = $breakdown['fee'];
        $totalDebit = MoneyService::add($amount, $fee); // صاحب الطلب يدفع المبلغ + الرسم

        return DB::transaction(function () use ($customer, $amount, $fee, $breakdown, $totalDebit, $expiryMinutes, $requesterType) {
            OperationControl::withdraw($requesterType, $amount);
            app(ServiceControlRegistry::class)->assertAdmissionOpen(
                ServiceControlRegistry::CASH_OUT,
                ServiceControlRegistry::SHARED,
            );
            // حجز المبلغ فوراً (يمنع الإنفاق المزدوج قبل وصول الوكيل)
            $this->guard()->hold($customer->id, $totalDebit, 'withdraw_request_hold');

            $req = WithdrawalRequest::create([
                'op_code' => $this->generateOpCode(),
                'customer_user_id' => $customer->id,
                'requester_type' => $requesterType,
                'amount' => $amount,
                'fee' => $fee,
                'agent_commission' => $breakdown['agent_commission'],
                'platform_profit' => $breakdown['platform_profit'],
                'total_debit' => $totalDebit,
                'fee_scheme_id' => $breakdown['scheme_id'],
                'fee_scheme_version' => $breakdown['scheme_version'],
                'status' => 'pending',
                'expires_at' => now()->addMinutes($expiryMinutes),
                'zone_code' => $customer->zone_code ?? 'SOUTH',
            ]);

            // AMIAL-LEDGER-CASHOUT-001 — الحجزُ يُرحَّل ساعةَ يقع، لا عند
            // الصرف. وداخلَ المعاملة: إمّا أن يتمّ الحجزُ وقيدُه معاً وإمّا
            // لا يتمّ شيء. (‏وهذا سببُ حذف `safeLedgerPost`.)
            $this->ledgerCashOutRequested(
                customerUserId: $customer->id,
                totalDebit: $totalDebit,
                sourceId: (string) $req->id,
            );

            $this->audit()->record([
                'actor_type' => 'customer', 'actor_user_id' => $customer->id,
                'action' => 'withdraw_request', 'decision_code' => 'WITHDRAW_PENDING',
                'severity' => 'info', 'zone_code' => $req->zone_code,
                'context' => ['op_code' => $req->op_code, 'amount' => $amount],
            ]);

            // AMIAL-NOTIFICATIONS-001 — إشعار العميل بإنشاء الطلب
            try {
                app(NotificationService::class)->dispatch(
                    $customer,
                    'withdraw_pending',
                    'طلب سحب جديد',
                    "تم إنشاء طلب سحب بمبلغ " . Helpers::money($req->amount) . " ر.ي. رقم العملية: {$req->op_code}. اذهب لأقرب وكيل.",
                    data: [
                        'op_code' => $req->op_code,
                        'amount' => (string)$req->amount,
                        'expires_at' => $req->expires_at->toIso8601String(),
                        'request_id' => $req->id,
                    ],
                );
            } catch (\Throwable $e) {
                logger()->warning('Withdraw notification failed: ' . $e->getMessage());
            }

            return $req;
        });
    }

    public function cancel(User $customer, int $requestId): WithdrawalRequest
    {
        return DB::transaction(function () use ($customer, $requestId) {
            $req = WithdrawalRequest::where('id', $requestId)
                ->where('customer_user_id', $customer->id)
                ->lockForUpdate()
                ->firstOrFail();

            // AMIAL-FIX(WITHDRAW-CANCEL): الملغاة/المنتهية سلفاً = نجاح صامت
            // (idempotent) — لا نرمي خطأً يمنع المستخدم من إغلاق الشاشة.
            if (in_array($req->status, ['cancelled', 'expired'], true)) {
                return $req;
            }
            if ($req->status !== 'pending') {
                throw new RuntimeException('لا يمكن إلغاء عملية غير معلّقة');
            }

            $this->releaseRequest($req, $req->expires_at->isPast() ? 'expired' : 'cancelled');

            return $req;
        });
    }

    /**
     * تنفيذ الوكيل. $identifier = هاتف العميل أو رقم حسابه أو هويته الوطنية.
     */
    /**
     * AGT-GAP-001/002 — `$context` يحمل سياقَ الشباك (الفرع والورديّة والصرّاف) حين
     * يُنفَّذ السحبُ من شباك وكيل: `branch_id` و`branch_name` و`branch_code` و`shift_id`
     * و`staff_id` و`teller_name` و`teller_code`. فيُكتب في `metadata` القيد والإيصال
     * فتقرؤه محرّكاتُ التسوية والتقارير، ويمرّ الإيصالُ من حارس الفروع. وغيابُه (مسار
     * تطبيق العميل/الوكيل المباشر) لا يغيّر شيئاً ممّا كان.
     *
     * @param  array<string, mixed>  $context
     */
    public function execute(User $agent, string $opCode, string $identifier, array $context = []): array
    {
        $result = DB::transaction(function () use ($agent, $opCode, $identifier, $context) {
            $req = WithdrawalRequest::where('op_code', $opCode)->lockForUpdate()->first();
            if (!$req) {
                throw new RuntimeException('رقم العملية غير صحيح');
            }
            if ($req->status === 'completed') {
                throw new RuntimeException('تم تنفيذ هذه العملية مسبقاً');
            }
            if ($req->status !== 'pending') {
                throw new RuntimeException('العملية ملغاة أو منتهية');
            }

            OperationControl::check('payout:agent-'.$req->id);
            OperationControl::check('cashout:'.$agent->id, (string) $req->amount);
            if ($req->expires_at->isPast()) {
                $this->releaseRequest($req, 'expired');
                return null;
            }

            // AMIAL-WITHDRAW-FIX: رقم العملية (op_code) هو المُصرّح الفعلي. تأكيد
            // الهوية اختياري (دفاع في العمق) — يُطابَق فقط إن أدخله الوكيل، ولا
            // يمنع تنفيذ عملية صحيحة. سابقاً كان إجبارياً ويقارن الهاتف حرفياً
            // (777… ≠ 967777…) فيرمي خطأً ولا تُسجَّل المعاملة إطلاقاً.
            $identifier = trim($identifier);
            // سحب التاجر: مبالغه أكبر، فلا يكفي رقم العملية؛ يتحقّق الوكيل من صاحبه.
            if ($req->requester_type === 'merchant' && $identifier === '') {
                throw new RuntimeException('أدخل هاتف التاجر أو رقم حسابه للتحقق قبل الصرف');
            }
            if ($identifier !== '' && !$this->identifierMatches($req->customer_user_id, $identifier)) {
                throw new RuntimeException('معرّف العميل لا يطابق صاحب العملية');
            }

            // AGT-GAP-006 — إيقاف الشركة الأم أو الوكيل يمنع تنفيذ السحب عند المال.
            $agentStatus = AgentCompanyStatus::inspect((int) $agent->id);
            if (!$agentStatus['operable']) {
                throw new RuntimeException((string) $agentStatus['reason']);
            }
            $companyId = (int) (\App\Models\Agent\AgentBranch::where('branch_user_id', $agent->id)->value('agent_user_id') ?? 0);
            if ($companyId > 0) {
                $companyStatus = AgentCompanyStatus::inspect($companyId);
                if (!$companyStatus['operable']) {
                    throw new RuntimeException((string) $companyStatus['reason']);
                }
            }

            // النقد يخرج من درج الوكيل هنا؛ لذلك يُفحص حد السحب لا حد الإيداع.
            app(AgentNetworkService::class)->assertCashOutAllowed($agent->id, (string)$req->amount);

            $adminId = \App\CentralLogics\Helpers::get_admin_id();
            $agentCredit = MoneyService::add((string)$req->amount, (string)$req->agent_commission);
            $txId = $this->newTransactionId();

            // يربط صفوف Transaction التالية بطلب السحب قبل إنشائها. بذلك
            // يعرف CustomerTurnoverObserver أنها تسوية لحجز قائم ولا
            // يسجّل أصل المبلغ مرةً ثانية بجانب WithdrawalTurnoverObserver.
            $req->update(['transaction_id' => $txId]);

            // 1) صرف المحجوز من العميل (المال غادر)
            $this->assertHoldsCovered($req);
            $this->guard()->captureHold($req->customer_user_id, (string)$req->total_debit, 'withdraw_execute');
            // 2) إضافة للوكيل: المبلغ (تعويض النقد) + العمولة
            $this->guard()->credit($agent->id, $agentCredit, 'withdraw_agent_credit');
            // 3) ربح المنصّة
            if (MoneyService::isPositive((string)$req->platform_profit)) {
                $this->guard()->creditAdminCharge($adminId, (string)$req->platform_profit);
            }

            // قيود محاسبية
            $this->recordTransaction([
                'transaction_id' => $txId,
                'ref_trans_id' => $txId,
                'user_id' => $req->customer_user_id,
                'transaction_type' => 'cash_out',
                'debit' => (string)$req->total_debit,
                'charge' => (string)$req->fee,
                'fee_scheme_id' => $req->fee_scheme_id,
                'fee_scheme_version' => $req->fee_scheme_version,
                'reference_id' => $agent->id,
                'zone_code' => $req->zone_code,
            ]);
            $this->recordTransaction([
                'transaction_id' => (string) \Illuminate\Support\Str::ulid(),
                'ref_trans_id' => $txId,
                'user_id' => $agent->id,
                'transaction_type' => 'cash_out',
                'credit' => $agentCredit,
                'reference_id' => $req->customer_user_id,
                'zone_code' => $req->zone_code,
            ]);
            if (MoneyService::isPositive((string)$req->platform_profit)) {
                $this->recordTransaction([
                    'transaction_id' => (string) \Illuminate\Support\Str::ulid(),
                    'ref_trans_id' => $txId,
                    'user_id' => $adminId,
                    'transaction_type' => ADMIN_CHARGE,
                    'credit' => (string)$req->platform_profit,
                    'reference_id' => $req->customer_user_id,
                    'zone_code' => $req->zone_code,
                ]);
            }

            // تسجيل حركة سيولة الوكيل
            app(AgentNetworkService::class)->recordFloatMovement($agent->id, 'cash_out', (string)$req->amount);

            // AMIAL-MERCHANT-CASHOUT-001 — أميال أعمال تقيّد السحب في دفترها (من المحفظة
            // إلى الصندوق والرسم مصروفاً)، فيبقى دفترها مطابقاً لرصيد المحفظة هنا.
            if ($req->requester_type === 'merchant'
                && ($link = \App\Models\BusinessGateway\BusinessLink::where('merchant_user_id', $req->customer_user_id)->first())) {
                app(\App\Services\BusinessGateway\BusinessOutbox::class)->record($link, 'merchant_cash_out.completed', [
                    'withdrawal_id' => (string) $req->id, 'transaction_id' => $txId,
                    'amount' => MoneyService::normalize((string) $req->amount), 'fee' => MoneyService::normalize((string) $req->fee),
                    'net_amount' => MoneyService::normalize((string) $req->amount), 'total_debit' => MoneyService::normalize((string) $req->total_debit),
                    'currency' => (string) config('amial_business.wallet_currency', 'YER'),
                    'completed_at' => now()->toIso8601String(),
                ]);
            }

            // **الصرفُ يُرحَّل**: من الحجز إلى الوكيل وإلى إيراد المنصّة.
            // ولا خصمَ من العميل هنا — خُصم عند الطلب.
            $this->ledgerCashOutExecuted(
                agentUserId: (int) $agent->id,
                amount: (string) $req->amount,
                agentCommission: (string) $req->agent_commission,
                platformProfit: (string) $req->platform_profit,
                sourceId: (string) $req->id,
                transactionId: $txId,
                metadata: array_merge($context, [
                    'fee_code' => 'CASH_OUT',
                    'op_code' => $opCode,
                    'fee' => MoneyService::normalize((string) $req->fee),
                    'commission' => MoneyService::normalize((string) $req->agent_commission),
                    'cash_paid' => MoneyService::normalize((string) $req->amount),
                    'agent_credit' => MoneyService::normalize($agentCredit),
                ]),
            );

            $req->update([
                'status' => 'completed',
                'agent_user_id' => $agent->id,
                'transaction_id' => $txId,
                'completed_at' => now(),
            ]);

            $this->audit()->record([
                'actor_type' => 'agent', 'actor_user_id' => $agent->id,
                'subject_type' => 'user', 'subject_id' => $req->customer_user_id,
                'action' => 'withdraw_execute', 'decision_code' => 'WITHDRAW_COMPLETED',
                'severity' => 'info', 'transaction_id' => $txId, 'zone_code' => $req->zone_code,
                'context' => ['op_code' => $opCode, 'amount' => (string)$req->amount],
            ]);

            // AMIAL-NOTIFICATIONS-001 — إشعار العميل بنجاح السحب
            try {
                $customer = \App\Models\User::find($req->customer_user_id);
                if ($customer) {
                    app(NotificationService::class)->dispatch(
                        $customer,
                        'withdrawal_completed',
                        'تم سحب المبلغ بنجاح',
                        "تم استلام " . Helpers::money($req->amount) . " ر.ي من الوكيل. رقم العملية: {$opCode}.",
                        data: [
                            'op_code' => $opCode,
                            'amount' => (string)$req->amount,
                            'agent_id' => $agent->id,
                            'transaction_id' => $txId,
                        ],
                    );
                }
            } catch (\Throwable $e) {
                logger()->warning('Withdraw completion notification failed: ' . $e->getMessage());
            }

            // AMIAL-RECEIPTS-002: إصدار إيصال للعميل عند اكتمال السحب.
            //
            // كان مسار السحب المبدوء من العميل هو المسار المالي الوحيد الذي لا
            // يُصدر إيصالاً — فتظهر كل العمليات في «الإيصالات» و«آخر العمليات»
            // إلا السحوبات. المستخدم يرى مالاً غادر حسابه بلا مستند يُثبته.
            //
            // يُصدَر بعد نجاح كل القيود، ويلتقط أي خطأ بصمت عبر
            // safeIssueSingleReceipt — العملية المالية تمّت، وفشل الإيصال
            // يُسجَّل ولا يُبطلها.
            $receiptPayload = [
                'user_id' => $req->customer_user_id,
                'counterparty_user_id' => $agent->id,
                'reference_transaction_id' => $txId,
                'receipt_type' => 'cash_out',
                'amount' => (string) $req->amount,
                'fee' => (string) $req->fee,
                'zone_code' => $req->zone_code,
                'metadata' => array_merge($context, [
                    'op_code' => $opCode,
                    'agent_user_id' => $agent->id,
                    'channel' => 'customer_withdraw',
                ]),
            ];
            if (isset($context['branch_id'])) {
                $receiptPayload['reference_type'] = 'agent_branch';
                $receiptPayload['reference_id'] = (int) $context['branch_id'];
            }
            $receiptNumber = $this->safeIssueSingleReceipt('debit', $receiptPayload);

            // رقم الإيصال يُعاد ليطبعه الصرّاف للعميل الواقف أمامه.
            return [
                'transaction_id' => $txId,
                'receipt_number' => $receiptNumber,
                'request' => $req->fresh(),
            ];
        });
        if ($result === null) {
            throw new \App\Exceptions\WithdrawalExpired('العملية ملغاة أو منتهية');
        }
        return $result;
    }

    public function expireStale(int $limit = 200): int
    {
        if ($limit < 1) {
            return 0;
        }
        $rows = WithdrawalRequest::where('status', 'pending')->where('expires_at', '<', now())
            ->select('id')->lazyById(min($limit, 200));
        $count = 0;
        foreach ($rows as $row) {
            try {
                $count += (int) $this->expirePending($row->id);
            } catch (\App\Exceptions\WithdrawalHoldMismatch $error) {
                logger()->warning($error->getMessage(), ['withdrawal_id' => $row->id]);
            }
            if ($count >= $limit) {
                break;
            }
        }
        return $count;
    }

    public function expirePending(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $row = WithdrawalRequest::whereKey($id)->lockForUpdate()->first();
            if (!$row || $row->status !== 'pending' || !$row->expires_at->isPast()) {
                return false;
            }
            $this->releaseRequest($row, 'expired');
            return true;
        });
    }

    private function releaseRequest(WithdrawalRequest $req, string $status): void
    {
        $wallet = $this->guard()->lockWallet($req->customer_user_id);
        $amount = (string) $req->total_debit;
        // Legacy repair: only finish a wallet-only release when the ledger
        // shows the exact missing credit and no other withdrawal is pending.
        $alreadyReleased = MoneyService::compare((string) $wallet->held_balance, '0') === 0
            && !WithdrawalRequest::where('customer_user_id', $req->customer_user_id)
                ->where('status', 'pending')->where('id', '!=', $req->id)->lockForUpdate()->first(['id'])
            && \App\Models\Ledger\LedgerJournalEntry::where('idempotency_key', 'cash_out_req_' . $req->id)->exists()
            && MoneyService::compare((string) $wallet->current_balance, MoneyService::add(
                (string) $this->ledgerService()->getOrCreateUserWallet($req->customer_user_id)->current_balance, $amount
            )) === 0;
        if (!$alreadyReleased) {
            $this->assertHoldsCovered($req);
            $this->guard()->releaseHold($req->customer_user_id, $amount, 'withdraw_' . $status);
        }
        $this->ledgerCashOutReleased($req->customer_user_id, $amount, (string) $req->id, $status);
        $req->update(['status' => $status]);
    }

    private function assertHoldsCovered(WithdrawalRequest $req): void
    {
        $id = $req->customer_user_id;
        $wallet = $this->guard()->lockWallet($id);
        // Current locking reads also work inside a longer caller transaction.
        $reservations = [
            WithdrawalRequest::where('customer_user_id', $id)->where('status', 'pending')->lockForUpdate()->sum('total_debit'),
            \App\Models\BillPaymentOrder::where('user_id', $id)->where('funds_state', 'held')->lockForUpdate()->sum('total_debited'),
            \App\Models\WrongTransferClaim::where('recipient_user_id', $id)->lockForUpdate()->sum('held_amount'),
            \App\Models\MerchantPayoutRequest::where('merchant_user_id', $id)
                ->whereIn('status', ['pending', 'approved'])->lockForUpdate()->sum('amount'),
            \App\Models\AgentSettlement::where('agent_user_id', $id)
                ->where('settlement_type', 'payout')->where('status', 'pending')->lockForUpdate()->sum('amount'),
        ];
        $required = '0';
        foreach ($reservations as $reserved) {
            $required = MoneyService::add($required, (string) $reserved);
        }
        if (MoneyService::compare((string) $wallet->held_balance, $required) < 0) {
            throw new \App\Exceptions\WithdrawalHoldMismatch('تحتاج حجوزات المحفظة إلى مطابقة قبل إتمام السحب');
        }
    }

    private function generateOpCode(): string
    {
        do {
            $code = (string) random_int(100000000, 999999999); // 9 أرقام
        } while (WithdrawalRequest::where('op_code', $code)->exists());
        return $code;
    }

    /** يطابق معرّف العميل: هاتف أو رقم حساب (الحقلان الموثوقان على users). */
    private function identifierMatches(int $customerId, string $identifier): bool
    {
        $identifier = trim($identifier);
        $customer = User::find($customerId);
        if (!$customer) return false;

        // AMIAL-WITHDRAW-FIX: توحيد صيغة الهاتف — الوكيل قد يُدخل الرقم المحلّي
        // (777…) بينما المخزَّن بصيغة الدولة (967777…). نطابق كل الصيغ المكافئة.
        $inputVariants = \App\Support\Phone::variants($identifier);
        $storedVariants = !empty($customer->phone) ? \App\Support\Phone::variants($customer->phone) : [];
        if (array_intersect($inputVariants, $storedVariants)) return true;
        if (!empty($customer->account_number) && $customer->account_number === $identifier) return true;

        // ملاحظة: الهوية الوطنية تُخزَّن مجزّأة في سجلّات الفحص لا كحقل عميل موثوق،
        // فلا نطابق عليها هنا. الوكيل يرى بطاقة العميل بصرياً للتأكيد، ورقم العملية
        // (op_code) هو المُصرّح الفعلي الذي أنشأه العميل بنفسه.
        return false;
    }
}
