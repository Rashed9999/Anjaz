<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * AMIAL-OWNER-CONTROL-360 · DATA-DOORS — **البياناتُ خلفَ صلاحية الشاشة.**
 *
 * كشف التدقيق العميق أنّ نقاط JSON الإدارية (قوائم عملاء/وكلاء، تفاصيل
 * حسابٍ كاملة مع وثائق ومحفظة ومخاطر AML، حركات، تسويات) كانت **بلا أي
 * صلاحية منصّة**: يكفي أن يكون الحساب مشرفًا نشطًا. بينما الشاشةُ الأمّ
 * محميّةٌ بـ`platform.customers.view` — فحُرست الصفحةُ وبقيت البياناتُ
 * مفتوحة. وهو نمط «الحمايةُ على الورق» نفسه الذي يحاربه المشروع.
 *
 * هذا الحارس يمنع رجوعه: لا نقطة بيانات إدارية بلا صلاحية، والاستثناءاتُ
 * مكتوبةٌ بأسبابها.
 */
class AdminDataEndpointPermissionTest extends TestCase
{
    use RefreshDatabase;

    /** استثناءاتٌ مكتوبة — لا صمت. */
    private const DECLARED = [
        // حالة المصادقة الثنائية للموظّف نفسه: لا بيانات عملاء ولا مال.
        'admin.amial.2fa.status',
    ];

    public function test_every_admin_data_endpoint_carries_a_platform_permission(): void
    {
        $leaks = [];
        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            $uri = $route->uri();

            if (! str_starts_with($name, 'admin.')) {
                continue;
            }
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }
            // نقاطُ البيانات: مسارُها ينتهي بـjson أو يحمل .json
            if (! str_contains($uri, 'json')) {
                continue;
            }
            if (in_array($name, self::DECLARED, true)) {
                continue;
            }

            $checked++;
            $hasPermission = collect($route->gatherMiddleware())->contains(
                fn ($mw) => is_string($mw)
                    && (str_contains($mw, 'PlatformPermissionMiddleware') || str_starts_with($mw, 'platform:'))
            );

            if (! $hasPermission) {
                $leaks[] = $name.' → '.$uri;
            }
        }

        $this->assertGreaterThan(20, $checked, 'لم تُفحص نقاط بياناتٍ كافية — الحارسُ يمرّ فارغًا');
        $this->assertSame([], $leaks,
            "نقاط بيانات إدارية بلا صلاحية منصّة:\n  ".implode("\n  ", $leaks));
    }
}
