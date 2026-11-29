<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Muwathaq\OpeningPhoneOtpService;
use App\Services\Otp\EmailOtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class OtpIssuanceBudgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['amial_otp.resend.api_key' => 'test-only', 'services.smsgate' => [
            'enabled' => true, 'base_url' => 'https://smsgate.example.test',
            'username' => 'test-only', 'password' => 'test-only', 'sim_number' => 1,
            'poll_attempts' => 1, 'ttl_seconds' => 300,
        ]]);
        Http::fake([
            'https://smsgate.example.test/*' => Http::response(['id' => 'sms-test', 'state' => 'Sent'], 202),
            'api.resend.com/*' => Http::response(['id' => 'email-test'], 200),
        ]);
    }

    private function rejected(callable $send): void
    {
        try {
            $send();
            $this->fail('Expected shared OTP budget rejection');
        } catch (RuntimeException|\DomainException $e) {
            $message = $e->getPrevious()?->getMessage() ?? $e->getMessage();
            // كلُّ رفضٍ يحمل سببه: انتظارٌ قصير، أو حظرٌ مؤقت، أو حدٌّ يومي.
            $this->assertMatchesRegularExpression(
                '/^(RESEND_TOO_SOON|OTP_TEMPORARY_BLOCK|OTP_DAILY_LIMIT_EXCEEDED):\d+$/',
                $message,
            );
        }
    }

    public function test_sms_and_email_share_account_cooldown_burst_and_expiry(): void
    {
        $user = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1,
            'requires_pin_setup' => true, 'phone' => '967771234569']);
        $sms = fn () => app(OpeningPhoneOtpService::class)->issueActivation($user, (string) Str::ulid());
        $mail = fn () => app(EmailOtpService::class)->issue($user->email, 'account_activation', $user->id, emailOnlyForActivation: true);
        // **الرمز ٣٠٠ ثانية على القناتين؛ الطول للدعوة لا للرمز.**
        $activationTtl = 300;
        $this->assertSame($activationTtl, $sms()['expires_in_seconds']);
        $this->rejected($mail);
        $this->travel(61)->seconds();
        $this->assertSame($activationTtl, $mail()['expires_in_seconds']);
        $this->travel(61)->seconds();
        $sms();
        $this->travel(61)->seconds();
        $this->rejected($mail);
        $this->assertDatabaseCount('otp_challenges', 3);
        $this->travel(30)->minutes();
        $mail();
        $this->assertDatabaseCount('otp_challenges', 4);
        Http::assertSentCount(4);
    }

    public function test_daily_limit_is_rolling_and_counts_all_purposes(): void
    {
        $send = fn () => app(EmailOtpService::class)->issue('budget@example.test', 'registration');
        for ($i = 0; $i < 10; $i++) {
            $send();
            $this->travel(60)->minutes();
        }
        $this->rejected($send);
        $this->assertDatabaseCount('otp_challenges', 10);
        $this->travel(15)->hours();
        $send();
        $this->assertDatabaseCount('otp_challenges', 11);
    }

    public function test_legacy_long_expiry_cannot_override_five_minute_policy(): void
    {
        // الدعوةُ ٧٢ ساعة، والرمزُ ٥ دقائق: صفٌّ يحمل `expires_at` بعد
        // ثلاثة أيام لا يُقبل بعد مرور خمس دقائق.
        $service = app(EmailOtpService::class);
        $challenge = $service->issue('legacy@example.test', 'account_activation', emailOnlyForActivation: true);
        DB::table('otp_challenges')->where('challenge_id', $challenge['challenge_id'])->update([
            'expires_at' => now()->addDays(3),
        ]);
        $this->travel(5)->minutes();
        $this->expectExceptionMessage('OTP_EXPIRED');
        $service->verify($challenge['challenge_id'], 'legacy@example.test', 'account_activation', '000000');
    }
}
