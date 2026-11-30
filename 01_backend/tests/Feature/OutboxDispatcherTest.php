<?php

namespace Tests\Feature;

use App\Services\Messaging\Outbox\MessageOutbox;
use App\Services\Messaging\Outbox\OutboxDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OutboxDispatcherTest extends TestCase
{
    use RefreshDatabase;

    private function seedMessage(int $priority, string $template): int
    {
        $id = 0;
        DB::transaction(function () use ($priority, $template, &$id): void {
            app(MessageOutbox::class)->enqueue('sms', $template, [], '+967700000000', $priority, 'test-' . $template);
            $id = (int) DB::table('messaging_outbox')->where('template', $template)->value('id');
        });

        return $id;
    }

    public function test_claim_takes_the_highest_priority_first(): void
    {
        $this->seedMessage(3, 'general');
        $this->seedMessage(1, 'financial');
        $this->seedMessage(0, 'otp');

        $claimed = app(OutboxDispatcher::class)->claim(10);

        $this->assertSame(['otp', 'financial', 'general'], $claimed->pluck('template')->all());
        $this->assertSame(3, DB::table('messaging_outbox')->where('status', 'dispatched')->count());
    }

    public function test_a_claimed_message_is_not_claimed_twice(): void
    {
        $this->seedMessage(0, 'otp');
        $first = app(OutboxDispatcher::class)->claim(10);
        $second = app(OutboxDispatcher::class)->claim(10);

        $this->assertCount(1, $first);
        $this->assertCount(0, $second, 'رسالةٌ مسحوبة عادت لعاملٍ آخر');
    }

    public function test_failure_backs_off_then_dies_after_the_cap(): void
    {
        $id = $this->seedMessage(0, 'otp');
        $dispatcher = app(OutboxDispatcher::class);
        $claimed = $dispatcher->claim(10)->first();
        $this->assertTrue($dispatcher->beginSend($id, $claimed->claim_token));

        $this->assertSame('retry', $dispatcher->markFailed($id, $claimed->claim_token, 'TRANSPORT_FAILED'));
        $row = DB::table('messaging_outbox')->where('id', $id)->first();
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNotNull($row->available_at, 'لا إعادة فورية بلا تباعد');

        for ($i = 2; $i <= OutboxDispatcher::MAX_ATTEMPTS; $i++) {
            DB::table('messaging_outbox')->where('id', $id)->update(['available_at' => now()]);
            $claimed = $dispatcher->claim(10)->first();
            $this->assertTrue($dispatcher->beginSend($id, $claimed->claim_token));
            $verdict = $dispatcher->markFailed($id, $claimed->claim_token, 'TRANSPORT_FAILED');
        }

        $this->assertSame('dead', $verdict);
        $this->assertSame('dead', DB::table('messaging_outbox')->where('id', $id)->value('status'));
    }
}
