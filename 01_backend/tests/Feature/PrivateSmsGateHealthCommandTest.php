<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PrivateSmsGateHealthCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_reconciliation_only_updates_live_direct_gateway_challenges_and_never_resends(): void
    {
        config(['services.smsgate' => [
            'enabled' => true, 'base_url' => 'https://sms.example.test',
            'username' => 'test', 'password' => 'test', 'poll_attempts' => 1,
        ]]);
        $create = function (string $reference, array $overrides = []): string {
            $id = (string) Str::ulid();
            DB::table('otp_challenges')->insert(array_merge([
                'challenge_id' => $id, 'identifier' => 'test-identifier',
                'channel' => 'sms', 'purpose' => 'opening_phone',
                'token_hash' => 'test-hash', 'expires_at' => now()->addMinutes(5),
                'delivery_status' => 'unknown', 'requested_by_type' => 'opening',
                'provider_message_id' => $reference, 'created_at' => now(), 'updated_at' => now(),
            ], $overrides));
            return $id;
        };
        $live = $create('live-ref');
        $expired = $create('expired-ref', ['expires_at' => now()->subSecond()]);
        $closed = $create('closed-ref', ['consumed_at' => now()]);
        $other = $create('other-ref', ['requested_by_type' => 'customer']);
        Http::fake([
            'https://sms.example.test/api/3rdparty/v1/devices' => Http::response([['state' => 'Active']], 200),
            'https://sms.example.test/api/3rdparty/v1/messages/live-ref' => Http::response(['state' => 'Delivered'], 200),
        ]);
        Http::preventStrayRequests();

        $this->artisan('amial:smsgate:health', ['--reconcile' => true])->assertSuccessful();
        $this->assertDatabaseHas('otp_challenges', ['challenge_id' => $live, 'delivery_status' => 'delivered', 'consumed_at' => null]);
        foreach ([$expired, $closed, $other] as $id) {
            $this->assertDatabaseHas('otp_challenges', ['challenge_id' => $id, 'delivery_status' => 'unknown']);
        }
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }
}
