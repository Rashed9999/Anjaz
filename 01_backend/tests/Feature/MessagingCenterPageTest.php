<?php

namespace Tests\Feature;

use App\Services\Messaging\MessagingHealthService;
use Tests\TestCase;

/** AMIAL-MSG-CENTER-001 — الصفحة تُعرض من لقطة الحالة ولا تكشف سراً. */
class MessagingCenterPageTest extends TestCase
{
    public function test_the_admin_page_renders_the_snapshot(): void
    {
        config(['amial_otp.resend.api_key' => 'secret-key']);
        $snapshot = app(MessagingHealthService::class)->snapshot();

        view()->share('errors', new \Illuminate\Support\ViewErrorBag());

        $html = view('admin-views.amial.messaging.index', ['snapshot' => $snapshot])->render();

        $this->assertStringContainsString('حالة الرسائل', $html);
        $this->assertStringContainsString('sms', $html);
        $this->assertStringContainsString('الـOutbox', $html);
        $this->assertStringNotContainsString('secret-key', $html);
    }

    public function test_the_page_route_is_registered(): void
    {
        $routes = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes());
        $route = $routes->first(fn ($r) => str_ends_with((string) $r->getName(), 'messaging.page'));

        $this->assertNotNull($route, 'مسار صفحة مركز الرسائل غير مسجّل');
    }
}
