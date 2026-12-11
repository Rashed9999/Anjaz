<?php

namespace Tests\Feature;

use App\Models\ApprovalRequest;
use App\Models\EMoney;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\CustomerActionService;
use App\Services\Otp\EmailOtpService;
use App\Services\PendingTransferService;
use App\Services\PlatformRoleService;
use App\Services\RuntimeConfigService;
use App\Services\TransactionPinService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class StolenPhonePinRecoveryShieldTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $sentEmailBodies = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'amial_otp.pin_recovery_channel' => 'email',
            'amial_otp.password_reset_channel' => 'email',
            'amial_otp.resend.api_key' => 're_test_stolen_phone_shield',
            'amial_otp.resend.from_address' => 'verify@amialpay.com',
        ]);

        $this->sentEmailBodies = [];
        Http::fake([
            'https://api.resend.com/*' => function ($request) {
                $data = $request->data();
                $this->sentEmailBodies[] = (string) (($data['text'] ?? '') . ' ' . ($data['html'] ?? ''));

                return Http::response(['id' => 're_msg_' . count($this->sentEmailBodies)], 200);
            },
        ]);
    }

    use \Tests\Concerns\UsesReviewedPinRecovery;

    private function lastOtpCode(): string
    {
        $last = (string) end($this->sentEmailBodies);
        $this->assertSame(1, preg_match('/(?<!\d)(\d{6})(?!\d)/u', $last, $m));

        return $m[1];
    }

    private function createFundedCustomer(string $email, string $password = 'Honest#Pass2026', string $pin = '827364'): User
    {
        $user = User::factory()->create([
            'type' => 2,
            'role' => 'customer',
            'email' => $email,
            'is_email_verified' => 1,
            'is_phone_verified' => 1,
            'is_kyc_verified' => 1,
            'identification_number' => '870123458',
            'kyc_tier' => 2,
            'is_active' => 1,
            'zone_code' => 'SOUTH',
            'verified_residence_governorate' => 'عدن',
            'residence_verified_at' => now(),
            'password' => Hash::make($password),
        ]);

        app(TransactionPinService::class)->setPin($user, $pin);

        EMoney::create([
            'user_id' => $user->id,
            'currency' => 'YER',
            'current_balance' => '50000.0000',
            'held_balance' => '0.0000',
            'pending_balance' => '0.0000',
            'charge_earned' => '0.0000',
            'zone_code' => 'SOUTH',
            'version' => 0,
        ]);

        return $user->fresh();
    }

    private function grantAllPlatformPermissions(User $admin): void
    {
        $admin->forceFill([
            'type' => ADMIN_TYPE,
            'role' => 'admin',
            'is_active' => true,
        ])->save();
        app(PlatformRoleService::class)->assign($admin, 'platform_admin');
        $admin->refresh();
    }

    #[Test]
    public function honest_customer_who_knows_password_recovers_pin_immediately_without_financial_hold(): void
    {
        $honest = $this->createFundedCustomer('honest@amialpay.test');
        $recipient = $this->createFundedCustomer('friend@amialpay.test');

        $req = $this->postJson('/api/v1/auth/email-otp/request', [
            'email' => $honest->email,
            'purpose' => EmailOtpService::PURPOSE_PIN_RECOVERY,
            'identification_number' => '870123458',
        ])->assertOk();

        $challengeId = (string) $req->json('meta.challenge_id');
        $verify = $this->postJson('/api/v1/auth/email-otp/verify', [
            'challenge_id' => $challengeId,
            'email' => $honest->email,
            'purpose' => EmailOtpService::PURPOSE_PIN_RECOVERY,
            'identification_number' => '870123458',
            'otp' => $this->lastOtpCode(),
        ])->assertOk()
          ->assertJsonPath('meta.password_required', true);

        $this->postJson('/api/v1/auth/pin-recovery/email', [
            'identification_number' => '870123458',
            'challenge_id' => $challengeId,
            'email' => $honest->email,
            'verification_token' => $verify->json('meta.verification_token'),
            'current_password' => 'Honest#Pass2026',
            'new_pin' => '619482',
            'new_pin_confirmation' => '619482',
        ])->assertOk()
          ->assertJsonPath('code', 'PIN_RESET')
          ->assertJsonPath('meta.security_hold_applied', false);

        $honest->refresh();
        $this->assertNull($honest->security_hold_until);
        $this->assertTrue(Hash::check('619482', (string) $honest->transaction_pin));

        // العميل المحترم يستطيع التحويل مباشرة دون أي تعطيل
        $pending = app(PendingTransferService::class)->initiate(
            sender: $honest,
            recipient: $recipient,
            amount: '5000',
            pin: '619482',
        );
        $this->assertSame('holding', $pending->status);
    }

    #[Test]
    public function thief_with_unlocked_phone_and_email_is_blocked_without_login_password_and_5_guesses_burn_challenge(): void
    {
        $victim = $this->createFundedCustomer('victim1@amialpay.test', 'OwnerOnly#991', '592837');

        $req = $this->postJson('/api/v1/auth/email-otp/request', [
            'email' => $victim->email,
            'purpose' => EmailOtpService::PURPOSE_PIN_RECOVERY,
            'identification_number' => '870123458',
        ])->assertOk();
        $challengeId = (string) $req->json('meta.challenge_id');

        $verify = $this->postJson('/api/v1/auth/email-otp/verify', [
            'challenge_id' => $challengeId,
            'email' => $victim->email,
            'purpose' => EmailOtpService::PURPOSE_PIN_RECOVERY,
            'identification_number' => '870123458',
            'otp' => $this->lastOtpCode(),
        ])->assertOk();
        $vToken = (string) $verify->json('meta.verification_token');

        // 4 محاولات خاطئة تُرفض دون استهلاك التحدي بعد، ثم المحاولة الـ 5 تحرق وتقفل الجلسة تماماً
        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/v1/auth/pin-recovery/email', [
            'identification_number' => '870123458',
                'challenge_id' => $challengeId,
                'email' => $victim->email,
                'verification_token' => $vToken,
                'current_password' => "ThiefGuess#{$i}",
                'new_pin' => '739582',
                'new_pin_confirmation' => '739582',
            ])->assertStatus(422)
              ->assertJsonPath('code', 'CURRENT_PASSWORD_INVALID');
        }

        $this->postJson('/api/v1/auth/pin-recovery/email', [
            'identification_number' => '870123458',
            'challenge_id' => $challengeId,
            'email' => $victim->email,
            'verification_token' => $vToken,
            'current_password' => 'ThiefGuess#5',
            'new_pin' => '739582',
            'new_pin_confirmation' => '739582',
        ])->assertStatus(429)
          ->assertJsonPath('code', 'OTP_LOCKED');

        // حتى لو أُرسلت كلمة المرور الصحيحة بعد القفل، التحدي محروق نهائياً وPIN الضحية لم يتغير
        $this->postJson('/api/v1/auth/pin-recovery/email', [
            'identification_number' => '870123458',
            'challenge_id' => $challengeId,
            'email' => $victim->email,
            'verification_token' => $vToken,
            'current_password' => 'OwnerOnly#991',
            'new_pin' => '739582',
            'new_pin_confirmation' => '739582',
        ])->assertStatus(409)
          ->assertJsonPath('code', 'OTP_ALREADY_USED');

        $this->assertTrue(Hash::check('592837', (string) $victim->fresh()->transaction_pin));
    }

    #[Test]
    public function thief_chaining_password_reset_then_pin_reset_triggers_24h_outbound_freeze_while_preserving_owner_login_and_maker_checker_release(): void
    {
        $victim = $this->createFundedCustomer('victim2@amialpay.test', 'Original#Pass1', '492817');
        $accomplice = $this->createFundedCustomer('accomplice@amialpay.test');

        // 1) السارق يغيّر كلمة المرور أولاً مستغلاً الوصول للبريد/الشريحة في الهاتف المسروق
        $pwReq = $this->postJson('/api/v1/auth/email-otp/request', [
            'email' => $victim->email,
            'purpose' => EmailOtpService::PURPOSE_PASSWORD_RESET,
        ])->assertOk();
        $pwChallenge = (string) $pwReq->json('meta.challenge_id');
        $pwVerify = $this->postJson('/api/v1/auth/email-otp/verify', [
            'challenge_id' => $pwChallenge,
            'email' => $victim->email,
            'purpose' => EmailOtpService::PURPOSE_PASSWORD_RESET,
            'otp' => $this->lastOtpCode(),
        ])->assertOk();

        $this->postJson('/api/v1/auth/password-reset/email', [
            'challenge_id' => $pwChallenge,
            'email' => $victim->email,
            'verification_token' => $pwVerify->json('meta.verification_token'),
            'password' => 'ThiefNew#Pass2026',
            'password_confirmation' => 'ThiefNew#Pass2026',
        ])->assertOk()->assertJsonPath('code', 'PASSWORD_RESET');

        // 2) السارق يحاول فوراً استعادة PIN مستعملاً كلمة المرور الجديدة التي عيّنها للتو
        $this->travel(65)->seconds();
        $pinReq = $this->postJson('/api/v1/auth/email-otp/request', [
            'email' => $victim->email,
            'purpose' => EmailOtpService::PURPOSE_PIN_RECOVERY,
            'identification_number' => '870123458',
        ])->assertOk();
        $pinChallenge = (string) $pinReq->json('meta.challenge_id');
        $pinVerify = $this->postJson('/api/v1/auth/email-otp/verify', [
            'challenge_id' => $pinChallenge,
            'email' => $victim->email,
            'purpose' => EmailOtpService::PURPOSE_PIN_RECOVERY,
            'identification_number' => '870123458',
            'otp' => $this->lastOtpCode(),
        ])->assertOk();

        $this->postJson('/api/v1/auth/pin-recovery/email', [
            'identification_number' => '870123458',
            'challenge_id' => $pinChallenge,
            'email' => $victim->email,
            'verification_token' => $pinVerify->json('meta.verification_token'),
            'current_password' => 'ThiefNew#Pass2026',
            'new_pin' => '739582',
            'new_pin_confirmation' => '739582',
        ])->assertForbidden();
        $this->assertTrue(Hash::check('492817', $victim->fresh()->transaction_pin));
        $this->travel(65)->seconds();
        $review = $this->reviewedPinRecovery($victim->fresh());
        $verified = app(EmailOtpService::class)->verify($review['challenge_id'], $victim->email,
            EmailOtpService::PURPOSE_PIN_RECOVERY, $this->lastOtpCode());
        $this->postJson('/api/v1/auth/pin-recovery/email', $review + [
            'email' => $victim->email, 'verification_token' => $verified,
            'new_pin' => '739582', 'new_pin_confirmation' => '739582',
        ])->assertOk()
          ->assertJsonPath('code', 'PIN_RESET')
          ->assertJsonPath('meta.security_hold_applied', true)
          ->assertJsonPath('meta.security_hold_hours', 24)
          ->assertJsonPath('meta.security_hold_reason', 'pin_recovery_after_password_reset');

        $victim->refresh();
        $this->assertNotNull($victim->security_hold_until);
        $this->assertTrue($victim->security_hold_until->isFuture());

        // 3) محاولة السارق سحب أو تحويل ريال واحد تفشل فوراً بحارس TX_SECURITY_HOLD
        try {
            app(PendingTransferService::class)->initiate(
                sender: $victim,
                recipient: $accomplice,
                amount: '1000',
                pin: '739582',
            );
            $this->fail('يجب منع التحويل الصادر أثناء الحجز المالي الاحترازي 24 ساعة');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('security hold', $e->getMessage());
        }

        $this->assertSame(
            '50000.0000',
            (string) EMoney::where('user_id', $victim->id)->value('current_balance'),
            'رصيد المحفظة بقي محفوظاً بالكامل ولم يخرج منه ريال واحد'
        );

        // 4) إذا كان العميل صادقاً ونسي كلمة المرور وPIN معاً ثم أثبت هويته للدعم،
        // يمكن رفع الحجز الاحترازي بنظام Maker-Checker (مشرفين مختلفين)
        $maker = User::factory()->admin()->create();
        $checker = User::factory()->admin()->create();
        $this->grantAllPlatformPermissions($maker);
        $this->grantAllPlatformPermissions($checker);

        $actionResult = app(CustomerActionService::class)->run(
            $victim,
            $maker,
            'clear_security_hold',
            'تم التحقق الهاتفي والبصري من هوية العميل ومطابقة البطاقة الشخصية'
        );
        $this->assertTrue($actionResult['approval_required']);

        app(ApprovalService::class)->approve(
            $checker,
            (int) $actionResult['approval_request_id'],
            'هوية العميل موثقة ومطابقة'
        );

        $victim->refresh();
        $this->assertNull($victim->security_hold_until);
    }

    #[Test]
    public function monotonic_hold_rule_never_shortens_existing_7_day_phone_change_hold_and_runtime_config_controls_always_hold(): void
    {
        $admin = User::factory()->admin()->create();
        $user = $this->createFundedCustomer('monotonic@amialpay.test');
        $sevenDays = now()->addHours(168);
        $user->forceFill([
            'security_hold_until' => $sevenDays,
            'security_hold_reason' => 'phone_change_admin_approved',
        ])->save();

        // تفعيل حجز دائم 12 ساعة من لوحة التحكم التشغيلية بدون المساس بالكود
        app(RuntimeConfigService::class)->updateMany(
            ['otp.pin_recovery_always_hold_hours' => 12],
            'تفعيل فترة تهدئة 12 ساعة من لوحة التحكم',
            $admin->id,
            '127.0.0.1'
        );
        app(RuntimeConfigService::class)->applyToConfig();

        $req = $this->postJson('/api/v1/auth/email-otp/request', [
            'email' => $user->email,
            'purpose' => EmailOtpService::PURPOSE_PIN_RECOVERY,
            'identification_number' => '870123458',
        ])->assertOk();
        $challengeId = (string) $req->json('meta.challenge_id');
        $verify = $this->postJson('/api/v1/auth/email-otp/verify', [
            'challenge_id' => $challengeId,
            'email' => $user->email,
            'purpose' => EmailOtpService::PURPOSE_PIN_RECOVERY,
            'identification_number' => '870123458',
            'otp' => $this->lastOtpCode(),
        ])->assertOk();

        $this->postJson('/api/v1/auth/pin-recovery/email', [
            'identification_number' => '870123458',
            'challenge_id' => $challengeId,
            'email' => $user->email,
            'verification_token' => $verify->json('meta.verification_token'),
            'current_password' => 'Honest#Pass2026',
            'new_pin' => '816429',
            'new_pin_confirmation' => '816429',
        ])->assertOk();

        $user->refresh();
        $this->assertSame('phone_change_admin_approved', $user->security_hold_reason);
        $this->assertTrue(
            $user->security_hold_until->greaterThan(now()->addHours(150)),
            'لا يجوز أبداً اختصار حجز الـ 7 أيام القائم إلى 12 ساعة عبر استعادة PIN'
        );
    }
}
