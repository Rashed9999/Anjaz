<?php

namespace Tests\Feature;

use App\Services\Messaging\Outbox\MessageOutbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * AMIAL-MSG-OUTBOX-001 — **الرسالةُ لا تسبق الالتزام.**
 */
class MessagingOutboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_outbox_message_rolls_back_with_its_transaction(): void
    {
        DB::beginTransaction();
        app(MessageOutbox::class)->enqueue('sms', 'transfer_sent', ['amount' => 100], '+967700000000', 1, 'test-transfer-event');
        DB::rollBack();

        $this->assertSame(0, DB::table('messaging_outbox')->count(), 'رسالةُ عمليةٍ تراجعت بقيت في الطابور');
    }

    public function test_a_committed_message_is_pending_with_a_priority(): void
    {
        DB::transaction(function (): void {
            app(MessageOutbox::class)->enqueue('sms', 'otp', ['code_ref' => 'x'], '+967700000000', 0);
        });

        $row = DB::table('messaging_outbox')->first();
        $this->assertNotNull($row);
        $this->assertSame('pending', $row->status);
        $this->assertSame(0, (int) $row->priority);
        $this->assertSame(0, (int) $row->attempts);
        $this->assertSame(26, strlen((string) $row->message_id));
    }

    public function test_an_unknown_channel_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OUTBOX_UNKNOWN_CHANNEL');

        DB::transaction(function (): void {
            app(MessageOutbox::class)->enqueue('carrier_pigeon', 'x', [], null);
        });
    }
}
