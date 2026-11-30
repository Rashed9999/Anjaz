<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** AMIAL-MSG-CENTER-001 — المسار مسجّل ومحمي، والردّ لا يحمل أسراراً. */
class MessagingCenterRouteTest extends TestCase
{
    public function test_the_endpoint_is_registered_under_an_admin_permission(): void
    {
        $route = Route::getRoutes()->getByName('admin.messaging.stats')
            ?? collect(Route::getRoutes()->getRoutes())
                ->first(fn ($r) => str_ends_with((string) $r->getName(), 'messaging.stats'));

        $this->assertNotNull($route, 'مسار مركز الرسائل غير مسجّل');
        $this->assertContains('platform:platform.settings.update', $route->gatherMiddleware());
    }

    public function test_the_controller_returns_no_secret_material(): void
    {
        config(['amial_otp.resend.api_key' => 'secret-xyz']);
        $snapshot = app(\App\Services\Messaging\MessagingHealthService::class)->snapshot();

        $this->assertStringNotContainsString('secret-xyz', json_encode($snapshot));
        $this->assertArrayHasKey('providers', $snapshot);
        $this->assertArrayHasKey('outbox', $snapshot);
    }
}
