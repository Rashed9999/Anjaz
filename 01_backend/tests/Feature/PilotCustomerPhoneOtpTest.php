<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\OTPController;
use App\Models\KycDocument;
use App\Models\User;
use App\Services\Kyc\ResidenceVerificationService;
use App\Services\Geo\YemenRegionsService;
use App\Services\KycTierService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PilotCustomerPhoneOtpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'amial.otp.pilot_customer_phone_enabled' => true,
            'amial.otp.pilot_customer_phone_code' => '123456',
            'amial.operational_governorates' => ['YE-AD'],
        ]);
    }

    private function customer(): User
    {
        return User::factory()->create([
            'type' => 2,
            'role' => 'customer',
            'phone' => '+967777123456',
            'is_phone_verified' => 0,
            'is_kyc_verified' => 0,
            'kyc_tier' => 0,
            'zone_code' => 'UNKNOWN',
            'verified_residence_governorate' => null,
            'residence_verified_at' => null,
        ]);
    }

    private function requestAs(User $user, string $uri, array $data = []): Request
    {
        $request = Request::create($uri, 'POST', $data);
        $request->setUserResolver(static fn () => $user);

        return $request;
    }

    /** @test */
    public function pilot_phone_otp_is_123456_and_needs_no_provider(): void
    {
        $user = $this->customer();
        $controller = app(OTPController::class);

        $response = $controller->checkOtp(
            $this->requestAs($user, '/api/v1/customer/check-otp')
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue((bool) $response->getData(true)['pilot_mode']);
        $this->assertSame('123456', $response->getData(true)['demo_otp']);

        // **الرمزُ يُخزَّن مُجزّأً لا صريحاً.** الإفصاح عنه في الاستجابة
        // مقصورٌ على رقم العرض، أمّا قاعدةُ البيانات فلا تحمل سرّاً قابلاً
        // للاستخدام إن سُرِّبت.
        $row = DB::table('phone_verifications')->where('phone', $user->phone)->first();
        $this->assertNull($row->otp, 'لا رمز صريح في القاعدة');
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('123456', (string) $row->code_hash));
    }

    /** @test */
    public function phone_verification_alone_keeps_the_customer_unverified(): void
    {
        $user = $this->customer();
        $controller = app(OTPController::class);

        $controller->checkOtp(
            $this->requestAs($user, '/api/v1/customer/check-otp')
        );

        $verified = $controller->verifyOtp(
            $this->requestAs($user, '/api/v1/customer/verify-otp', [
                'otp' => '123456',
            ])
        );

        $this->assertSame(200, $verified->getStatusCode());

        $fresh = $user->fresh();
        $this->assertSame(1, (int) $fresh->is_phone_verified);
        $this->assertSame(0, (int) $fresh->kyc_tier);
        $this->assertSame(0, app(KycTierService::class)->effectiveTier($fresh));
    }

    /** @test */
    public function approved_operational_residence_completes_partial_verification(): void
    {
        $user = $this->customer();
        $user->is_phone_verified = 1;
        $user->save();

        $document = KycDocument::create([
            'user_id' => $user->id,
            'doc_type' => KycDocument::TYPE_ADDRESS_PROOF,
            'status' => KycDocument::STATUS_APPROVED,
            'encrypted_path' => 'kyc/'.Str::random(12).'.enc',
            'size_bytes' => 1024,
            'ocr_status' => 'not_run',
            'reviewed_at' => now(),
        ]);

        $service = app(ResidenceVerificationService::class);
        $selection = app(YemenRegionsService::class)->resolveDistrict(
            'YE-AD',
            29,
        );
        $submitted = $service->submit(
            $user->fresh(),
            'YE-SN',
            $selection,
            'دار سعد',
            'قرب المستشفى',
            'lease_contract',
            $document,
        );

        $reviewer = User::factory()->create([
            'type' => 0,
            'role' => 'admin',
            'is_active' => 1,
        ]);

        // لا يقبل الإنتاج إثبات السكن بلا مطابقة اسم الوثيقة؛
        // ابنِ نفس الخطوة في تجربة النجاح بدلاً من تعطيل الحارس.
        $names = app(\App\Services\Kyc\LegalNameService::class);
        $names->confirmResidenceDocumentName(
            (int) $submitted['verification_id'],
            $reviewer,
            $names->declared($user->fresh()),
        );
        $service->decide(
            (int) $submitted['verification_id'],
            $reviewer,
            ResidenceVerificationService::STATUS_VERIFIED,
        );

        $fresh = $user->fresh();
        $this->assertSame(1, (int) $fresh->is_phone_verified);
        $this->assertSame(1, (int) $fresh->kyc_tier);
        $this->assertSame(1, app(KycTierService::class)->effectiveTier($fresh));
        $this->assertSame(
            'عميل موثق جزئيا',
            app(KycTierService::class)->getUserTierInfo($fresh)['tier_name'],
        );
    }

    /** @test */
    public function unsupported_residence_does_not_block_registration_or_partial_verification(): void
    {
        config(['amial.operational_governorates' => ['YE-AD']]);

        $user = $this->customer();
        $user->is_phone_verified = 1;
        $user->save();

        $document = KycDocument::create([
            'user_id' => $user->id,
            'doc_type' => KycDocument::TYPE_ADDRESS_PROOF,
            'status' => KycDocument::STATUS_APPROVED,
            'encrypted_path' => 'kyc/'.Str::random(12).'.enc',
            'size_bytes' => 1024,
            'ocr_status' => 'not_run',
            'reviewed_at' => now(),
        ]);

        $service = app(ResidenceVerificationService::class);
        $selection = app(YemenRegionsService::class)->resolveDistrict(
            'YE-SN',
            13,
        );
        $submitted = $service->submit(
            $user->fresh(),
            'YE-TA',
            $selection,
            'حي الجامعة',
            'قرب الجامعة',
            'lease_contract',
            $document,
        );

        $reviewer = User::factory()->create([
            'type' => 0,
            'role' => 'admin',
            'is_active' => 1,
        ]);

        // لا يقبل الإنتاج إثبات السكن بلا مطابقة اسم الوثيقة؛
        // ابنِ نفس الخطوة في تجربة النجاح بدلاً من تعطيل الحارس.
        $names = app(\App\Services\Kyc\LegalNameService::class);
        $names->confirmResidenceDocumentName(
            (int) $submitted['verification_id'],
            $reviewer,
            $names->declared($user->fresh()),
        );
        $service->decide(
            (int) $submitted['verification_id'],
            $reviewer,
            ResidenceVerificationService::STATUS_VERIFIED,
        );

        $fresh = $user->fresh();

        // التوثيق نجح رغم أن السكن خارج نطاق التشغيل الحالي.
        $this->assertSame(1, (int) $fresh->kyc_tier);
        $this->assertSame(1, app(KycTierService::class)->effectiveTier($fresh));

        // AMIAL-ZONE-BOUNDARY-002 — والتحويلُ الإلكترونيّ (ledger) لا يحتاج
        // نطاقَ تشغيلٍ أصلاً: لا نقدٌ يعبر فيه.
        app(KycTierService::class)->assertFeatureAllowed($fresh, 'send_money');

        // لكن الاستقبالَ عبر عدّاد الوكيل (نقدٌ حقيقيّ) يبقى خلف سياسة التغطية.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('خارج نطاق تشغيل أميال الحالي');

        app(KycTierService::class)->assertFeatureAllowed($fresh, 'receive_money');
    }

    /** @test */
    public function registration_persists_phone_ownership_when_pilot_otp_is_accepted(): void{
        $phone = '777654321';

        $this->postJson('/api/v1/customer/auth/register', [
            'dial_country_code' => '+967',
            'phone' => $phone,
            'otp' => '123456',
        ])
            ->assertStatus(410)
            ->assertJsonPath('code', 'ACCOUNT_CREATION_OWNED_BY_MUWATHAQ');

        $this->assertDatabaseMissing('users', ['phone' => '967'.$phone]);
        $this->assertDatabaseMissing('audit_decisions', [
            'decision_code' => 'PHONE_OTP_VERIFIED_AT_REGISTRATION',
        ]);
    }

}
