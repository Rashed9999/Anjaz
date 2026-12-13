<?php

namespace Tests\Feature;

use App\Models\AccountSecurityEvent;
use App\Models\User;
use App\Services\PlatformRoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityEventsPageRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create(['type' => ADMIN_TYPE, 'role' => 'admin']);
        app(PlatformRoleService::class)->assign($admin, PlatformRoleService::ADMIN);

        return $admin->refresh();
    }

    public function test_empty_events_page_renders(): void
    {
        $this->actingAs($this->admin(), 'user')
            ->get(route('admin.amial.security-events.index'))
            ->assertOk()
            ->assertViewHas('events');
    }

    public function test_populated_events_page_renders_and_detects_repeated_failures(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create(['type' => CUSTOMER_TYPE]);
        for ($i = 0; $i < 4; $i++) {
            AccountSecurityEvent::create([
                'user_id' => $customer->id,
                'event_type' => 'PIN_FAILED',
                'severity' => 'warning',
                'created_at' => now(),
            ]);
        }

        $this->actingAs($admin, 'user')
            ->get(route('admin.amial.security-events.index', [
                'user_id' => $customer->id,
                'event_type' => 'PIN_FAILED',
                'severity' => 'warning',
            ]))
            ->assertOk()
            ->assertSee('PIN_FAILED')
            ->assertViewHas('events', fn ($events) => $events->total() === 4)
            ->assertViewHas('suspicious_users', fn ($users) => $users->contains(
                fn ($user) => (int) $user->user_id === $customer->id && (int) $user->failed_count === 4
            ));
    }

    public function test_malformed_filter_is_rejected_instead_of_throwing_server_error(): void
    {
        $this->actingAs($this->admin(), 'user')
            ->getJson(route('admin.amial.security-events.index', ['severity' => ['warning']]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('severity');
    }
}
