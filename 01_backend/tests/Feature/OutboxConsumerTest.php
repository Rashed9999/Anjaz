<?php

namespace Tests\Feature;

use App\Services\Messaging\Outbox\MessageOutbox;
use App\Services\Messaging\Outbox\OutboxConsumer;
use App\Services\Messaging\Outbox\OutboxTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OutboxConsumerTest extends TestCase
{
    use RefreshDatabase;

    private function fakeTransport(bool $ok): OutboxTransport
    {
        return new class($ok) implements OutboxTransport {
            public array $sent = [];
            public function __construct(private bool $ok) {}
            public function send(object $row): bool
            {
                $this->sent[] = $row->template;
                return $this->ok;
            }
            public function queueFor(int $priority): string
            {
                return 'p' . max(0, min(3, $priority));
            }
        };
    }

    private function enqueue(int $priority, string $template): void
    {
        DB::transaction(fn () => app(MessageOutbox::class)
            ->enqueue('sms', $template, ['text' => 'x'], '+967700000000', $priority, 'test-' . $template));
    }

    public function test_successful_send_marks_the_row_sent(): void
    {
        $this->enqueue(0, 'otp');
        $transport = $this->fakeTransport(true);

        $result = (new OutboxConsumer(app(\App\Services\Messaging\Outbox\OutboxDispatcher::class), $transport))
            ->drain(10);

        $this->assertSame(1, $result['sent']);
        $this->assertSame(['p0' => 1], $result['queues']);
        $this->assertSame('sent', DB::table('messaging_outbox')->value('status'));
        $this->assertNotNull(DB::table('messaging_outbox')->value('sent_at'));
    }

    public function test_failed_send_is_rescheduled_not_marked_sent(): void
    {
        $this->enqueue(2, 'operational');
        $transport = $this->fakeTransport(false);

        $result = (new OutboxConsumer(app(\App\Services\Messaging\Outbox\OutboxDispatcher::class), $transport))
            ->drain(10);

        $row = DB::table('messaging_outbox')->first();
        $this->assertSame(1, $result['failed']);
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertSame('TRANSPORT_FAILED', $row->last_error);
    }

    public function test_priority_maps_to_p0_through_p3(): void
    {
        foreach ([0, 1, 2, 3] as $i => $p) {
            $this->enqueue($p, 't' . $i);
        }

        $result = (new OutboxConsumer(app(\App\Services\Messaging\Outbox\OutboxDispatcher::class), $this->fakeTransport(true)))
            ->drain(10);

        $this->assertSame(['p0' => 1, 'p1' => 1, 'p2' => 1, 'p3' => 1], $result['queues']);
        $this->assertSame(4, $result['sent']);
    }
}
