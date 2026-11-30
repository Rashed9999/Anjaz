<?php

namespace Tests\Feature;

use App\Services\Messaging\Outbox\OutboxDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OutboxStaleReclaimTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_stuck_dispatched_row_is_returned_to_pending_after_the_window(): void
    {
        $stale = DB::table('messaging_outbox')->insertGetId([
            'message_id' => (string) \Illuminate\Support\Str::ulid(), 'channel' => 'sms',
            'priority' => 0, 'template' => 'otp', 'payload' => null, 'status' => 'dispatched',
            'attempts' => 0, 'available_at' => now(), 'created_at' => now()->subMinutes(20),
            'updated_at' => now()->subMinutes(11),
        ]);
        $fresh = DB::table('messaging_outbox')->insertGetId([
            'message_id' => (string) \Illuminate\Support\Str::ulid(), 'channel' => 'sms',
            'priority' => 0, 'template' => 'otp2', 'payload' => null, 'status' => 'dispatched',
            'attempts' => 0, 'available_at' => now(), 'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(1, app(OutboxDispatcher::class)->reclaimStale(10));
        $this->assertSame('pending', DB::table('messaging_outbox')->where('id', $stale)->value('status'));
        $this->assertSame('dispatched', DB::table('messaging_outbox')->where('id', $fresh)->value('status'));
    }
}
