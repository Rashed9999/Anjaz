<?php

namespace App\Services;

use App\Exceptions\InsufficientBalanceException;
use App\Models\EMoney;
use Illuminate\Support\Facades\DB;

/**
 * AMIAL-REFACTOR-CORE-001
 *
 * FinancialGuardService — الطبقة المركزية الوحيدة المسموح لها بفحص + خصم رصيد.
 *
 * كل دالة في TransactionTrait تستدعي هذا الـ Service بدلاً من القراءة/الكتابة
 * المباشرة على EMoney. الهدف:
 *
 *   1. ضمان lockForUpdate في كل قراءة سيتبعها خصم.
 *   2. ضمان إجراء الفحص داخل DB::transaction (يرمي exception لو لا).
 *   3. ضمان رمي InsufficientBalanceException بدلاً من `return null` الغامض.
 *   4. كتابة decision في audit_decisions تلقائياً.
 *
 * مهم: هذا Service لا يبدأ DB::transaction — يفترض أن الـ caller داخل واحدة.
 * هذا متعمد لأن العملية المالية الواحدة تتضمن عدة خصم/إضافة كذرات،
 * وكلها يجب أن تكون في نفس الـ transaction.
 */
class FinancialGuardService
{
    public function __construct(
        private readonly AuditService $audit,
    ) {}

    /**
     * AMIAL-STOLEN-PHONE-SHIELD-001 — يمنع أي سحب أو تحويل أو سداد صادر
     * طوال فترة الحجز الأمني الاحترازي (`security_hold_until`) عبر جميع الخدمات المالية.
     */
    public function assertNotUnderSecurityHold(\App\Models\User|int $userOrId): void
    {
        $userId = $userOrId instanceof \App\Models\User ? (int) $userOrId->id : (int) $userOrId;
        $query = \App\Models\User::whereKey($userId)->useWritePdo();
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }
        $user = $query->first();
        if (! $user) {
            throw new \RuntimeException("User {$userId} not found");
        }

        if ($user->security_hold_until && $user->security_hold_until->isFuture()) {
            $this->audit->record([
                'actor_type' => 'system',
                'actor_user_id' => $userId,
                'subject_type' => 'user',
                'subject_id' => (string) $userId,
                'action' => 'TRANSACTION_BLOCKED_BY_HOLD',
                'decision_code' => 'TX_SECURITY_HOLD',
                'reason' => 'User is in security hold until ' . $user->security_hold_until,
                'severity' => 'warning',
                'context' => [
                    'security_hold_reason' => $user->security_hold_reason,
                ],
            ]);
            throw new \RuntimeException('Account is in security hold until ' . $user->security_hold_until->toIso8601String());
        }
    }

    /**
     * يقفل صف المحفظة ويعيده. يستخدم SELECT ... FOR UPDATE.
     *
     * @throws \RuntimeException إن لم تكن داخل DB::transaction.
     */
    /**
     * AMIAL-SCALE-DEADLOCK-001 — يقفل عدة محافظ بترتيب ثابت (الأصغر user_id أولاً)
     * لمنع الـ deadlock عند العمليات المتعاكسة (A→B و B→A متزامنين).
     * يُستدعى أول كل عملية تلمس أكثر من محفظة، قبل أي debit/credit.
     */
    public function lockWalletsOrdered(array $userIds): void
    {
        $this->assertInTransaction();
        $ids = array_values(array_unique(array_filter($userIds)));
        sort($ids, SORT_NUMERIC); // ترتيب تصاعدي ثابت عبر كل العمليات
        foreach ($ids as $id) {
            $this->lockWallet((int) $id);
        }
    }

    /**
     * AMIAL-MULTI-CURRENCY-002 — **والعملةُ معاملٌ أخيرٌ افتراضُه الأساس.**
     *
     * فكلُّ نداءٍ قائمٍ في المشروع — وهي مئات — يبقى يعني الريالَ حرفاً
     * بحرف، ومن أراد الدولارَ **يقوله**. والصمتُ لا يقود إلى محفظةٍ غير
     * التي كان يقود إليها أمس.
     */
    public function lockWallet(int $userId, string $currency = \App\Support\Money\Currencies::BASE): EMoney
    {
        $this->assertInTransaction();
        $cur = \App\Support\Money\Currencies::normalize($currency);

        $wallet = EMoney::inCurrency($cur)->where('user_id', $userId)->lockForUpdate()->first();

        if (!$wallet) {
            // إنشاء محفظة لو غير موجودة — نادر، لكن آمن (mass assignment محمي في model).
            // ملاحظة: داخل transaction، الإنشاء يلتزم بـ atomicity.
            //
            // **والتصادمُ جوابٌ لا خطأ**: عمليّتان متزامنتان على محفظةٍ لم
            // تُنشأ بعدُ تُخفقان في القراءة معاً ثمّ تُدرجان معاً، فتصطدم
            // الثانيةُ بالمفتاح الفريد `(user_id, currency)`. وهو النمطُ
            // نفسُه الذي أسقط `USER_WALLET_{id}` في الدفتر من قبل — فمن
            // سبقني أنشأه، أقرؤه بقفل.
            try {
                EMoney::create([
                    'user_id' => $userId,
                    'currency' => $cur,
                    'current_balance' => '0.0000',
                    'charge_earned' => '0.0000',
                    'pending_balance' => '0.0000',
                    'held_balance' => '0.0000',
                    'zone_code' => 'SOUTH',
                    'version' => 0,
                ]);
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                // أنشأها غيري بين قراءتي وإدراجي — تُقرأ أدناه بقفل.
            }

            // نعيد القفل (Eloquent::create لا يقفل الصف الجديد)
            $wallet = EMoney::inCurrency($cur)->where('user_id', $userId)->lockForUpdate()->first();
        }

        return $wallet;
    }

    /**
     * يخصم مبلغاً من محفظة المستخدم. يرمي InsufficientBalanceException عند عدم الكفاية.
     *
     * @param int    $userId
     * @param string $amount مبلغ decimal (string)
     * @return EMoney المحفظة بعد التحديث
     */
    /**
     * AMIAL-AGENT-NETWORK-001 (v2.3): قراءة المحفظة بدون قفل (للعرض/الإحصاءات).
     * لا تستخدمها للعمليات المالية — استخدم debit/credit.
     */
    public function getWallet(int $userId, string $currency = \App\Support\Money\Currencies::BASE): ?EMoney
    {
        return EMoney::inCurrency($currency)->where('user_id', $userId)->first();
    }

    /**
     * كلُّ محافظ المستخدم — **مصفوفةً بالعملة، لا مجموعاً.**
     *
     * فجمعُ دولارٍ وريالٍ في رقمٍ واحدٍ ليس مبلغاً من شيء. من أراد رقماً
     * واحداً يحوّل بسعرٍ مذكورِ المصدر (`FxRateService`) ويقول إنّه محوَّل.
     *
     * @return array<string, EMoney>
     */
    public function walletsOf(int $userId): array
    {
        return EMoney::anyCurrency()->where('user_id', $userId)->get()
            ->keyBy(fn (EMoney $w) => (string) $w->currency)->all();
    }

    public function debit(
        int $userId,
        string $amount,
        string $reason = 'debit',
        string $currency = \App\Support\Money\Currencies::BASE,
    ): EMoney {
        $this->assertInTransaction();
        $amount = MoneyService::normalize($amount);

        if (!MoneyService::isPositive($amount)) {
            throw new \InvalidArgumentException('Debit amount must be positive');
        }

        $wallet = $this->lockWallet($userId, $currency);

        if (!MoneyService::gte($wallet->current_balance, $amount)) {
            // log القرار قبل رمي الـ exception
            $this->audit->record([
                'actor_type' => 'system',
                'actor_user_id' => $userId,
                'subject_type' => 'wallet',
                'subject_id' => (string)$userId,
                'action' => 'DEBIT_DENIED',
                'decision_code' => 'TX_INSUFFICIENT_BALANCE',
                'reason' => $reason,
                'severity' => 'warning',
                'context' => [
                    'required' => $amount,
                    'available' => (string)$wallet->current_balance,
                    // **والعملةُ تُقال في سجلّ الرفض**: «لم يكفِ ١٠٠» بلا عملةٍ
                    // ترسل المحقّقَ إلى المحفظة الخطأ. (القاعدة السابعة.)
                    'currency' => (string) $wallet->currency,
                ],
            ]);

            throw new InsufficientBalanceException(
                userId: $userId,
                required: $amount,
                available: (string)$wallet->current_balance,
            );
        }

        $wallet->current_balance = MoneyService::sub($wallet->current_balance, $amount);
        $wallet->version = $wallet->version + 1;
        $wallet->save();

        return $wallet;
    }

    /**
     * يضيف مبلغاً لمحفظة المستخدم. لا فحص مطلوب لكنه atomic ومقفل.
     */
    public function credit(
        int $userId,
        string $amount,
        string $reason = 'credit',
        string $currency = \App\Support\Money\Currencies::BASE,
    ): EMoney {
        $this->assertInTransaction();
        $amount = MoneyService::normalize($amount);

        if (!MoneyService::isPositive($amount)) {
            throw new \InvalidArgumentException('Credit amount must be positive');
        }

        $wallet = $this->lockWallet($userId, $currency);
        $wallet->current_balance = MoneyService::add($wallet->current_balance, $amount);
        $wallet->version = $wallet->version + 1;
        $wallet->save();

        return $wallet;
    }

    /**
     * إضافة لرسوم admin (charge_earned). الأدمن فقط.
     */
    /**
     * AMIAL-SCALE-FEES-001 — يسجّل رسماً للمنصّة دون قفل صف الأدمن الساخن.
     *
     * بدل lockForUpdate على محفظة الأدمن الوحيدة (عنق زجاجة تحت الحمل)، نُدرج
     * قيداً append-only في platform_fee_entries. تُسوّى في رصيد الأدمن دورياً
     * عبر amial:reconcile-fees. الإدراج لا يتنافس على صف ساخن → تحمّل عالٍ.
     *
     * يُعيد محفظة الأدمن (قراءة بلا قفل) للتوافق مع لقطات الرصيد في القيود؛
     * قيمة charge_earned فيها = آخر تسوية (تقريبية للّقطة، والرسم الدقيق في القيد).
     */
    public function creditAdminCharge(int $adminUserId, string $charge, ?array $meta = null): EMoney
    {
        $this->assertInTransaction();
        $charge = MoneyService::normalize($charge);

        if (MoneyService::isPositive($charge)) {
            \App\Models\PlatformFeeEntry::create([
                'admin_user_id' => $adminUserId,
                'amount' => $charge,
                'source_type' => $meta['source_type'] ?? null,
                'transaction_id' => $meta['transaction_id'] ?? null,
                'from_user_id' => $meta['from_user_id'] ?? null,
                'zone_code' => $meta['zone_code'] ?? 'SOUTH',
                'reconciled' => false,
            ]);
        }

        // قراءة بلا قفل (لا تتنافس) — للقطة الرصيد فقط
        $wallet = EMoney::where('user_id', $adminUserId)->first();
        if (!$wallet) {
            $wallet = new EMoney([
                'user_id' => $adminUserId, 'current_balance' => '0.0000',
                'charge_earned' => '0.0000', 'pending_balance' => '0.0000',
                'held_balance' => '0.0000', 'zone_code' => 'SOUTH', 'version' => 0,
            ]);
        }
        return $wallet;
    }

    /**
     * يحجز مبلغاً في held_balance (للدفع الآمن — v0.7 لكن نضع البنية الآن).
     * يخصم من current_balance ويضيف إلى held_balance — صفر-sum.
     */
    public function hold(int $userId, string $amount, string $reason): EMoney
    {
        $this->assertInTransaction();
        $amount = MoneyService::normalize($amount);

        if (!MoneyService::isPositive($amount)) {
            throw new \InvalidArgumentException('يجب أن يكون مبلغ الحجز موجباً');
        }

        $wallet = $this->lockWallet($userId);
        if (!MoneyService::gte($wallet->current_balance, $amount)) {
            throw new InsufficientBalanceException($userId, $amount, (string)$wallet->current_balance);
        }

        $wallet->current_balance = MoneyService::sub($wallet->current_balance, $amount);
        $wallet->held_balance = MoneyService::add($wallet->held_balance, $amount);
        $wallet->version = $wallet->version + 1;
        $wallet->save();

        return $wallet;
    }

    /**
     * AMIAL-WRONG-TRANSFER-001 — يحجز **ما وُجد** حتّى سقف المطلوب.
     *
     * ══════════════════════════════════════════════════════════════════
     * **ولمَ لا تكفي `hold` الصارمة هنا:** دعوى «حوّلتُ إلى الرقم الخطأ»
     * تصل غالباً **بعد** أن أنفق المستلِمُ بعضَ المال. فـ`hold` ترمي
     * `InsufficientBalanceException` عند أوّل ريالٍ ناقص — أي أنّ من
     * أنفق ٦٠ من ١٠٠ **لا يُحجَز منه شيءٌ إطلاقاً**، والأربعون الباقية
     * تُنفَق في الدقائق التالية. فيصير الحرصُ على الدقّة سبباً في ضياع
     * كلِّ المال.
     *
     * فتُحجَز الأربعون، ويُسجَّل النقصُ ذمّةً في `wrong_transfer_claims`.
     *
     * **وهي مرآةُ `releaseHoldUpTo`** ولا تختلف عنها في المبدأ: مسارُ
     * حمايةٍ يأخذ ما استطاع ويقول كم أخذ، ولا يفشل صامتاً ولا يفشل
     * كلّيّاً.
     *
     * @return string المبلغ الذي حُجز فعلاً (قد يكون «0.0000»)
     */
    public function holdUpTo(int $userId, string $amount, string $reason = 'hold_up_to'): string
    {
        $this->assertInTransaction();
        $amount = MoneyService::normalize($amount);

        if (!MoneyService::isPositive($amount)) {
            throw new \InvalidArgumentException('Hold amount must be positive');
        }

        $wallet = $this->lockWallet($userId);

        $toHold = MoneyService::gte($wallet->current_balance, $amount)
            ? $amount
            : MoneyService::normalize($wallet->current_balance);

        if (MoneyService::compare($toHold, '0') <= 0) {
            return MoneyService::normalize('0');
        }

        $wallet->current_balance = MoneyService::sub($wallet->current_balance, $toHold);
        $wallet->held_balance = MoneyService::add($wallet->held_balance, $toHold);
        $wallet->version = $wallet->version + 1;
        $wallet->save();

        $this->audit->record([
            'actor_type' => 'system',
            'actor_user_id' => $userId,
            'subject_type' => 'wallet',
            'subject_id' => (string) $userId,
            'action' => 'HOLD_PARTIAL',
            'decision_code' => 'HOLD_UP_TO',
            'reason' => $reason,
            'severity' => MoneyService::compare($toHold, $amount) < 0 ? 'warning' : 'notice',
            'context' => [
                'requested' => $amount,
                'held' => $toHold,
                'shortfall' => MoneyService::sub($amount, $toHold),
            ],
        ]);

        return $toHold;
    }

    /**
     * يفكّ الحجز ويعيد المبلغ إلى الرصيد المتاح (إلغاء/انتهاء صلاحية).
     * held -= amount ، current += amount — صفر-sum.
     */
    /** Wallet is already locked. Reserve live wrong-transfer holds from all other consumers. */
    private function spendableHold(EMoney $wallet, ?string $claimUlid = null): string
    {
        $claims = \App\Models\WrongTransferClaim::query()
            ->where('recipient_user_id', $wallet->user_id)
            ->whereIn('status', \App\Models\WrongTransferClaim::LIVE)
            ->orderBy('id')->lockForUpdate()->get(['claim_ulid', 'held_amount']);
        $reserved = '0.0000';
        $own = null;
        foreach ($claims as $claim) {
            $reserved = MoneyService::add($reserved, $claim->held_amount);
            if ($claimUlid !== null && $claim->claim_ulid === $claimUlid) $own = (string) $claim->held_amount;
        }
        if (MoneyService::compare($wallet->held_balance, $reserved) < 0) {
            throw new \DomainException('إجمالي الحجز لا يغطي المطالبات المسجلة؛ يلزم المطابقة.');
        }
        if ($claimUlid !== null) {
            if ($own === null) throw new \DomainException('حجز المطالبة غير موجود.');
            return $own;
        }
        return MoneyService::sub($wallet->held_balance, $reserved);
    }

    public function releaseHold(int $userId, string $amount, string $reason = 'release_hold', ?string $claimUlid = null): EMoney
    {
        $this->assertInTransaction();
        $amount = MoneyService::normalize($amount);

        if (!MoneyService::isPositive($amount)) {
            throw new \InvalidArgumentException('يجب أن يكون مبلغ الحجز موجباً');
        }

        $wallet = $this->lockWallet($userId);
        if (!MoneyService::gte($this->spendableHold($wallet, $claimUlid), $amount)) {
            throw new \RuntimeException("لا يوجد محجوز كافٍ لفكّه (user={$userId})");
        }

        $wallet->held_balance = MoneyService::sub($wallet->held_balance, $amount);
        $wallet->current_balance = MoneyService::add($wallet->current_balance, $amount);
        $wallet->version = $wallet->version + 1;
        $wallet->save();

        return $wallet;
    }

    /**
     * AMIAL-FIX(WITHDRAW-CANCEL): يفكّ من الحجز «ما هو موجود فعلاً» حتى سقف
     * المبلغ المطلوب، بدل الرمي عند النقص. لمسارات الإلغاء/انتهاء الصلاحية
     * فقط — حيث قد يكون الحجز حُرّر جزئياً من مسار آخر (كنس انتهاء الصلاحية،
     * إعادة بذر تجريبية…) ولا يجوز أن يبقى الطلب عالقاً بلا إلغاء.
     * تبقى releaseHold الصارمة للمسارات المالية الاعتيادية.
     *
     * @return string المبلغ الذي فُكّ فعلاً (قد يكون 0)
     */
    public function releaseHoldUpTo(int $userId, string $amount, string $reason = 'release_hold'): string
    {
        $this->assertInTransaction();
        $amount = MoneyService::normalize($amount);

        $wallet = $this->lockWallet($userId);
        $available = $this->spendableHold($wallet);
        $toRelease = MoneyService::gte($available, $amount) ? $amount : $available;

        if (MoneyService::compare($toRelease, '0') <= 0) {
            return MoneyService::normalize('0');
        }

        $wallet->held_balance = MoneyService::sub($wallet->held_balance, $toRelease);
        $wallet->current_balance = MoneyService::add($wallet->current_balance, $toRelease);
        $wallet->version = $wallet->version + 1;
        $wallet->save();

        return $toRelease;
    }

    /**
     * يصرف المبلغ المحجوز نهائياً (يخرج من المحفظة) — عند تنفيذ السحب.
     * held -= amount فقط (المال غادر؛ يُضاف للوكيل/الأدمن بعمليات منفصلة).
     */
    public function captureHold(int $userId, string $amount, string $reason = 'capture_hold', ?string $claimUlid = null): EMoney
    {
        $this->assertInTransaction();
        $amount = MoneyService::normalize($amount);

        if (!MoneyService::isPositive($amount)) {
            throw new \InvalidArgumentException('يجب أن يكون مبلغ الحجز موجباً');
        }

        $wallet = $this->lockWallet($userId);
        if (!MoneyService::gte($this->spendableHold($wallet, $claimUlid), $amount)) {
            throw new \RuntimeException("لا يوجد محجوز كافٍ لصرفه (user={$userId})");
        }

        $wallet->held_balance = MoneyService::sub($wallet->held_balance, $amount);
        $wallet->version = $wallet->version + 1;
        $wallet->save();

        return $wallet;
    }

    /**
     * يحرس أننا داخل DB::transaction. لو لم نكن، نرمي بوضوح.
     */
    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \RuntimeException(
                'FinancialGuardService methods must be called within DB::transaction(). ' .
                'Current transactionLevel=0. This is a safety guard to prevent partial writes.'
            );
        }
    }
}
