<?php

namespace Tests\Feature;

use App\Services\Messaging\Outbox\MessageOutbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MessagingHealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_snapshot_reports_state_without_leaking_secrets(): void
    {
        config(['amial_otp.resend.api_key' => 'super-secret-key']);
        DB::transaction(fn () => app(MessageOutbox::class)->enqueue('sms', 'otp', ['text' => 'x'], '+967700000000', 0));

        $json = $this->artisan('amial:messaging:health', ['--json' => true])->run();
        $snapshot = app(\App\Services\Messaging\MessagingHealthService::class)->snapshot();

        $this->assertTrue($snapshot['providers']['email']['enabled']);
        $this->assertContains('resend', $snapshot['providers']['email']['providers']);
        $this->assertSame(1, $snapshot['outbox']['pending']);
        $this->assertArrayHasKey('otp', $snapshot);
        $this->assertStringNotContainsString('super-secret-key', json_encode($snapshot));
    }

    public function test_channel_counters_are_time_bounded_and_do_not_expose_challenge_data(): void
    {
        foreach ([
            ['sms', 'sent', true, now()->subHour()],
            ['sms', 'unknown', false, now()->subHour()],
            ['sms', 'failed', false, now()->subDays(2)],
            ['email', 'delivered', false, now()->subHour()],
        ] as [$channel, $status, $verified, $created]) {
            DB::table('otp_challenges')->insert([
                'challenge_id' => (string) \Illuminate\Support\Str::ulid(),
                'identifier' => 'private-test-identifier',
                'channel' => $channel,
                'purpose' => 'account_activation',
                'token_hash' => 'private-test-hash',
                'expires_at' => $created->copy()->addMinutes(5),
                'delivery_status' => $status,
                'verified_at' => $verified ? $created : null,
                'created_at' => $created,
                'updated_at' => $created,
            ]);
        }

        $snapshot = app(\App\Services\Messaging\MessagingHealthService::class)->snapshot();
        $this->assertTrue($snapshot['otp_available']);
        $sms = $snapshot['otp_by_channel_24h']['sms'];
        $this->assertSame(2, $sms['total']);
        $this->assertSame(1, $sms['states']['sent']);
        $this->assertSame(1, $sms['states']['unknown']);
        $this->assertSame(0, $sms['states']['failed']);
        $this->assertSame(1, $sms['verified']);
        $this->assertSame(1, $snapshot['otp_by_channel_24h']['email']['states']['delivered']);
        $this->assertSame(0, $snapshot['otp_by_channel_24h']['whatsapp']['total']);
        $this->assertStringNotContainsString('private-test-identifier', json_encode($snapshot));
        $this->assertStringNotContainsString('private-test-hash', json_encode($snapshot));
    }

    public function test_command_exits_cleanly(): void
    {
        $this->artisan('amial:messaging:health')->assertSuccessful();
    }
}
