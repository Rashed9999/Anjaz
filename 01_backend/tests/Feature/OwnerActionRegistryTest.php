<?php

namespace Tests\Feature;

use App\Support\OwnerControl\PlatformActionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Tests\TestCase;

/**
 * AMIAL-OWNER-CONTROL-360 — لا مسارَ إداريًّا مغيّرًا للحالة بلا تصنيف.
 *
 * هذا الحارسُ المعماريّ هو ما يمنع أن يعود المشروع إلى ما كان عليه:
 * 256 إجراءً إداريًّا، منها 16 مصنَّفة. فأيُّ نقطةِ نهايةٍ تُضاف غدًا
 * بلا تصنيفٍ صريحٍ تُسقط هذا الاختبار في CI قبل أن تصل الإنتاج.
 */
class OwnerActionRegistryTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<int,RoutingRoute> */
    private function mutatingAdminRoutes(): array
    {
        $out = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();
            if (!str_starts_with($name, 'admin.')) {
                continue;
            }
            $methods = array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']);
            if ($methods === []) {
                continue;
            }
            $out[] = $route;
        }

        return $out;
    }

    public function test_every_mutating_admin_route_requires_a_platform_permission(): void
    {
        // الاستثناءاتُ خدماتٌ ذاتيّة على حساب الموظّف نفسه: لا تمسّ مالكًا
        // آخر ولا مالًا ولا هويّةً. وكلُّ استثناءٍ مكتوبٌ بسببِه هنا عمدًا.
        $selfService = [
            'admin.amial.2fa.confirm' => 'تأكيد مصادقة الموظّف لنفسه',
            'admin.amial.2fa.disable' => 'تعطيل مصادقة الموظّف لنفسه',
            'admin.amial.2fa.regenerate' => 'رموز استرداد الموظّف لنفسه',
            'admin.amial.2fa.setup' => 'تهيئة مصادقة الموظّف لنفسه',
            'admin.amial.locale' => 'تبديل لغة واجهة الموظّف',
            'admin.auth.pin.update' => 'تغيير الموظّف رمزه السري',
            'admin.auth.' => 'تسجيل دخول الموظّف',
            'admin.auth.two-factor.verify' => 'تحقّق الخطوة الثانية للموظّف نفسه',
            'admin.settings-password' => 'تغيير الموظّف كلمة مروره',
        ];

        $unguarded = [];
        foreach ($this->mutatingAdminRoutes() as $route) {
            $name = (string) $route->getName();
            if (array_key_exists($name, $selfService)) {
                continue;
            }
            $hasPermission = false;
            foreach ($route->gatherMiddleware() as $mw) {
                if (!is_string($mw)) {
                    continue;
                }
                if (str_contains($mw, 'PlatformPermissionMiddleware:') || str_starts_with($mw, 'platform:')) {
                    $hasPermission = true;
                    break;
                }
            }
            if (! $hasPermission) {
                $unguarded[] = $name.' '.$route->uri();
            }
        }

        $this->assertSame([], $unguarded,
            "مسارات إدارية مغيّرة للحالة بلا صلاحية منصّة وبلا استثناءٍ مكتوب:\n".implode("\n", $unguarded));
    }

    public function test_every_mutating_admin_route_is_classified(): void
    {
        $unclassified = [];

        foreach ($this->mutatingAdminRoutes() as $route) {
            $name = (string) $route->getName();
            if (PlatformActionRegistry::classify($name) === null) {
                $unclassified[] = $name.' '.implode('|', $route->methods()).' '.$route->uri();
            }
        }

        $this->assertSame([], $unclassified,
            "مسارات إدارية مغيّرة للحالة بلا تصنيف في PlatformActionRegistry:\n".implode("\n", $unclassified));
    }

    public function test_money_routes_are_never_direct(): void
    {
        $offenders = [];

        foreach ($this->mutatingAdminRoutes() as $route) {
            $row = PlatformActionRegistry::classify((string) $route->getName());
            if ($row === null) {
                continue;
            }
            if ($row['level'] === PlatformActionRegistry::DIRECT && $row['rule'] !== 'administrative_direct') {
                $offenders[] = $route->getName();
            }
        }

        $this->assertSame([], $offenders);
    }

    public function test_sensitive_deletions_are_hard_invariant(): void
    {
        $row = PlatformActionRegistry::classify('admin.amial.kyc.documents.delete');
        $this->assertNotNull($row);
        $this->assertSame(PlatformActionRegistry::HARD_INVARIANT, $row['level']);

        $row = PlatformActionRegistry::classify('admin.amial.vault.export');
        $this->assertNotNull($row);
        $this->assertSame(PlatformActionRegistry::HARD_INVARIANT, $row['level']);
    }

    public function test_money_and_security_are_guarded(): void
    {
        foreach ([
            'admin.amial.treasury.issue',
            'admin.amial.settlements.generate',
            'admin.amial.safe-payments.approve',
            'admin.amial.kyc.approve',
            'admin.amial.aml.flag',
            'admin.amial.control-center.features.change',
        ] as $name) {
            $row = PlatformActionRegistry::classify($name);
            $this->assertNotNull($row, "المسار $name غير مصنَّف");
            $this->assertSame(PlatformActionRegistry::GUARDED, $row['level'], "المسار $name يجب أن يكون محروسًا");
        }
    }

    public function test_ordinary_administration_is_direct(): void
    {
        foreach ([
            'admin.support-center.tickets.reply',
            'admin.blog.category.store',
            'admin.amial.zone.update',
        ] as $name) {
            $row = PlatformActionRegistry::classify($name);
            $this->assertNotNull($row, "المسار $name غير مصنَّف");
            $this->assertSame(PlatformActionRegistry::DIRECT, $row['level']);
        }
    }

    public function test_non_admin_routes_are_out_of_this_registry(): void
    {
        // مساراتُ التطبيق والوكيل ليست «إدارة المنصّة»؛ لها حرّاسُها في خدماتها.
        $this->assertNull(PlatformActionRegistry::classify('api.v1.customer.transfer'));
        $this->assertNull(PlatformActionRegistry::classify(''));
    }
}
