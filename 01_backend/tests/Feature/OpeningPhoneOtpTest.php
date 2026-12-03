<?php

namespace Tests\Feature;

use App\Models\MuwathaqOpeningEvidence;
use App\Models\User;
use App\Services\Muwathaq\MuwathaqAccountOpeningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpeningPhoneOtpTest extends TestCase
{
    use RefreshDatabase;

    private function configureSms(): void
    {
        config(['services.smsgate' => [
            'enabled' => true, 'base_url' => 'https://smsgate.amialpay.com',
            'username' => 'test-only', 'password' => 'test-only', 'sim_number' => 1,
            'ttl_seconds' => 300, 'poll_attempts' => 1,
        ]]);
    }

    private function opening(): array
    {
        $user = User::factory()->create([
            'type' => CUSTOMER_TYPE, 'gender' => 'female', 'is_phone_verified' => 0,
            'phone' => '9677'.random_int(10000000, 99999999),
        ]);
        $application = app(MuwathaqAccountOpeningService::class)->submitFor($user);
        $token = app(\App\Services\Muwathaq\MuwathaqOpeningProgressService::class)->issueAccessToken($application);
        return [$user, $application, $token];
    }

    private function sendFakeSms(?string &$code): void
    {
        Http::fake(function (ClientRequest $request) use (&$code) {
            preg_match('/(?<!\\d)\\d{6}(?!\\d)/', (string) ($request->data()['textMessage']['text'] ?? ''), $m);
            $code = $m[0] ?? null;
            return Http::response(['id' => 'fake-message', 'state' => 'Sent'], 202);
        });
    }

    /** @test */
    public function missing_opening_token_cannot_request_or_confirm_a_code(): void
    {
        $this->configureSms();
        [, $application] = $this->opening();
        $base = '/api/v1/auth/account-opening/'.$application->application_ulid.'/phone';
        $this->postJson($base.'/request')->assertStatus(403);
        $this->postJson($base.'/confirm', ['code' => '123456'])->assertStatus(403);
        $this->assertDatabaseCount('otp_challenges', 0);
    }

    /** @test */
    public function phone_proof_uses_a_unique_hashed_single_use_sms_code_not_a_pilot_code(): void
    {
        $this->configureSms();
        $code = null;
        $this->sendFakeSms($code);
        [$user, $application, $token] = $this->opening();
        $base = '/api/v1/auth/account-opening/'.$application->application_ulid.'/phone';
        $headers = ['Authorization' => 'Bearer '.$token];

        $res = $this->postJson($base.'/request', [], $headers)->assertOk();
        $this->assertSame('sent', $res->json('data.delivery_status'));
        $this->assertNotNull($code);
        $this->assertStringNotContainsString((string) $code, $res->getContent());

        $row = DB::table('otp_challenges')->where('purpose', 'opening_phone')->first();
        $this->assertSame('sms', $row->channel);
        $this->assertSame($user->id, (int) $row->user_id);
        $this->assertTrue(Hash::check((string) $code, $row->token_hash));
        $this->assertNotSame($code, $row->token_hash);
        $this->postJson($base.'/confirm', ['code' => $code], $headers)->assertOk();
        $this->assertDatabaseHas('muwathaq_opening_evidences', [
            'application_id' => $application->id,
            'kind' => MuwathaqOpeningEvidence::PHONE,
            'state' => MuwathaqOpeningEvidence::STATE_SUBMITTED,
        ]);
        $payload = \Illuminate\Support\Facades\Crypt::decryptString(
            (string) MuwathaqOpeningEvidence::where('application_id', $application->id)->where('kind', 'phone')->value('payload_encrypted')
        );
        $this->assertStringContainsString('sms_otp', $payload);
        $this->assertStringNotContainsString((string) $code, $payload);
        $this->assertSame(0, (int) $user->fresh()->is_phone_verified, 'The KYC decision still owns account-level verification.');
        $this->postJson($base.'/confirm', ['code' => $code], $headers)->assertStatus(422);
    }

    /** @test */
    public function wrong_code_attempts_are_persisted_and_exhaustion_locks_the_code(): void
    {
        $this->configureSms();
        $code = null; $this->sendFakeSms($code);
        [, $application, $token] = $this->opening();
        $base = '/api/v1/auth/account-opening/'.$application->application_ulid.'/phone';
        $headers = ['Authorization' => 'Bearer '.$token];
        $this->postJson($base.'/request', [], $headers)->assertOk();
        $wrong = $code === '000000' ? '999999' : '000000';
        for ($i = 0; $i < 3; $i++) {
            $this->postJson($base.'/confirm', ['code' => $wrong], $headers)->assertStatus(422);
        }
        $row = DB::table('otp_challenges')->where('purpose', 'opening_phone')->first();
        $this->assertSame(3, (int) $row->attempts);
        $this->assertNotNull($row->consumed_at);
        $this->postJson($base.'/confirm', ['code' => $code], $headers)->assertStatus(422);
        $this->assertDatabaseMissing('muwathaq_opening_evidences', ['application_id' => $application->id, 'kind' => 'phone']);
    }

    /** @test */
    public function disabled_private_gateway_and_expired_codes_fail_closed(): void
    {
        [$user, $application, $token] = $this->opening();
        $base = '/api/v1/auth/account-opening/'.$application->application_ulid.'/phone';
        $headers = ['Authorization' => 'Bearer '.$token];
        $this->postJson($base.'/request', [], $headers)->assertStatus(422);
        $this->assertDatabaseCount('otp_challenges', 0);

        $this->configureSms();
        $code = null; $this->sendFakeSms($code);
        $this->postJson($base.'/request', [], $headers)->assertOk();
        DB::table('otp_challenges')->where('purpose', 'opening_phone')->update(['expires_at' => now()->subMinute()]);
        $this->postJson($base.'/confirm', ['code' => $code], $headers)->assertStatus(422);
        $this->assertDatabaseMissing('muwathaq_opening_evidences', ['application_id' => $application->id, 'kind' => 'phone']);
    }
}
