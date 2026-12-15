<?php

namespace Tests\Feature;

use App\Http\Middleware\PlatformPermissionMiddleware;
use App\Mail\PlatformLoginPinMail;
use App\Models\User;
use App\Services\PlatformLoginPinService;
use App\Services\PlatformRoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * AMIAL-PLATFORM-LOGIN-PIN-001
 *
 * حارس عقد دخول موظفي المنصّة:
 * هاتف + كلمة مرور + PIN مستقل من 4 أرقام، بلا CAPTCHA.
 */
class PlatformAdminLoginPinGuardTest extends TestCase
{
    use RefreshDatabase;

    private function operator(string $role = PlatformRoleService::ADMIN, array $overrides = []): User
    {
        $u = User::factory()->create(array_merge([
            'type' => ADMIN_TYPE,
            'role' => 'admin',
            'is_active' => 1,
            'phone' => '9677' . random_int(100000000, 999999999),
            'email' => 'operator-' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => Hash::make('StrongPass123!'),
        ], $overrides));

        app(PlatformRoleService::class)->assign($u, $role);

        return $u->refresh();
    }

    protected function tearDown(): void
    {
        RateLimiter::clear('test');
        parent::tearDown();
    }

    /** @test */
    public function login_page_uses_employee_pin_and_no_longer_requires_captcha(): void
    {
        $r = $this->get(route('admin.auth.login'));

        $r->assertOk()
            ->assertSee('name="login_pin"', false)
            ->assertSee('رمز PIN الوظيفي', false)
            ->assertSee('owner-pin-recovery-form', false)
            ->assertDontSee('name="default_captcha_value"', false)
            ->assertDontSee('data-testid="captcha-img"', false);
    }

    /** @test */
    public function correct_phone_password_and_pin_open_the_admin_session(): void
    {
        $admin = $this->operator();
        app(PlatformLoginPinService::class)->issue(
            $admin, '4821', null, 'test', false, 'not_required');

        $r = $this->post(route('admin.auth.login'), [
            'phone' => $admin->phone,
            'password' => 'StrongPass123!',
            'login_pin' => '4821',
        ]);

        $r->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($admin, 'user');
    }

    /** @test */
    public function configured_owner_can_recover_pin_before_login_with_password_and_totp_without_employee_role(): void
    {
        $owner = User::factory()->create([
            'type' => ADMIN_TYPE,
            'role' => 'admin',
            'is_active' => 1,
            'phone' => '9677' . random_int(100000000, 999999999),
            'email' => 'owner-' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => Hash::make('StrongPass123!'),
            'two_factor_enabled' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-encrypted-secret',
        ]);
        config(['amial.control_owner_id' => $owner->id]);
        $service = app(PlatformLoginPinService::class);
        $service->issue($owner, '1234', null, 'bootstrap', true, 'not_required');

        $sessionId = 'owner-session-' . bin2hex(random_bytes(6));
        $hasDatabaseSessions = DB::getSchemaBuilder()->hasTable('sessions');
        if ($hasDatabaseSessions) {
            config(['session.driver' => 'database']);
            DB::table('sessions')->insert([
                'id' => $sessionId,
                'user_id' => $owner->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'owner-recovery-test',
                'payload' => base64_encode(serialize([])),
                'last_activity' => now()->timestamp,
            ]);
        }

        $this->assertSame(0, DB::table('admin_user_roles')->where('user_id', $owner->id)->count());
        $this->mock(\App\Services\TwoFactorAuthService::class, function ($mock) use ($owner) {
            $mock->shouldReceive('verify')->once()
                ->withArgs(fn ($candidate, $code) => (int) $candidate->id === (int) $owner->id && $code === '123456')
                ->andReturn(true);
        });

        $response = $this->post(route('admin.auth.owner-pin-recovery'), [
            'recovery_phone' => $owner->phone,
            'recovery_password' => 'StrongPass123!',
            'recovery_code' => '123456',
            'new_login_pin' => '8642',
            'new_login_pin_confirmation' => '8642',
        ]);

        $response->assertRedirect(route('admin.auth.login'))->assertSessionHas('success');
        $this->assertGuest('user');
        $this->assertTrue($service->verify($owner->fresh(), '8642')['ok']);
        $this->assertFalse((bool) DB::table('platform_login_pins')->where('user_id', $owner->id)->value('must_change'));
        if ($hasDatabaseSessions) {
            $this->assertDatabaseMissing('sessions', ['id' => $sessionId]);
        }
        $this->assertDatabaseHas('audit_decisions', [
            'actor_user_id' => $owner->id,
            'subject_type' => 'operator',
            'subject_id' => (string) $owner->id,
            'action' => 'PLATFORM_OWNER_LOGIN_PIN_RECOVERED',
            'decision_code' => 'PIN_RECOVERED',
        ]);
    }

    /** @test */
    public function configured_owner_can_use_a_recovery_code_to_recover_pin_before_login(): void
    {
        $owner = User::factory()->create([
            'type' => ADMIN_TYPE, 'role' => 'admin', 'is_active' => 1,
            'phone' => '9677' . random_int(100000000, 999999999),
            'password' => Hash::make('StrongPass123!'),
            'two_factor_enabled' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-encrypted-secret',
        ]);
        config(['amial.control_owner_id' => $owner->id]);
        $service = app(PlatformLoginPinService::class);
        $service->issue($owner, '1234', null, 'bootstrap', true, 'not_required');

        $this->mock(\App\Services\TwoFactorAuthService::class, function ($mock) use ($owner) {
            $mock->shouldReceive('verify')->once()
                ->withArgs(fn ($candidate, $code) => (int) $candidate->id === (int) $owner->id && $code === 'ABCD-1234')
                ->andReturn(true);
        });

        $this->post(route('admin.auth.owner-pin-recovery'), [
            'recovery_phone' => $owner->phone,
            'recovery_password' => 'StrongPass123!',
            'recovery_code' => 'ABCD-1234',
            'new_login_pin' => '9753',
            'new_login_pin_confirmation' => '9753',
        ])->assertRedirect(route('admin.auth.login'))->assertSessionHas('success');

        $this->assertGuest('user');
        $this->assertTrue($service->verify($owner->fresh(), '9753')['ok']);
    }

    /** @test */
    public function invalid_owner_two_factor_code_cannot_change_the_login_pin(): void
    {
        $owner = User::factory()->create([
            'type' => ADMIN_TYPE, 'role' => 'admin', 'is_active' => 1,
            'phone' => '9677' . random_int(100000000, 999999999),
            'password' => Hash::make('StrongPass123!'),
            'two_factor_enabled' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-encrypted-secret',
        ]);
        config(['amial.control_owner_id' => $owner->id]);
        $service = app(PlatformLoginPinService::class);
        $service->issue($owner, '1234', null, 'bootstrap', true, 'not_required');

        $this->mock(\App\Services\TwoFactorAuthService::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn(false);
        });

        $this->post(route('admin.auth.owner-pin-recovery'), [
            'recovery_phone' => $owner->phone,
            'recovery_password' => 'StrongPass123!',
            'recovery_code' => '000000',
            'new_login_pin' => '8642',
            'new_login_pin_confirmation' => '8642',
        ])->assertSessionHasErrors('owner_recovery');

        $this->assertTrue($service->verify($owner->fresh(), '1234')['ok']);
        $this->assertDatabaseMissing('audit_decisions', [
            'subject_id' => (string) $owner->id,
            'action' => 'PLATFORM_OWNER_LOGIN_PIN_RECOVERED',
        ]);
    }

    /** @test */
    public function a_non_owner_cannot_use_the_owner_pin_recovery_endpoint(): void
    {
        $configuredOwner = User::factory()->create([
            'type' => ADMIN_TYPE, 'is_active' => 1,
            'phone' => '9677' . random_int(100000000, 999999999),
            'password' => Hash::make('StrongPass123!'),
        ]);
        config(['amial.control_owner_id' => $configuredOwner->id]);

        $staff = User::factory()->create([
            'type' => ADMIN_TYPE, 'is_active' => 1,
            'phone' => '9677' . random_int(100000000, 999999999),
            'password' => Hash::make('StrongPass123!'),
            'two_factor_enabled' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-encrypted-secret',
        ]);
        app(PlatformLoginPinService::class)->issue($staff, '1111', null, 'test', false, 'not_required');

        $this->mock(\App\Services\TwoFactorAuthService::class, function ($mock) {
            $mock->shouldNotReceive('verify');
        });

        $this->post(route('admin.auth.owner-pin-recovery'), [
            'recovery_phone' => $staff->phone,
            'recovery_password' => 'StrongPass123!',
            'recovery_code' => '123456',
            'new_login_pin' => '8642',
            'new_login_pin_confirmation' => '8642',
        ])->assertSessionHasErrors('owner_recovery');

        $this->assertTrue(app(PlatformLoginPinService::class)->verify($staff->fresh(), '1111')['ok']);
        $this->assertDatabaseMissing('audit_decisions', [
            'subject_id' => (string) $staff->id,
            'action' => 'PLATFORM_OWNER_LOGIN_PIN_RECOVERED',
        ]);
    }

    /** @test */
    public function password_alone_cannot_open_the_admin_session(): void
    {
        $admin = $this->operator();
        app(PlatformLoginPinService::class)->issue(
            $admin, '4821', null, 'test', false, 'not_required');

        $this->post(route('admin.auth.login'), [
            'phone' => $admin->phone,
            'password' => 'StrongPass123!',
        ])->assertSessionHasErrors('login_pin');

        $this->assertGuest('user');
    }

    /** @test */
    public function five_wrong_pins_lock_the_employee_pin_temporarily(): void
    {
        $admin = $this->operator();
        $service = app(PlatformLoginPinService::class);
        $service->issue($admin, '4821', null, 'test', false, 'not_required');

        for ($i = 0; $i < PlatformLoginPinService::MAX_ATTEMPTS; $i++) {
            $service->verify($admin, '0000');
        }

        $row = DB::table('platform_login_pins')->where('user_id', $admin->id)->firstOrFail();
        $this->assertSame(PlatformLoginPinService::MAX_ATTEMPTS, (int) $row->failed_attempts);
        $this->assertNotNull($row->locked_until);

        $result = $service->verify($admin, '4821');
        $this->assertFalse($result['ok']);
        $this->assertSame('locked', $result['reason']);
    }

    /** @test */
    public function bootstrap_platform_admin_gets_default_1234_but_other_staff_do_not(): void
    {
        $admin = $this->operator(PlatformRoleService::ADMIN);
        $support = $this->operator(PlatformRoleService::SUPPORT);
        $service = app(PlatformLoginPinService::class);

        $this->assertTrue($service->verify($admin, '1234')['ok']);
        $this->assertTrue((bool) DB::table('platform_login_pins')
            ->where('user_id', $admin->id)->value('must_change'));

        $this->assertSame('not_configured', $service->verify($support, '1234')['reason']);
        $this->assertDatabaseMissing('platform_login_pins', ['user_id' => $support->id]);
    }

    /** @test */
    public function creating_an_employee_requires_email_generates_random_pin_and_sends_it_without_storing_plaintext(): void
    {
        Mail::fake();
        $admin = $this->operator();

        $email = 'new.support@example.test';
        $phone = '967777333444';

        // AMIAL-OPERATOR-TABS-001 — **الصلاحيّةُ تُطلب تبويباً لا دوراً.**
        //
        // كان يُرسَل `role_ids`، فصار الطلبُ يُردّ بـ٤٢٢ على حقلٍ ناقص
        // ولا يُنشأ حساب — ثمّ يُقرأ ذلك «رمزُ الدخول لا يُرسَل»، وهو
        // عطلٌ آخر تماماً. والمحروسُ هنا رمزُ الدخول لا شكلُ الصلاحيّة،
        // فتُرسَل صلاحيّةٌ صالحةٌ ليبلغ الطلبُ ما كُتب الاختبارُ له.
        $this->actingAs($admin, 'user')->post(route('admin.amial.ops.operators.store'), [
            'f_name' => 'دعم',
            'l_name' => 'جديد',
            'phone' => $phone,
            'email' => $email,
            'password' => 'AnotherStrong123!',
            'tab_access' => ['customer_support' => ['read' => 1]],
        ])->assertRedirect();

        $employee = User::where('email', $email)->firstOrFail();
        $row = DB::table('platform_login_pins')->where('user_id', $employee->id)->firstOrFail();

        Mail::assertSent(PlatformLoginPinMail::class, function (PlatformLoginPinMail $mail) use ($email, $row) {
            return $mail->hasTo($email)
                && preg_match('/^\d{4}$/', $mail->pin) === 1
                && $row->pin_hash !== $mail->pin
                && Hash::check($mail->pin, $row->pin_hash);
        });

        $this->assertSame('sent', DB::table('platform_login_pins')
            ->where('user_id', $employee->id)->value('delivery_status'));
    }

    /** @test */
    public function only_a_platform_admin_can_reset_an_employee_pin(): void
    {
        Mail::fake();
        $supportActor = $this->operator(PlatformRoleService::SUPPORT);
        $target = $this->operator(PlatformRoleService::SUPPORT);
        app(PlatformLoginPinService::class)->issue($target, '1111', null, 'test', false, 'sent');

        // نعزل هنا الحارس الداخلي الأدق عن صلاحية الوصول العامة للصفحة.
        $this->withoutMiddleware(PlatformPermissionMiddleware::class);

        $this->actingAs($supportActor, 'user')
            ->post(route('admin.amial.ops.roles.update', $target->id), [
                'operator_action' => 'reset_login_pin',
            ])->assertForbidden();

        Mail::assertNothingSent();
        $hash = DB::table('platform_login_pins')->where('user_id', $target->id)->value('pin_hash');
        $this->assertTrue(Hash::check('1111', $hash));
    }

    /** @test */
    public function platform_admin_reset_emails_the_new_pin_and_never_exposes_it_in_the_response(): void
    {
        Mail::fake();
        $admin = $this->operator();
        $target = $this->operator(PlatformRoleService::SUPPORT);
        app(PlatformLoginPinService::class)->issue($target, '1111', null, 'test', false, 'sent');

        $response = $this->actingAs($admin, 'user')
            ->post(route('admin.amial.ops.roles.update', $target->id), [
                'operator_action' => 'reset_login_pin',
            ])->assertRedirect();

        $row = DB::table('platform_login_pins')->where('user_id', $target->id)->firstOrFail();
        $mailedPin = null;

        Mail::assertSent(PlatformLoginPinMail::class, function (PlatformLoginPinMail $mail) use ($target, $row, &$mailedPin) {
            $mailedPin = $mail->pin;
            return $mail->hasTo($target->email)
                && $mail->reason === 'reset'
                && Hash::check($mail->pin, $row->pin_hash);
        });

        $this->assertNotNull($mailedPin);
        $this->assertStringNotContainsString($mailedPin, $response->getContent());
    }

    /** @test */
    public function configured_owner_can_reset_an_employee_pin_without_holding_platform_admin_role(): void
    {
        Mail::fake();
        $owner = User::factory()->create([
            'type' => ADMIN_TYPE, 'role' => 'admin', 'is_active' => 1,
            'phone' => '9677' . random_int(100000000, 999999999),
            'email' => 'owner-' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => Hash::make('StrongPass123!'),
        ]);
        config(['amial.control_owner_id' => $owner->id]);
        app(PlatformLoginPinService::class)->issue($owner, '1234', null, 'bootstrap', false, 'not_required');

        $target = $this->operator(PlatformRoleService::SUPPORT);
        app(PlatformLoginPinService::class)->issue($target, '1111', null, 'test', false, 'sent');

        $this->assertSame(0, DB::table('admin_user_roles')->where('user_id', $owner->id)->count());

        $this->actingAs($owner, 'user')
            ->post(route('admin.amial.ops.roles.update', $target->id), [
                'operator_action' => 'reset_login_pin',
            ])->assertRedirect();

        Mail::assertSent(PlatformLoginPinMail::class, fn (PlatformLoginPinMail $mail) => $mail->hasTo($target->email)
            && $mail->reason === 'reset'
            && Hash::check($mail->pin, app(PlatformLoginPinService::class)->hashFor($target->id)));
    }

    /** @test */
    public function admin_can_change_the_default_pin_only_after_proving_the_current_pin(): void
    {
        $admin = $this->operator();
        $service = app(PlatformLoginPinService::class);
        $this->assertTrue($service->verify($admin, '1234')['ok']);

        $this->actingAs($admin, 'user')
            ->post(route('admin.amial.ops.roles.update', $admin->id), [
                'operator_action' => 'change_own_login_pin',
                'current_login_pin' => '1234',
                'new_login_pin' => '8642',
                'new_login_pin_confirmation' => '8642',
            ])->assertRedirect();

        $row = DB::table('platform_login_pins')->where('user_id', $admin->id)->firstOrFail();
        $this->assertFalse(Hash::check('1234', $row->pin_hash));
        $this->assertTrue(Hash::check('8642', $row->pin_hash));
        $this->assertFalse((bool) $row->must_change);
    }
}
