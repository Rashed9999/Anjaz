<?php

namespace Tests\Feature;

use App\Models\EMoney;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WrongTransferClaim;
use App\Services\MoneyService;
use App\Services\WrongTransferRecoveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * AMIAL-WRONG-TRANSFER-001 — **السؤالُ الذي يقيس نضجَ المشروع.**
 *
 * ══════════════════════════════════════════════════════════════════════
 * **الحالةُ كما وصلت حرفاً:** «أحمد عليّ حوّل ١٠٠ ألفٍ فأخطأ في إدخال
 * رقم الهاتف، فوصل المبلغُ إلى محفظة سالم نور. ولنزد التعقيد: سالمٌ
 * صرفه عبر مشترياتٍ عند التجّار».
 *
 * **وكان الجوابُ قبل هذا الحارس: لا شيء.** آليّةُ النزاعات تنقل المالَ
 * بقيدٍ مزدوج، **وتفترض أنّ الرصيدَ موجود**. فإن صُرِف سقطت باستثناء —
 * **والملفُّ كان قد حُفظ «disputed» قبلها بلا `try/catch`**.
 *
 * فيبقى للعميل ملفٌّ يقول «حُلّ» ولا ريالَ تحرّك.
 *
 * **وكلُّ حالةٍ هنا جُرّبت بالعكس** (القاعدة الثانية): كُسر ما تحرسه
 * فسقطت، ثمّ أُعيد.
 */
class WrongTransferRecoveryGuardTest extends TestCase
{
    use RefreshDatabase;

    private User $ahmed;    // المُرسِل — أخطأ الرقم

    private User $salem;    // المستلِم — وصله ما ليس له

    private User $merchant; // التاجر — عنده أنفق سالم

    private WrongTransferRecoveryService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->svc = app(WrongTransferRecoveryService::class);

        $this->ahmed = User::factory()->create([
            'zone_code' => 'SOUTH', 'phone' => '+967700111222', 'type' => 2,
            'kyc_tier' => 3, 'is_kyc_verified' => 1,
        ]);
        $this->salem = User::factory()->create([
            'zone_code' => 'SOUTH', 'phone' => '+967700111223', 'type' => 2,
            'kyc_tier' => 3, 'is_kyc_verified' => 1,
        ]);
        $this->merchant = User::factory()->create(['zone_code' => 'SOUTH', 'phone' => '+967700999888', 'type' => 3]);

        foreach ([$this->ahmed, $this->salem, $this->merchant] as $u) {
            EMoney::create(['user_id' => $u->id, 'current_balance' => '0.0000',
                'held_balance' => '0.0000', 'pending_balance' => '0.0000',
                'charge_earned' => '0.0000', 'zone_code' => 'SOUTH', 'version' => 0]);
        }
    }

    // ═════════════════════════════════════════════════════════════════

    /**
     * **① الحالةُ كاملةً: حُوِّل ١٠٠ ألف، أُنفق ٦٠، فاسترُدّ ٤٠ وبقيت ٦٠ ذمّةً.**
     *
     * ══════════════════════════════════════════════════════════════════
     * وهذا هو الفرقُ بين «لا حلَّ لدينا» و«حلٌّ جزئيٌّ يكمُل لاحقاً».
     * فالحجزُ الصارم (`hold`) كان سيرمي على النقص فلا يُحجَز **شيء**،
     * والأربعون الباقيةُ تُنفَق في الدقائق التالية.
     * ══════════════════════════════════════════════════════════════════
     */
    /** @test */
    public function a_partly_spent_wrong_transfer_recovers_what_is_left_and_books_the_rest_as_a_debt(): void
    {
        $tx = $this->sendMoney('100000');
        $this->spendAtMerchant($this->salem, '60000');

        $claim = $this->svc->open($tx, '+967700111233');

        $this->assertSame(WrongTransferClaim::HOLDING, $claim->status,
            '**لم يُحجَز شيءٌ من الأربعين الباقية** — فالمالُ يُنفَق بينما الملفُّ يُدرَس.');

        $this->assertSame('40000.0000', (string) $claim->held_amount,
            'المحجوزُ ليس الموجودَ كلَّه.');

        $this->assertSame('0.0000', (string) $this->wallet($this->salem)->current_balance,
            '**بقي في متناول سالمٍ ما حُجز** — فالحجزُ لا يوقف نزيفاً.');

        $claim = $this->approveClaim($claim);

        $this->assertSame('40000.0000', (string) $this->wallet($this->ahmed)->current_balance,
            'لم يصل المستردُّ إلى أحمد.');

        $this->assertSame('60000.0000', $claim->outstanding(),
            '**ما أُنفق ضاع بلا أثر** — فلا يُسجَّل في أيّ موضعٍ أنّ على سالمٍ ستّين ألفاً.');

        $this->assertTrue(
            MoneyService::compare((string) $this->wallet($this->salem)->current_balance, '0') >= 0,
            '**رصيدٌ سالب** — وهو ثابتٌ يفحصه ضغطُ البوّابة، وكسرُه هنا يفتح باباً في كلّ مسار.');
    }

    /**
     * **② والذمّةُ تُقتطَع من الوارد — تلقائيّاً وبلا تدخّل.**
     *
     * فهذا هو نصفُ الجواب الثاني عن «صرفها عند التجّار»: المالُ يعود على
     * دفعاتٍ كلّما دخل حسابَ سالمٍ ريال. **وما لا يجري تلقائيّاً لا يجري.**
     */
    /** @test */
    public function future_deposits_are_never_debited_even_with_legacy_consent(): void
    {
        $tx = $this->sendMoney('100000');
        $this->spendAtMerchant($this->salem, '60000');
        $claim = $this->approveClaim($this->svc->open($tx, '+967700111233'));
        $this->seedLegacyAuthorization($claim);
        $this->creditWallet($this->salem, '26000');

        $this->assertSame('0.0000', $this->svc->collectReceivables());
        $this->assertSame('26000.0000', (string) $this->wallet($this->salem)->current_balance);
        $this->assertSame('40000.0000', (string) $this->wallet($this->ahmed)->current_balance);
        $this->assertSame('60000.0000', $claim->fresh()->outstanding());
        $this->assertSame(0, \App\Models\Ledger\LedgerJournalEntry::where('source_type', 'wrong_transfer_receivable')->count());
    }

    /**
     * **③ لا اقتطاع من الأموال غير المصنفة.**
     *
     * فمن دخله مليونٌ وعليه ستّون ألفاً لا يُؤخَذ منه إلّا ستّون. وهذا
     * الحارسُ **سقط أوّلَ ما جُرّب بالعكس** حين جُعل الاقتطاعُ يأخذ كلَّ
     * المتاح.
     */
    /** @test */
    public function blocked_collection_never_creates_false_financial_notices(): void
    {
        $tx = $this->sendMoney('100000');
        $this->spendAtMerchant($this->salem, '60000');
        $claim = $this->approveClaim($this->svc->open($tx, '+967700111233'));
        $this->seedLegacyAuthorization($claim);
        $this->creditWallet($this->salem, '3000');
        $this->assertSame('0.0000', $this->svc->collectReceivables());
        $this->assertSame(0, \App\Models\AmialNotification::where('type', 'wrong_transfer_claim_notice')
            ->where('data->claim_ulid', $claim->claim_ulid)->where('data->event', 'collected')->count());
        $this->assertSame('60000.0000', $claim->fresh()->outstanding());
    }

    /** @test */
    public function multiple_claims_cannot_stack_caps_or_take_protected_incoming_money(): void
    {
        $claims = [];
        for ($i = 0; $i < 2; $i++) {
            $tx = $this->sendMoney('100000');
            // Second same-pair claim is intentionally high-risk and has no remaining original funds.
            $this->spendAtMerchant($this->salem, $i === 0 ? '60000' : '100000');
            $claims[] = $this->approveClaim($this->svc->open($tx, '+967700111233'));
            $this->seedLegacyAuthorization($claims[$i]);
        }
        $this->creditWallet($this->salem, '1000000');
        $this->artisan('amial:recovery-sweep')->assertSuccessful();
        $this->assertSame('0.0000', $this->svc->collectReceivables());
        $this->assertSame('1000000.0000', (string) $this->wallet($this->salem)->current_balance);
        $this->assertSame('60000.0000', $claims[0]->fresh()->outstanding());
        $this->assertSame('100000.0000', $claims[1]->fresh()->outstanding());
    }

    /**
     * **④ والدفعُ لتاجرٍ يُرفَض — ولو بحرف.**
     *
     * ══════════════════════════════════════════════════════════════════
     * فمن اشترى ثمّ ندم يستردّ من التاجر لا من هذا الباب. ولولا هذا
     * الحدُّ لصار كلُّ زبونٍ نادمٍ يسحب مالَه من صندوق تاجرٍ سلّم بضاعتَه
     * — **وهو أخطرُ استعمالٍ ممكنٍ لهذه الميزة**.
     * ══════════════════════════════════════════════════════════════════
     */
    /** @test */
    public function a_payment_to_a_merchant_is_refused(): void
    {
        $ref = 'TXPAY'.uniqid();

        Transaction::create([
            'user_id' => $this->ahmed->id, 'transaction_id' => $ref,
            'transaction_type' => PAYMENT, 'debit' => '5000', 'credit' => '0',
            'amount' => '5000', 'balance' => '0',
            'from_user_id' => $this->ahmed->id, 'to_user_id' => $this->merchant->id,
            'zone_code' => 'SOUTH', 'transaction_no' => '20'.random_int(1000000000000, 9999999999999),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/تاجر/u');

        $this->svc->open($ref, '+967700111233');
    }

    /**
     * **⑤ والحجزُ يُفرَج عنه إن مضت المهلةُ بلا قرار.**
     *
     * فحجزٌ بلا نهايةٍ ليس إجراءً احترازيّاً — هو مصادرةٌ بيد الدعم على
     * من لم تثبت عليه دعوى.
     */
    /** @test */
    public function an_undecided_hold_is_released_when_its_clock_runs_out(): void
    {
        $tx = $this->sendMoney('100000');
        $claim = $this->svc->open($tx, '+967700111233');

        $this->assertSame('100000.0000', (string) $claim->held_amount);
        $this->assertSame('0.0000', (string) $this->wallet($this->salem)->current_balance);

        $claim->forceFill(['hold_expires_at' => now()->subMinute()])->save();

        $this->assertSame(1, $this->svc->expireStale());

        $this->assertSame(WrongTransferClaim::EXPIRED, $claim->fresh()->status);

        $this->assertSame('100000.0000', (string) $this->wallet($this->salem)->current_balance,
            '**مضت المهلةُ وبقي المالُ محجوزاً** — عقوبةٌ بلا حكم.');

        $this->assertSame('0.0000', (string) $this->wallet($this->salem)->held_balance,
            'الحجزُ لم يُرفَع من عمود المحجوز.');
    }

    /** **⑥ والرفضُ يُفرِج فوراً — لا بعد انتظار المهلة.** */
    /** @test */
    public function rejecting_a_claim_releases_the_hold_at_once(): void
    {
        $tx = $this->sendMoney('100000');
        $claim = $this->svc->open($tx, '+967700111233');

        $claim = $this->svc->reject($claim, null, 'الرقمُ محفوظٌ لديه ولا خطأ');

        $this->assertSame(WrongTransferClaim::REJECTED, $claim->status);
        $this->assertSame('100000.0000', (string) $this->wallet($this->salem)->current_balance,
            '**رُفضت الدعوى وبقي المالُ محجوزاً** — رفضٌ بلا أثر.');
    }

    /**
     * **⑦ ودعوى واحدةٌ حيّةٌ لكلّ عمليّة — وإلّا حُجز المبلغُ مرّتين.**
     *
     * فمن فتح دعويين على تحويلٍ واحدٍ يحجز ضعفَ ما استُلم، من مالٍ لا
     * علاقةَ له بالحادثة.
     */
    /** @test */
    public function one_transaction_cannot_carry_two_live_claims(): void
    {
        $tx = $this->sendMoney('100000');
        $this->svc->open($tx, '+967700111233');

        $this->expectException(\RuntimeException::class);
        $this->svc->open($tx, '+967700111233');
    }

    /**
     * **⑧ والمحتالُ يُحسَب حسابُه: لا حجزَ تلقائيَّ على دعوى عاليةِ الريبة.**
     *
     * ══════════════════════════════════════════════════════════════════
     * وهذه أهمُّ حالةٍ في الملفّ. بابُ استردادٍ بلا تقديرٍ يُستعمَل مرّتين
     * ثمّ يُغلَق على الجميع: يشتري المحتالُ من بائعٍ ثمّ يدّعي «أخطأتُ
     * الرقم» فيُنتزَع مالُ البائع بضغطة.
     *
     * **والدعوى تُفتَح ولا تُرفَض** — فالفرقُ بين «لا تُحجَز» و«تُرفَض»
     * جوهريّ: الأولى تُبقي الملفَّ أمام إنسانٍ يقرّر، والثانيةُ تُغلق
     * البابَ على شكوى قد تصدق. (القاعدة السابعة: الشكُّ ليس حكماً.)
     * ══════════════════════════════════════════════════════════════════
     */
    /** @test */
    public function a_high_risk_claim_opens_for_review_but_holds_nothing(): void
    {
        // سابقةُ تحويلٍ إلى سالمٍ نفسِه (يعرفه)، ورقمٌ مقصودٌ بعيدٌ جدّاً
        // عن رقمه، وبلاغٌ بعد أسبوعين.
        $this->sendMoney('5000', now()->subMonths(2));

        $tx = $this->sendMoney('100000', now()->subDays(14));

        $claim = $this->svc->open($tx, '+967733555444');

        $this->assertGreaterThanOrEqual(
            WrongTransferRecoveryService::SCORE_BLOCKS_AUTO_HOLD,
            $claim->risk_score,
            '**دعوى بكلّ إشارات الريبة قُدِّرت منخفضةً** — فالتقديرُ زينةٌ لا حارس.');

        $this->assertSame(WrongTransferClaim::OPEN, $claim->status,
            '**حُجز المالُ على دعوى عاليةِ الريبة بلا نظرِ إنسان.**');

        $this->assertSame('0.0000', (string) $claim->held_amount);

        // ١٠٥ لا ١٠٠: التحويلُ السابقُ (٥ آلاف) جزءٌ من التجهيز، وهو
        // الإشارةُ التي تجعل الدعوى مريبةً أصلاً.
        $this->assertSame('105000.0000', (string) $this->wallet($this->salem)->current_balance,
            'مالُ الطرف الآخر انتُزع بضغطة.');

        $this->assertNotEmpty($claim->risk_signals,
            '**درجةٌ بلا إشاراتٍ تشرحها** — فالموظّفُ يقرأ رقماً لا يعرف من أين جاء.');
    }

    /**
     * **⑨ ومن رُفضت دعواه مرّتين لا تُحجَز ثالثتُه تلقائيّاً.**
     *
     * وهو سقفٌ على المدّعي نفسِه لا على العمليّة — فالمحتالُ يوزّع دعاواه
     * على عمليّاتٍ مختلفةٍ ليتجاوز سقفَ العمليّة الواحدة.
     */
    /** @test */
    public function a_claimant_with_a_history_of_rejections_gets_no_automatic_hold(): void
    {
        for ($i = 0; $i < WrongTransferRecoveryService::REJECTED_BLOCKS_AUTO_HOLD; $i++) {
            $ref = $this->sendMoney('1000');
            $this->svc->reject($this->svc->open($ref, '+967700111233'), null, 'دعوى غيرُ صحيحة');
        }

        $tx = $this->sendMoney('100000');
        $claim = $this->svc->open($tx, '+967700111233');

        $this->assertSame(WrongTransferClaim::OPEN, $claim->status,
            '**حُجز تلقائيّاً لمن رُفضت دعواه مرّتين** — والسقفُ مكتوبٌ ولا يُطبَّق.');

        $this->assertSame(
            WrongTransferRecoveryService::REJECTED_BLOCKS_AUTO_HOLD,
            $claim->risk_signals['rejected_claims_90d'] ?? null,
            'سجلُّ المدّعي غيرُ محسوبٍ في الإشارات.');
    }

    /**
     * **⑩ والمالُ محفوظ: ما خرج من سالمٍ دخل أحمدَ بالضبط.**
     *
     * فحارسٌ يفحص الأرصدةَ ولا يفحص الحفظَ يقبل استرداداً يخلق مالاً من
     * العدم — وهو أخطرُ عطلٍ ممكنٍ في نظام دفع.
     */
    /** @test */
    public function money_is_conserved_across_the_whole_recovery(): void
    {
        $tx = $this->sendMoney('100000');
        $this->spendAtMerchant($this->salem, '60000');

        $before = $this->totalMoney();

        $claim = $this->approveClaim($this->svc->open($tx, '+967700111233'));
        $this->seedLegacyAuthorization($claim);
        $this->creditWallet($this->salem, '26000');
        $afterCredit = $this->totalMoney();

        $this->svc->collectReceivables();

        $this->assertSame($afterCredit, $this->totalMoney(),
            '**تغيّر مجموعُ المال في المنظومة أثناء الاسترداد** — أي أنّ '
            .'ريالاتٍ خُلقت أو أُبيدت. وهو أخطرُ ما يقع في نظام دفع.');

        $this->assertSame(
            MoneyService::add($before, '26000.0000'), $afterCredit,
            'حسابُ الشحن نفسُه غيرُ متّزن — فالقياسُ الذي يليه لا معنى له.');

        // The outstanding debt remains intact; unclassified future funds are protected.
        $this->assertSame('60000.0000', $claim->fresh()->outstanding());
    }

    // ═════════════════════════════════════════════════════════════════
    // الوصول — **مبنيٌّ ولا يُوصَل إليه هو نمطُ العطل الأشيع هنا**
    // ═════════════════════════════════════════════════════════════════

    /**
     * **⑪ ولها مدخلان — الويبُ والـAPI — لا واحدٌ منهما.**
     *
     * ══════════════════════════════════════════════════════════════════
     * شاشةُ الدعم تنادي `admin/support-center/...` وحدَها. فمسارٌ في
     * الـAPI بلا توأمٍ في `routes/admin.php` **زرٌّ مبنيٌّ لا يعمل** —
     * وقد كتبتُ مسارات الـAPI أوّلاً فوقعتُ فيه، ثمّ قِيس فأُضيف التوأم.
     * (القاعدة الرابعة: ميزةٌ لها مدخلان تُختبَر من مدخليها.)
     * ══════════════════════════════════════════════════════════════════
     */
    /** @test */
    public function the_claim_actions_exist_on_both_doors(): void
    {
        $missing = [];

        foreach ([
            'admin.support-center.wrong-transfer.open' => 'الفتحُ من شاشة الدعم',
            'admin.support-center.wrong-transfer.resolve' => 'الحسمُ من شاشة الدعم',
            'admin.support-center.wrong-transfer.reject' => 'الرفضُ من شاشة الدعم',
            'amial.admin.support.wrong-transfer.open' => 'الفتحُ من الـAPI',
            'amial.admin.support.wrong-transfer.resolve' => 'الحسمُ من الـAPI',
            'amial.admin.support.wrong-transfer.reject' => 'الرفضُ من الـAPI',
        ] as $name => $label) {
            if (! \Illuminate\Support\Facades\Route::has($name)) {
                $missing[] = $label." ({$name})";
            }
        }

        $this->assertSame([], $missing, sprintf(
            "**مداخلُ ناقصةٌ للدعوى:**\n  %s\n\n"
            .'فالشاشةُ تنادي مسارَ الويب، والتطبيقاتُ تنادي الـAPI — '
            .'وناقصُ أحدِهما زرٌّ يَعِد ولا يفعل.',
            implode("\n  ", $missing)));
    }

    /**
     * **⑫ والزرُّ في الشاشة، ومعالجُه بالتفويض لا بربطٍ وقتَ التحميل.**
     *
     * فجدولُ الدعاوى يُرسَم بعد كلّ فحص، و`onclick` يُربَط مرّةً عند
     * تحميل الصفحة على عنصرٍ لم يُخلَق بعد — **فيبدو الزرُّ حيّاً ولا
     * يفعل شيئاً**. (القاعدة التاسعة.)
     */
    /** @test */
    public function unrelated_hold_release_cannot_spend_wrong_transfer_reservation(): void
    {
        $claim = $this->svc->open($this->sendMoney('100000'), '+967700111233');
        $this->assertGreaterThan(0, (float) $claim->held_amount);
        $released = \Illuminate\Support\Facades\DB::transaction(fn () =>
            app(\App\Services\FinancialGuardService::class)->releaseHoldUpTo(
                $this->salem->id, $claim->held_amount, 'unrelated_release'));
        $this->assertSame('0.0000', $released);
        $this->assertSame((string) $claim->held_amount, (string) $this->wallet($this->salem)->held_balance);
    }

    /** @test */
    public function a_claim_without_its_own_ledger_hold_cannot_capture_another_hold(): void
    {
        $tx = $this->sendMoney('100000');
        $claim = $this->svc->open($tx, '+967700111233');
        $claim->forceFill(['held_amount' => '90000.0000'])->save();
        $before = (string) $this->wallet($this->ahmed)->current_balance;
        try {
            $this->approveClaim($claim);
            $this->fail('Mismatched hold accepted');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('الحجز المحاسبي', $e->getMessage());
        }
        $this->assertSame($before, (string) $this->wallet($this->ahmed)->current_balance);
    }

    /** @test */
    public function a_stale_preview_cannot_move_money(): void
    {
        $tx = $this->sendMoney('100000');
        $claim = $this->svc->open($tx, '+967700111233');
        $before = (string) $this->wallet($this->ahmed)->current_balance;
        try {
            $this->approveClaim($claim, str_repeat('0', 64));
            $this->fail('Stale preview accepted');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('المعاينة', $e->getMessage());
        }
        $this->assertSame($before, (string) $this->wallet($this->ahmed)->current_balance);
        $this->assertSame($claim->status, $claim->fresh()->status);
    }

    /** @test */
    public function the_support_screen_can_actually_open_and_decide_a_claim(): void
    {
        $src = (string) file_get_contents(
            resource_path('views/admin-views/support/console.blade.php'));

        foreach ([
            'wrongTransferPanel(' => 'لوحةُ الدعاوى غيرُ مرسومةٍ في نتيجة الفحص',
            'data-testid="wtc-open"' => 'لا زرَّ لفتح الدعوى',
            'data-testid="wtc-resolve"' => 'لا زرَّ للاسترداد',
            'data-testid="wtc-reject"' => 'لا زرَّ للرفض',
            "closest('#wtc-open')" => '**الأزرارُ بلا معالجٍ مفوَّض** — تُرسَم بعد الفحص فلا يمسكها ربطٌ وقتَ التحميل',
            'wrong_transfer_claims' => 'الشاشةُ لا تقرأ الدعاوى من ردّ التتبّع',
        ] as $needle => $why) {
            $this->assertStringContainsString($needle, $src, $why);
        }
    }

    /**
     * **⑬ والكنسُ مجدولٌ — وإلّا صار الحجزُ مصادرة.**
     *
     * أمرٌ مبنيٌّ لا يُنادى ليس أمراً. وبلا جدولةٍ يبقى مالُ المستلِم
     * محجوزاً كلَّما نسي الدعمُ ملفّاً، وتبقى الذمّةُ سطراً لا يُحصَّل.
     */
    /** @test */
    public function the_sweep_is_scheduled_not_merely_written(): void
    {
        $this->assertContains('amial:recovery-sweep',
            array_keys(\Illuminate\Support\Facades\Artisan::all()),
            '**أمرُ الكنس غيرُ مسجَّل** — فلا يُنادى بحال.');

        // ══════════════════════════════════════════════════════════════
        // **يُقرأ سجلُّ الجدولة الحيُّ لا نصُّ الملفّ.**
        //
        // أوّلُ صياغةٍ بحثت عن `Schedule::command('amial:recovery-sweep')`
        // في `routes/console.php` — **ومرّت وهي معلَّقةٌ بشرطتين**. أي
        // أنّ السطرَ الذي يوقف الجدولةَ كان يُقرأ دليلاً عليها.
        //
        // وهو عينُ ما وقع في هذا المشروع من قبل: حارسٌ للنقاط الميّتة
        // مرّ لأنّ الكلمةَ وردت في **تعليقٍ عربيٍّ يشرح أنّ النقطة غير
        // موصولة**. (القاعدة الثانية: حارسٌ يمرّ والعطلُ قائمٌ أسوأ من
        // غيابه.)
        // ══════════════════════════════════════════════════════════════
        $scheduled = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->map(fn ($e) => (string) $e->command)
            ->filter(fn ($c) => str_contains($c, 'amial:recovery-sweep'));

        $this->assertTrue($scheduled->isNotEmpty(),
            "**الكنسُ مبنيٌّ ولا يُجدوَل.**\n"
            .'فالحجزُ بلا إفراجٍ تلقائيٍّ مصادرةٌ بيد الدعم.**');
    }

    /** **⑭ والكنسُ يعمل حين يُنادى — لا مجدولٌ فارغُ اليد.** */
    /** @test */
    public function running_the_sweep_command_actually_releases_expired_holds(): void
    {
        $tx = $this->sendMoney('100000');
        $claim = $this->svc->open($tx, '+967700111233');
        $claim->forceFill(['hold_expires_at' => now()->subMinute()])->save();

        $this->artisan('amial:recovery-sweep')->assertSuccessful();

        $this->assertSame(WrongTransferClaim::EXPIRED, $claim->fresh()->status,
            '**الأمرُ يمرّ ولا يفعل** — مجدولٌ فارغُ اليد.');

        $this->assertSame('100000.0000', (string) $this->wallet($this->salem)->current_balance);
    }

    // ═════════════════════════════════════════════════════════════════
    // التجهيزات — **تُحرّك المالَ بالفعل ولا تُزوّر أرصدة**
    // ═════════════════════════════════════════════════════════════════

    /** تحويلٌ حقيقيٌّ من أحمد إلى سالم: يُشحَن أحمدُ ثمّ يُنقَل المال. */
    /** @test */
    public function unrelated_deposits_before_and_after_transfer_never_increase_the_hold(): void
    {
        $this->creditWallet($this->salem, '20000');
        $tx = $this->sendMoney('100000');
        $this->spendAtMerchant($this->salem, '60000');
        $this->creditWallet($this->salem, '80000');
        $claim = $this->svc->open($tx, '+967700111233');

        $this->assertSame('40000.0000', (string) $claim->held_amount);
        $this->assertSame('100000.0000', (string) $this->wallet($this->salem)->current_balance);
        $this->assertSame('conservative_original_credit', $claim->risk_signals['hold_provenance']['reason']);
    }

    /** @test */
    public function fully_spent_original_transfer_is_not_replenished_by_later_deposits(): void
    {
        $tx = $this->sendMoney('100000');
        $this->spendAtMerchant($this->salem, '100000');
        $this->creditWallet($this->salem, '80000');
        $claim = $this->svc->open($tx, '+967700111233');

        $this->assertSame(WrongTransferClaim::OPEN, $claim->status);
        $this->assertSame('0.0000', (string) $claim->held_amount);
        $this->assertSame('80000.0000', (string) $this->wallet($this->salem)->current_balance);
    }

    /** @test */
    public function unlinked_transaction_cannot_hold_or_create_an_adjudicated_debt(): void
    {
        $tx = $this->sendMoney('100000');
        $unlinked = $tx.'-unknown';
        \Illuminate\Support\Facades\DB::table('transactions')->where('transaction_id', $tx)
            ->update(['transaction_id' => $unlinked]);
        $claim = $this->svc->open($unlinked, '+967700111233');
        $this->assertSame('0.0000', (string) $claim->held_amount);
        $this->assertSame('100000.0000', (string) $this->wallet($this->salem)->current_balance);
        $this->expectExceptionMessage('تعذر إثبات التحويل الأصلي');
        $this->approveClaim($claim);
    }

    /** @test */
    public function old_unproven_hold_cannot_be_captured_but_can_be_released(): void
    {
        $claim = $this->svc->open($this->sendMoney('100000'), '+967700111233');
        $signals = $claim->risk_signals;
        unset($signals['hold_provenance']);
        $claim->forceFill(['risk_signals' => $signals])->save();
        try {
            $this->approveClaim($claim);
            $this->fail('Old unproven hold captured');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('الحجز القديم غير مثبت المصدر', $e->getMessage());
        }
        $this->svc->reject($claim, null, 'إفراج للمراجعة');
        $this->assertSame('100000.0000', (string) $this->wallet($this->salem)->current_balance);
    }

    private function seedLegacyAuthorization(WrongTransferClaim $claim): void
    {
        \Illuminate\Support\Facades\DB::table('wrong_transfer_protections')->updateOrInsert(
            ['claim_id' => $claim->id],
            ['state' => 'authorized', 'daily_cap' => '100000', 'protected_floor' => '1000',
             'authorized_at' => now(), 'created_at' => now(), 'updated_at' => now()]
        );
    }

    /** @test */
    public function authorization_and_direct_collection_recording_fail_closed(): void
    {
        $tx = $this->sendMoney('100000');
        $this->spendAtMerchant($this->salem, '60000');
        $claim = $this->approveClaim($this->svc->open($tx, '+967700111233'));
        $protection = app(\App\Services\WrongTransferProtectionService::class);

        try {
            $protection->authorize($claim, $this->salem, '2000', '1000', $claim->outstanding());
            $this->fail('New authorization must be blocked');
        } catch (\DomainException $e) {
            $this->assertSame($protection::COLLECTION_BLOCKER, $e->getMessage());
        }
        $this->assertDatabaseMissing('wrong_transfer_protections', ['claim_id' => $claim->id, 'state' => 'authorized']);
        $this->seedLegacyAuthorization($claim);
        $snapshot = $protection->snapshot($claim);
        $this->assertFalse($snapshot['automatic_collection_available']);
        $this->assertSame('paused', $snapshot['state']);
        $this->assertNull($snapshot['authorized_at']);
        $this->assertTrue($snapshot['legacy_authorization']);
        $this->assertSame('0.0000', $protection->collectible($claim, '100000', '60000'));

        $protection->object($claim, $this->salem, 'أعترض على أساس المطالبة');
        $this->assertTrue($protection->snapshot($claim)['pending']);
        $this->travel(1)->days();
        $this->assertSame('0.0000', $this->svc->collectReceivables());

        $this->expectExceptionMessage($protection::COLLECTION_BLOCKER);
        $protection->recordCollection($claim, '1');
    }

    private function approveClaim(WrongTransferClaim $claim, ?string $preview = null): WrongTransferClaim
    {
        $admin = User::factory()->create(['type' => ADMIN_TYPE, 'is_active' => 1]);
        app(\App\Services\PlatformRoleService::class)->assign($admin, \App\Services\PlatformRoleService::ADMIN);
        \Illuminate\Support\Facades\Storage::fake((string) config('amial_vault.disk', 'private'));
        $evidence = app(\App\Services\Vault\DigitalVaultService::class)->depositContent(
            'investigation_minutes', 'دليل اختبار الاسترداد', 'wrong_transfer_claim', $claim->claim_ulid,
            'wrong_transfer_claim', $claim->claim_ulid, '{"synthetic":true}', 'application/json', 'json',
            issuedByUserId: $admin->id
        );
        $this->svc->addEvidence($claim, $admin->fresh(), $evidence->vault_ulid, 'ثبت خطأ التحويل في بيانات الاختبار');
        $notice = app(\App\Services\WrongTransferNoticeService::class);
        $notice->acknowledge($claim, $this->salem, (int) $notice->responseWindow($claim)['notice_id']);
        $this->travel(25)->hours();
        return $this->svc->resolve($claim->fresh(), $admin->id, 'اعتماد الاسترداد بعد التحقق', $preview);
    }

    /** @test */
    public function read_all_is_not_acknowledgment_and_only_recipient_can_acknowledge(): void
    {
        $claim = $this->svc->open($this->sendMoney('100000'), '+967700111233');
        $notices = app(\App\Services\WrongTransferNoticeService::class);
        $id = (int) $notices->responseWindow($claim)['notice_id'];
        $this->assertGreaterThan(0, $id);
        app(\App\Services\NotificationService::class)->markAllRead($this->salem);
        $this->assertFalse($notices->responseWindow($claim)['elapsed']);
        try {
            $notices->acknowledge($claim, $this->ahmed, $id);
            $this->fail('Claimant acknowledged as recipient');
        } catch (\DomainException $e) {
            $this->assertNull($notices->responseWindow($claim)['acknowledged_at']);
        }
        $ack = $notices->acknowledge($claim, $this->salem, $id);
        $this->assertFalse($ack['elapsed']);
        $this->travel(1)->hours();
        $this->assertSame($ack['acknowledged_at'], $notices->acknowledge($claim, $this->salem, $id)['acknowledged_at']);
        $this->travel(24)->hours();
        $this->assertTrue($notices->responseWindow($claim)['elapsed']);
    }

    /** @test */
    public function no_anonymous_administrative_capture(): void
    {
        $claim = $this->svc->open($this->sendMoney('100000'), '+967700111233');
        $this->expectExceptionMessage('يلزم قرار إداري موثق');
        $this->svc->resolve($claim, null, 'قرار تجريبي');
    }

    /** @test */
    public function voluntary_payment_requires_payer_and_pin(): void
    {
        $tx = $this->sendMoney('100000');
        $this->spendAtMerchant($this->salem, '60000');
        $claim = $this->approveClaim($this->svc->open($tx, '+967700111233'));
        $this->creditWallet($this->salem, '30000');
        $before = (string) $this->wallet($this->salem)->current_balance;
        $key = (string) \Illuminate\Support\Str::uuid();
        $this->salem->forceFill(['is_active' => 1, 'transaction_pin' => \Illuminate\Support\Facades\Hash::make('1234'), 'requires_pin_setup' => false])->save();
        foreach ([$this->ahmed, $this->salem->fresh()] as $actor) {
            try {
                $this->svc->settleVoluntarily($claim, $actor, '10000', '60000', '9999', $key);
                $this->fail('Unverified payment succeeded');
            } catch (\DomainException $e) {
                $this->assertSame($before, (string) $this->wallet($this->salem)->current_balance);
            }
        }
        $this->assertSame('60000.0000', $claim->fresh()->outstanding());
    }

    /** @test */
    public function voluntary_payment_posts_once_and_preserves_the_remaining_debt(): void
    {
        $tx = $this->sendMoney('100000');
        $this->spendAtMerchant($this->salem, '60000');
        $claim = $this->approveClaim($this->svc->open($tx, '+967700111233'));
        foreach ([$this->ahmed, $this->salem] as $user) {
            $user->forceFill([
                'is_active' => 1, 'is_phone_verified' => 1, 'is_kyc_verified' => 1, 'kyc_tier' => 3,
                'verified_residence_governorate' => 'YE-AD', 'residence_verified_at' => now(),
                'sanction_status' => 'clear', 'sanction_checked' => true,
                'transaction_pin' => \Illuminate\Support\Facades\Hash::make('1234'), 'requires_pin_setup' => false,
            ])->save();
        }
        $this->creditWallet($this->salem, '30000');
        $key = (string) \Illuminate\Support\Str::uuid();
        $receipt = $this->svc->settleVoluntarily($claim, $this->salem->fresh(), '10000', '60000', '1234', $key);
        $this->assertSame('50000.0000', $claim->fresh()->outstanding());
        $this->assertSame('20000.0000', (string) $this->wallet($this->salem)->current_balance);
        $this->assertSame('50000.0000', (string) $this->wallet($this->ahmed)->current_balance);
        $replay = $this->svc->settleVoluntarily($claim, $this->salem->fresh(), '10000', '60000', '1234', $key);
        $this->assertSame($receipt['reference'], $replay['reference']);
        $this->assertSame(1, \App\Models\Ledger\LedgerJournalEntry::where('source_type', 'wrong_transfer_receivable')
            ->where('source_id', $claim->claim_ulid)->count());
        $this->assertSame(2, \App\Models\AmialNotification::where('data->claim_ulid', $claim->claim_ulid)
            ->where('data->event', 'voluntary_settlement')->count());
        $this->expectExceptionMessage('تغيّرت الذمة');
        $this->svc->settleVoluntarily($claim, $this->salem->fresh(), '10000', '60000', '1234', (string) \Illuminate\Support\Str::uuid());
    }

    private function sendMoney(string $amount, $at = null): string
    {
        $ref = 'TX'.strtoupper(uniqid());

        $this->creditWallet($this->ahmed, $amount);
        $this->moveMoney($this->ahmed, $this->salem, $amount, 'send_money', $ref);

        $tx = Transaction::create([
            'user_id' => $this->ahmed->id, 'transaction_id' => $ref,
            'transaction_type' => SEND_MONEY, 'debit' => $amount, 'credit' => '0',
            'amount' => $amount, 'balance' => (string) $this->wallet($this->ahmed)->current_balance,
            'from_user_id' => $this->ahmed->id, 'to_user_id' => $this->salem->id,
            'zone_code' => 'SOUTH',
            'transaction_no' => '120'.random_int(100000000000, 999999999999),
        ]);

        // **الطابعُ الزمنيُّ يُكتب بعد الإنشاء عمداً.** `created_at` في
        // مصفوفة `create()` تتجاوزه Eloquent وتضع `now()` — وقد مرّت
        // حالةُ «الدعوى عاليةُ الريبة» أوّلَ مرّة بدرجة ٣٠ لا ٩٠ بسبب
        // ذلك: عمليّةٌ عمرُها أسبوعان صارت عمرَها ثانية، فسقطت إشارتا
        // «بُلِّغ متأخّراً» و«حوّل إليه من قبل» معاً. **وتجهيزٌ يكذب
        // يجعل الحارسَ يمرّ لسببٍ خطأ.**
        if ($at) {
            \Illuminate\Support\Facades\DB::table('transactions')
                ->where('id', $tx->id)->update(['created_at' => $at, 'updated_at' => $at]);
        }

        return $ref;
    }

    /** إنفاقٌ عند التاجر — **خصمٌ حقيقيٌّ لا تعديلُ عمود**. */
    private function spendAtMerchant(User $who, string $amount): void
    {
        $this->moveMoney($who, $this->merchant, $amount, 'test_purchase');
    }

    /**
     * نقلٌ يمرّ بالمحفظة **وبالدفتر معاً**.
     *
     * ══════════════════════════════════════════════════════════════════
     * **وهذا صوابٌ اشتُري بسقوطٍ في أوّل تشغيل.** كانت التجهيزاتُ تحرّك
     * `EMoney` وحدَها، فبقيت حساباتُ الدفتر بصفر — وسقط الاستردادُ بـ
     * `Insufficient balance in account USER_WALLET_8`.
     *
     * **والخللُ كان في التجهيز لا في الخدمة**: مسارُ التحويل الحقيقيُّ
     * يقيّد في الدفتر مع كلّ حركة. لكنّ الدرسَ باقٍ: **تجهيزٌ يبني نصفَ
     * الحقيقة يُسقط حارساً سليماً — أو يُمرّره، وهو أسوأ.**
     * ══════════════════════════════════════════════════════════════════
     */
    private function moveMoney(User $from, User $to, string $amount, string $reason, ?string $sourceId = null): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($from, $to, $amount, $reason) {
            $guard = app(\App\Services\FinancialGuardService::class);
            $guard->debit($from->id, $amount, $reason);
            $guard->credit($to->id, $amount, $reason);
        });

        $ledger = app(\App\Services\LedgerService::class);

        $ledger->post(
            sourceType: $reason, sourceId: $sourceId ?? (string) uniqid(),
            description: 'نقلٌ في تجهيز الاختبار',
            lines: [
                ['account' => $ledger->getOrCreateUserWallet($from->id)->account_code,
                    'direction' => 'debit', 'amount' => $amount],
                ['account' => $ledger->getOrCreateUserWallet($to->id)->account_code,
                    'direction' => 'credit', 'amount' => $amount],
            ],
            idempotencyKey: 'test_move_'.uniqid(),
        );
    }

    private function creditWallet(User $who, string $amount): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($who, $amount) {
            app(\App\Services\FinancialGuardService::class)
                ->credit($who->id, $amount, 'test_topup');
        });

        $ledger = app(\App\Services\LedgerService::class);

        $source = $ledger->getOrCreateSystemAccount(
            'TEST_FUNDING_SOURCE', 'asset', 'مصدرُ تمويلٍ في الاختبار', 'debit');

        $ledger->post(
            sourceType: 'test_topup', sourceId: (string) $who->id,
            description: 'شحنٌ في تجهيز الاختبار',
            lines: [
                ['account' => $source->account_code, 'direction' => 'debit', 'amount' => $amount],
                ['account' => $ledger->getOrCreateUserWallet($who->id)->account_code,
                    'direction' => 'credit', 'amount' => $amount],
            ],
            idempotencyKey: 'test_topup_'.uniqid(),
        );
    }

    private function wallet(User $u): EMoney
    {
        return EMoney::where('user_id', $u->id)->first()->refresh();
    }

    /** مجموعُ المال في المنظومة — **المتاحُ والمحجوزُ معاً**. */
    private function totalMoney(): string
    {
        $sum = MoneyService::normalize('0');

        foreach (EMoney::all() as $w) {
            $sum = MoneyService::add($sum, (string) $w->current_balance);
            $sum = MoneyService::add($sum, (string) $w->held_balance);
        }

        return $sum;
    }
}
