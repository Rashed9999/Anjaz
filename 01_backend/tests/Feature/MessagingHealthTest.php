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

    public function test_command_exits_cleanly(): void
    {
        $this->artisan('amial:messaging:health')->assertSuccessful();
    }
}
