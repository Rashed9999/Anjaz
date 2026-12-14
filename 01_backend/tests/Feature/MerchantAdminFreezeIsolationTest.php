<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PlatformRoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * AMIAL-OWNER-CONTROL-360 · التجار المجمّدون — **العزل يُثبت لا يُدّعى.**
 *
 * التكليف يجعل التجار خارج نطاق التطوير، ويشترط **إثبات عزلهم وحفظ
 * الالتزامات القائمة**. والعزلُ في الكود وسيطٌ واحد
 * (`BlockFrozenMerchantAdminRoutes`) يردّ ‎404‎ على عائلات مساراتٍ بعينها.
 * ووسيطٌ لم يُجرَّب مرّةً ليس عزلًا: يكفي أن يُحذف سطرٌ منه أو يُغيَّر اسمُ
 * مجموعةٍ فيُفتح ما أُغلق بلا أن يسقط شيء.
 *
 * وهذا الاختبار يثبت الوجهين:
 *   - مسارات التجار الإدارية **مغلقة** (404 وليست 403 — لا تُكشف حتى).
 *   - وما ليس منها **مفتوح** لصاحب الصلاحية (كي لا يكون الحارس تعطيلًا).
 */
class MerchantAdminFreezeIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create(['type' => ADMIN_TYPE, 'role' => 'admin']);
        app(PlatformRoleService::class)->assign($u, PlatformRoleService::ADMIN);

        return $u->refresh();
    }

    public function test_frozen_merchant_admin_routes_are_not_reachable_even_by_a_full_admin(): void
    {
        $admin = $this->admin();
        $merchant = User::factory()->create(['type' => MERCHANT_TYPE, 'is_active' => 1]);

        // صفحة مركز التاجر — مغلقة في المرحلة الحالية.
        $this->actingAs($admin, 'user')
            ->get('/admin/amial/merchant-center/'.$merchant->id)
            ->assertNotFound();

        // ودفع مستحقات التاجر — ماليّ، وأشدّ حاجةً للإغلاق.
        $this->actingAs($admin, 'user')
            ->postJson('/admin/amial/merchant-payouts/'.$merchant->id.'/approve')
            ->assertNotFound();
    }

    public function test_the_freeze_does_not_disable_ordinary_administration(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'user')->get('/admin')->assertOk();

        // مركز العملاء (غير التاجر) يبقى مفتوحًا لصاحب صلاحية العملاء.
        $this->actingAs($admin, 'user')->get('/admin/amial/hub/customers')->assertOk();
    }

    public function test_the_guard_covers_every_merchant_family_it_claims(): void
    {
        // أسماءُ المجموعات كما في الوسيط — يُقارَن بها اسمُ المسار الفعليّ.
        $families = [
            'admin.amial.merchant-center.',
            'admin.amial.merchants.',
            'admin.amial.merchant-payouts.',
            'admin.amial.hub.merchants',
            'admin.amial.hub.staff',
            'admin.amial.hub.subscriptions',
            'admin.amial.hub.plans',
            'admin.amial.retail.',
            'admin.amial.fuel.',
            'admin.amial.catalog.',
            'admin.amial.invoices.',
            'admin.amial.verticals.',
            'admin.amial.entitlements.',
        ];

        $registered = collect(app('router')->getRoutes()->getRoutes())
            ->map(fn ($r) => (string) $r->getName())
            ->filter();

        foreach ($families as $prefix) {
            $this->assertTrue(
                $registered->contains(fn (string $name) => str_starts_with($name, $prefix)),
                "لا مسارَ مسجَّلٌ بالمجموعة {$prefix} — فالعزلُ في الوسيط يشير إلى ما لا وجودَ له"
            );
        }
    }
}
