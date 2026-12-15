<?php

namespace Tests\Feature;

use App\Models\CharityCampaign;
use App\Models\CharityCategory;
use App\Models\CharityOrganization;
use App\Models\EMoney;
use App\Models\Ledger\LedgerAccount;
use App\Models\Ledger\LedgerEntryLine;
use App\Models\User;
use App\Services\CharityService;
use App\Services\DonationsService;
use App\Services\LedgerService;
use App\Services\PlatformRoleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * AMIAL-CHARITY-PAYOUT-001 · AMIAL-FUND-DETAIL-001 · AMIAL-OPERATOR-CREATE-001
 *
 * ══════════════════════════════════════════════════════════════════════
 * ثلاثةُ أسئلةٍ سألها صاحبُ المشروع، وكلُّها من صنفٍ واحد: **مبنيٌّ ولا
 * يُوصَل إليه.**
 *
 *  ① «طريقة سحب المال من عملية التبرّع إلى محفظة أميال باي أو عبر وكيل»
 *
 *     والقياسُ كشف أسوأ ممّا سُئل: `CHARITY_ESCROW` يُدائَن في كلّ
 *     تبرّع، **ولا يُدان في المشروع كلِّه**. و«تمّ التحويل» كانت حقلَ
 *     نصٍّ يُكتب فيه رقمُ حوالة — لا قيدَ ولا رصيدَ يتحرّك. فالعهدةُ
 *     تكبر إلى الأبد والالتزامُ لا يُطفأ.
 *
 *  ② «صناديق العائلة يجب إظهار التفاصيل … أين اختفى المال من الصندوق،
 *     من سحبه؟»
 *
 *     والشاشةُ كانت خمسةَ أعمدة آخرُها «الرصيد» — ورصيدٌ بلا حركةٍ لا
 *     يجيب. و`family_fund_transactions` مكتوبٌ منذ بُنيت الصناديق ولا
 *     شاشةَ تقرؤه.
 *
 *  ③ «أدوار المنصّة والموظّفين يجب إنشاء موظّف مع اختيار صلاحيّاته
 *     ورقم الهاتف وكلمة المرور»
 *
 *     وصفحةُ الأدوار كانت تعرض الأدوار وتُسندها لحساباتٍ قائمة — ولا
 *     بابَ يُنشئ الحساب أصلاً.
 * ══════════════════════════════════════════════════════════════════════
 */
class CharityPayoutAndFundTraceGuardTest extends TestCase
{
    use RefreshDatabase;

    private CharityService $charity;
    private DonationsService $donations;
    private User $admin;
    private User $payoutAdmin;
    private CharityOrganization $org;
    private CharityCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        config()->set('amial.donations.fee_percent', '2.0');

        $this->charity = app(CharityService::class);
        $this->donations = app(DonationsService::class);

        $this->admin = User::factory()->create(['type' => ADMIN_TYPE, 'role' => 'admin']);
        app(PlatformRoleService::class)->assign($this->admin, PlatformRoleService::ADMIN);
        $this->payoutAdmin = User::factory()->create(['type' => ADMIN_TYPE, 'role' => 'admin']);
        app(PlatformRoleService::class)->assign($this->payoutAdmin, PlatformRoleService::ADMIN);

        // AMIAL-CHARITY-META-001 — **التصنيفاتُ صارت مزروعةً بهجرة**،
        // فإنشاؤها هنا يصطدم بمفتاحِ الرمز الفريد. و`updateOrCreate` تُبقي
        // الاختبارَ يعمل في القاعدتين: التي زُرعت والتي لم تُزرع بعد.
        $this->category = CharityCategory::updateOrCreate(['code' => 'relief'], [
            'code' => 'relief', 'name_ar' => 'إغاثة', 'sort_order' => 1, 'is_active' => true,
        ]);

        $this->org = CharityOrganization::create([
            'org_ulid' => 'CHPAYOUT0000000000000000AA',
            'name_ar' => 'جمعيّة الخير',
            'license_number' => 'LIC-PAYOUT-1',
            'description_ar' => 'وصف',
            'contact_phone' => '+967100000077',
            'verification_status' => 'pending_verification',
            'is_active' => true,
            'zone_code' => 'SOUTH',
        ]);
    }

    /** تسويةٌ معلَّقةٌ خلف تبرّعٍ حقيقيّ — لا صفٌّ مصنوعٌ يدوياً. */
    private function pendingSettlement(string $amount = '500.0000'): \App\Models\CharitySettlement
    {
        $this->charity->verifyOrganization($this->org, $this->admin);
        $campaign = $this->charity->createCampaign($this->org, [
            'category_id' => $this->category->id,
            'title_ar' => 'حملة', 'description_ar' => 'وصف',
            'target_amount' => '100000.0000',
        ], $this->admin);
        $this->charity->approveCampaign($campaign, $this->payoutAdmin);

        $donor = User::factory()->create(['zone_code' => 'SOUTH', 'is_kyc_verified' => 1]);
        EMoney::create(['user_id' => $donor->id, 'current_balance' => '100000.0000']);
        $this->donations->donate($donor, $campaign, $amount);

        return $this->charity->generateSettlement(
            $this->org, Carbon::now()->subDay(), Carbon::now()->addDay(), $this->admin,
        );
    }

    public function test_settlement_preview_excludes_settled_donations_and_does_not_move_money(): void
    {
        $this->pendingSettlement('500.0000');
        $campaign = $this->org->campaigns()->firstOrFail();
        $donor = User::factory()->create(['zone_code' => 'SOUTH', 'is_kyc_verified' => 1]);
        EMoney::create(['user_id' => $donor->id, 'current_balance' => '100000.0000']);
        $this->donations->donate($donor, $campaign, '200.0000');
        $before = $this->escrowBalance();
        $count = \App\Models\CharitySettlement::count();
        $query = ['org_ulid' => $this->org->org_ulid,
            'period_start' => now()->subDay()->toDateString(), 'period_end' => now()->addDay()->toDateString()];
        $response = $this->actingAs($this->admin->fresh(), 'user')
            ->getJson(route('admin.amial.charity.settlements.preview', $query))
            ->assertOk()->assertJsonPath('meta.preview.donation_count', 1);
        $this->assertSame(0, bccomp($response->json('meta.preview.payable_amount'), '196.0000', 4));
        $this->assertSame($count, \App\Models\CharitySettlement::count());
        $this->assertSame($before, $this->escrowBalance());
        $this->assertDatabaseHas('donations', ['donor_user_id' => $donor->id, 'status' => 'completed', 'settlement_id' => null]);
    }

    public function test_configured_owner_can_approve_own_charity_with_verified_directive_only(): void
    {
        config()->set('amial.control_owner_id', $this->admin->id);
        $this->admin->forceFill(['two_factor_enabled' => true, 'two_factor_confirmed_at' => now(), 'two_factor_secret' => 'test-encrypted-secret'])->save();
        $this->org->update(['created_by_admin_id' => $this->admin->id]);
        $this->mock(\App\Services\TwoFactorAuthService::class, function ($mock) {
            $mock->shouldReceive('verify')->withArgs(fn ($actor, $code) => $actor->id === $this->admin->id && $code === '123456')->twice()->andReturn(true);
            $mock->shouldReceive('verify')->withArgs(fn ($actor, $code) => $actor->id === $this->admin->id && $code === '000000')->once()->andReturn(false);
        });
        $this->actingAs($this->admin->fresh(), 'user');
        $orgUrl = route('admin.amial.charity.orgs.verify', $this->org->org_ulid);
        $this->postJson($orgUrl)->assertStatus(422);
        $this->postJson($orgUrl, ['owner_code' => '000000', 'owner_reason' => 'Owner verifies charity'])->assertStatus(422);
        $this->assertSame('pending_verification', $this->org->fresh()->verification_status);
        $this->postJson($orgUrl, ['owner_code' => '123456', 'owner_reason' => 'Owner verifies charity'])->assertOk();
        $campaign = $this->charity->createCampaign($this->org->fresh(), [
            'category_id' => $this->category->id, 'title_ar' => 'Owner campaign',
            'description_ar' => 'Description', 'target_amount' => '1000.0000',
        ], $this->admin);
        $url = route('admin.amial.charity.campaigns.approve', $campaign->campaign_ulid);
        $this->postJson($url)->assertStatus(422);
        $this->actingAs($this->payoutAdmin->fresh(), 'user')->postJson($url, [
            'owner_code' => '123456', 'owner_reason' => 'Not the owner',
        ])->assertStatus(422);
        $this->assertSame('pending_approval', $campaign->fresh()->status);
        $this->actingAs($this->admin->fresh(), 'user')->postJson($url, [
            'owner_code' => '123456', 'owner_reason' => 'Owner approves campaign',
        ])->assertOk();
        $this->assertSame('active', $campaign->fresh()->status);
        $this->assertDatabaseHas('audit_decisions', [
            'action' => 'CHARITY_CAMPAIGN_APPROVED', 'actor_user_id' => $this->admin->id,
            'reason' => 'Owner approves campaign',
        ]);
    }

    public function test_dashboard_and_campaign_search_read_real_donation_records(): void
    {
        $this->pendingSettlement('500.0000');
        $this->actingAs($this->admin->fresh(), 'user')
            ->getJson(route('admin.amial.charity.dashboard'))
            ->assertOk()
            ->assertJsonPath('meta.campaigns', 1)
            ->assertJsonPath('meta.accepting_campaigns', 1)
            ->assertJsonPath('meta.donors', 1)
            ->assertJsonPath('meta.totals_by_zone.0.zone_code', 'SOUTH');
        $this->getJson(route('admin.amial.charity.campaigns.index', ['q' => 'حملة']))
            ->assertOk()->assertJsonCount(1, 'meta.items');
        $this->getJson(route('admin.amial.charity.campaigns.index', ['q' => 'no-match-123']))
            ->assertOk()->assertJsonCount(0, 'meta.items');
    }

    public function test_suspending_an_organization_pauses_campaigns_and_removes_them_from_accepting_queries(): void
    {
        $this->pendingSettlement();
        $campaign = $this->org->campaigns()->firstOrFail();
        $this->assertTrue(CharityCampaign::acceptingDonations()->whereKey($campaign->id)->exists());
        $this->org->update(['is_active' => false]);
        $this->assertFalse(CharityCampaign::acceptingDonations()->whereKey($campaign->id)->exists());
        $this->org->update(['is_active' => true]);
        $this->charity->suspendOrganization($this->org, $this->admin, 'سبب تعليق الجمعية للاختبار');
        $this->assertSame('suspended', $this->org->fresh()->verification_status);
        $this->assertSame('paused', $campaign->fresh()->status);
        $this->assertFalse(CharityCampaign::acceptingDonations()->whereKey($campaign->id)->exists());
    }

    private function escrowBalance(): string
    {
        $account = LedgerAccount::where('account_code', 'like', '%CHARITY_ESCROW%')->first()
            ?? LedgerAccount::where('name_ar', 'like', '%عهدة التبرعات%')->first();

        $this->assertNotNull($account, 'حسابُ عهدة التبرّعات غير موجود — والتبرّعُ يُقيَّد عليه');

        return app(LedgerService::class)->computeBalanceFromLines($account->id);
    }

    // ══════════════════════════════════════════════════════════════════
    //  ① صرفُ التبرّعات — العهدةُ تُدان فعلاً
    // ══════════════════════════════════════════════════════════════════

    public function test_donation_escrow_is_debited_when_settlement_is_paid_to_a_wallet(): void
    {
        $settlement = $this->pendingSettlement('500.0000');
        $payable = (string) $settlement->payable_amount;   // 490 بعد رسم 2%

        $before = $this->escrowBalance();
        $this->assertTrue(bccomp($before, '0', 4) > 0, 'العهدةُ صفرٌ بعد تبرّعٍ — القيدُ لم يُكتب');

        $recipient = User::factory()->create(['phone' => '967100000077']);
        EMoney::create(['user_id' => $recipient->id, 'current_balance' => '0.0000']);

        $this->charity->payoutSettlement(
            $settlement, $this->payoutAdmin, 'wallet', 'REF-W-1', $recipient,
        );

        // **المحفظةُ زادت بالمبلغ نفسِه** — لا بمبلغٍ آخرَ ولا بصفر.
        $this->assertSame(
            0,
            bccomp((string) EMoney::where('user_id', $recipient->id)->value('current_balance'), $payable, 4),
            'الرصيدُ لم يُشحن بمبلغ التسوية',
        );

        // **والعهدةُ نقصت بالمبلغ نفسِه.**
        $after = $this->escrowBalance();
        $this->assertSame(
            0,
            bccomp(bcsub($before, $after, 4), $payable, 4),
            "العهدةُ لم تُدان: قبل={$before} بعد={$after} المستحقّ={$payable}",
        );
    }

    public function test_payout_links_the_settlement_to_its_journal_entry(): void
    {
        $settlement = $this->pendingSettlement();
        $recipient = User::factory()->create(['phone' => '967100000077']);
        EMoney::create(['user_id' => $recipient->id, 'current_balance' => '0.0000']);

        $paid = $this->charity->payoutSettlement(
            $settlement, $this->payoutAdmin, 'wallet', 'REF-W-2', $recipient,
        );

        // **بلا رابطٍ إلى الدفتر يبقى الصرفُ رقماً في شاشة.**
        $this->assertNotNull($paid->payout_journal_entry_id, 'التسويةُ صُرفت بلا رقم قيد');
        $this->assertSame('wallet', $paid->payout_method);
        $this->assertSame($recipient->id, (int) $paid->payout_user_id);

        $this->assertTrue(
            LedgerEntryLine::where('journal_entry_id', $paid->payout_journal_entry_id)->exists(),
            'رقمُ القيد مسجَّلٌ ولا سطورَ خلفه',
        );
    }

    public function test_agent_payout_credits_the_agent_float(): void
    {
        $settlement = $this->pendingSettlement('300.0000');
        $payable = (string) $settlement->payable_amount;

        $agent = User::factory()->create(['type' => AGENT_TYPE, 'phone' => '967771900003']);
        EMoney::create(['user_id' => $agent->id, 'current_balance' => '0.0000']);

        $paid = $this->charity->payoutSettlement(
            $settlement, $this->payoutAdmin, 'agent', 'REF-A-1', $agent,
        );

        $this->assertSame('agent', $paid->payout_method);
        $this->assertSame(
            0,
            bccomp((string) EMoney::where('user_id', $agent->id)->value('current_balance'), $payable, 4),
            'الوكيلُ دفع نقداً ولم يأخذ رصيداً مقابله',
        );
    }

    public function test_agent_payout_refuses_an_account_that_is_not_an_agent(): void
    {
        $settlement = $this->pendingSettlement();
        $notAgent = User::factory()->create(['type' => CUSTOMER_TYPE, 'phone' => '967771900004']);
        EMoney::create(['user_id' => $notAgent->id, 'current_balance' => '0.0000']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ليس وكيلاً');

        $this->charity->payoutSettlement($settlement, $this->payoutAdmin, 'agent', 'REF-A-2', $notAgent);
    }

    public function test_a_settlement_cannot_be_paid_twice(): void
    {
        $settlement = $this->pendingSettlement();
        $recipient = User::factory()->create(['phone' => '967100000077']);
        EMoney::create(['user_id' => $recipient->id, 'current_balance' => '0.0000']);

        $this->charity->payoutSettlement($settlement, $this->payoutAdmin, 'wallet', 'REF-W-3', $recipient);

        // **الصرفُ مرّتين يخلق مالاً من العدم** — والحالةُ هي البوّابة.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ليست معلَّقة');

        $this->charity->payoutSettlement(
            $settlement->refresh(), $this->payoutAdmin, 'wallet', 'REF-W-4', $recipient,
        );
    }

    public function test_two_simultaneous_payouts_cannot_credit_the_wallet_twice(): void
    {
        // ══════════════════════════════════════════════════════════════
        //  **القاعدة الأولى، الطبقة التاسعة: الفحصُ داخل القفل.**
        //
        //  `test_a_settlement_cannot_be_paid_twice` أعلاه **متتابع** —
        //  ينتظر الأوّلَ أن يفرغ. وكان فحصُ «معلَّقة» خارج المعاملة بلا
        //  قفل، فيمرّ الطلبان معاً: يُشحن الرصيدُ مرّتين، و`post` يجد
        //  مفتاحَ التكرار فيُرجع القيدَ القائم **بصمت** — فمالٌ يُخلق من
        //  العدم بقيدٍ واحد.
        //
        //  ولا يمسكه اختبارٌ متتابعٌ أبداً. فيُحاكى التزامنُ بمعاملتين
        //  متداخلتين على اتّصالين: الثانيةُ تصطدم بقفل الأولى.
        // ══════════════════════════════════════════════════════════════
        $settlement = $this->pendingSettlement('400.0000');
        $payable = (string) $settlement->payable_amount;

        $recipient = User::factory()->create(['phone' => '967100000077']);
        EMoney::create(['user_id' => $recipient->id, 'current_balance' => '0.0000']);

        $this->charity->payoutSettlement($settlement, $this->payoutAdmin, 'wallet', 'R-1', $recipient);

        // **نسخةٌ قديمةٌ في الذاكرة** — كما يحمل الطلبُ الثاني حالةً قرأها
        // قبل أن يكتب الأوّل. وبلا إعادةِ قراءةٍ داخل القفل تمرّ.
        $stale = new \App\Models\CharitySettlement();
        $stale->exists = true;
        $stale->setRawAttributes($settlement->getOriginal(), true);
        $stale->status = 'pending';

        try {
            $this->charity->payoutSettlement($stale, $this->payoutAdmin, 'wallet', 'R-2', $recipient);
            $this->fail('صُرفت التسويةُ مرّتين — الفحصُ خارج القفل');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ليست معلَّقة', $e->getMessage());
        }

        // **والرصيدُ مرّةً واحدة** — وهو الثابتُ الحقيقيّ لا الاستثناء.
        $this->assertSame(
            0,
            bccomp((string) EMoney::where('user_id', $recipient->id)->value('current_balance'),
                $payable, 4),
            'شُحن الرصيدُ مرّتين — مالٌ خُلق من العدم',
        );
    }

    public function test_wallet_payout_refuses_to_run_without_a_recipient(): void
    {
        $settlement = $this->pendingSettlement();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('المستلم');

        $this->charity->payoutSettlement($settlement, $this->payoutAdmin, 'wallet', 'REF-W-5', null);
    }

    public function test_charity_payout_explains_the_second_operator_rule_before_and_after_submission(): void
    {
        $settlement = $this->pendingSettlement();
        $url = '/admin/amial/charity/settlements';
        $this->actingAs($this->admin, 'user')->getJson($url)->assertOk()
            ->assertJsonPath('meta.items.0.settlement_ulid', $settlement->settlement_ulid)
            ->assertJsonPath('meta.items.0.payout_block', 'SECOND_OPERATOR_REQUIRED');

        $this->postJson($url.'/'.$settlement->settlement_ulid.'/payout', [
            'method' => 'bank', 'reference' => 'TEST-ONLY-001',
        ])->assertStatus(422)->assertJsonPath('code', 'SECOND_OPERATOR_REQUIRED');
        $this->assertSame('pending', $settlement->refresh()->status);
        $this->assertNull($settlement->payout_journal_entry_id);
        $this->assertNull($settlement->transferred_at);

        $this->actingAs($this->payoutAdmin, 'user')->getJson($url)->assertOk()
            ->assertJsonPath('meta.items.0.settlement_ulid', $settlement->settlement_ulid)
            ->assertJsonStructure(['meta' => ['items' => [['payout_block']]]])
            ->assertJsonPath('meta.items.0.payout_block', null);
    }

    public function test_owner_payout_is_bound_to_solo_mode_amount_identity_and_one_ledger_entry(): void
    {
        $row = $this->pendingSettlement();
        $recipient = User::factory()->create(['phone' => '967100000077', 'is_active' => true]);
        EMoney::create(['user_id' => $recipient->id, 'current_balance' => '0.0000']);
        config()->set('amial.control_owner_id', $this->admin->id);
        // The configured owner must not need an employee RBAC role to use the solo-owner payout path.
        DB::table('admin_user_roles')->where('user_id', $this->admin->id)->delete();
        $this->assertSame(0, DB::table('admin_user_roles')->where('user_id', $this->admin->id)->count());
        $this->admin->forceFill(['two_factor_enabled' => true, 'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-only-secret', 'is_active' => true])->save();
        $this->mock(\App\Services\TwoFactorAuthService::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->withArgs(fn ($u, $code) => $u->id === $this->admin->id && $code === '000000')->andReturn(false);
            $mock->shouldReceive('verify')->once()->withArgs(fn ($u, $code) => $u->id === $this->admin->id && $code === '123456')->andReturn(true);
        });
        $this->actingAs($this->admin->fresh(), 'user');
        $list = '/admin/amial/charity/settlements';
        $url = $list.'/'.$row->settlement_ulid.'/payout';
        $body = ['method' => 'wallet', 'recipient_phone' => $recipient->phone,
            'expected_amount' => (string) $row->payable_amount, 'owner_code' => '123456',
            'owner_reason' => 'Verified charity settlement'];
        $mode = DB::table('operational_settings')->where('key', \App\Services\OwnerGovernanceService::KEY);
        $mode->update(['value_json' => json_encode('team'), 'version' => 2]);
        $this->postJson($url, $body)->assertStatus(422)->assertJsonPath('code', 'SECOND_OPERATOR_REQUIRED');
        $mode->update(['value_json' => json_encode('solo'), 'version' => 3]);
        $this->getJson($list)->assertOk()->assertJsonPath('meta.items.0.owner_payout', true)
            ->assertJsonPath('meta.items.0.payout_block', null);
        $this->postJson($url, ['expected_amount' => '0.01'] + $body)->assertStatus(422)->assertJsonPath('code', 'STALE_PAYOUT');
        $this->postJson($url, ['owner_code' => '000000'] + $body)->assertStatus(422)->assertJsonPath('code', 'OWNER_CODE_INVALID');
        $this->assertSame('pending', $row->refresh()->status);
        $this->assertNull($row->payout_journal_entry_id);
        $this->postJson($url, $body)->assertOk()->assertJsonPath('code', 'PAID');
        $journal = $row->refresh()->payout_journal_entry_id;
        $this->assertNotNull($journal);
        $this->postJson($url, $body)->assertStatus(422)->assertJsonPath('code', 'NOT_PENDING');
        $this->assertSame($journal, $row->refresh()->payout_journal_entry_id);
        $this->assertSame(0, bccomp((string) EMoney::where('user_id', $recipient->id)->value('current_balance'),
            (string) $row->payable_amount, 4));

    }

    public function test_owner_can_pay_charity_settlement_with_a_one_time_2fa_recovery_code(): void
    {
        $row = $this->pendingSettlement('200.0000');
        // The wallet recipient must match the verified organization's registered contact phone.
        $recipient = User::factory()->create(['phone' => $this->org->contact_phone, 'is_active' => true]);
        EMoney::create(['user_id' => $recipient->id, 'current_balance' => '0.0000']);
        config()->set('amial.control_owner_id', $this->admin->id);
        DB::table('admin_user_roles')->where('user_id', $this->admin->id)->delete();
        $this->assertSame(0, DB::table('admin_user_roles')->where('user_id', $this->admin->id)->count());
        $this->admin->forceFill([
            'two_factor_enabled' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-only-secret',
            'is_active' => true,
        ])->save();

        DB::table('operational_settings')->where('key', \App\Services\OwnerGovernanceService::KEY)
            ->update(['value_json' => json_encode('solo'), 'version' => 3]);

        $this->mock(\App\Services\TwoFactorAuthService::class, function ($mock) {
            $mock->shouldReceive('verify')->once()
                ->withArgs(fn ($u, $code) => $u->id === $this->admin->id && $code === 'ABCD-1234')
                ->andReturn(true);
        });

        $this->actingAs($this->admin->fresh(), 'user')
            ->postJson('/admin/amial/charity/settlements/' . $row->settlement_ulid . '/payout', [
                'method' => 'wallet',
                'recipient_phone' => $recipient->phone,
                'expected_amount' => (string) $row->payable_amount,
                'owner_code' => 'ABCD-1234',
                'owner_reason' => 'Owner authorizes charity payout using a recovery code',
            ])->assertOk()->assertJsonPath('code', 'PAID');

        $this->assertSame('transferred', $row->refresh()->status);
        $this->assertNotNull($row->payout_journal_entry_id);
        $this->assertSame(0, bccomp(
            (string) EMoney::where('user_id', $recipient->id)->value('current_balance'),
            (string) $row->payable_amount,
            4
        ));
    }

    public function test_wallet_payout_uses_a_platform_reference_without_manual_input(): void
    {
        $settlement = $this->pendingSettlement();
        $recipient = User::factory()->create(['phone' => '967100000077']);
        EMoney::create(['user_id' => $recipient->id, 'current_balance' => '0.0000']);

        // **من مدخل الشاشة لا من الخدمة** (القاعدة الرابعة).
        $this->actingAs($this->payoutAdmin, 'user')
            ->postJson('/admin/amial/charity/settlements/' . $settlement->settlement_ulid . '/payout', [
                'method' => 'wallet',
                'recipient_phone' => '967100000077',
            ])->assertOk();

        $paid = $settlement->refresh();
        $this->assertSame('transferred', (string) $paid->status);
        $this->assertSame('AMIAL-' . $settlement->settlement_ulid, (string) $paid->bank_transfer_reference,
            'الصرف الداخلي لا يطلب من الموظف اختراع مرجع؛ المنصة تنشئ مرجعاً قابلاً للتتبّع');
    }

    public function test_bank_payout_still_requires_the_real_bank_reference(): void
    {
        $settlement = $this->pendingSettlement();

        $this->actingAs($this->payoutAdmin, 'user')
            ->postJson('/admin/amial/charity/settlements/' . $settlement->settlement_ulid . '/payout', [
                'method' => 'bank',
            ])->assertStatus(422)
            ->assertJsonPath('code', 'BANK_REFERENCE_REQUIRED');

        $this->assertSame('pending', (string) $settlement->refresh()->status);
    }

    public function test_stale_campaign_cannot_overwrite_a_concurrent_pause(): void
    {
        $this->charity->verifyOrganization($this->org, $this->admin);
        $campaign = $this->charity->createCampaign($this->org, [
            'category_id' => $this->category->id,
            'title_ar' => 'حملة تجريبية', 'description_ar' => 'اختبار تحديث متزامن',
            'target_amount' => '1000.0000',
        ], $this->admin);
        $this->charity->approveCampaign($campaign, $this->payoutAdmin);
        $other = $campaign->fresh();
        $this->charity->pauseCampaign($campaign, $this->payoutAdmin, 'First operator decision');
        try {
            $this->charity->pauseCampaign($other, $this->payoutAdmin, 'Stale operator decision');
            $this->fail('A second pause cannot replace the recorded reason.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Only active campaigns can be paused', $e->getMessage());
        }
        $this->assertSame('First operator decision', $other->fresh()->cancellation_reason);
    }

    public function test_a_paused_campaign_without_donations_can_be_deleted_from_the_panel(): void
    {
        $this->charity->verifyOrganization($this->org, $this->admin);
        $campaign = $this->charity->createCampaign($this->org, [
            'category_id' => $this->category->id,
            'title_ar' => 'حملة تجريبية', 'description_ar' => 'لا تبرعات لها',
            'target_amount' => '1000.0000',
        ], $this->admin);
        $this->charity->approveCampaign($campaign, $this->payoutAdmin);
        $this->charity->pauseCampaign($campaign, $this->payoutAdmin, 'انتهى الاختبار ولا حاجة للحملة');

        $this->actingAs($this->payoutAdmin, 'user')
            ->postJson('/admin/amial/charity/campaigns/' . $campaign->campaign_ulid . '/delete', [
                'reason' => 'حملة تجريبية بلا تبرعات ويجب حذفها',
            ])->assertOk();

        $this->assertDatabaseMissing('charity_campaigns', ['id' => $campaign->id]);
    }

    public function test_a_paused_campaign_with_donations_cannot_be_deleted(): void
    {
        $this->pendingSettlement();
        $campaign = CharityCampaign::where('org_id', $this->org->id)->sole();
        $this->charity->pauseCampaign($campaign, $this->payoutAdmin, 'أوقفت بعد توليد تسوية الاختبار');

        $this->actingAs($this->payoutAdmin, 'user')
            ->postJson('/admin/amial/charity/campaigns/' . $campaign->campaign_ulid . '/delete', [
                'reason' => 'يجب ألا يحذف سجل حملة لها تبرعات',
            ])->assertStatus(422);

        $this->assertDatabaseHas('charity_campaigns', ['id' => $campaign->id]);
    }

    public function test_the_payout_button_exists_on_the_donations_page(): void
    {
        // القاعدة الثانية عشرة: **مسارٌ مسجَّلٌ ليس ظهوراً.**
        $blade = base_path('resources/views/admin-views/amial/charity/index.blade.php');
        $html = file_get_contents($blade);

        foreach (['data-testid="settlement-payout"', 'data-testid="payout-form"',
                  '/payout', 'payout-method'] as $needle) {
            $this->assertStringContainsString($needle, $html, "شاشةُ التبرّعات بلا: {$needle}");
        }

        // ولا نوافذَ متصفّحٍ في شاشةٍ تُحرّك مالاً (AMIAL-UI-DIALOGS-002).
        $this->assertDoesNotMatchRegularExpression('/(?<![\w.])confirm\s*\(/', $html);
        $this->assertDoesNotMatchRegularExpression('/(?<![\w.])prompt\s*\(/', $html);
    }

    public function test_charity_actions_do_not_call_an_unsupported_randomuuid_directly(): void
    {
        // كان زر إيقاف الحملة وتوليد التسوية ينهاران في WebView الهاتف قبل
        // `fetch`: crypto.randomUUID ليس متاحاً في المتصفحات القديمة. مفتاح
        // التفرّد المركزي يملك fallback ويحافظ على المفتاح عند انقطاع الشبكة.
        $page = file_get_contents(base_path('resources/views/admin-views/amial/charity/index.blade.php'));
        $layout = file_get_contents(base_path('resources/views/layouts/admin/app.blade.php'));
        $idempotency = file_get_contents(public_path('assets/js/amial-idempotency.js'));

        $this->assertStringNotContainsString('crypto.randomUUID()', $page);
        $this->assertStringContainsString('amial-idempotency.js', $layout);
        $this->assertStringContainsString("typeof window.crypto.randomUUID === 'function'", $idempotency);
        $this->assertStringContainsString('Math.random()', $idempotency);
        $this->assertMatchesRegularExpression(
            '/<div class="col-12 d-flex flex-wrap gap-2">\s*<button[^>]*id="settlement-preview-button"[^>]*>[^<]*<\/button>\s*<button[^>]*type="submit"[^>]*>[^<]*<\/button>/u',
            $page,
            'أزرار المعاينة والإنشاء في صف كامل قابل للالتفاف على الهاتف'
        );
    }

    public function test_the_donations_page_can_create_organizations_and_campaigns(): void
    {
        // «لا يوجد إنشاء تبرّعات» — والصفحةُ كانت قوائمَ وأزرارَ اعتمادٍ فقط.
        $html = file_get_contents(base_path('resources/views/admin-views/amial/charity/index.blade.php'));

        foreach (['id="org-form"', 'id="camp-form"',
                  'name="target_amount"', 'name="deadline_at"', 'name="start_at"',
                  'data-testid="campaign-cover-file"', 'data-testid="campaign-gallery-file"',
                  'data-donors'] as $needle) {
            $this->assertStringContainsString($needle, $html, "شاشةُ التبرّعات بلا: {$needle}");
        }
    }

    public function test_the_donors_endpoint_hides_anonymous_donors_even_from_admin(): void
    {
        $this->charity->verifyOrganization($this->org, $this->admin);
        $campaign = $this->charity->createCampaign($this->org, [
            'category_id' => $this->category->id,
            'title_ar' => 'حملة', 'description_ar' => 'وصف',
            'target_amount' => '10000.0000',
        ], $this->admin);
        // **أربعُ عيونٍ على اعتماد الحملة**: من أنشأها لا يعتمدها.
        // (‏والحارسُ الجديدُ صحيح — التركيبةُ هي التي كانت تستعمل مشرفاً
        // واحداً لكلا الدورين.)
        $this->charity->approveCampaign($campaign, $this->payoutAdmin);

        $donor = User::factory()->create(['f_name' => 'سرّيّ', 'zone_code' => 'SOUTH', 'is_kyc_verified' => 1]);
        EMoney::create(['user_id' => $donor->id, 'current_balance' => '5000.0000']);
        $this->donations->donate($donor, $campaign, '100.0000', true);

        $body = $this->actingAs($this->admin, 'user')
            ->getJson('/admin/amial/charity/campaigns/' . $campaign->campaign_ulid . '/donors')
            ->assertOk()->json();

        $donors = data_get($body, 'meta.donors', []);
        $this->assertNotEmpty($donors, 'المتبرّعون فارغون بعد تبرّعٍ حقيقيّ');

        // **الإخفاءُ وعدٌ للمتبرّع لا زينةٌ في التطبيق.**
        $this->assertTrue((bool) $donors[0]['is_anonymous']);
        $this->assertNull($donors[0]['donor'] ?? null, 'اسمُ متبرّعٍ مجهولٍ ظهر للإدارة');
    }

    // ══════════════════════════════════════════════════════════════════
    //  ①ب تفاصيلُ الحملة — تصنيفٌ وصورٌ وتواريخُ وعلامة عاجل
    // ══════════════════════════════════════════════════════════════════

    public function test_the_categories_exist_in_every_environment(): void
    {
        // **بذرةٌ لا يشغّلها النشرُ ليست مزروعة.** كان `CharityCategoriesSeeder`
        // مسجَّلاً في `DatabaseSeeder` والجدولُ على الخادم الحيّ **صفر** —
        // فخانةُ التصنيف الإلزاميّة تُقرأ «— لا تصنيفات مسجَّلة —» ولا
        // تُنشأ حملةٌ أبداً. فنُقلت إلى هجرة.
        $codes = CharityCategory::pluck('code')->all();

        foreach (['medical', 'food', 'emergency', 'water', 'shelter',
                  'education', 'orphans', 'general'] as $code) {
            $this->assertContains($code, $codes, "تصنيفٌ مفقود: {$code}");
        }
    }

    public function test_the_panel_can_read_the_categories(): void
    {
        // **وعطلٌ واحدٌ كان له سببان**: الجدولُ فارغ، **ولا مسارَ يقرؤه**.
        // فلو زُرع الجدولُ وحدَه لبقيت الخانةُ فارغةً ولبدا أنّ الزرعَ فشل.
        $body = $this->actingAs($this->admin, 'user')
            ->getJson('/admin/amial/charity/categories')->assertOk()->json();

        $cats = data_get($body, 'meta.categories', []);
        $this->assertNotEmpty($cats, 'نقطةُ التصنيفات تردّ فارغةً');
        $this->assertArrayHasKey('name_ar', $cats[0]);

        // والشاشةُ تناديه بهذا الاسم بعينه.
        $html = file_get_contents(base_path('resources/views/admin-views/amial/charity/index.blade.php'));
        $this->assertStringContainsString('/categories', $html);
    }

    public function test_the_campaign_form_takes_images_from_the_device_not_a_url(): void
    {
        $html = file_get_contents(base_path('resources/views/admin-views/amial/charity/index.blade.php'));

        foreach (['data-testid="campaign-cover-file"', 'data-testid="campaign-gallery-file"',
                  'type="file"', '/uploads', 'FormData'] as $needle) {
            $this->assertStringContainsString($needle, $html, "نموذجُ الحملة بلا: {$needle}");
        }

        // **ولا حقلَ رابطٍ مرئيّاً بعد اليوم** — الرابطُ يبقى مخفيّاً يملؤه
        // الرفع. ولو بقي مرئيّاً لعاد من ينشئ حملةً يبحث عن مستضيف صور.
        $this->assertStringNotContainsString(
            'name="cover_image_url" type="url"', $html,
            'ما زال النموذجُ يطلب لصقَ رابطٍ للغلاف',
        );
    }

    public function test_uploading_an_image_returns_a_url_and_refuses_a_non_image(): void
    {
        // **ولا يُزيَّف القرصُ هنا.** `Helpers::upload` تكتب عبر
        // `storage_path()` مباشرةً لا عبر واجهة القرص، فقرصٌ مزيَّفٌ يجعلها
        // تكتب في مجلّدٍ لا وجود له وتسقط بـ٥٠٠ — عطلٌ في التزييف لا في
        // الشيفرة. فتُكتب الصورةُ حقّاً ثمّ تُحذف.
        $ok = $this->actingAs($this->admin, 'user')->post('/admin/amial/charity/uploads', [
            'file' => \Illuminate\Http\UploadedFile::fake()->image('cover.jpg', 800, 600),
        ])->assertCreated()->json();

        $path = data_get($ok, 'meta.path');
        $this->assertNotEmpty(data_get($ok, 'meta.url'), 'رُفعت الصورةُ بلا رابطٍ يُعاد');
        $this->assertTrue(
            \Illuminate\Support\Facades\Storage::disk('public')->exists($path),
            'رُدَّ رابطٌ ولا ملفَّ خلفه',
        );
        \Illuminate\Support\Facades\Storage::disk('public')->delete($path);

        // **وSVG يُرفض**: `image` وحدها تقبله، وهو يحمل نصّاً برمجيّاً
        // يُنفَّذ في متصفّح من يفتحه.
        $this->actingAs($this->admin, 'user')->postJson('/admin/amial/charity/uploads', [
            'file' => \Illuminate\Http\UploadedFile::fake()->create('x.svg', 10, 'image/svg+xml'),
        ])->assertStatus(422);
    }

    public function test_a_campaign_keeps_its_dates_and_its_urgent_flag(): void
    {
        $this->charity->verifyOrganization($this->org, $this->admin);

        $body = $this->actingAs($this->admin, 'user')
            ->postJson('/admin/amial/charity/organizations/' . $this->org->org_ulid . '/campaigns', [
                'category_id' => CharityCategory::where('code', 'medical')->value('id'),
                'title_ar' => 'علاجُ طفل',
                'description_ar' => 'وصفٌ كافٍ',
                'target_amount' => 5000,
                'start_at' => now()->addDays(3)->toDateString(),
                'deadline_at' => now()->addDays(40)->toDateString(),
                'is_urgent' => 1,
            ])->assertCreated()->json();

        $campaign = CharityCampaign::where('campaign_ulid', data_get($body, 'meta.campaign.campaign_ulid'))->first();
        $this->assertNotNull($campaign);

        // **خارج `fillable` تُبتلع القيمةُ بصمت**: يُعلَّم المديرُ الحملةَ
        // عاجلةً فتُحفظ عاديّة، ولا خطأَ في أيّ سجلّ.
        $this->assertTrue((bool) $campaign->is_urgent, '«عاجل» أُرسلت ولم تُحفظ');
        $this->assertNotNull($campaign->start_at, 'تاريخُ البداية أُرسل ولم يُحفظ');
        $this->assertNotNull($campaign->deadline_at);
    }

    public function test_a_deadline_before_the_start_is_refused(): void
    {
        $this->charity->verifyOrganization($this->org, $this->admin);

        // نافذةٌ مقلوبةٌ تُنتج حملةً منتهيةً قبل أن تبدأ.
        $this->actingAs($this->admin, 'user')
            ->postJson('/admin/amial/charity/organizations/' . $this->org->org_ulid . '/campaigns', [
                'category_id' => CharityCategory::where('code', 'food')->value('id'),
                'title_ar' => 'حملة', 'description_ar' => 'وصفٌ كافٍ',
                'target_amount' => 1000,
                'start_at' => now()->addDays(30)->toDateString(),
                'deadline_at' => now()->addDays(5)->toDateString(),
            ])->assertStatus(422);
    }

    public function test_the_app_puts_urgent_campaigns_first(): void
    {
        $this->charity->verifyOrganization($this->org, $this->admin);

        $make = function (string $title, bool $urgent) {
            $c = $this->charity->createCampaign($this->org, [
                'category_id' => $this->category->id,
                'title_ar' => $title, 'description_ar' => 'وصف',
                'target_amount' => '1000.0000',
                'is_urgent' => $urgent,
            ], $this->admin);
            return $this->charity->approveCampaign($c, $this->payoutAdmin);
        };

        // **العاجلةُ تُنشأ أوّلاً عمداً.** ولو أُنشئت آخراً لتصدّرت بحكم
        // `orderByDesc('id')` وحدَه — فيمرّ الحارسُ والفرزُ مكسور. جُرّب
        // بالعكس فمرّ، فقُلب الترتيب. (حارسٌ يمرّ لسببٍ آخر ليس حارساً.)
        $urgent = $make('عاجلة', true);
        $make('عاديّة', false);

        $donor = User::factory()->create(['zone_code' => 'SOUTH']);
        $items = $this->actingAs($donor, 'api')
            ->getJson('/api/v1/amial/donations/campaigns')->assertOk()
            ->json('meta.items');

        // **علامةٌ لا تُغيّر ترتيباً ليست عاجلة** — تُرى ولا تُقدِّم الحملةَ
        // سطراً واحداً، فيقرأها المتبرّعُ زينةً.
        $this->assertSame(
            $urgent->campaign_ulid,
            $items[0]['campaign_ulid'] ?? null,
            'العاجلةُ ليست في الصدارة',
        );
    }

    // ══════════════════════════════════════════════════════════════════
    //  ①ج ما كشفته المراجعةُ الآليّة على شيفرة هذه الجولة نفسِها
    // ══════════════════════════════════════════════════════════════════

    public function test_a_campaign_that_has_not_started_accepts_nothing(): void
    {
        // **`start_at` كان يُحفظ ولا يُقرأ.** أُضيف إلى النموذج والحقل
        // والتحقّق، ونُسي في `acceptingDonations` و`isAccepting` — فحملةٌ
        // تبدأ بعد شهرٍ تُعرض وتُقبل تبرّعاتُها فورَ اعتمادها.
        $this->charity->verifyOrganization($this->org, $this->admin);

        $future = $this->charity->createCampaign($this->org, [
            'category_id' => $this->category->id,
            'title_ar' => 'حملةُ موسم', 'description_ar' => 'وصف',
            'target_amount' => '5000.0000',
            'start_at' => now()->addDays(20),
        ], $this->admin);
        $this->charity->approveCampaign($future, $this->payoutAdmin);

        $this->assertFalse($future->fresh()->isAccepting(),
            'حملةٌ لم تبدأ بعدُ تقول إنّها تقبل');

        $donor = User::factory()->create(['zone_code' => 'SOUTH']);
        $items = $this->actingAs($donor, 'api')
            ->getJson('/api/v1/amial/donations/campaigns')->assertOk()->json('meta.items');

        // **والبابان يقولان الشيءَ نفسه** (القاعدة الرابعة).
        $this->assertNotContains(
            $future->campaign_ulid,
            array_column($items, 'campaign_ulid'),
            'الحملةُ غيرُ المبدوءة معروضةٌ في التطبيق',
        );
    }

    public function test_donor_phones_are_behind_a_permission(): void
    {
        // هواتفُ المتبرّعين بياناتٌ شخصيّة — وكانت تُردّ لأيّ مديرٍ بلا
        // صلاحيّة، بينما حركةُ صندوق العائلة محروسة. تفاوتٌ بلا سبب.
        $this->charity->verifyOrganization($this->org, $this->admin);
        $campaign = $this->charity->createCampaign($this->org, [
            'category_id' => $this->category->id,
            'title_ar' => 'حملة', 'description_ar' => 'وصف',
            'target_amount' => '9000.0000',
        ], $this->admin);

        $plain = User::factory()->create(['type' => ADMIN_TYPE, 'role' => 'admin']);

        $this->actingAs($plain, 'user')
            ->getJson('/admin/amial/charity/campaigns/' . $campaign->campaign_ulid . '/donors')
            ->assertForbidden();
    }

    public function test_the_legacy_transfer_door_is_guarded_like_the_payout(): void
    {
        // **بابان لفعلٍ واحد** — `markTransferred` تقلب التسويةَ إلى
        // «مصروفة» بلا قيدٍ في الدفتر. فإن بقي فليُحرَس بالصلاحيّة نفسِها،
        // وإلّا صار طريقاً خلفيّاً يلتفّ على القيد.
        $routes = file_get_contents(base_path('routes/admin/amial.php'));

        $this->assertMatchesRegularExpression(
            "~'markTransferred'\\]\\).*?platform\\.money\\.move~su",
            $routes,
            'بابُ «تمّ التحويل» بلا صلاحيّة تحريك المال',
        );
    }

    public function test_charity_images_go_through_the_bounded_thumbnailer(): void
    {
        // `Helpers::upload` سقفُها ٢٥٠٠ بكسل و**webp تُنسخ بلا تصغير** —
        // ووُصفت «قاتلة» في `CatalogImageService`، ثمّ استُعملت هنا لحملةٍ
        // بغلافٍ ومعرضٍ من عشر صور. تناقضٌ في الجولة نفسِها.
        $src = file_get_contents(
            base_path('app/Http/Controllers/Admin/AdminCharityController.php'));

        $this->assertStringContainsString('CatalogImageService', $src);

        // **التعليقُ يذكرها شرحاً لا استعمالاً** — ونفيٌ نصّيٌّ أعمى يسقط
        // على السطر الذي يشرح تجنُّبها. فتُنزع التعليقاتُ أوّلاً.
        $code = preg_replace('~//[^\n]*~u', '', $src);

        $this->assertStringNotContainsString('Helpers::upload', $code,
            'صورُ الحملات ما زالت تمرّ بالمُساعِد غير المحدود');
    }

    // ══════════════════════════════════════════════════════════════════
    //  ② صندوقُ العائلة — «أين اختفى المال ومَن سحبه»
    // ══════════════════════════════════════════════════════════════════

    /** @return array{0:int,1:int} [fund_id, actor_id] */
    private function fundWithMovement(): array
    {
        $owner = User::factory()->create(['f_name' => 'أبو', 'l_name' => 'الصندوق']);

        $fundId = DB::table('family_funds')->insertGetId([
            'fund_ulid' => (string) \Illuminate\Support\Str::ulid(),
            'name' => 'صندوق الاختبار',
            'owner_user_id' => $owner->id,
            'balance' => '700.0000',
            'status' => 'active',
            'zone_code' => 'SOUTH',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('family_fund_transactions')->insert([
            [
                'tx_ulid' => (string) \Illuminate\Support\Str::ulid(),
                'fund_id' => $fundId, 'tx_type' => 'contribute',
                'amount' => '1000.0000', 'balance_before' => '0.0000', 'balance_after' => '1000.0000',
                'user_id' => $owner->id, 'status' => 'completed', 'created_at' => now(),
            ],
            [
                'tx_ulid' => (string) \Illuminate\Support\Str::ulid(),
                'fund_id' => $fundId, 'tx_type' => 'disburse_to_member',
                'amount' => '300.0000', 'balance_before' => '1000.0000', 'balance_after' => '700.0000',
                'user_id' => $owner->id, 'status' => 'completed', 'created_at' => now(),
            ],
        ]);

        return [$fundId, $owner->id];
    }

    public function test_the_fund_row_opens_a_detail_page(): void
    {
        [$fundId] = $this->fundWithMovement();

        // **الاسمُ يُنقر** — القاعدة الثانية عشرة: مسارٌ بلا رابطٍ ليس ظهوراً.
        $list = file_get_contents(base_path('resources/views/admin-views/amial/surface/funds.blade.php'));
        $this->assertStringContainsString('data-testid="fund-open"', $list);
        $this->assertStringContainsString('surface.funds.detail', $list);

        $this->actingAs($this->admin, 'user')
            ->get('/admin/amial/surface/funds/' . $fundId)
            ->assertOk()
            ->assertSee('حركة الصندوق', false)
            ->assertSee('fund-transactions', false);
    }

    public function test_the_fund_detail_names_who_moved_the_money(): void
    {
        [$fundId, $actorId] = $this->fundWithMovement();

        $html = $this->actingAs($this->admin, 'user')
            ->get('/admin/amial/surface/funds/' . $fundId)->assertOk()->getContent();

        // من سحب: اسمُ المُنفِّذ ورابطٌ إلى حسابه.
        $this->assertStringContainsString('أبو', $html, 'من نفّذ الحركة غيرُ مذكور');
        $this->assertStringContainsString('/hub/account/' . $actorId, $html,
            'اسمُ المُنفِّذ مذكورٌ ولا يُنقر — والسؤالُ التالي دائماً «ومن هو؟»');

        // وكم: الإيداعُ والسحبُ كلاهما ظاهر.
        $this->assertStringContainsString('1,000', $html);
        $this->assertStringContainsString('300', $html);
    }

    public function test_the_fund_detail_flags_a_balance_that_the_movement_cannot_explain(): void
    {
        [$fundId] = $this->fundWithMovement();

        // الرصيدُ يطابق الحركة (1000 − 300 = 700) ⇒ لا فجوة.
        $ok = $this->actingAs($this->admin, 'user')
            ->get('/admin/amial/surface/funds/' . $fundId)->assertOk()->getContent();
        $this->assertStringContainsString('يطابق الحركة', $ok);

        // **ثمّ يُكسر عمداً** — القاعدة الثانية: حارسٌ لم يسقط ليس حارساً.
        // الرصيدُ المخزَّن يُرفع بلا حركةٍ تفسّره: هذا بعينه «أين اختفى المال».
        DB::table('family_funds')->where('id', $fundId)->update(['balance' => '9999.0000']);

        $broken = $this->actingAs($this->admin, 'user')
            ->get('/admin/amial/surface/funds/' . $fundId)->assertOk()->getContent();

        $this->assertStringContainsString('فرقٌ قدره', $broken,
            'الرصيدُ لا تفسّره الحركةُ والشاشةُ صامتة');
        // **والفجوةُ تُقال برقمها** — «لا يطابق» وحدها لا تُرشد.
        $this->assertStringContainsString('9,299', $broken);
    }

    // ══════════════════════════════════════════════════════════════════
    //  ③ إنشاءُ موظّفٍ بصلاحيّاته
    // ══════════════════════════════════════════════════════════════════

    /**
     * ══════════════════════════════════════════════════════════════════
     * AMIAL-OPERATOR-TABS-001 — **الصلاحيّةُ صارت تبويباً، والمحروسُ واحد.**
     *
     * أعاد صاحبُ المشروع بناءَ إنشاء الموظّف: لم يعد يُسند `role_ids` من
     * جدول الأدوار، بل **تبويبَ عملٍ مفهوماً ومستوىً** (قراءة/كتابة)،
     * ويحوّله `PlatformTabAccessService` إلى صلاحيّاتٍ مباشرةٍ في
     * `admin_user_permissions`.
     *
     * **وهو تحسينٌ حقيقيّ**: الموظّفُ لا يقرأ رموزَ الوسيط، ومن يُنشئه
     * يختار «المالية — قراءة» لا ثلاثةَ رموزٍ يحفظها.
     *
     * **فسقطت هذه الحرّاسُ الثلاثةُ على تحسينٍ سليم** — لأنّها تسأل عن
     * **الجدول** (`admin_user_roles`) وعن **اسم الحقل** (`role_ids`).
     * والمحروسُ لم يتغيّر: أن يُنشأ الموظّفُ **بصلاحيّاته في خطوةٍ
     * واحدة**، وأن **لا يُنشأ بلا صلاحيّةٍ أبداً**.
     *
     * فتُقاس القدرةُ نفسُها (`hasPlatformPermission`) لا موضعُ تخزينها:
     * حارسٌ على الجدول يسقط مع أوّل إعادة تنظيم، وحارسٌ على القدرة يبقى.
     * ══════════════════════════════════════════════════════════════════
     */
    public function test_the_roles_page_has_a_form_that_creates_an_employee(): void
    {
        $html = file_get_contents(base_path('resources/views/admin-views/amial/ops/roles.blade.php'));

        foreach (['data-testid="operator-create-form"', 'name="phone"',
                  'name="password"', 'tab_access'] as $needle) {
            $this->assertStringContainsString($needle, $html, "صفحةُ الأدوار بلا: {$needle}");
        }
    }

    public function test_creating_an_employee_grants_the_chosen_roles_in_one_step(): void
    {
        $this->actingAs($this->admin, 'user')
            ->post('/admin/amial/ops/operators', [
                'f_name' => 'موظّف', 'l_name' => 'جديد',
                'phone' => '967771900010',
                // **والبريدُ صار إلزاميّاً** (AMIAL-AUTH-PIN): رمزُ دخول
                // الموظّف يُرسَل إليه، فحسابٌ بلا بريدٍ لا يستطيع الدخول.
                'email' => 'new.operator@amialpay.test',
                'password' => 'Passw0rd!2026',
                'tab_access' => ['finance' => ['read' => 1]],
            ])->assertRedirect();

        $created = User::whereIn('phone', \App\Support\Phone::variants('967771900010'))->first();
        $this->assertNotNull($created, 'اللوحةُ ردّت بنجاح ولا حسابَ في القاعدة');

        // ══════════════════════════════════════════════════════════════
        // **وحسابٌ بلا صلاحيّةٍ يولد أعمى.**
        //
        // جُرّب هذا المقياسُ بالعكس فمرّ في صياغته الأولى: خُفّف الحقلُ
        // إلى `nullable` ولم يسقط — لأنّه يفحص أنّ الصلاحيّةَ أُسندت حين
        // تُرسَل، **ولا يفحص أنّ إرسالَها إلزاميّ**. فحسابٌ يُنشأ بلا
        // صلاحيّةٍ يدخل اللوحةَ ويرى ٤٠٣ في كلّ باب، بلا رسالةٍ تقول
        // لماذا — وهو العطلُ الذي أدخل `PlatformRoleService` أصلاً.
        $this->actingAs($this->admin, 'user')
            ->post('/admin/amial/ops/operators', [
                'f_name' => 'بلا صلاحيّة',
                'phone' => '967771900019',
                'email' => 'roleless@amialpay.test',
                'password' => 'Passw0rd!2026',
            ])->assertSessionHasErrors('tab_access');

        $this->assertNull(
            User::whereIn('phone', \App\Support\Phone::variants('967771900019'))->first(),
            'أُنشئ حسابُ إدارةٍ بلا صلاحيّة — يدخل ولا يرى شيئاً');
        $this->assertSame(ADMIN_TYPE, (int) $created->type, 'الموظّفُ أُنشئ بنوعٍ لا يدخل اللوحة');

        // **والقياسُ على القدرة لا على الجدول.** صفٌّ في
        // `admin_user_permissions` لا يعني أنّ البابَ يُفتح؛ والسؤالُ
        // الذي يسأله الوسيطُ نفسُه هو `hasPlatformPermission`.
        $this->assertTrue($created->fresh()->hasPlatformPermission('platform.money.view'),
            'أُنشئ الموظّفُ بلا الصلاحيّة التي اختير تبويبُها');

        // **وقراءةٌ لا تصير كتابةً.** تبويبٌ يُمنح «قراءة» فيفتح التحريك
        // هو أخطرُ ما في هذا الباب: موظّفٌ يُظنّ أنّه يقرأ وهو يُحرّك مالاً.
        $this->assertFalse($created->fresh()->hasPlatformPermission('platform.money.move'),
            'مُنح «قراءة» فحصل على تحريك المال — المستوى لا يُحترم');
    }

    public function test_creating_an_employee_refuses_a_phone_that_is_already_taken(): void
    {
        User::factory()->create(['phone' => '967771900011']);

        // **الطلبُ سليمٌ في كلّ شيءٍ إلّا الهاتف** — وإلّا ردّه التحقّقُ من
        // حقلٍ ناقصٍ قبل أن يُسأل عن الرقم، فيمرّ الاختبارُ ولم يُشغَّل
        // الحارسُ الذي يسمّيه. (‏القاعدة الثانية: حارسٌ لم يُجرَّب ليس حارساً.)
        $this->actingAs($this->admin, 'user')
            ->post('/admin/amial/ops/operators', [
                'f_name' => 'مكرَّر',
                'phone' => '967771900011',
                'email' => 'dup.operator@amialpay.test',
                'password' => 'Passw0rd!2026',
                'tab_access' => ['finance' => ['read' => 1]],
            ])->assertSessionHasErrors('phone');

        // **رقمٌ بحسابين يكسر الدخول نفسَه**: من يسجّل الدخول لا يُعرف مَن هو.
        $this->assertSame(
            1,
            User::whereIn('phone', \App\Support\Phone::variants('967771900011'))->count(),
        );
    }
}
