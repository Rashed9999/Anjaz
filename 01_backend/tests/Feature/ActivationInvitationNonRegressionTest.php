<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Otp\EmailOtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * AMIAL-AXIS9-INVITE-001 — **انتهاءُ رمز التفعيل لا يُلغي الحساب المعتمد.**
 *
 * الرمز ٣٠٠ ثانية والدعوة ٧٢ ساعة: بعد انتهاء الرمز يبقى الحساب قابلاً
 * للتفعيل ويُطلب رمزٌ جديد بلا إعادة تسجيل ولا إعادة اعتماد.
 */
class ActivationInvitationNonRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_expired_code_leaves_the_approved_account_and_invitation_intact(): void
    {
        $user = User::factory()->create([
            'type' => CUSTOMER_TYPE,
            'is_active' => 0,
            'requires_pin_setup' => 1,
            'phone' => '967771230001',
            'email' => 'invite-nonregression@example.test',
        ]);
        $user->forceFill(['activation_invitation_expires_at' => now()->addHours(72)])->save();

        config(['amial_otp.resend.api_key' => 'test-only']);
        \Illuminate\Support\Facades\Http::fake(['api.resend.com/*' => \Illuminate\Support\Facades\Http::response(['id' => 'm'], 200)]);

        $first = app(EmailOtpService::class)->issue(
            (string) $user->email, 'account_activation', (int) $user->id, emailOnlyForActivation: true,
        );

        // ٣٠١ ثانية: الرمز مات.
        $this->travel(301)->seconds();
        $this->assertSame('OTP_EXPIRED', $this->verifyError($first['challenge_id'], (string) $user->email));

        // الحساب والدعوة كما هما.
        $fresh = $user->fresh();
        $this->assertSame(1, (int) $fresh->requires_pin_setup, 'الحساب المعتمد فُقد بانتهاء الرمز');
        $this->assertNotNull($fresh->activation_invitation_expires_at, 'الدعوة أُفرغت');
        $this->assertTrue(
            \Illuminate\Support\Carbon::parse($fresh->activation_invitation_expires_at)->greaterThan(now()->addHours(71)),
            'الدعوة انتهت مع الرمز: ' . (string) $fresh->activation_invitation_expires_at,
        );

        // رمزٌ جديد داخل النافذة، بلا إعادة تسجيل.
        $this->travel(61)->seconds();
        $second = app(EmailOtpService::class)->issue(
            (string) $fresh->email, 'account_activation', (int) $fresh->id, emailOnlyForActivation: true,
        );
        $this->assertNotSame($first['challenge_id'], $second['challenge_id']);
        $this->assertSame(1, User::query()->where('email', $fresh->email)->count(), 'أُعيد إنشاء الحساب');
    }

    private function verifyError(string $challengeId, string $email): string
    {
        try {
            app(EmailOtpService::class)->verify($challengeId, $email, 'account_activation', '000000');
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        return 'NO_ERROR';
    }
}
