<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** AMIAL-MSG-CENTER-001 — الصفحة لا تُفتح لغير المخوّل. */
class MessagingCenterAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_cannot_read_the_messaging_center(): void
    {
        $route = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($r) => str_ends_with((string) $r->getName(), 'messaging.page'));
        $this->assertNotNull($route);

        $response = $this->get('/' . ltrim($route->uri(), '/'));
        $this->assertNotSame(200, $response->getStatusCode(), 'الصفحة متاحة بلا مصادقة');
    }

    public function test_a_guest_cannot_read_the_stats_endpoint(): void
    {
        $route = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($r) => str_ends_with((string) $r->getName(), 'messaging.stats'));
        $this->assertNotNull($route);

        // لوحة الإدارة تحوّل الزائر إلى تسجيل الدخول (302) ولا تُرجع البيانات.
        $response = $this->getJson('/' . ltrim($route->uri(), '/'));
        $this->assertNotSame(200, $response->getStatusCode(), 'نقطة الإحصاءات متاحة بلا مصادقة');
    }
}
