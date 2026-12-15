<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TwoFactorAuthService;
use App\Services\PlatformProfitDistributionService;
use App\Services\OwnerGovernanceService;
use App\Services\Treasury\ProfitDistributionSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * AMIAL-OWNER-CONTROL-360 · C — **توزيعُ الأرباح يُدار من اللوحة لا من env.**
 *
 * كان المحرّكُ كاملًا ومعطّلًا افتراضًا بمفاتيح بيئة، فكلُّ طلبِ سحبٍ يفشل
 * برسالةٍ لا تقول ما ينقص. وهذه الحزمة تُثبت:
 *   ١) الافتراضُ المعطّل مقروءٌ ويقول ما ينقص صراحةً.
 *   ٢) التفعيلُ من اللوحة يستلزم إثبات مالك + مستفيدًا + احتياطيًا موجبًا.
 *   ٣) بعد التفعيل يقرأ المحرّكُ القيمَ من القاعدة، لا من config.
 *   ٤) ولا يخرج توزيعٌ يتجاوز المتاح.
 */
class ProfitDistributionControlTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $owner = User::factory()->create(['type' => 0, 'is_active' => 1]);
        config(['amial.control_owner_id' => (string) $owner->id]);

        return $owner;
    }

    /**
     * الإثباتُ الحقيقيّ يُختبر لا يُستبدل: نُهيّئ مالكًا بمصادقةٍ ثنائية
     * ونُبدّل خدمة 2FA وحدها (كيف يُتحقّق من الرمز)، فيمرّ التوقيع الفعليّ.
     */
    private function ownerWithTwoFactor(): User
    {
        $owner = $this->owner();
        $owner->forceFill([
            'two_factor_enabled' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-encrypted-secret',
        ])->save();

        $this->mock(TwoFactorAuthService::class, function ($mock) {
            $mock->shouldReceive('verify')->andReturn(true);
        });

        DB::table('operational_settings')->updateOrInsert(
            ['key' => OwnerGovernanceService::KEY],
            [
                'group_key' => 'governance',
                'value_type' => 'json',
                'is_secret' => false,
                'value_json' => json_encode('solo', JSON_THROW_ON_ERROR),
                'version' => 1,
                'reason' => 'Test owner configures solo governance mode',
                'updated_by' => $owner->id,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        return $owner->fresh();
    }

    public function test_default_state_explains_exactly_what_is_missing(): void
    {
        $readiness = app(ProfitDistributionSettings::class)->readiness();

        $this->assertFalse($readiness['ready']);
        $this->assertCount(3, $readiness['missing']);
        $this->assertStringContainsString('المستفيد', implode(' ', $readiness['missing']));
        $this->assertStringContainsString('الاحتياطي', implode(' ', $readiness['missing']));
    }

    public function test_enabling_without_a_beneficiary_or_reserve_is_refused(): void
    {
        $owner = $this->ownerWithTwoFactor();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('المستفيد');

        app(ProfitDistributionSettings::class)->update($owner, [
            'enabled' => true, 'beneficiary' => '', 'reserve' => '',
        ], 0, 'أريد تفعيل توزيع الأرباح الآن', '123456');
    }

    public function test_the_panel_settings_drive_the_engine_not_config(): void
    {
        $owner = $this->ownerWithTwoFactor();

        $result = app(ProfitDistributionSettings::class)->update($owner, [
            'enabled' => true,
            'beneficiary' => 'YE00-TEST-BANK-0001',
            'reserve' => '500000',
        ], 0, 'ضبط المستفيد والاحتياطي لتفعيل سحب الأرباح', '123456');

        $this->assertSame(1, $result['revision']);

        $readiness = app(ProfitDistributionSettings::class)->readiness();
        $this->assertSame('panel', $readiness['settings']['source']);
        $this->assertTrue($readiness['ready'], 'الإعداد المقروء من اللوحة لم يُكمل الشروط');

        $assessment = app(PlatformProfitDistributionService::class)->assessment();
        $this->assertTrue($assessment['enabled']);
        $this->assertNotContains('RESERVE_NOT_CONFIGURED', $assessment['blockers']);
        $this->assertNotContains('BENEFICIARY_NOT_CONFIGURED', $assessment['blockers']);

        // ويُقرأ الإعداد من القاعدة لا من config.
        config(['amial_profit_distribution.enabled' => false, 'amial_profit_distribution.beneficiary_reference' => null]);
        $this->assertTrue(app(ProfitDistributionSettings::class)->current()['enabled']);

        $this->assertDatabaseHas('operational_settings', ['key' => ProfitDistributionSettings::KEY]);
        $this->assertDatabaseHas('audit_decisions', [
            'action' => 'PROFIT_DISTRIBUTION_POLICY_UPDATED',
            'decision_code' => 'ENABLED',
        ]);
    }

    public function test_a_stale_revision_cannot_overwrite_the_policy(): void
    {
        $owner = $this->ownerWithTwoFactor();
        $svc = app(ProfitDistributionSettings::class);

        $svc->update($owner, ['enabled' => true, 'beneficiary' => 'BANK-1', 'reserve' => '100'], 0,
            'تفعيل أولي للتوزيع بعد الضبط', '123456');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('تغيّرت سياسة التوزيع');

        $svc->update($owner, ['enabled' => false, 'beneficiary' => 'BANK-2', 'reserve' => '200'], 0,
            'محاولة قديمة بصفحة لم تُحدَّث', '123456');
    }

    public function test_distribution_cannot_exceed_what_is_available(): void
    {
        $owner = $this->ownerWithTwoFactor();
        app(ProfitDistributionSettings::class)->update($owner, [
            'enabled' => true, 'beneficiary' => 'BANK-1', 'reserve' => '100',
        ], 0, 'تفعيل التوزيع قبل اختبار السقف', '123456');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('PROFIT_INSUFFICIENT_AVAILABLE');

        app(PlatformProfitDistributionService::class)
            ->requestAllocation($owner, '1000', 'محاولة سحب تتجاوز المتاح', 'PROFIT-TEST-1');
    }

    public function test_the_profit_center_screen_opens_and_names_the_missing_setup(): void
    {
        $owner = $this->owner();

        $response = $this->actingAs($owner->fresh(), 'user')->get('/admin/amial/fees/profits');

        $response->assertOk();
        $response->assertSee('أرباح المنصّة', false);
        $response->assertSee('لماذا لا يمكن السحب الآن؟', false);
        $response->assertSee('الاحتياطي الأدنى', false);
    }
}
