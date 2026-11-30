<?php

namespace Tests\Feature;

use App\Jobs\SendMuwathaqWelcomeEmailJob;
use App\Models\User;
use App\Services\Muwathaq\MuwathaqProvisioningService;
use App\Services\Muwathaq\MuwathaqWelcomeEmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** التسجيل عبر موثّق: الاسم الرباعي، وضع إثبات الهاتف الجاهز للتفعيل، ورسالة الدخول الأولى بعد الاعتماد. */
class MuwathaqRegistrationHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function event(array $applicant = [], string $kind = 'customer'): array
    {
        $ulid = (string) Str::ulid();

        return [
            'event_version' => 1, 'event_type' => 'account.approved', 'application_ulid' => $ulid,
            'decision_reference' => 'MWT-'.strtoupper(substr(md5($ulid), 0, 12)),
            'subject_kind' => $kind, 'verification_path' => 'standard_customer', 'business_type' => null, 'requested_tier' => null,
            'applicant' => $applicant + ['f_name' => 'محمد', 'l_name' => 'القحطاني', 'phone' => '+9677'.random_int(10000000, 99999999),
                'dial_country_code' => '+967', 'email' => 'welcome-'.strtolower(Str::random(8)).'@example.test', 'gender' => 'male'],
            'subject' => [],
            'decision_context' => ['policy_version' => 'standard-customer-v1', 'verified_phone' => true, 'verified_residence_governorate' => 'YE-AD', 'verified_identity' => true],
        ];
    }

    private function provision(array $event): User
    {
        $r = app(MuwathaqProvisioningService::class)->provisionApproved($event);

        return User::query()->findOrFail((int) $r['user_id']);
    }

    /** @test */
    public function a_four_part_name_is_stored_as_parts_and_marked_declared_not_verified(): void
    {
        Queue::fake();
        $u = $this->provision($this->event(['father_name' => 'أحمد', 'grandfather_name' => 'علي', 'family_name' => 'القحطاني']));
        $this->assertSame('محمد أحمد علي القحطاني', $u->declared_legal_name);
        $this->assertSame(['أحمد', 'علي', 'القحطاني'], [$u->father_name, $u->grandfather_name, $u->family_name]);
        $this->assertSame('declared', $u->legal_name_status);
        $this->assertNull($u->legal_name_verified_at);
        $this->assertSame(1, DB::table('legal_name_events')->where('user_id', $u->id)->where('event_type', 'DECLARED_AT_REGISTRATION')->where('source', 'muwathaq')->count());
    }

    /** @test */
    public function an_older_two_part_event_still_works_and_is_declared(): void
    {
        Queue::fake();
        $u = $this->provision($this->event());
        $this->assertSame('محمد القحطاني', $u->declared_legal_name);
        $this->assertSame('declared', $u->legal_name_status);
    }

    /** @test */
    public function phone_ownership_follows_the_mode_and_the_audit_says_which(): void
    {
        Queue::fake();
        config(['muwathaq.phone_verification' => 'reviewer']);
        $a = $this->provision($this->event());
        $this->assertSame(1, (int) $a->is_phone_verified, 'الوضع الحالي: علامة المراجع تُفعّل الهاتف');

        config(['muwathaq.phone_verification' => 'otp']);
        $b = $this->provision($this->event());
        $this->assertSame(0, (int) $b->is_phone_verified, 'وضع otp: لا تفعيل من علامة المراجع');
        $ctx = json_decode((string) DB::table('audit_decisions')->where('action', 'MUWATHAQ_ACCOUNT_PROVISIONED')->where('subject_id', (string) $b->id)->value('context'), true);
        $this->assertSame('otp', $ctx['phone_verification']);
        $this->assertFalse($ctx['phone_verified']);
    }

    /** @test */
    public function approval_queues_exactly_one_welcome_email_and_a_replay_does_not_queue_another(): void
    {
        Queue::fake();
        $event = $this->event();
        $u = $this->provision($event);
        Queue::assertPushed(SendMuwathaqWelcomeEmailJob::class, fn ($j) => $j->userId === $u->id && $j->kind === 'customer' && $j->applicationUlid === $event['application_ulid']);
        $this->assertSame(['duplicate' => true], ['duplicate' => app(MuwathaqProvisioningService::class)->provisionApproved($event)['duplicate']]);
        Queue::assertPushed(SendMuwathaqWelcomeEmailJob::class, 1);
    }

    /** @test */
    public function the_approval_email_separates_the_five_minute_code_from_the_three_day_invitation(): void
    {
        config(['amial_otp.resend.api_key' => 'rk_test']);
        Http::fake(['api.resend.com/*' => Http::response(['id' => 'msg_1'], 200)]);
        Queue::fake();
        $event = $this->event();
        $u = $this->provision($event);
        $challengeId = app(MuwathaqWelcomeEmailService::class)->send($u, 'customer', $event['application_ulid']);
        Http::assertSent(function (ClientRequest $r) use ($u, $challengeId): bool {
            $d = $r->data();
            $this->assertSame([$u->email], $d['to']);
            $this->assertSame('email-otp/'.$challengeId, $r->header('Idempotency-Key')[0]);
            $this->assertStringContainsString('تفعيل الحساب', $d['text']);
            $this->assertMatchesRegularExpression('/(?<!\d)\d{6}(?!\d)/u', $d['text'], 'الرمز في نص البريد');
            $this->assertStringContainsString('5 دقائق', $d['text'], 'الرمز خمس دقائق لا أياماً');
            $this->assertStringContainsString('3 أيام', $d['text'], 'دعوة التفعيل ثلاثة أيام');
            $this->assertStringNotContainsString('نسيت كلمة المرور', $d['text'], 'لا طريق التفافيّ: الرمز هو باب الدخول الأول');

            return true;
        });
        $row = DB::table('otp_challenges')->where('challenge_id', $challengeId)->first();
        $this->assertSame('account_activation', $row->purpose);
        $this->assertSame($u->id, (int) $row->user_id);
        $this->assertEqualsWithDelta(300, strtotime((string) $row->expires_at) - strtotime((string) $row->created_at), 5);
        $this->assertNotNull($u->fresh()->activation_invitation_expires_at, 'الدعوة لها نافذة مستقلة');
    }

    /** @test */
    public function an_expired_activation_invitation_is_refused_but_the_account_survives(): void
    {
        Queue::fake();
        $u = $this->provision($this->event());
        $u->forceFill(['activation_invitation_expires_at' => now()->subMinute()])->save();

        $this->postJson('/api/v1/auth/email-otp/request', [
            'email' => $u->email,
            'purpose' => 'account_activation',
        ])->assertStatus(410)->assertJsonPath('code', 'ACTIVATION_INVITATION_EXPIRED');

        // الحسابُ المعتمد لا يُحذف ولا يُطلب تسجيلٌ جديد.
        $this->assertDatabaseHas('users', ['id' => $u->id, 'requires_pin_setup' => 1]);
        $this->assertSame(0, DB::table('otp_challenges')->where('user_id', $u->id)->count());
    }

    /** @test */
    public function a_new_code_is_issued_inside_the_invitation_window_without_reapproval(): void
    {
        Queue::fake();
        config(['amial_otp.resend.api_key' => 'rk_test']);
        Http::fake(['api.resend.com/*' => Http::response(['id' => 'msg_1'], 200)]);
        $u = $this->provision($this->event());

        $this->postJson('/api/v1/auth/email-otp/request', [
            'email' => $u->email,
            'purpose' => 'account_activation',
        ])->assertOk();

        $this->assertSame(1, DB::table('otp_challenges')
            ->where('user_id', $u->id)->where('purpose', 'account_activation')->count());

        // بعد انتهاء الرمز (٥ دقائق) وانقضاء مهلة إعادة الإرسال: رمزٌ جديد
        // داخل نافذة الدعوة نفسها، بلا إعادة اعتماد من موثّق.
        $this->travel(6)->minutes();
        $this->postJson('/api/v1/auth/email-otp/request', [
            'email' => $u->email,
            'purpose' => 'account_activation',
        ])->assertOk();

        $this->assertSame(2, DB::table('otp_challenges')
            ->where('user_id', $u->id)->where('purpose', 'account_activation')->count());
        $this->assertSame(1, DB::table('muwathaq_account_opening_applications')
            ->where('user_id', $u->id)->count(), 'لا إعادة اعتماد ولا طلب فتح جديد');
    }

    /** @test */
    public function the_validity_label_reads_in_minutes_hours_or_days(): void
    {
        $this->assertSame('5 دقائق', \App\Services\Otp\EmailOtpService::ttlLabel(5));
        $this->assertSame('3 أيام', \App\Services\Otp\EmailOtpService::ttlLabel(4320));
        $this->assertSame('يوم واحد', \App\Services\Otp\EmailOtpService::ttlLabel(1440));
    }

    /** @test */
    public function a_provider_failure_is_retried_but_a_missing_key_is_skipped_and_audited(): void
    {
        Queue::fake();
        $u = $this->provision($this->event());
        config(['amial_otp.resend.api_key' => 'rk_test']);
        Http::fake(['api.resend.com/*' => Http::response('down', 503)]);
        $threw = false;
        try {
            (new SendMuwathaqWelcomeEmailJob($u->id, 'customer', (string) Str::ulid()))->handle(app(MuwathaqWelcomeEmailService::class));
        } catch (\RuntimeException $e) {
            $threw = true;
            $this->assertSame('OTP_DELIVERY_FAILED', $e->getMessage());
            $this->assertSame('RESEND_HTTP_503', $e->getPrevious()?->getMessage());
        }
        $this->assertTrue($threw, 'فشل المزوّد يرمي ليُعاد');

        config(['amial_otp.resend.api_key' => '']);
        (new SendMuwathaqWelcomeEmailJob($u->id, 'customer', (string) Str::ulid()))->handle(app(MuwathaqWelcomeEmailService::class));
        $this->assertSame(1, DB::table('audit_decisions')->where('action', 'MUWATHAQ_WELCOME_EMAIL_FAILED')->where('subject_id', (string) $u->id)->count());
    }
    /** @test */
    public function a_customer_without_email_is_provisioned_with_null_and_no_fake_identity(): void
    {
        Queue::fake();
        $user = $this->provision($this->event(['email' => null]));
        $this->assertNull($user->email);
        $this->assertSame(0, (int) $user->is_email_verified);
        $this->assertTrue((bool) $user->requires_pin_setup);
        Queue::assertPushed(SendMuwathaqWelcomeEmailJob::class, 1);
    }

    /** @test */
    public function a_non_customer_without_email_is_rejected_at_the_provisioning_boundary(): void
    {
        Queue::fake();
        $event = $this->event(['email' => null], 'agent');
        $event['verification_path'] = 'agent_operation';
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('MUWATHAQ_APPLICANT_INCOMPLETE');
        app(MuwathaqProvisioningService::class)->provisionApproved($event);
    }

    /** @test */
    public function standard_customer_reaches_tier_one_after_approval(): void
    {
        Queue::fake();
        $user = $this->provision($this->event());

        $this->assertGreaterThanOrEqual(1, (int) $user->fresh()->kyc_tier, 'المسار القياسي لم يبلغ Tier 1');
    }

    /** @test */
    public function women_progressive_holds_tier_three_only_with_identity_and_ownership(): void
    {
        Queue::fake();
        $event = $this->event();
        $event['verification_path'] = 'women_progressive';
        $event['requested_tier'] = 3;
        $event['decision_context']['verified_identity'] = true;
        $event['decision_context']['verified_ownership_assurance'] = true;
        $user = $this->provision($event);

        $this->assertSame(3, (int) $user->fresh()->kyc_tier, 'المسار التدريجي لم يبلغ Tier 3 مع إثباتي الهوية والملكية');

        Queue::fake();
        $without = $this->event();
        $without['verification_path'] = 'women_progressive';
        $without['requested_tier'] = 3;
        $without['decision_context']['verified_identity'] = false;
        $without['decision_context']['verified_ownership_assurance'] = false;

        try {
            $unproven = $this->provision($without);
            $this->assertLessThan(3, (int) $unproven->fresh()->kyc_tier,
                'Tier 3 مُنح بلا إثبات هوية أو ملكية');
        } catch (\DomainException $e) {
            $this->assertTrue(true, 'رُفض الطلب كما يجب');
        }
    }

    /** @test */
    public function women_progressive_starts_at_tier_one_without_identity_proofs(): void
    {
        Queue::fake();
        $event = $this->event();
        $event['verification_path'] = 'women_progressive';
        $event['requested_tier'] = 1;

        $user = $this->provision($event);

        $this->assertSame(1, (int) $user->fresh()->kyc_tier, 'المسار التدريجي لم يبدأ من Tier 1');
    }
}
