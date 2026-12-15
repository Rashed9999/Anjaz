<?php

namespace App\Services;

use App\CentralLogics\Helpers;
use App\Models\EMoney;
use App\Models\Ledger\LedgerJournalEntry;
use App\Models\User;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * AMIAL-TREASURY-ISSUANCE-001
 *
 * The only service allowed to create platform float. A balance increment is
 * not an accounting event by itself: the matching cash reserve and the audit
 * evidence are both part of the event.
 */
class PlatformTreasuryService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AuditService $audit,
        private readonly FinancialGuardService $wallets,
    ) {
    }

    /** @return array{transaction_id:?string,entry:LedgerJournalEntry,duplicate:bool} */
    /**
     * AMIAL-TREASURY-SOURCE-001 — **«أين وصل المالُ الحقيقيّ؟»**
     *
     * ══════════════════════════════════════════════════════════════════
     * المحورُ ٣٣ من وثيقة المركز الماليّ يطلب أن يختفي «إنشاء رصيد»
     * ويحلَّ محلَّه **طلبُ إصدارٍ يبدأ من مصدر التمويل**، ولكلّ مصدرٍ
     * مسارُه.
     *
     * **ولماذا هذا ليس حقلاً إضافيّاً في نموذج:** كلُّ إصدارٍ كان يُقيَّد
     * مديناً على `TREASURY_CASH_RESERVE` — أي **«دخل نقدٌ إلى خزينتنا»**.
     * وهي جملةٌ صحيحةٌ إن جاء المالُ توريدَ خزينةٍ أو تسويةَ وكيل، **وكاذبةٌ
     * في ثلاثةٍ من الخمسة**:
     *
     * | المصدر | الحقيقةُ المحاسبيّة | ما كان يُكتب |
     * |---|---|---|
     * | إيداعٌ بنكيّ | زاد **رصيدُ البنك** لا نقدُ الخزينة | نقدٌ في الخزينة |
     * | رأسُ مالٍ من المالك | زادت **حقوقُ الملكيّة** | نقدٌ في الخزينة |
     * | تصحيحٌ محاسبيّ | حسابٌ **معلَّقٌ** ينتظر تفسيراً | نقدٌ في الخزينة |
     *
     * فميزانيّةٌ تُقرأ من هذا الدفتر تقول إنّ في الخزنة نقداً ليس فيها.
     * **ومن جرَد الخزنةَ وجدها ناقصةً بمقدار كلّ إيداعٍ بنكيٍّ منذ النشأة**
     * — ولا عطلَ في أيّ سجلّ، ولا سببَ يُعرف.
     *
     * @var array<string,array{label:string,account:string,type:string,normal:string,name:string}>
     */
    public const FUNDING_SOURCES = [
        'treasury_supply' => [
            'label' => 'توريدُ نقدٍ إلى الخزينة',
            'account' => 'TREASURY_CASH_RESERVE', 'type' => 'asset', 'normal' => 'debit',
            'name' => 'احتياطي نقد الخزينة الموثق',
        ],
        'agent_settlement' => [
            'label' => 'تسويةُ وكيل — سلّم نقداً',
            'account' => 'TREASURY_CASH_RESERVE', 'type' => 'asset', 'normal' => 'debit',
            'name' => 'احتياطي نقد الخزينة الموثق',
        ],
        'bank_deposit' => [
            'label' => 'إيداعٌ في حسابٍ بنكيّ',
            'account' => 'TREASURY_BANK', 'type' => 'asset', 'normal' => 'debit',
            'name' => 'أرصدة المنصّة البنكيّة',
        ],
        'capital' => [
            'label' => 'رأسُ مالٍ أو تمويلٌ داخليّ',
            'account' => 'PLATFORM_CAPITAL', 'type' => 'equity', 'normal' => 'credit',
            'name' => 'رأس مال المنصّة',
        ],
        'accounting_correction' => [
            'label' => 'تصحيحٌ محاسبيّ',
            'account' => 'ISSUANCE_CORRECTION_SUSPENSE', 'type' => 'asset', 'normal' => 'debit',
            'name' => 'حساب معلّق لتصحيحات الإصدار قيد التحقيق',
        ],
    ];

    /**
     * AMIAL-TREASURY-MAKERCHECKER-001 — **«لا زرَّ واحدٌ يخلق مليارات».**
     *
     * ══════════════════════════════════════════════════════════════════
     * المحورُ ٣٤ من وثيقة المركز الماليّ يطلب مساراً لا ضغطة:
     *
     *     Maker → يُدخل إثباتَ التمويل → Pending Verification
     *           → Checker يتحقّق → معاينةٌ محاسبيّة → اعتماد
     *           → ترحيلٌ ذرّيّ → مصالحة → اكتمال
     *
     * **وهذا الإجراءُ وحدَه يخلق مالاً من العدم.** سواه يُحرّك موجوداً أو
     * يفتح باباً؛ وهذا يزيد المعروضَ من الريال الإلكترونيّ. وموظّفٌ واحدٌ
     * يملك زرَّه يملك المنصّةَ كلَّها.
     *
     * ══════════════════════════════════════════════════════════════════
     * **وحاجزٌ يجعل الميزةَ مستحيلةً ليس حماية** — وهو عطلٌ وقع في هذا
     * المشروع من قبل (‏أمرُ ترحيل المحافظ اشترط قضيّةً لا يمكن أن توجد
     * لحظةَ النشر). فمنصّةٌ بمشرفٍ واحدٍ لا يمكن أن يُعتمَد فيها طلب:
     * **يُقال ذلك صراحةً بالاسم**، ولا يُترك الطلبُ معلّقاً إلى الأبد
     * ينتظر من لا وجودَ له.
     *
     * **والحدُّ يُقرأ من الإعداد لا يُثبَّت:** صفرٌ يعني «كلُّ إصدارٍ
     * يحتاج عينين ثانيتين» وهو الافتراضُ الآمن، ومن أراد استثناءً
     * تشغيليّاً ضبطه صراحةً — **فيكون قراراً موقَّعاً لا سهواً**.
     *
     * @return array{mode:'issued'|'pending_approval', entry?:mixed,
     *   transaction_id?:?string, duplicate?:bool, request?:\App\Models\ApprovalRequest}
     */
    public function requestIssuance(
        string|int|float $amount,
        User $actor,
        string $reference,
        string $reason,
        string $fundingSource = 'treasury_supply',
        ?string $idempotencyKey = null,
        ?string $ownerCode = null,
    ): array {
        $amount = MoneyService::normalize($amount);
        if (bccomp($amount, '0', 4) <= 0) {
            throw new RuntimeException('يجب أن يكون مبلغ الإصدار موجباً.');
        }
        if ($ownerCode !== null) {
            return $this->issueByOwner($amount,$actor,trim($reference),trim($reason),$fundingSource,$idempotencyKey,$ownerCode);
        }
        OperationControl::treasury($fundingSource, $amount);
        $threshold = MoneyService::normalize(
            (string) config('amial.treasury.approval_threshold', '0'));

        // دون الحدّ: يُصدَر مباشرةً — وهو استثناءٌ مضبوطٌ بقرارٍ لا سهو.
        $direct = bccomp($threshold, '0', 4) > 0 && bccomp($amount, $threshold, 4) <= 0;

        // **ولا يُقبل طلبٌ لا يستطيع أحدٌ اعتمادَه.**
        if (! $direct && ! $this->hasAnotherApprover($actor)) {
            throw new RuntimeException(
                'لا يمكن إصدارُ رصيدٍ الآن: **لا مشرفَ ثانٍ يعتمد الطلب**. '
                . 'وإصدارُ المال يحتاج عينين ثانيتين. '
                . 'أنشئ حسابَ مشرفٍ آخرَ، أو اضبط '
                . '`AMIAL_TREASURY_APPROVAL_THRESHOLD` بقرارٍ مكتوبٍ لاستثناء '
                . 'المبالغ الصغيرة.'
            );
        }

        // **ولا يُصدَر شيءٌ هنا** — الترحيلُ يقع لحظةَ الاعتماد بيد
        // المُراجِع. وإصدارٌ يقع عند الطلب ثمّ «يُعتمَد» توقيعٌ على أمرٍ واقع.
        $request = DB::transaction(function () use ($actor,$amount,$reference,$reason,$fundingSource,$direct,$idempotencyKey) {
            $ref = trim($reference);
            if ($ref === '' || !isset(self::FUNDING_SOURCES[$fundingSource])) {
                throw new RuntimeException('مرجع أو مصدر غير صالح.');
            }
            EMoney::where('user_id',Helpers::get_admin_id())->lockForUpdate()->firstOrFail();
            OperationControl::treasury($fundingSource,$amount);
            if (! $direct && LedgerJournalEntry::where('idempotency_key','treasury:'.hash('sha256',$ref))->lockForUpdate()->first()) {
                throw new RuntimeException('سند التوريد مقيد مسبقاً.');
            }
            $previous = \App\Models\ApprovalRequest::where('action_type','treasury_issuance')
                ->where('status','pending')->where('payload->reference',$ref)
                ->where('expires_at','>',now())->lockForUpdate()->first();
            if ($previous) {
                if ((int)$previous->maker_admin_id !== (int)$actor->id
                    || ($previous->payload['funding_source'] ?? '') !== $fundingSource
                    || bccomp($previous->payload['amount'],$amount,4) !== 0) {
                    throw new RuntimeException('سند التوريد مستخدم في طلب آخر.');
                }
                return $previous;
            }
            // A threshold change must never bypass an outstanding review.
            if ($direct) {
                return $this->issueAdminFloat(
                    $amount, $actor, $ref, $reason, $idempotencyKey, $fundingSource
                ) + ['mode' => 'issued'];
            }
            return app(ApprovalService::class)->submit(
                maker: $actor,
                actionType: 'treasury_issuance',
                subjectUserId: (int) Helpers::get_admin_id(),
                reason: trim($reason),
                payload: [
                    'amount' => $amount,
                    'reference' => trim($reference),
                    'funding_source' => $fundingSource,
                    // **المعاينةُ المحاسبيّةُ تُحفَظ مع الطلب** — فالمُراجِعُ
                    // يرى القيدَ الذي سيقع قبل أن يعتمد، لا بعده.
                    'preview' => $this->issuancePreview($amount, $fundingSource),
                ],
            );
        },3);
        return is_array($request) ? $request : ['mode' => 'pending_approval', 'request' => $request];
    }

    /**
     * **المعاينةُ المحاسبيّةُ قبل الاعتماد** (المحور ٣٦ من وثيقة الدفتر).
     *
     * مُراجِعٌ يوقّع على «إصدار ٥٠٠٬٠٠٠» لا يعرف أين ستقع. **ورقمٌ بلا
     * قيدٍ يُوقَّع عليه بالثقة لا بالمراجعة.**
     *
     * @return array<string,mixed>
     */
    private function issuancePreview(string $amount, string $fundingSource): array
    {
        $src = self::FUNDING_SOURCES[$fundingSource] ?? self::FUNDING_SOURCES['treasury_supply'];

        return [
            'funding_source' => $fundingSource,
            'funding_source_label' => $src['label'],
            'lines' => [
                ['account' => $src['account'], 'name' => $src['name'],
                    'direction' => 'مدين', 'amount' => $amount],
                ['account' => 'USER_WALLET_'.Helpers::get_admin_id(), 'name' => 'محفظة الإدارة',
                    'direction' => 'دائن', 'amount' => $amount],
            ],
            'effect' => sprintf(
                'يزيد «%s» بمقدار %s، ويزيد الرصيدُ الإلكترونيُّ المُصدَر بالمقدار نفسِه.',
                $src['name'], $amount),
        ];
    }

    /**
     * Guarded solo issuance only under already-approved positive transaction and
     * daily limits. No change to the limits, no pending-request bypass, and no
     * accounting correction or agent-settlement shortcut.
     */
    private function issueByOwner(string $amount, User $actor, string $reference, string $reason, string $source, ?string $key, string $code): array
    {
        if (!in_array($source,['treasury_supply','bank_deposit','capital'],true)
            || $reference === '' || mb_strlen($reference) > 120) {
            throw new RuntimeException('الإصدار الفردي يتطلب مرجع تمويل حقيقي ومصدرًا مسموحًا.');
        }
        $subject = ['amount'=>$amount,'currency'=>'YER','reference'=>$reference,'source'=>$source,
            'wallet_user_id'=>(int)Helpers::get_admin_id()];
        $directive = app(OwnerDirectiveService::class);
        $proof = $directive->verifyFundedIssuance($actor,$code,$reason,$subject);
        return DB::transaction(function () use ($amount,$actor,$reference,$reason,$source,$key,$subject,$directive,$proof) {
            $wallet = EMoney::where('user_id',$subject['wallet_user_id'])->lockForUpdate()->firstOrFail();
            if ((int)Helpers::get_admin_id() !== $subject['wallet_user_id']) throw new RuntimeException('تغيّرت محفظة الإدارة.');
            $directive->assertFundedIssuanceCurrent($actor,$reason,$subject,$proof);
            // Materialize and lock both policies, including when no rule exists.
            // No missing rule may be treated as unlimited in the owner path.
            OperationControl::row('issuance:YER');
            OperationControl::row('source:'.$source);
            $limits = OperationControl::read('issuance:YER');
            $sourceLimits = OperationControl::read('source:'.$source);
            foreach ([$limits['cap'] ?? null,$limits['daily'] ?? null,$sourceLimits['cap'] ?? null] as $limit) {
                if (!is_scalar($limit) || !preg_match('/^\d{1,16}(\.\d{1,4})?$/D',(string)$limit)
                    || bccomp((string)$limit,'0',4) <= 0) {
                    throw new RuntimeException('يلزم اعتماد سقف موجب للعملية واليوم ومصدر التمويل قبل الإصدار الفردي.');
                }
            }
            $pending = \App\Models\ApprovalRequest::where('action_type','treasury_issuance')
                ->where('status','pending')->where('payload->reference',$reference)->lockForUpdate()->first();
            if ($pending) throw new RuntimeException('يوجد طلب إصدار معلّق بهذا المرجع؛ لا يجوز تجاوزه.');

            // AMIAL-OWNER-CONTROL-360 · C — **المرجعُ ليس دليلًا.**
            // يُطلب مستندُ توريدٍ مُتحقَّقٌ منه بيد مشرفٍ آخر، غيرِ مستهلك،
            // ويُستهلك في هذه المعاملة نفسِها: فإن رُدّ الإصدارُ عاد الدليل.
            // **وإعادةُ المحاولة ليست إصدارًا جديدًا**: إن كان القيدُ منشورًا
            // بهذا المرجع فالدليلُ استُهلك فيه أصلًا، ولا يُطلب دليلٌ ثانٍ
            // لإعادةٍ لا تخلق مالًا.
            $alreadyPosted = \App\Models\Ledger\LedgerJournalEntry::where(
                'idempotency_key', 'treasury:'.hash('sha256', $reference)
            )->lockForUpdate()->first();

            $evidence = $alreadyPosted === null
                ? app(\App\Services\Treasury\TreasuryFundingEvidenceService::class)
                    ->assertConsumable($source, $reference, $amount, 'YER')
                : null;

            // issueAdminFloat rechecks policy, daily cap, ledger and wallet under
            // the same transaction and uses the business reference for deduplication.
            $out = $this->issueAdminFloat($amount,$actor,$reference,$reason,$key,$source);
            if (!$out['duplicate']) {
                if ($evidence !== null) {
                    app(\App\Services\Treasury\TreasuryFundingEvidenceService::class)
                        ->consume($evidence, $out['entry']->entry_ulid);
                }
                $this->audit->recordCritical([
                    'actor_type'=>'admin','actor_user_id'=>$actor->id,'subject_type'=>'treasury_issuance',
                    'subject_id'=>$out['entry']->entry_ulid,'action'=>'OWNER_FUNDED_ISSUANCE',
                    'decision_code'=>'POSTED','severity'=>'critical','reason'=>$reason,
                    'context'=>['action_key'=>'treasury.issue.funded','execution_mode'=>'owner_guarded',
                        'amount'=>$amount,'currency'=>'YER','funding_source'=>$source,'reference'=>$reference,
                        'limits'=>['cap'=>$limits['cap'],'daily'=>$limits['daily'],'source_cap'=>$sourceLimits['cap']]],
                ]);
            }
            return $out + ['mode'=>'issued'];
        },3);
    }

    /** أثمّة مشرفٌ آخرُ يستطيع الاعتماد؟ */
    private function hasAnotherApprover(User $actor): bool
    {
        // AMIAL-OWNER-CONTROL-360 · C — **«ثانٍ» لا تعني «أيّ أحد».**
        //
        // كان الشرط: أيُّ حسابِ مشرفٍ نشطٍ غيرِ الطالب. فحسابُ مشرفٍ بلا
        // صلاحية `platform.treasury.issue` كان يُعدّ «معتمِداً متاحاً»،
        // فيُقبل الطلبُ ويُنتظر اعتمادٌ لا يستطيع أحدٌ تقديمَه — أو يُفتح
        // البابُ لإصدارِ مالٍ بعينين ليست له أهليّةُ المال.
        return User::where('type', ADMIN_TYPE)
            ->where('id', '!=', $actor->id)
            ->where('is_active', 1)
            ->get()
            ->contains(fn (User $admin): bool => $admin->hasPlatformPermission('platform.treasury.issue'));
    }

    public function issueAdminFloat(
        string|int|float $amount,
        ?User $actor,
        string $reference,
        string $reason,
        ?string $idempotencyKey = null,
        string $fundingSource = 'treasury_supply',
    ): array {
        $amount = MoneyService::normalize($amount);
        if (! MoneyService::isPositive($amount)) {
            throw new RuntimeException('مبلغ الإصدار يجب أن يكون أكبر من صفر');
        }

        $reference = trim($reference);
        $reason = trim($reason);
        if ($reference === '' || $reason === '') {
            throw new RuntimeException('مرجع الإثبات وسبب الإصدار إلزاميان');
        }

        // **ولا مصدرَ مخترَع.** قيمةٌ غيرُ معروفةٍ تعني أنّ الطرفَ المقابلَ
        // مجهول، والقيدُ عندئذٍ يخترع حساباً — فيُرفض قبل أن يُكتب حرف.
        if (! isset(self::FUNDING_SOURCES[$fundingSource])) {
            throw new RuntimeException(
                'مصدرُ التمويل غيرُ معروف: «'.$fundingSource.'». '
                . 'المتاح: '.implode('، ', array_keys(self::FUNDING_SOURCES))
            );
        }

        $source = self::FUNDING_SOURCES[$fundingSource];

        // A retry or double click must return the original event, never mint
        // again.  The ledger column is 80 chars while external references and
        // HTTP idempotency keys may be longer, so store a fixed-size digest.
        $key = 'treasury:' . hash('sha256', $reference);

        return DB::transaction(function () use ($amount, $actor, $reference, $reason, $key, $idempotencyKey, $fundingSource, $source) {
            $existing = LedgerJournalEntry::where('idempotency_key', $key)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                if (bccomp((string) $existing->total_amount, $amount, 4) !== 0
                    || ($existing->metadata['funding_source'] ?? '') !== $fundingSource) {
                    throw new RuntimeException('سند التوريد مقيد بقيمة أو مصدر مختلف.');
                }
                return [
                    'transaction_id' => $existing->metadata['legacy_transaction_id'] ?? null,
                    'entry' => $existing,
                    'duplicate' => true,
                ];
            }

            $adminId = Helpers::get_admin_id();
            $operationalWallet = EMoney::where('user_id', $adminId)->lockForUpdate()->first();
            if (! $operationalWallet) {
                throw new RuntimeException('محفظة الإدارة غير موجودة');
            }

            // A unique ledger row cannot be locked before it exists.  The
            // operational wallet is the shared serialisation point for every
            // issuance, so re-check after acquiring that lock to close the
            // "both requests saw no row" race.
            $existing = LedgerJournalEntry::where('idempotency_key', $key)->first();
            if ($existing) {
                if (bccomp((string) $existing->total_amount, $amount, 4) !== 0
                    || ($existing->metadata['funding_source'] ?? '') !== $fundingSource) {
                    throw new RuntimeException('سند التوريد مقيد بقيمة أو مصدر مختلف.');
                }
                return [
                    'transaction_id' => $existing->metadata['legacy_transaction_id'] ?? null,
                    'entry' => $existing,
                    'duplicate' => true,
                ];
            }

            OperationControl::treasury($fundingSource, $amount);
            $adminWallet = $this->ledger->getOrCreateUserWallet($adminId);
            $ledgerBefore = $this->ledger->computeBalanceFromLines($adminWallet->id);
            if (bccomp((string) $operationalWallet->current_balance, $ledgerBefore, 4) !== 0) {
                throw new RuntimeException(
                    'لا يمكن إصدار رصيد فوق انحراف قائم: طابق محفظة الإدارة مع الدفتر أولاً'
                );
            }

            // لا نستخدم Helpers::make_transaction هنا: ذلك المسار يغيّر
            // e_money مباشرةً قبل أن يثبت الدفتر. نولّد مرجع سجل التوافق
            // مسبقاً، ثم نرحّل القيد ونحدّث المحفظة داخل المعاملة نفسها.
            $legacyTransactionId = (string) Str::ulid();

            // **الطرفُ المقابلُ يتبع مصدرَ المال لا يُثبَّت على النقد.**
            // (‏انظر جدولَ الكذبات فوق `FUNDING_SOURCES`.)
            $counter = $this->ledger->getOrCreateSystemAccount(
                $source['account'], $source['type'], $source['name'], $source['normal'],
            );

            $entry = $this->ledger->post(
                sourceType: 'treasury_issuance',
                sourceId: $legacyTransactionId,
                description: "إصدار رصيد خزينة: {$reference}",
                // **ومحفظةُ الإدارة دائنةٌ دائماً** — الرصيدُ المُصدَر
                // التزامٌ على المنصّة تجاه حامله. أمّا الطرفُ الآخر فيتبع
                // المصدر: أصلٌ يُدان (‏نقدٌ أو بنك)، وحقوقُ ملكيّةٍ تُدان
                // أيضاً في هذا الاتّجاه لأنّ المالكَ ضخّ فزادت مطلوبيّةُ
                // المنصّة تجاهه — والقيدُ متوازنٌ في الحالين.
                lines: [
                    ['account' => $counter->account_code, 'direction' => 'debit', 'amount' => $amount,
                        'description' => $source['label']],
                    ['account' => $adminWallet->account_code, 'direction' => 'credit', 'amount' => $amount,
                        'description' => 'رصيد الإدارة المُصدر'],
                ],
                idempotencyKey: $key,
                createdByUserId: $actor?->id,
                metadata: [
                    'reference' => $reference,
                    'reason' => $reason,
                    'funding_source' => $fundingSource,
                    'funding_source_label' => $source['label'],
                    'counter_account' => $source['account'],
                    'legacy_transaction_id' => $legacyTransactionId,
                    'actor_user_id' => $actor?->id,
                    'issued_at' => now()->toIso8601String(),
                    // The business reference is the ledger identity.  Keep a
                    // non-sensitive fingerprint of a transport retry key for
                    // incident correlation without letting it mint a second
                    // issuance for the same proof reference.
                    'request_idempotency_hash' => $idempotencyKey
                        ? hash('sha256', $idempotencyKey) : null,
                ],
            );

            $walletAfter = $this->wallets->credit(
                $adminId, $amount, 'treasury_issuance',
            );
            $expectedWalletAfter = MoneyService::add(
                (string) $operationalWallet->current_balance, $amount,
            );
            if (MoneyService::compare(
                (string) $walletAfter->current_balance, $expectedWalletAfter,
            ) !== 0) {
                throw new RuntimeException(
                    'نتيجة محفظة الإدارة لا تطابق قيد الإصدار؛ رُدّت العملية كاملة',
                );
            }

            // سجل التوافق القديم للعرض والإيصالات فقط؛ لا يغيّر الرصيد.
            Transaction::create([
                'user_id' => $adminId,
                'transaction_id' => $legacyTransactionId,
                'transaction_type' => CASH_IN,
                'debit' => '0.0000',
                'credit' => $amount,
                'amount' => $amount,
                'balance' => $expectedWalletAfter,
                'from_user_id' => $adminId,
                'to_user_id' => $adminId,
                'note' => "إصدار خزينة: {$reference} — {$reason}",
                'idempotency_key' => $key,
                'decision_code' => 'POSTED',
                'zone_code' => (string) $operationalWallet->zone_code,
            ]);

            $this->audit->recordCritical([
                'actor_type' => 'admin', 'actor_user_id' => $actor?->id,
                'subject_type' => 'treasury_issuance', 'subject_id' => $entry->entry_ulid,
                'action' => 'TREASURY_FLOAT_ISSUED', 'decision_code' => 'POSTED',
                'reason' => $reason, 'transaction_id' => $legacyTransactionId,
                'severity' => 'critical',
                'context' => [
                    'amount' => $amount, 'reference' => $reference,
                    'ledger_entry_ulid' => $entry->entry_ulid, 'idempotency_key' => $key,
                ],
            ]);

            return ['transaction_id' => $legacyTransactionId, 'entry' => $entry, 'duplicate' => false];
        });
    }
}
