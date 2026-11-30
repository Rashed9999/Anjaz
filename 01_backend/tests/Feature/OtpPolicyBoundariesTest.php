<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Otp\EmailOtpService;
use App\Services\Otp\OtpIssuanceBudget;
use App\Services\Otp\PhoneVerificationCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * AMIAL-OTP-AUDIT-001 — **حدودُ السياسة مقيسةً لا موصوفة.**
 *
 * كلُّ اختبارٍ هنا يقف على حدٍّ واحدٍ بعينه (٥٩/٦١ ثانية، ٢٩٩/٣٠١ ثانية،
 * المحاولة الرابعة/الخامسة، الطلب الثالث/الرابع، العاشر/الحادي عشر)،
 * ويُثبت أن العدّاد يعبر القنوات والأغراض وصيغ الرقم — وأنه لا يعيش في
 * الذاكرة فيضيع بإعادة التشغيل.
 */
class OtpPolicyBoundariesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['amial_otp.resend.api_key' => 'test-only']);
        Http::fake(['api.resend.com/*' => Http::response(['id' => 'msg'], 200)]);
    }

    private function issue(string $email, string $purpose = 'registration', ?int $userId = null): array
    {
        return app(EmailOtpService::class)->issue($email, $purpose, $userId);
    }

    private function reject(callable $send): string
    {
        try {
            $send();
        } catch (RuntimeException $e) {
            return (string) ($e->getPrevious()?->getMessage() ?? $e->getMessage());
        }

        $this->fail('Expected the shared OTP budget to reject this request');
    }

    private function lastEmailCode(): string
    {
        $code = '';
        foreach (Http::recorded() as [$request]) {
            if (preg_match('/(?<!\d)\d{6}(?!\d)/u', (string) ($request->data()['text'] ?? ''), $m)) {
                $code = $m[0];
            }
        }

        return $code;
    }

    public function test_resend_is_refused_at_59_seconds_and_allowed_at_61(): void
    {
        $email = 'boundary-resend@example.test';
        $this->issue($email);

        $this->travel(59)->seconds();
        $this->assertStringStartsWith('RESEND_TOO_SOON:', $this->reject(fn () => $this->issue($email)));

        $this->travel(2)->seconds();
        $this->assertArrayHasKey('challenge_id', $this->issue($email));
    }

    public function test_code_is_alive_at_299_seconds_and_dead_at_301(): void
    {
        // الزمن مُجمَّد عند الإصدار: `created_at` بدقّة الثانية في MySQL،
        // فبدون التجميد يقف الاختبار على ٢٩٩.٤ ثانية فيقرأها ٣٠٠.
        $this->freezeTime();
        $email = 'boundary-expiry@example.test';
        $service = app(EmailOtpService::class);

        $first = $this->issue($email);
        $firstCode = $this->lastEmailCode();
        $this->travel(299)->seconds();
        $this->assertNotEmpty($firstCode);
        $service->verify($first['challenge_id'], $email, 'registration', $firstCode);

        // رمزٌ جديد: الحدّ يُقاس من إنشائه لا من إنشاء سابقٍ استُهلك.
        $second = $this->issue($email);
        $secondCode = $this->lastEmailCode();
        $this->travel(301)->seconds();

        $this->expectExceptionMessage('OTP_EXPIRED');
        $service->verify($second['challenge_id'], $email, 'registration', $secondCode);
    }

    public function test_fourth_wrong_attempt_is_invalid_and_fifth_locks(): void
    {
        $email = 'boundary-attempts@example.test';
        $service = app(EmailOtpService::class);
        $challenge = $this->issue($email);

        for ($i = 1; $i <= 3; $i++) {
            try {
                $service->verify($challenge['challenge_id'], $email, 'registration', '000000');
            } catch (RuntimeException $e) {
                $this->assertSame('OTP_INVALID', $e->getMessage());
            }
        }

        try {
            $service->verify($challenge['challenge_id'], $email, 'registration', '000000');
            $this->fail('المحاولة الرابعة يجب أن تُرفض');
        } catch (RuntimeException $e) {
            $this->assertSame('OTP_INVALID', $e->getMessage());
        }

        try {
            $service->verify($challenge['challenge_id'], $email, 'registration', '000000');
            $this->fail('المحاولة الخامسة يجب أن تقفل الرمز');
        } catch (RuntimeException $e) {
            $this->assertSame('OTP_LOCKED', $e->getMessage());
        }

        $this->assertSame('OTP_LOCKED', $this->expectRejection(
            fn () => $service->verify($challenge['challenge_id'], $email, 'registration', $this->lastEmailCode()),
        ));
    }

    private function expectRejection(callable $call): string
    {
        try {
            $call();
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        $this->fail('Expected a rejection');
    }

    public function test_third_request_is_allowed_and_fourth_hits_the_thirty_minute_block(): void
    {
        $email = 'boundary-burst@example.test';

        $this->issue($email);
        $this->travel(61)->seconds();
        $this->issue($email);
        $this->travel(61)->seconds();
        $this->issue($email);
        $this->travel(61)->seconds();

        $message = $this->reject(fn () => $this->issue($email));
        $this->assertStringStartsWith('OTP_TEMPORARY_BLOCK:', $message);

        $seconds = (int) substr($message, strlen('OTP_TEMPORARY_BLOCK:'));
        $this->assertGreaterThan(1700, $seconds, 'الحظر يقارب الثلاثين دقيقة');

        // بعد انقضاء الحظر يُسمح بطلبٍ جديد.
        $this->travel(31)->minutes();
        $this->assertArrayHasKey('challenge_id', $this->issue($email));
    }

    public function test_tenth_request_is_allowed_and_eleventh_hits_the_daily_limit(): void
    {
        $email = 'boundary-daily@example.test';

        for ($i = 1; $i <= 10; $i++) {
            $this->issue($email);
            // ١٦ دقيقة: تُبعد الحظر اللحظي (٣/١٥د) وتبقي الطلبات داخل ٢٤ ساعة.
            $this->travel(16)->minutes();
        }

        $message = $this->reject(fn () => $this->issue($email));
        $this->assertStringStartsWith('OTP_DAILY_LIMIT_EXCEEDED:', $message);
    }

    public function test_phone_format_variants_share_one_budget_key(): void
    {
        $code = app(PhoneVerificationCode::class);
        $code->issue('777123456', '111111');

        // الصيغ الأربع لرقمٍ واحد: لا تفتح كلٌّ منها عدّاداً مستقلاً.
        foreach (['+967777123456', '00967777123456', '0777123456'] as $variant) {
            $this->assertStringStartsWith(
                'RESEND_TOO_SOON:',
                $this->reject(fn () => $code->issue($variant, '222222')),
                "الصيغة {$variant} فتحت عدّاداً مستقلاً",
            );
        }
    }

    public function test_email_and_legacy_phone_share_the_account_budget(): void
    {
        $user = User::factory()->create([
            'type' => CUSTOMER_TYPE, 'is_active' => 1,
            'phone' => '967771234567', 'email' => 'shared-budget@example.test',
        ]);

        // ثلاثُ طلباتٍ على قناة الهاتف تملأ الحدّ اللحظي للحساب نفسه،
        // فيُرفض الطلب الرابع ولو جاء على قناة البريد.
        for ($i = 1; $i <= 3; $i++) {
            app(PhoneVerificationCode::class)->issue(
                $user->phone, '333333', PhoneVerificationCode::PURPOSE_PHONE_OWNERSHIP, (int) $user->id,
            );
            $this->travel(61)->seconds();
        }

        $this->assertStringStartsWith(
            'OTP_TEMPORARY_BLOCK:',
            $this->reject(fn () => $this->issue($user->email, 'password_reset', (int) $user->id)),
            'تبديل القناة فتح عدّاداً جديداً',
        );
    }

    public function test_budget_lives_in_the_database_not_in_cache(): void
    {
        $email = 'boundary-cache@example.test';
        $this->issue($email);
        $this->travel(61)->seconds();
        $this->issue($email);
        $this->travel(61)->seconds();
        $this->issue($email);
        $this->travel(61)->seconds();

        Cache::flush();
        app()->forgetInstance(OtpIssuanceBudget::class);

        $this->assertStringStartsWith(
            'OTP_TEMPORARY_BLOCK:',
            $this->reject(fn () => $this->issue($email)),
            'تفريغ الذاكرة أعاد الحدود إلى الصفر',
        );
    }

    public function test_legacy_code_cannot_be_replayed_and_is_never_stored_in_plaintext(): void
    {
        $code = app(PhoneVerificationCode::class);
        $code->issue('777999888', '444444');

        $row = \App\Models\PhoneVerification::query()->where('phone', '777999888')->first();
        $this->assertNull($row->otp, 'الرمز مكتوبٌ صريحاً');
        $this->assertTrue(Hash::check('444444', (string) $row->code_hash));

        $this->assertNotNull($code->find('777999888', '444444'));
        $code->consume('777999888');

        // نفس الرمز بعد الاستهلاك: لا يُقبل مرّةً ثانية.
        $this->assertNull($code->find('777999888', '444444'));
    }
}
