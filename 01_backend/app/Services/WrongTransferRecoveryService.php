<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\User;
use App\Models\WrongTransferClaim;
use App\Traits\TransactionTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * AMIAL-WRONG-TRANSFER-001 — **حوّل إلى الرقم الخطأ. ماذا الآن؟**
 *
 * ══════════════════════════════════════════════════════════════════════
 * **السؤال كما وصل:** «أحمد حوّل ١٠٠ ألفٍ فأخطأ رقمَ الهاتف فوصلت
 * سالماً. ولنزد التعقيد: سالمٌ صرفها عند التجّار».
 *
 * **والجواب في أربع حركات، لا واحدة:**
 *
 *   ① **يُحجَز الموجودُ فوراً** — `holdUpTo` تأخذ ما وُجد ولا ترمي على
 *      النقص. فمن أنفق ٦٠ من ١٠٠ تُحجَز أربعونه، لا صفر.
 *   ② **وتُسجَّل الذمّةُ بالباقي** — ولا يُصنَع رصيدٌ سالب. («لا رصيدَ
 *      سالب» ثابتٌ يفحصه ضغطُ البوّابة، وكسرُه هنا يفتح باباً في كلّ
 *      مسارٍ ماليّ لا في هذا وحدَه.)
 *   ③ **ويُفرَج تلقائيّاً بعد المهلة** — حجزٌ بلا نهايةٍ عقوبةٌ بيد
 *      الدعم، ودعوى بلا قرارٍ ليست إدانة.
 *   ④ **وتُقاس الدعوى قبل أن تُحجَز** — فمن يحفظ أموالَ الناس يجب أن
 *      يحسب حسابَ المحتالين: بلا تقديرٍ يصير هذا البابُ سلاحاً بيد من
 *      يشتري ثمّ يدّعي الخطأ.
 *
 * ══════════════════════════════════════════════════════════════════════
 * **وثلاثةُ حدودٍ مكتوبةٍ لا مسكوتٌ عنها:**
 *
 * **أوّلاً — الشراءُ من تاجرٍ ليس تحويلاً خاطئاً.** من دفع لتاجرٍ ثمّ
 * ندم يستردّ **من التاجر** بمسار `MerchantSaleRefundService`. ولو فُتح
 * هذا البابُ على مدفوعات التجّار لصار كلُّ زبونٍ نادمٍ يسحب مالَه من
 * صندوق تاجرٍ سلّم بضاعتَه. فتُرفَض `PAYMENT` و`merchant_payment` صراحةً.
 *
 * **ثانياً — يُحجَز المبلغُ ولا يُجمَّد الحساب.** تجميدُ حساب سالمٍ كلِّه
 * على **دعوى** يعاقب بريئاً قبل التحقيق. والحجزُ يوقف النزيفَ ولا يمسّ
 * باقي ماله.
 *
 * **ثالثاً — لا يُسأل `assertFinancialEligibility` عن المستلِم.** وهي
 * تُسأل في كلّ مسارٍ ماليٍّ آخر، والاستثناءُ هنا مقصود: أن نمتنع عن
 * **إعادة** المال لأنّ حساب آخذِه محظور، عقوبةٌ تقع على المجنيّ عليه.
 * والاستردادُ حركةُ إصلاحٍ لا خدمةٌ تُقدَّم للمستلِم.
 */
class WrongTransferRecoveryService
{
    // **`TransactionTrait` وحدَها — وهي تضمّ `PostsToLedger` في داخلها.**
    // وضمُّ الاثنتين هنا يُسقط الصنفَ بتصادم `ledgerService`، وهو خطأٌ
    // قاتلٌ عند التحميل لا عند التشغيل: لا يظهر في أيّ سجلٍّ حتّى يُنادى.
    use TransactionTrait;

    /** المهلةُ الافتراضيّةُ للحجز — ثلاثةُ أيّامٍ عملٍ تقريباً. */
    public const HOLD_HOURS = 72;

    /** أنواعُ العمليّات التي يجوز فتحُ دعوى عليها. */
    public const CLAIMABLE = [SEND_MONEY];

    /** ما يُرفَض صراحةً — ولكلٍّ مسارُ استردادٍ خاصٌّ به. */
    public const NOT_CLAIMABLE = [PAYMENT, 'merchant_payment'];

    /** أكثرُ ما يُسمَح به من دعاوى حيّةٍ لمدّعٍ واحد. */
    public const MAX_LIVE_PER_CLAIMANT = 3;

    /** عددُ الرفوضات في تسعين يوماً الذي يُوقف الحجزَ التلقائيّ. */
    public const REJECTED_BLOCKS_AUTO_HOLD = 2;

    /** فوق هذه الدرجة لا يُحجَز تلقائيّاً — تُفتح الدعوى وتنتظر إنساناً. */
    public const SCORE_BLOCKS_AUTO_HOLD = 70;

    // ═════════════════════════════════════════════════════════════════
    // ① الفتحُ والحجز
    // ═════════════════════════════════════════════════════════════════

    /**
     * يفتح دعوى ويحجز ما وُجد من المبلغ لدى المستلِم.
     *
     * @throws \RuntimeException برسالةٍ عربيّةٍ تقول **السبب**، لا «خطأ ما».
     */
    public function open(
        string $transactionId,
        ?string $intendedPhone = null,
        ?int $openedBy = null,
    ): WrongTransferClaim {
        $tx = Transaction::where('transaction_id', $transactionId)->first();

        if (! $tx) {
            throw new \RuntimeException('العمليّةُ غيرُ موجودة: '.$transactionId);
        }

        if (in_array($tx->transaction_type, self::NOT_CLAIMABLE, true)) {
            throw new \RuntimeException(
                'هذه عمليّةُ دفعٍ لتاجر، لا تحويلاً إلى رقمٍ خاطئ. '
                .'واستردادُها يكون من التاجر عبر «مرتجَعات المبيعات» — '
                .'فسحبُ المال من صندوق تاجرٍ سلّم بضاعتَه ليس استرداداً.');
        }

        if (! in_array($tx->transaction_type, self::CLAIMABLE, true)) {
            throw new \RuntimeException(
                'نوعُ العمليّة «'.$tx->transaction_type.'» لا تُفتح عليه دعوى '
                .'تحويلٍ خاطئ — الدعوى للتحويل بين العملاء وحدَه.');
        }

        $claimantId = (int) $tx->from_user_id;
        $recipientId = (int) $tx->to_user_id;

        if (! $claimantId || ! $recipientId) {
            throw new \RuntimeException('العمليّةُ بلا طرفين واضحين — لا يُعرف من يطالب ومن يُطالَب.');
        }

        if ($claimantId === $recipientId) {
            throw new \RuntimeException('المُرسِلُ والمستلِمُ واحد — لا تحويلَ خاطئاً هنا.');
        }

        // **دعوى واحدةٌ حيّةٌ لكلّ عمليّة** — والقاعدةُ تحرسه أيضاً بقيدٍ
        // فريد، وهذا الفحصُ ليقولَ السببَ بالعربيّة قبل أن يرمي المحرّك
        // `1062 Duplicate entry` في وجه موظّف الدعم.
        $live = WrongTransferClaim::where('transaction_id', $transactionId)
            ->whereIn('status', WrongTransferClaim::LIVE)->first();

        if ($live) {
            throw new \RuntimeException(
                'توجد دعوى مفتوحةٌ على هذه العمليّة برقم '.$live->claim_ulid.'.');
        }

        // **وما حُسم لا يُعاد فتحُه** — ولا يُحجَز المبلغُ مرّتين.
        if (WrongTransferClaim::where('transaction_id', $transactionId)
            ->where('status', WrongTransferClaim::RECOVERED)->exists()) {
            throw new \RuntimeException('استُرِدَّت هذه العمليّةُ سلفاً.');
        }

        $liveCount = WrongTransferClaim::where('claimant_user_id', $claimantId)
            ->whereIn('status', WrongTransferClaim::LIVE)->count();

        if ($liveCount >= self::MAX_LIVE_PER_CLAIMANT) {
            throw new \RuntimeException(
                'لهذا العميل '.$liveCount.' دعاوى مفتوحةٌ بالفعل — والحدُّ '
                .self::MAX_LIVE_PER_CLAIMANT.'. تُحسَم القائمةُ أوّلاً.');
        }

        $amount = MoneyService::normalize($tx->amount ?? $tx->debit ?? '0');

        if (! MoneyService::isPositive($amount)) {
            throw new \RuntimeException('مبلغُ العمليّة صفرٌ أو غيرُ صالح.');
        }

        $assessment = $this->score($tx, $claimantId, $recipientId, $intendedPhone);

        return DB::transaction(function () use (
            $tx, $transactionId, $claimantId, $recipientId,
            $amount, $intendedPhone, $openedBy, $assessment
        ) {
            // AMIAL-OWNER-CONTROL-360 · P0-B — **لا دعوى على عمليّةٍ سبق ردُّها بنزاع.**
            // قيودُ النزاع مربوطةٌ برقم العمليّة، وقيودُ الدعوى بمفتاحها؛ فمن
            // نظر إلى مفتاحه وحده لم يرَ الآخر. والسقفُ هنا على العمليّة.
            Transaction::where('transaction_id', $transactionId)->lockForUpdate()->firstOrFail();
            $this->assertBaseCurrency($transactionId);
            User::whereKey($claimantId)->lockForUpdate()->firstOrFail();
            if (WrongTransferClaim::where('transaction_id', $transactionId)
                ->whereIn('status', [...WrongTransferClaim::LIVE, WrongTransferClaim::RECOVERED])->exists()
                || WrongTransferClaim::where('claimant_user_id', $claimantId)
                    ->whereIn('status', WrongTransferClaim::LIVE)->count() >= self::MAX_LIVE_PER_CLAIMANT) {
                throw new \DomainException('تغيّرت حالة المطالبات؛ أعد الفحص.');
            }
            $refunds = app(\App\Services\Ledger\TransactionRefundInvariant::class);
            if ($refunds->hasRecoveryFromOtherPath($transactionId, 'wrong_transfer_recovery')) {
                throw new \RuntimeException(
                    'سبق ردُّ هذه العمليّة من مسار النزاع؛ لا تُفتح لها دعوى تحويلٍ خاطئ — '
                    .'وإلّا دُفع المبلغُ مرّتين.'
                );
            }

            // Recompute under the claimant lock; concurrent claims cannot bypass limits.
            $assessment = $this->score($tx, $claimantId, $recipientId, $intendedPhone);
            $risk = app(WrongTransferAbuseService::class)->assess($claimantId, $recipientId, $transactionId);
            $assessment['signals'] += $risk;
            if ($risk['frequency_warning']) $assessment['score'] = min(100, $assessment['score'] + 20);
            if ($risk['state'] !== 'clear' || $assessment['score'] >= self::SCORE_BLOCKS_AUTO_HOLD) $assessment['auto_hold'] = false;
            $proven = $assessment['auto_hold']
                ? $this->provenHold($transactionId, $claimantId, $recipientId, $amount)
                : ['amount' => '0.0000', 'line_id' => null, 'reason' => 'risk_review'];
            $assessment['signals']['hold_provenance'] = $proven;
            $claim = WrongTransferClaim::create([
                'claim_ulid' => (string) Str::ulid(),
                'transaction_id' => $transactionId,
                'claimant_user_id' => $claimantId,
                'recipient_user_id' => $recipientId,
                'amount' => $amount,
                'claimed_intended_phone' => $intendedPhone,
                'status' => WrongTransferClaim::OPEN,
                'risk_score' => $assessment['score'],
                'risk_signals' => $assessment['signals'] + ['claim_type' => 'wrong_recipient'],
                'opened_by' => $openedBy,
                'hold_expires_at' => now()->addHours(self::HOLD_HOURS),
            ]);

            // ══════════════════════════════════════════════════════════
            // **والحجزُ التلقائيُّ يُوقَف عند الشكّ — ولا تُغلَق الدعوى.**
            //
            // فمن ادّعى وقُدِّرت دعواه عاليةَ الخطورة تُفتَح دعواه ويُقرأ
            // سببُها، **ولا يُنتزَع مالُ الطرف الآخر بضغطة**. والفرقُ بين
            // «لا تُحجَز» و«تُرفَض» جوهريّ: الأولى تُبقي الملفَّ حيّاً
            // أمام إنسانٍ يقرّر، والثانيةُ تُغلق البابَ على شكوى قد تصدق.
            // ══════════════════════════════════════════════════════════
            if (MoneyService::isPositive($proven['amount'])) {
                $held = $this->guard()->holdUpTo(
                    $recipientId, $proven['amount'], 'wrong_transfer_claim:'.$claim->claim_ulid);

                if (MoneyService::isPositive($held)) {
                    $this->ledgerWrongTransferHold($recipientId, $held, $claim->claim_ulid);
                    $claim->held_amount = $held;
                    $claim->status = WrongTransferClaim::HOLDING;
                    $claim->save();
                }
            }

            $this->audit()->recordCritical([
                'actor_type' => $openedBy ? 'admin' : 'system',
                'actor_user_id' => $openedBy,
                'subject_type' => 'wrong_transfer_claim',
                'subject_id' => $claim->claim_ulid,
                'action' => 'WRONG_TRANSFER_CLAIM_OPENED',
                'decision_code' => MoneyService::isPositive($claim->held_amount ?? '0') ? 'CLAIM_HELD' : 'CLAIM_NEEDS_REVIEW',
                'transaction_id' => $transactionId,
                'severity' => 'notice',
                'context' => [
                    'claimant_user_id' => $claimantId,
                    'recipient_user_id' => $recipientId,
                    'amount' => $amount,
                    'held_amount' => (string) $claim->held_amount,
                    'risk_score' => $assessment['score'],
                    'risk_signals' => $assessment['signals'],
                ],
            ]);

            $claim->refresh();
            app(WrongTransferNoticeService::class)->both($claim, 'opened', (string) $claim->held_amount);
            return $claim;
        }, 3);
    }

    // ═════════════════════════════════════════════════════════════════
    // ② التقدير
    // ═════════════════════════════════════════════════════════════════

    /**
     * **درجةٌ لا حكم.** يُعيد `score` (٠–١٠٠، الأعلى أكثرُ ريبةً)
     * و`signals` مقروءةً بالعربيّة و`auto_hold`.
     *
     * ══════════════════════════════════════════════════════════════════
     * **ولمَ تُقاس أصلاً:** «حسابُ المحتالين» ليس تشدّداً على المظلوم —
     * هو شرطُ بقاء البابِ مفتوحاً له. فبابُ استردادٍ بلا تقديرٍ يُستعمَل
     * مرّتين ثمّ يُغلَق على الجميع.
     *
     * **وكلُّ إشارةٍ تُقاس من مصدرها لا تُخمَّن** (القاعدة السادسة)،
     * **وما لا يُعرَف يُقال «غيرُ معروف» ولا يُقرأ صفراً** (السابعة):
     * فمن لم يذكر الرقمَ المقصود لا تُحسَب له براءةُ «خطأِ إصبع»، ولا
     * يُدان بها.
     * ══════════════════════════════════════════════════════════════════
     */
    public function score(
        Transaction $tx,
        int $claimantId,
        int $recipientId,
        ?string $intendedPhone,
    ): array {
        $signals = [];
        $score = 0;

        // ① **مسافةُ الرقم** — أقوى إشارةٍ في الباب.
        $recipientPhone = (string) (User::where('id', $recipientId)->value('phone') ?? '');
        $intended = preg_replace('/\D+/', '', (string) $intendedPhone);
        $actual = preg_replace('/\D+/', '', $recipientPhone);

        if ($intended === '' || $actual === '') {
            $signals['phone_distance'] = 'غيرُ معروف — لم يُذكر الرقمُ المقصود';
            $score += 15;
        } else {
            $d = levenshtein(substr($intended, -9), substr($actual, -9));
            $signals['phone_distance'] = $d;

            if ($d === 0) {
                // الرقمُ المقصودُ هو المستلِمُ نفسُه — فأينَ الخطأ؟
                $signals['phone_note'] = 'الرقمُ المقصودُ يطابق المستلِم — لا خطأَ في الإدخال';
                $score += 60;
            } elseif ($d <= 2) {
                $signals['phone_note'] = 'فرقُ رقمٍ أو رقمين — خطأُ إصبعٍ مُرجَّح';
            } else {
                $signals['phone_note'] = 'فرقٌ كبيرٌ بين الرقمين — ليس زلّةَ إصبع';
                $score += 30;
            }
        }

        // ② **زمنُ البلاغ.** من انتبه بعد دقائقَ أصدقُ ممّن انتبه بعد أيّام.
        $minutes = $tx->created_at ? $tx->created_at->diffInMinutes(now()) : null;
        $signals['minutes_since_transfer'] = $minutes ?? 'غيرُ معروف';

        if ($minutes !== null) {
            if ($minutes > 60 * 24 * 7) {
                $signals['timing_note'] = 'بُلِّغ بعد أكثرَ من أسبوع';
                $score += 25;
            } elseif ($minutes > 60 * 24) {
                $signals['timing_note'] = 'بُلِّغ بعد أكثرَ من يوم';
                $score += 10;
            }
        }

        // ③ **سابقةُ التحويل إلى المستلِم نفسِه.** من حوّل إليه قبلَها
        //    مرّةً واحدةً على الأقلّ **يعرفه** — فدعوى «رقمٌ خاطئ» تضعف.
        $priorCount = Transaction::where('from_user_id', $claimantId)
            ->where('to_user_id', $recipientId)
            ->where('transaction_id', '!=', $tx->transaction_id)
            ->where('created_at', '<', $tx->created_at ?? now())
            ->count();

        $signals['prior_transfers_to_recipient'] = $priorCount;

        if ($priorCount > 0) {
            $signals['prior_note'] = 'حوّل إلى هذا الرقم من قبل — يعرفه';
            $score += 35;
        }

        // ④ **أهو في المفضّلة؟** رقمٌ حفظه بنفسِه ليس رقماً أخطأ فيه.
        $isFavourite = DB::table('favourite_numbers')
            ->where('user_id', $claimantId)
            ->where(function ($q) use ($recipientPhone) {
                $q->where('value', $recipientPhone)->orWhere('phone', $recipientPhone);
            })->exists();

        $signals['recipient_is_favourite'] = $isFavourite;

        if ($isFavourite) {
            $signals['favourite_note'] = 'الرقمُ محفوظٌ في مفضّلة المُرسِل';
            $score += 30;
        }

        // ⑤ **سجلُّ المدّعي.** من رُفضت دعواه مرّتين في تسعين يوماً
        //    لا تُصدَّق ثالثتُه تلقائيّاً — **وتُقرأ ولا تُرفَض سلفاً**.
        $rejected = WrongTransferClaim::where('claimant_user_id', $claimantId)
            ->where('status', WrongTransferClaim::REJECTED)
            ->where('created_at', '>=', now()->subDays(90))
            ->count();

        $signals['rejected_claims_90d'] = $rejected;

        if ($rejected > 0) {
            $score += min(40, $rejected * 20);
            $signals['history_note'] = $rejected.' دعوى مرفوضةٌ في تسعين يوماً';
        }

        $score = max(0, min(100, $score));

        return [
            'score' => $score,
            'signals' => $signals,
            'auto_hold' => $score < self::SCORE_BLOCKS_AUTO_HOLD
                && $rejected < self::REJECTED_BLOCKS_AUTO_HOLD,
        ];
    }

    // ═════════════════════════════════════════════════════════════════
    // ③ الحسمُ — استردادٌ كاملٌ أو جزئيٌّ مع ذمّة
    // ═════════════════════════════════════════════════════════════════

    /**
     * يحسم الدعوى لصالح المدّعي: يُصرَف المحجوزُ إليه، ويُسجَّل الباقي ذمّةً.
     *
     * **ولا يُحفَظ القرارُ خارج المعاملة.** كان في مسار النزاعات القديم
     * `$dispute->save()` قبل حركة المال بلا `try/catch`؛ فإن سقطت الحركة
     * بقي الملفُّ يقول «حُلّ» ولا ريالَ تحرّك. **وسجلٌّ ماليٌّ يكذب أسوأ
     * من سجلٍّ لا يوجد.**
     */
    /** A claim may spend only its own posted hold, never another claim's ledger allocation. */
    private function assertClaimHold(WrongTransferClaim $claim, string $amount): void
    {
        $entries = \App\Models\Ledger\LedgerJournalEntry::query()
            ->where('source_id', $claim->claim_ulid)->where('status', 'posted')
            ->whereIn('source_type', ['wrong_transfer_hold', 'wrong_transfer_release', 'wrong_transfer_recovery'])
            ->lockForUpdate()->get();
        $allocated = '0.0000';
        foreach ($entries as $entry) {
            if ($entry->currency !== \App\Support\Money\Currencies::BASE) {
                throw new \DomainException('عملة الحجز غير مدعومة في هذا المسار.');
            }
            $allocated = $entry->source_type === 'wrong_transfer_hold'
                ? MoneyService::add($allocated, $entry->total_amount)
                : MoneyService::sub($allocated, $entry->total_amount);
        }
        $wallet = $this->guard()->lockWallet((int) $claim->recipient_user_id);
        if (MoneyService::compare($allocated, $amount) !== 0
            || MoneyService::compare($wallet->held_balance, $amount) < 0) {
            throw new \DomainException('الحجز المحاسبي لا يطابق المطالبة؛ يلزم تحقيق ومطابقة قبل تحريك المال.');
        }
    }

    /**
     * Verify the exact original credit, not just a transaction row or a current
     * balance. The recipient ledger account is locked after the wallet lock.
     * No original source, ambiguous credit, reversal or wrong party => no proof.
     */
    private function originalCredit(string $transactionId, int $sender, int $recipient, string $amount): ?\App\Models\Ledger\LedgerEntryLine
    {
        $entries = \App\Models\Ledger\LedgerJournalEntry::where('source_type', 'send_money')
            ->where('source_id', $transactionId)->lockForUpdate()->get();
        if ($entries->count() !== 1) return null;
        $entry = $entries->first();
        if ($entry->status !== 'posted' || $entry->is_reversal || $entry->reversed_by_entry_id
            || $entry->currency !== \App\Support\Money\Currencies::BASE) return null;

        $account = \App\Models\Ledger\LedgerAccount::where('account_code', 'USER_WALLET_'.$recipient)
            ->where('owner_user_id', $recipient)->where('currency', \App\Support\Money\Currencies::BASE)
            ->where('normal_balance', 'credit')->lockForUpdate()->first();
        if (!$account) return null;

        $senderAccount = \App\Models\Ledger\LedgerAccount::where('account_code', 'USER_WALLET_'.$sender)
            ->where('owner_user_id', $sender)->where('currency', \App\Support\Money\Currencies::BASE)->first();
        if (!$senderAccount) return null;
        $lines = $entry->lines()->lockForUpdate()->get();
        $credits = $lines->where('account_id', $account->id);
        $debits = $lines->where('account_id', $senderAccount->id);
        if ($credits->count() !== 1 || $debits->count() !== 1) return null;
        $credit = $credits->first();
        $debit = $debits->first();
        if ($credit->direction !== 'credit' || $debit->direction !== 'debit'
            || !MoneyService::eq($credit->amount, $amount)
            || MoneyService::compare($debit->amount, $amount) < 0) return null;
        return $credit;
    }

    /**
     * Conservative lower bound: charge EVERY later debit against this credit
     * first, never replenish it with subsequent deposits or released holds.
     * This is not FIFO or a claim to legally trace individual units of money.
     */
    private function provenHold(string $transactionId, int $sender, int $recipient, string $amount): array
    {
        $none = ['amount' => '0.0000', 'line_id' => null, 'reason' => 'original_credit_unverified'];
        $wallet = $this->guard()->lockWallet($recipient);
        $credit = $this->originalCredit($transactionId, $sender, $recipient, $amount);
        if (!$credit) return $none;

        $account = \App\Models\Ledger\LedgerAccount::whereKey($credit->account_id)->lockForUpdate()->firstOrFail();
        if (!MoneyService::eq($account->current_balance, $wallet->current_balance)) {
            return array_replace($none, ['reason' => 'wallet_ledger_mismatch']);
        }
        // Bounded current reads, under the ledger account lock. Large histories
        // require specialist review, never an estimated amount.
        $later = \App\Models\Ledger\LedgerEntryLine::where('account_id', $account->id)
            ->where('id', '>', $credit->id)->orderBy('id')->limit(10001)->lockForUpdate()->get();
        if ($later->count() > 10000) return array_replace($none, ['reason' => 'history_review_required']);

        $left = MoneyService::normalize($credit->amount);
        $balance = MoneyService::normalize($credit->balance_after);
        foreach ($later as $line) {
            if (!MoneyService::eq($balance, $line->balance_before)
                || !in_array($line->direction, ['debit', 'credit'], true)) {
                return array_replace($none, ['reason' => 'ledger_chain_mismatch']);
            }
            $balance = $line->direction === 'debit'
                ? MoneyService::sub($balance, $line->amount) : MoneyService::add($balance, $line->amount);
            if (!MoneyService::eq($balance, $line->balance_after)) {
                return array_replace($none, ['reason' => 'ledger_chain_mismatch']);
            }
            if ($line->direction === 'debit') $left = MoneyService::sub($left, $line->amount);
        }
        if (!MoneyService::eq($balance, $wallet->current_balance)) {
            return array_replace($none, ['reason' => 'ledger_chain_mismatch']);
        }
        if (MoneyService::compare($left, $wallet->current_balance) > 0) $left = $wallet->current_balance;
        return ['amount' => MoneyService::isPositive($left) ? MoneyService::normalize($left) : '0.0000',
            'line_id' => $credit->id, 'reason' => 'conservative_original_credit'];
    }

    private function assertBaseCurrency(string $transactionId): void
    {
        // This legacy engine and its ledger helpers are base-currency only.
        // Do not interpret a known foreign-currency original as YER.
        $currencies = \App\Models\Ledger\LedgerJournalEntry::query()
            ->where('source_type', 'send_money')->where('source_id', $transactionId)
            ->where('status', 'posted')->pluck('currency')->unique();
        if ($currencies->contains(fn ($currency) => $currency !== \App\Support\Money\Currencies::BASE)) {
            throw new \DomainException('استرداد هذه العملة يحتاج مسارًا محاسبيًا خاصًا؛ لا تحرك محفظة الريال.');
        }
    }

    public function evidence(WrongTransferClaim $claim): array
    {
        return DB::table('wrong_transfer_evidence')->where('claim_id', $claim->id)
            ->orderBy('id')->get(['id', 'reference', 'finding', 'actor_id', 'created_at'])->all();
    }

    public function verifiedEvidence(WrongTransferClaim $claim, string $reference): \App\Models\Vault\ArchiveDocument
    {
        $doc = \App\Models\Vault\ArchiveDocument::where('vault_ulid', $reference)
            ->where(function ($q) use ($claim) {
                $q->where(fn ($q) => $q->where('source_type', 'wrong_transfer_claim')->where('source_id', $claim->claim_ulid))
                  ->orWhere(fn ($q) => $q->where('source_type', 'transaction')->where('source_id', $claim->transaction_id));
            })->first();
        if (!$doc || !$doc->immutable_locked_at
            || !app(\App\Services\Vault\DigitalVaultService::class)->verifyIntegrity($doc)['valid']) {
            throw new \DomainException('مرجع الدليل غير مرتبط بالمطالبة أو تعذر التحقق من سلامته في الخزنة.');
        }
        return $doc;
    }

    public function addEvidence(WrongTransferClaim $claim, User $actor, string $reference, string $finding): void
    {
        DB::transaction(function () use ($claim, $actor, $reference, $finding) {
            $claim = WrongTransferClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            if (!in_array($claim->status, WrongTransferClaim::LIVE, true)
                || !$actor->fresh()?->hasPlatformPermission('platform.disputes.decide')) {
                throw new \DomainException('لا يمكن إضافة دليل لهذه المطالبة.');
            }
            $this->verifiedEvidence($claim, $reference);
            $id = DB::table('wrong_transfer_evidence')->insertGetId([
                'claim_id' => $claim->id, 'actor_id' => $actor->id, 'reference' => $reference,
                'finding' => $finding, 'created_at' => now(),
            ]);
            $this->audit()->recordCritical([
                'actor_type' => 'admin', 'actor_user_id' => $actor->id,
                'subject_type' => 'wrong_transfer_claim', 'subject_id' => $claim->claim_ulid,
                'action' => 'WRONG_TRANSFER_EVIDENCE_ADDED', 'decision_code' => 'RECORDED',
                'severity' => 'notice', 'context' => ['evidence_id' => $id],
            ]);
        }, 3);
    }

    public function decisionPreview(WrongTransferClaim $claim): array
    {
        $held = MoneyService::normalize($claim->held_amount);
        $remaining = MoneyService::sub($claim->amount, MoneyService::add($claim->recovered_amount, $held));
        $snapshot = [(string) $claim->claim_ulid, (string) $claim->transaction_id,
            (int) $claim->claimant_user_id, (int) $claim->recipient_user_id, $claim->status,
            (string) $claim->amount, $held, (string) $claim->recovered_amount,
            $claim->hold_expires_at?->toISOString(), array_map(fn ($row) => $row->id, $this->evidence($claim)),
            app(WrongTransferProtectionService::class)->snapshot($claim),
            app(WrongTransferNoticeService::class)->responseWindow($claim)];
        return ['recover_now' => $held, 'remaining_after' => $remaining,
            'token' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR))];
    }

    public function resolve(WrongTransferClaim $claim, ?int $adminId = null, string $note = '',
        ?string $previewToken = null, ?User $owner = null, ?string $ownerFingerprint = null): WrongTransferClaim
    {
        if ($adminId === null) {
            throw new \DomainException('يلزم قرار إداري موثق؛ لا استرداد بهوية نظام مجهولة.');
        }
        if (! in_array($claim->status, WrongTransferClaim::LIVE, true)) {
            throw new \RuntimeException('الدعوى محسومةٌ سلفاً ('.$claim->status.').');
        }

        return DB::transaction(function () use ($claim, $adminId, $note, $previewToken, $owner, $ownerFingerprint) {
            Transaction::where('transaction_id', $claim->transaction_id)->lockForUpdate()->firstOrFail();
            $claim = WrongTransferClaim::whereKey($claim->id)->lockForUpdate()->first();
            if ($previewToken !== null && !hash_equals($this->decisionPreview($claim)['token'], $previewToken)) {
                throw new \DomainException('تغيّرت بيانات المطالبة؛ أعد المعاينة قبل الاسترداد.');
            }
            if ($adminId !== null && User::find($adminId)?->isPlatformOwner() && $owner === null) {
                throw new \DomainException('OWNER_CODE_INVALID');
            }
            if ($owner !== null) {
                if ($ownerFingerprint === null || $previewToken === null || (int) $owner->id !== $adminId) {
                    throw new \DomainException('OWNER_FORBIDDEN');
                }
                app(OwnerDirectiveService::class)->assertRecoveryCurrent($owner, $note, $this->decisionPreview($claim), $ownerFingerprint);
                $evidence = $this->evidence($claim);
                if (!$evidence) throw new \DomainException('سجّل مرجع الدليل ونتيجة التحقيق قبل الاعتماد.');
                foreach ($evidence as $row) $this->verifiedEvidence($claim, $row->reference);
                if (in_array((int) $owner->id, [(int) $claim->claimant_user_id, (int) $claim->recipient_user_id], true)) {
                    throw new \DomainException('لا يجوز اعتماد مطالبة تخص حساب صاحب القرار.');
                }
            }

            if (! in_array($claim->status, WrongTransferClaim::LIVE, true)) {
                throw new \RuntimeException('الدعوى حُسمت في هذه اللحظة من مسارٍ آخر.');
            }

            if (app(\App\Services\Ledger\TransactionRefundInvariant::class)
                ->hasRecoveryFromOtherPath((string) $claim->transaction_id, 'wrong_transfer_recovery')) {
                throw new \DomainException('سبق رد العملية عبر النزاع؛ راجع المطالبة دون صرف موازٍ.');
            }
            if ($claim->hold_expires_at && $claim->hold_expires_at->isPast()) {
                throw new \DomainException('انتهت مهلة الحجز؛ أعد مراجعة المطالبة.');
            }
            app(WrongTransferProtectionService::class)->assertNoPendingObjection($claim);
            if ($adminId !== null) {
                $window = app(WrongTransferNoticeService::class)->responseWindow($claim);
                if (!$window['elapsed']) {
                    throw new \DomainException('يلزم إقرار المستلم بالإشعار وإتاحة 24 ساعة للاعتراض؛ لا تمديد تلقائي للحجز.');
                }
                $actor = User::findOrFail($adminId);
                if (!$actor->hasPlatformPermission('platform.disputes.decide') || in_array($adminId, [(int) $claim->claimant_user_id, (int) $claim->recipient_user_id], true)) {
                    throw new \DomainException('قرار غير مصرح أو تضارب مصالح.');
                }
                $evidence = $this->evidence($claim);
                if (!$evidence || mb_strlen(trim($note)) < 10) throw new \DomainException('يلزم دليل موثق وسبب قرار.');
                foreach ($evidence as $row) $this->verifiedEvidence($claim, $row->reference);
            }
            $held = MoneyService::normalize($claim->held_amount);

            $this->assertBaseCurrency((string) $claim->transaction_id);
            $this->guard()->lockWallet((int) $claim->recipient_user_id);
            $origin = $this->originalCredit((string) $claim->transaction_id, (int) $claim->claimant_user_id,
                (int) $claim->recipient_user_id, (string) $claim->amount);
            if (!$origin) throw new \DomainException('تعذر إثبات التحويل الأصلي وعملته؛ يلزم تحقيق متخصص.');
            if (MoneyService::isPositive($held)) {
                $proof = $claim->risk_signals['hold_provenance'] ?? [];
                if (($proof['reason'] ?? null) !== 'conservative_original_credit'
                    || (int) ($proof['line_id'] ?? 0) !== (int) $origin->id
                    || MoneyService::compare((string) ($proof['amount'] ?? '0'), $held) < 0) {
                    throw new \DomainException('الحجز القديم غير مثبت المصدر؛ يلزم الإفراج والمراجعة قبل الاسترداد.');
                }
                $this->assertClaimHold($claim, $held);
                // AMIAL-OWNER-CONTROL-360 · P0-B — السقفُ على العمليّة لا على الدعوى:
                // قد يكون النزاعُ ردّ جزءاً منها، فلا يُردّ الباقي مرّتين.
                app(\App\Services\Ledger\TransactionRefundInvariant::class)->assertRoomFor(
                    (string) $claim->transaction_id,
                    $held,
                );
                $this->moveHeldToClaimant($claim, $held);
                $claim->recovered_amount = MoneyService::add($claim->recovered_amount, $held);
                $claim->held_amount = MoneyService::normalize('0');
            }

            // **الفارقُ ذمّةٌ لا رصيدٌ سالب.**
            $outstanding = MoneyService::sub($claim->amount, $claim->recovered_amount);
            $claim->receivable_amount = MoneyService::compare($outstanding, '0') > 0
                ? $outstanding : MoneyService::normalize('0');

            $claim->status = WrongTransferClaim::RECOVERED;
            $claim->resolved_by = $adminId;
            $claim->resolution_note = $note !== '' ? $note : null;
            $claim->resolved_at = now();
            $claim->hold_expires_at = null;
            $claim->save();

            $this->audit()->recordCritical([
                'actor_type' => $adminId ? 'admin' : 'system',
                'actor_user_id' => $adminId,
                'subject_type' => 'wrong_transfer_claim',
                'subject_id' => $claim->claim_ulid,
                'action' => 'WRONG_TRANSFER_CLAIM_RESOLVED',
                'decision_code' => MoneyService::isPositive($claim->receivable_amount)
                    ? 'RECOVERED_PARTIAL' : 'RECOVERED_FULL',
                'transaction_id' => $claim->transaction_id,
                'severity' => 'notice',
                'context' => [
                    'amount' => (string) $claim->amount,
                    'recovered' => (string) $claim->recovered_amount,
                    'receivable' => (string) $claim->receivable_amount,
                    'note' => $note,
                ],
            ]);

            app(WrongTransferNoticeService::class)->both($claim, 'resolved', $held);
            return $claim;
        }, 3);
    }

    /** يرفض الدعوى ويُفرِج عن المحجوز — **والإفراجُ جزءٌ من الرفض لا خطوةٌ بعده**. */
    public function reject(WrongTransferClaim $claim, ?int $adminId = null, string $note = ''): WrongTransferClaim
    {
        if (! in_array($claim->status, WrongTransferClaim::LIVE, true)) {
            throw new \RuntimeException('الدعوى محسومةٌ سلفاً ('.$claim->status.').');
        }

        return $this->closeAndRelease($claim, WrongTransferClaim::REJECTED, $adminId, $note,
            'WRONG_TRANSFER_CLAIM_REJECTED');
    }

    // ═════════════════════════════════════════════════════════════════
    // ④ الكنسُ — الإفراجُ التلقائيُّ وتحصيلُ الذمم
    // ═════════════════════════════════════════════════════════════════

    /**
     * يُفرِج عن كلّ حجزٍ مضت مهلتُه بلا قرار.
     *
     * **وهذا شرطُ مشروعيّة الحجز كلِّه.** حجزٌ بلا نهايةٍ ليس إجراءً
     * احترازيّاً — هو مصادرةٌ بيد الدعم. ولا يُقال «سنراجعه يدويّاً»:
     * ما لا يجري تلقائيّاً لا يجري.
     *
     * @return int عددُ الدعاوى التي انتهت مهلتُها
     */
    public function expireStale(): int
    {
        $due = WrongTransferClaim::whereIn('status', WrongTransferClaim::LIVE)
            ->whereNotNull('hold_expires_at')
            ->where('hold_expires_at', '<=', now())
            ->get();

        $n = 0;

        foreach ($due as $claim) {
            try {
                $this->closeAndRelease($claim, WrongTransferClaim::EXPIRED, null,
                    'انقضت المهلةُ بلا قرار — أُفرِج عن الحجز تلقائيّاً.',
                    'WRONG_TRANSFER_CLAIM_EXPIRED');
                $n++;
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error(
                    'AMIAL-WRONG-TRANSFER-001: تعذّر الإفراجُ عن حجز الدعوى '
                    .$claim->claim_ulid.' — '.$e->getMessage());
            }
        }

        return $n;
    }

    /**
     * Receivables remain recorded. Background debits are prohibited until
     * eligible funding provenance, wallet-wide protections and lawful authority
     * are enforceable. Original claim-specific hold/release remains independent.
     */
    public function collectReceivables(): string
    {
        return MoneyService::normalize('0');
    }

    // ═════════════════════════════════════════════════════════════════
    // الداخليّات
    // ═════════════════════════════════════════════════════════════════

    /**
     * One immediate recipient-initiated settlement, not a future mandate.
     * Financial guards, refund ceiling and the claim/ledger update are atomic.
     */
    public function settleVoluntarily(WrongTransferClaim $claim, User $payer, string $amount, string $expectedDue, string $pin, string $requestKey): array
    {
        foreach ([$amount, $expectedDue] as $value) {
            if (!preg_match('/^\d{1,16}(\.\d{1,4})?$/D', $value)) throw new \DomainException('مبلغ غير صالح.');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $requestKey)) throw new \DomainException('مفتاح العملية غير صالح.');
        $amount = MoneyService::normalize($amount);
        if (!MoneyService::isPositive($amount) || (int) $payer->id !== (int) $claim->recipient_user_id
            || (int) $payer->type !== CUSTOMER_TYPE || !$payer->is_active) {
            throw new \DomainException('السداد متاح للمستلم صاحب الحساب فقط.');
        }
        // The PIN failure counter must survive a refused payment.
        $pinFingerprint = DB::transaction(function () use ($payer, $pin) {
            $fresh = User::whereKey($payer->id)->lockForUpdate()->firstOrFail();
            if (!$fresh->is_active || empty($fresh->transaction_pin) || $fresh->requires_pin_setup
                || !\App\CentralLogics\Helpers::pin_check($fresh->id, $pin)) return null;
            return (string) $fresh->transaction_pin;
        });
        if ($pinFingerprint === null) throw new \DomainException('تعذر التحقق من رمز المعاملات.');
        $this->screenAml((int) $payer->id, (int) $claim->claimant_user_id, SEND_MONEY, $amount);

        return DB::transaction(function () use ($claim, $payer, $amount, $expectedDue, $requestKey, $pinFingerprint) {
            Transaction::where('transaction_id', $claim->transaction_id)->lockForUpdate()->firstOrFail();
            $claim = WrongTransferClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            $from = (int) $claim->recipient_user_id;
            $to = (int) $claim->claimant_user_id;
            if ($from !== (int) $payer->id || $from === $to) throw new \DomainException('طرف السداد غير صالح.');
            $ledgerKey = 'wtc_vol_'.hash('sha256', $claim->claim_ulid.'|'.$from.'|'.$requestKey);
            $posted = \App\Models\Ledger\LedgerJournalEntry::where('idempotency_key', $ledgerKey)->first();
            if ($posted) {
                if ($posted->status !== 'posted' || $posted->source_type !== 'wrong_transfer_receivable'
                    || $posted->source_id !== $claim->claim_ulid || !MoneyService::eq($posted->total_amount, $amount)
                    || !MoneyService::eq((string) ($posted->metadata['expected_due'] ?? '0'), $expectedDue)) {
                    throw new \DomainException('مفتاح السداد مستخدم ببيانات مختلفة.');
                }
                return ['reference' => $posted->entry_ulid, 'amount' => $amount, 'outstanding' => $claim->outstanding()];
            }
            if ($claim->status !== WrongTransferClaim::RECOVERED
                || !MoneyService::eq($claim->outstanding(), $expectedDue)
                || MoneyService::compare($amount, $claim->outstanding()) > 0) {
                throw new \DomainException('تغيّرت الذمة أو تجاوز المبلغ المتبقي؛ أعد المعاينة.');
            }
            app(WrongTransferProtectionService::class)->assertNoPendingObjection($claim);
            $users = User::whereIn('id', [$from, $to])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $sender = $users->get($from); $receiver = $users->get($to);
            if (!$sender || !$receiver || !$sender->is_active || !$receiver->is_active
                || (int) $sender->type !== CUSTOMER_TYPE || (int) $receiver->type !== CUSTOMER_TYPE
                || !hash_equals($pinFingerprint, (string) $sender->transaction_pin)
                || $sender->requires_pin_setup || $sender->pin_locked_until?->isFuture()) {
                throw new \DomainException('تغيرت أهلية الحساب؛ أعد التحقق.');
            }
            $this->assertFinancialEligibility($from, 'send_money');
            $this->assertIndividualCustomerTransactionAllowed($from, $amount, 'send_money');
            $this->assertIndividualCustomerCanReceive($to, $amount);
            $kinds = app(RecipientVerificationService::class);
            $kinds->assertSendableKind($sender);
            $kinds->assertReceivableKind($receiver);
            app(ServiceControlRegistry::class)->assertAdmissionOpen(ServiceControlRegistry::SEND_MONEY, ServiceControlRegistry::SHARED);
            $this->guard()->lockWalletsOrdered([$from, $to]);
            $this->assertBaseCurrency((string) $claim->transaction_id);
            if (!$this->originalCredit((string) $claim->transaction_id, $to, $from, (string) $claim->amount)) {
                throw new \DomainException('تعذر إثبات التحويل الأصلي وعملته.');
            }
            $invariant = app(\App\Services\Ledger\TransactionRefundInvariant::class);
            if ($invariant->hasRecoveryFromOtherPath((string) $claim->transaction_id, 'wrong_transfer_recovery')) {
                throw new \DomainException('يوجد استرداد من مسار آخر.');
            }
            $invariant->assertRoomFor((string) $claim->transaction_id, $amount);
            \App\Models\TransactionLimit::consumeCustomerTransfer($from, $amount);
            $this->guard()->debit($from, $amount, 'wrong_transfer_voluntary:'.$claim->claim_ulid);
            $this->guard()->credit($to, $amount, 'wrong_transfer_voluntary:'.$claim->claim_ulid);
            $this->recordBothSides($claim, $amount, 'سداد اختياري لتحويل خاطئ');
            $this->ledgerTransfer($from, $to, $amount, 'wrong_transfer_receivable',
                $claim->claim_ulid, 'سداد اختياري لتحويل خاطئ', $ledgerKey,
                ['voluntary' => true, 'payer_id' => $from, 'expected_due' => MoneyService::normalize($expectedDue)]);
            $receipt = \App\Models\Ledger\LedgerJournalEntry::where('idempotency_key', $ledgerKey)->firstOrFail();
            $claim->receivable_settled = MoneyService::add($claim->receivable_settled, $amount);
            $claim->recovered_amount = MoneyService::add($claim->recovered_amount, $amount);
            $claim->save();
            $this->audit()->recordCritical([
                'actor_type' => 'user', 'actor_user_id' => $from,
                'subject_type' => 'wrong_transfer_claim', 'subject_id' => $claim->claim_ulid,
                'action' => 'WRONG_TRANSFER_VOLUNTARY_SETTLEMENT', 'decision_code' => 'POSTED',
                'transaction_id' => $claim->transaction_id, 'severity' => 'notice',
                'context' => ['amount' => $amount, 'reference' => $receipt->entry_ulid, 'outstanding' => $claim->outstanding()],
            ]);
            app(WrongTransferNoticeService::class)->both($claim, 'voluntary_settlement', $amount);
            return ['reference' => $receipt->entry_ulid, 'amount' => $amount, 'outstanding' => $claim->outstanding()];
        }, 3);
    }

    /** يصرف المحجوزَ من المستلِم ويُضيفه للمدّعي — بقيدٍ مزدوجٍ وسجلَّي عمليّة. */
    private function moveHeldToClaimant(WrongTransferClaim $claim, string $held): void
    {
        $this->guard()->captureHold((int) $claim->recipient_user_id, $held,
            'wrong_transfer_capture:'.$claim->claim_ulid, $claim->claim_ulid);

        $this->guard()->credit((int) $claim->claimant_user_id, $held,
            'wrong_transfer_refund:'.$claim->claim_ulid);

        $this->recordBothSides($claim, $held, 'استردادُ تحويلٍ إلى رقمٍ خاطئ');

        $this->ledgerWrongTransferCaptured(
            recipientUserId: (int) $claim->recipient_user_id,
            claimantUserId: (int) $claim->claimant_user_id,
            heldAmount: $held,
            claimUlid: $claim->claim_ulid,
        );
    }

    /**
     * سطرا العمليّة — **ومرجعُهما العمليّةُ الأصليّة**، فيظهر الاستردادُ
     * في تتبّع الدعم تحت العمليّة التي أخطأت لا مبتوراً عنها.
     */
    private function recordBothSides(WrongTransferClaim $claim, string $amount, string $note): void
    {
        $claimantWallet = $this->guard()->getWallet((int) $claim->claimant_user_id);
        $recipientWallet = $this->guard()->getWallet((int) $claim->recipient_user_id);

        $this->recordTransaction([
            'user_id' => (int) $claim->claimant_user_id,
            'transaction_id' => $this->newTransactionId(),
            'ref_trans_id' => $claim->transaction_id,
            'transaction_type' => ADDED_DISPUTE_MONEY,
            'debit' => '0',
            'credit' => $amount,
            'amount' => $amount,
            'balance' => (string) ($claimantWallet->current_balance ?? '0'),
            'from_user_id' => (int) $claim->recipient_user_id,
            'to_user_id' => (int) $claim->claimant_user_id,
            'note' => $note,
            'decision_code' => 'WRONG_TRANSFER_RECOVERED',
            'zone_code' => $claimantWallet->zone_code ?? 'SOUTH',
        ]);

        $this->recordTransaction([
            'user_id' => (int) $claim->recipient_user_id,
            'transaction_id' => $this->newTransactionId(),
            'ref_trans_id' => $claim->transaction_id,
            'transaction_type' => DEDUCTED_DISPUTE_MONEY,
            'debit' => $amount,
            'credit' => '0',
            'amount' => $amount,
            'balance' => (string) ($recipientWallet->current_balance ?? '0'),
            'from_user_id' => (int) $claim->recipient_user_id,
            'to_user_id' => (int) $claim->claimant_user_id,
            'note' => $note,
            'decision_code' => 'WRONG_TRANSFER_RECOVERED',
            'zone_code' => $recipientWallet->zone_code ?? 'SOUTH',
        ]);
    }

    /** يُغلق الدعوى بحالةٍ نهائيّةٍ **ويُفرِج عن محجوزها في المعاملة نفسِها**. */
    private function closeAndRelease(
        WrongTransferClaim $claim,
        string $status,
        ?int $adminId,
        string $note,
        string $action,
    ): WrongTransferClaim {
        return DB::transaction(function () use ($claim, $status, $adminId, $note, $action) {
            Transaction::where('transaction_id', $claim->transaction_id)->lockForUpdate()->firstOrFail();
            $claim = WrongTransferClaim::whereKey($claim->id)->lockForUpdate()->first();
            if ($status === WrongTransferClaim::EXPIRED && (!$claim->hold_expires_at || $claim->hold_expires_at->isFuture())) return $claim;

            if (! in_array($claim->status, WrongTransferClaim::LIVE, true)) {
                return $claim;
            }

            $held = MoneyService::normalize($claim->held_amount);
            $released = MoneyService::normalize('0');

            if (MoneyService::isPositive($held)) {
                // Release only the exact claim reservation. A mismatch requires reconciliation.
                $this->assertBaseCurrency((string) $claim->transaction_id);
                $this->assertClaimHold($claim, $held);
                $this->guard()->releaseHold((int) $claim->recipient_user_id, $held,
                    'wrong_transfer_release:'.$claim->claim_ulid, $claim->claim_ulid);
                $released = $held;
                if (MoneyService::isPositive($released)) {
                    $this->ledgerWrongTransferReleased((int) $claim->recipient_user_id, $released, $claim->claim_ulid);
                }
            }

            $claim->held_amount = MoneyService::normalize('0');
            $claim->status = $status;
            $claim->resolved_by = $adminId;
            $claim->resolution_note = $note !== '' ? $note : null;
            $claim->resolved_at = now();
            $claim->hold_expires_at = null;
            $claim->save();

            $this->audit()->recordCritical([
                'actor_type' => $adminId ? 'admin' : 'system',
                'actor_user_id' => $adminId,
                'subject_type' => 'wrong_transfer_claim',
                'subject_id' => $claim->claim_ulid,
                'action' => $action,
                'decision_code' => $status === WrongTransferClaim::EXPIRED
                    ? 'HOLD_EXPIRED' : 'CLAIM_REJECTED',
                'transaction_id' => $claim->transaction_id,
                'severity' => 'notice',
                'context' => [
                    'released' => $released,
                    'note' => $note,
                ],
            ]);

            app(WrongTransferNoticeService::class)->both($claim, $status === WrongTransferClaim::EXPIRED ? 'expired' : 'rejected', $released);
            return $claim;
        }, 3);
    }
}
