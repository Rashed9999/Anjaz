<?php

namespace Tests\Feature;

use App\Models\AccountRecoveryRequest;
use App\Models\AccountSecurityEvent;
use App\Models\User;
use App\Services\AccountRecoveryService;
use App\Services\TransactionPinService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * AMIAL-RECOVERY-001
 */
class AccountRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private AccountRecoveryService $svc;
    private TransactionPinService $pinSvc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(AccountRecoveryService::class);
        $this->pinSvc = app(TransactionPinService::class);
    }

    /** @test */
    public function customer_can_initiate_self_service_phone_change(): void
    {
        $user = User::factory()->create([
            'type' => 2,
            'phone' => '+967777111222',
            'zone_code' => 'SOUTH',
        ]);

        $req = $this->svc->initiateSelfServicePhoneChange(
            user: $user,
            newPhone: '+967777999888',
            ip: '1.2.3.4',
            userAgent: 'Test',
        );

        $this->assertSame('phone_change_self', $req->request_type);
        $this->assertSame('pending_otp', $req->status);
        $this->assertNotNull($req->otp_old_phone);
        $this->assertNotNull($req->otp_new_phone);
        $this->assertSame(6, strlen($req->otp_old_phone));
        $this->assertSame(6, strlen($req->otp_new_phone));
    }

    /** @test */
    public function agent_cannot_use_self_service(): void
    {
        $agent = User::factory()->create(['type' => 1, 'zone_code' => 'SOUTH']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('admin-mediated');
        $this->svc->initiateSelfServicePhoneChange(
            user: $agent,
            newPhone: '+967777999888',
            ip: '1.2.3.4',
            userAgent: 'Test',
        );
    }

    /** @test */
    public function duplicate_phone_is_rejected(): void
    {
        User::factory()->create(['phone' => '+967777999888', 'type' => 2]);
        $user = User::factory()->create(['phone' => '+967777111222', 'type' => 2]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('already in use');
        $this->svc->initiateSelfServicePhoneChange(
            user: $user,
            newPhone: '+967777999888',
            ip: '1.2.3.4',
            userAgent: 'Test',
        );
    }

    /** @test */
    public function recovery_cannot_claim_another_users_phone_written_in_a_different_format(): void
    {
        User::factory()->create(['phone' => '+967777999888', 'type' => 2]);
        $user = User::factory()->create(['phone' => '+967777111222', 'type' => 2]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('already in use');

        // 00967 هي الصيغة نفسها، لكن فحص النص الخام كان يعدّها رقماً جديداً.
        $this->svc->initiateSelfServicePhoneChange(
            user: $user,
            newPhone: '00967777999888',
            ip: '1.2.3.4',
            userAgent: 'Test',
        );
    }

    /** @test */
    public function verify_otp_success_marks_verified(): void
    {
        $user = User::factory()->create(['type' => 2, 'phone' => '+967777111', 'zone_code' => 'SOUTH']);
        $req = $this->svc->initiateSelfServicePhoneChange(
            $user, '+967777222', '1.2.3.4', 'Test'
        );

        // نأخذ القيم الحقيقية للـ OTPs (المُولّدة)
        $otpOld = $req->otp_old_phone;
        $otpNew = $req->otp_new_phone;

        $ok = $this->svc->verifyOtp($req, $otpOld, $otpNew);
        $this->assertTrue($ok);

        $req->refresh();
        $this->assertTrue($req->otp_old_verified);
        $this->assertTrue($req->otp_new_verified);
    }

    /** @test */
    public function verify_otp_fails_with_wrong_codes(): void
    {
        $user = User::factory()->create(['type' => 2, 'phone' => '+967777111', 'zone_code' => 'SOUTH']);
        $req = $this->svc->initiateSelfServicePhoneChange(
            $user, '+967777222', '1.2.3.4', 'Test'
        );

        $ok = $this->svc->verifyOtp($req, '000000', '000000');
        $this->assertFalse($ok);
    }

    /** @test */
    public function complete_requires_verified_otp_and_correct_pin(): void
    {
        $user = User::factory()->create(['type' => 2, 'phone' => '+967777111', 'zone_code' => 'SOUTH']);
        $this->pinSvc->setPin($user, '4827');
        $user->refresh();

        $req = $this->svc->initiateSelfServicePhoneChange(
            $user, '+967777222', '1.2.3.4', 'Test'
        );

        // محاولة إكمال قبل verify OTP — يفشل
        $ok = $this->svc->completeSelfServiceChange($req, '4827');
        $this->assertFalse($ok);

        // verify OTP
        $this->svc->verifyOtp($req, $req->otp_old_phone, $req->otp_new_phone);
        $req->refresh();

        // محاولة إكمال بـ PIN خاطئ — يفشل
        $ok = $this->svc->completeSelfServiceChange($req, '9999');
        $this->assertFalse($ok);
        $req->refresh();
        $this->assertSame('pending_otp', $req->status); // لم يتغير

        // محاولة إكمال بـ PIN صحيح — ينجح
        $ok = $this->svc->completeSelfServiceChange($req, '4827');
        $this->assertTrue($ok);
        $req->refresh();
        $this->assertSame('approved', $req->status);
    }

    /** @test */
    public function complete_applies_security_hold(): void
    {
        $user = User::factory()->create(['type' => 2, 'phone' => '+967777111', 'zone_code' => 'SOUTH']);
        $this->pinSvc->setPin($user, '4827');
        $user->refresh();

        $req = $this->svc->initiateSelfServicePhoneChange(
            $user, '+967777222', '1.2.3.4', 'Test'
        );
        $this->svc->verifyOtp($req, $req->otp_old_phone, $req->otp_new_phone);
        $req->refresh();

        $this->svc->completeSelfServiceChange($req, '4827');

        $user->refresh();
        $this->assertNotNull($user->security_hold_until);
        $this->assertTrue($user->security_hold_until->isFuture());
        $this->assertSame('phone_change_self', $user->security_hold_reason);
    }

    /** @test */
    public function complete_creates_security_event(): void
    {
        $user = User::factory()->create(['type' => 2, 'phone' => '+967777111', 'zone_code' => 'SOUTH']);
        $this->pinSvc->setPin($user, '4827');
        $user->refresh();

        $req = $this->svc->initiateSelfServicePhoneChange(
            $user, '+967777222', '1.2.3.4', 'Test'
        );
        $this->svc->verifyOtp($req, $req->otp_old_phone, $req->otp_new_phone);
        $req->refresh();
        $this->svc->completeSelfServiceChange($req, '4827');

        $events = AccountSecurityEvent::where('user_id', $user->id)->get();
        $this->assertGreaterThan(0, $events->count());
        $this->assertTrue($events->pluck('event_type')->contains('PHONE_CHANGED_PENDING'));
    }

    /** @test */
    public function lost_phone_initiates_pending_review_request(): void
    {
        $user = User::factory()->create(['type' => 2, 'phone' => '+967777111', 'zone_code' => 'SOUTH']);

        $req = $this->svc->initiateLostPhoneRecovery(
            user: $user,
            newPhone: '+967777222',
            identificationDocuments: ['doc1.jpg', 'doc2.jpg'],
            userNotes: 'فقدت هاتفي',
            ip: '1.2.3.4',
            userAgent: 'Test',
        );

        $this->assertSame('phone_change_lost_phone', $req->request_type);
        $this->assertSame('pending_review', $req->status);
        $this->assertNull($req->otp_old_phone); // لا OTP للقديم
    }

    /** @test */
    public function admin_can_approve_lost_phone_request(): void
    {
        $admin = User::factory()->create(['type' => 0]);
        $user = User::factory()->create(['type' => 2, 'phone' => '+967777111', 'zone_code' => 'SOUTH']);

        $req = $this->svc->initiateLostPhoneRecovery(
            $user, '+967777222', ['d.jpg'], 'note', '1.2.3.4', 'Test'
        );

        $ok = $this->approveLostPhone($req, $admin, 'مراجعة ناجحة');

        $this->assertTrue($ok);
        $req->refresh();
        $user->refresh();

        $this->assertSame('approved', $req->status);
        $this->assertSame($admin->id, $req->reviewed_by);
        $this->assertNotNull($user->security_hold_until);
        $this->assertSame('phone_change_admin_approved', $user->security_hold_reason);
    }

    /** @test */
    public function admin_can_reject_lost_phone_request(): void
    {
        $admin = User::factory()->create(['type' => 0]);
        $user = User::factory()->create(['type' => 2, 'phone' => '+967777111', 'zone_code' => 'SOUTH']);

        $req = $this->svc->initiateLostPhoneRecovery(
            $user, '+967777222', ['d.jpg'], 'note', '1.2.3.4', 'Test'
        );

        $ok = $this->svc->adminReject($req, $admin->id, 'مستندات غير كافية');

        $this->assertTrue($ok);
        $req->refresh();
        $user->refresh();

        $this->assertSame('rejected', $req->status);
        $this->assertNull($user->security_hold_until); // لم يُفعَّل hold
    }

    /** @test */
    public function apply_approved_change_actually_changes_phone_after_hold(): void
    {
        $admin = User::factory()->create(['type' => 0]);
        $user = User::factory()->create(['type' => 2, 'phone' => '+967111', 'zone_code' => 'SOUTH']);

        $req = $this->svc->initiateLostPhoneRecovery(
            $user, '+967222', ['d.jpg'], null, '1.2.3.4', 'T'
        );
        $this->approveLostPhone($req, $admin);

        // نضع hold في الماضي (يحاكي انتهاء الـ hold)
        $user->refresh();
        $user->forceFill(['security_hold_until' => now()->subMinute()])->save();

        $applied = $this->svc->applyApprovedChange($req);
        $this->assertTrue($applied);

        $user->refresh();
        $this->assertSame('+967222', $user->phone);
        $this->assertNull($user->security_hold_until);

        $this->assertFalse($this->svc->applyApprovedChange($req));
        $this->assertSame(1, \App\Models\AccountSecurityEvent::query()
            ->where('user_id', $user->id)
            ->where('event_type', 'PHONE_CHANGED')
            ->count());
    }

    /** @test */
    public function apply_approved_change_fails_during_active_hold(): void
    {
        $admin = User::factory()->create(['type' => 0]);
        $user = User::factory()->create(['type' => 2, 'phone' => '+967111', 'zone_code' => 'SOUTH']);

        $req = $this->svc->initiateLostPhoneRecovery(
            $user, '+967222', ['d.jpg'], null, '1.2.3.4', 'T'
        );
        $this->approveLostPhone($req, $admin);

        // الـ hold ساري بـ default
        $applied = $this->svc->applyApprovedChange($req);
        $this->assertFalse($applied);

        $user->refresh();
        $this->assertSame('+967111', $user->phone); // لم يتغير
    }

    /** @test */
    public function risk_score_is_higher_for_new_unverified_user(): void
    {
        $newUser = User::factory()->create([
            'type' => 2,
            'phone' => '+967111',
            'zone_code' => 'SOUTH',
            'created_at' => now()->subDays(5), // < 30 يوم
            'is_kyc_verified' => false,
        ]);
        $this->pinSvc->setPin($newUser, '4827');
        $newUser->refresh();

        $req = $this->svc->initiateSelfServicePhoneChange(
            $newUser, '+967222', '1.2.3.4', 'T'
        );
        $this->svc->verifyOtp($req, $req->otp_old_phone, $req->otp_new_phone);
        $req->refresh();
        $this->svc->completeSelfServiceChange($req, '4827');

        $req->refresh();
        // 30 (حديث) + 25 (لا KYC) = 55
        $this->assertGreaterThanOrEqual(55, $req->risk_score);
    }

    public function test_evidence_request_keeps_credentials_and_private_notes_separate(): void
    {
        $admin = User::factory()->create(['type' => ADMIN_TYPE, 'is_active' => 1]);
        app(\App\Services\PlatformRoleService::class)->assign($admin, \App\Services\PlatformRoleService::ADMIN);
        $user = User::factory()->create(['type' => 2, 'phone' => '+967777111', 'zone_code' => 'SOUTH']);
        $request = $this->svc->initiateLostPhoneRecovery(
            $user, '+967777222', ['d.jpg'], 'note', '1.2.3.4', 'Test'
        );
        $before = $user->fresh()->only(['phone', 'password', 'security_hold_until']);
        $url = route('admin.amial.evidence.recovery', ['recovery', $request->request_ulid]);
        $data = [
            'missing' => 'legibility', 'internal' => 'private reviewer comment',
            'due' => now()->addDays(2)->toDateString(), 'revision' => 0,
        ];
        $this->actingAs($admin->refresh(), 'user')->post($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $data)->assertSessionHasErrors('evidence');
        $notice = \App\Models\AmialNotification::where('user_id', $user->id)->where('type', 'evidence_request')->sole();
        $this->assertStringNotContainsString($data['internal'], $notice->toJson());
        $this->assertSame($before, $user->fresh()->only(['phone', 'password', 'security_hold_until']));
        $this->assertSame('pending_review', $request->fresh()->status);
    }

    /**
     * AMIAL-OWNER-CONTROL-360 · A — لا اعتمادَ استعادةٍ قبل إثبات الرقم الجديد.
     */
    private function approveLostPhone(\App\Models\AccountRecoveryRequest $req, User $admin, ?string $notes = null): bool
    {
        $this->svc->verifyOtp($req->fresh(), '', (string) $req->fresh()->otp_new_phone);

        return $this->svc->adminApprove($req->fresh(), $admin->id, $notes);
    }

    public function test_lost_phone_approval_is_refused_when_new_number_otp_is_unverified(): void
    {
        $admin = User::factory()->create(['type' => 0]);
        $user = User::factory()->create(['type' => 2, 'phone' => '+967777111', 'zone_code' => 'SOUTH']);

        $req = $this->svc->initiateLostPhoneRecovery($user, '+967777222', ['d.jpg'], 'note', '1.2.3.4', 'Test');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('RECOVERY_OTP_REQUIRED');
        $this->svc->adminApprove($req, $admin->id, 'اعتمادٌ قبل إثبات الرقم');
    }

    public function test_lost_phone_request_requires_at_least_one_document(): void
    {
        $user = User::factory()->create(['type' => 2, 'phone' => '+967777111', 'zone_code' => 'SOUTH']);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('RECOVERY_EVIDENCE_REQUIRED');
        $this->svc->initiateLostPhoneRecovery($user, '+967777222', ['  ', ''], 'note', '1.2.3.4', 'Test');
    }

    public function test_lost_phone_request_cannot_be_approved_after_expiry(): void
    {
        $admin = User::factory()->create(['type' => 0]);
        $user = User::factory()->create(['type' => 2, 'phone' => '+967777111', 'zone_code' => 'SOUTH']);
        $req = $this->svc->initiateLostPhoneRecovery($user, '+967777222', ['d.jpg'], 'note', '1.2.3.4', 'Test');
        $this->svc->verifyOtp($req->fresh(), '', (string) $req->fresh()->otp_new_phone);

        $req->forceFill(['expires_at' => now()->subHour()])->save();

        try {
            $this->svc->adminApprove($req->fresh(), $admin->id, 'متأخر');
            $this->fail('اعتُمد طلبٌ منتهي المهلة');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('RECOVERY_EXPIRED', $e->getMessage());
        }
        $this->assertSame('expired', $req->fresh()->status);
    }
}
