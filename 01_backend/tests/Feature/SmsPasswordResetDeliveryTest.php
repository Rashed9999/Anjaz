<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Messaging\ProviderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * AMIAL-PHONE-SMS-RECOVERY-001 — استعادة كلمة المرور عبر SMS لا تكذب بالنجاح عند غياب
 * المزوّد أو فشله، وتنجح كاملةً (طلب → تحقق → تغيير كلمة المرور) عند تفعيل المزوّد.
 */
class SmsPasswordResetDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function customer(string $phone = '+967771998877'): User
    {
        return User::factory()->create([
            'type' => CUSTOMER_TYPE,
            'phone' => $phone,
            'is_active' => 1,
            'password' => bcrypt('Old#Pass123'),
        ]);
    }

    public function test_unavailable_sms_provider_returns_503_and_does_not_store_reset_row(): void
    {
        $customer = $this->customer('+967771998801');

        $this->mock(ProviderRegistry::class, function ($m): void {
            $m->shouldReceive('hasEnabled')->andReturn(false);
        });

        $this->withHeaders(['device-id' => 'dev-sms-reset-1'])
            ->postJson('/api/v1/customer/auth/forgot-password', ['phone' => '771998801'])
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'OTP_DELIVERY_UNAVAILABLE');

        $this->assertDatabaseMissing('password_resets', ['phone' => $customer->phone]);
    }

    public function test_failed_sms_delivery_returns_502_and_cleans_up_reset_row(): void
    {
        $customer = $this->customer('+967771998802');

        $this->mock(ProviderRegistry::class, function ($m): void {
            $m->shouldReceive('hasEnabled')->andReturn(true);
            $m->shouldReceive('sendOtp')->andReturn('error');
        });

        $this->withHeaders(['device-id' => 'dev-sms-reset-2'])
            ->postJson('/api/v1/customer/auth/forgot-password', ['phone' => '771998802'])
            ->assertStatus(502)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'OTP_DELIVERY_FAILED');

        $this->assertDatabaseMissing('password_resets', ['phone' => $customer->phone]);
    }

    public function test_successful_sms_password_reset_completes_end_to_end(): void
    {
        $customer = $this->customer('+967771998803');
        $capturedOtp = null;

        $this->mock(ProviderRegistry::class, function ($m) use (&$capturedOtp): void {
            $m->shouldReceive('hasEnabled')->andReturnUsing(fn (string $ch) => $ch === 'sms');
            $m->shouldReceive('sendOtp')->andReturnUsing(function (string $ch, string $phone, string $otp) use (&$capturedOtp): string {
                $capturedOtp = $otp;

                return 'success';
            });
        });

        $this->withHeaders(['device-id' => 'dev-sms-reset-3'])
            ->postJson('/api/v1/customer/auth/forgot-password', ['phone' => '771998803'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('code', 'OTP_SENT');

        $this->assertNotNull($capturedOtp);
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $capturedOtp);

        $this->withHeaders(['device-id' => 'dev-sms-reset-3'])
            ->postJson('/api/v1/customer/auth/verify-token', [
                'phone' => '771998803',
                'otp' => $capturedOtp,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->withHeaders(['device-id' => 'dev-sms-reset-3'])
            ->putJson('/api/v1/customer/auth/reset-password', [
                'phone' => '771998803',
                'otp' => $capturedOtp,
                'password' => 'New#Pass456',
                'confirm_password' => 'New#Pass456',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertTrue(Hash::check('New#Pass456', (string) $customer->fresh()->password));
        $this->assertSame(0, DB::table('password_resets')->where('phone', $customer->phone)->count());
    }
}
