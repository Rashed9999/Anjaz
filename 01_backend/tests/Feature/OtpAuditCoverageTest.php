<?php

namespace Tests\Feature;

use App\Services\Otp\EmailOtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** AMIAL-AUDIT-COVERAGE-001 — الأحداث الأمنية لدورة OTP تُكتب فعلاً. */
class OtpAuditCoverageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['amial_otp.resend.api_key' => 'test-only']);
        Http::fake(['api.resend.com/*' => Http::response(['id' => 'msg'], 200)]);
    }

    public function test_dispatch_and_exhaustion_are_recorded(): void
    {
        $service = app(EmailOtpService::class);
        $challenge = $service->issue('audit@example.test', 'registration');

        $this->assertSame(1, DB::table('audit_decisions')->where('action', 'OTP_DISPATCHED')->count());
        $this->assertSame(1, DB::table('audit_decisions')->where('action', 'OTP_ISSUED')->count());

        for ($i = 0; $i < 5; $i++) {
            try {
                $service->verify($challenge['challenge_id'], 'audit@example.test', 'registration', '000000');
            } catch (RuntimeException) {
            }
        }

        $this->assertSame(1, DB::table('audit_decisions')->where('action', 'OTP_ATTEMPTS_EXHAUSTED')->count());
    }
}
