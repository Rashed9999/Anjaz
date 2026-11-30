<?php

namespace Tests\Feature;

use App\Services\Messaging\Outbox\MessageOutbox;
use App\Services\Messaging\Outbox\OutboxTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OutboxDrainCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_command_sends_claimed_messages_and_reports_counts(): void
    {
        $this->app->instance(OutboxTransport::class, new class implements OutboxTransport {
            public function send(object $row): bool { return true; }
            public function queueFor(int $priority): string { return 'p' . max(0, min(3, $priority)); }
        });

        DB::transaction(fn () => app(MessageOutbox::class)
            ->enqueue('sms', 'otp', ['text' => 'x'], '+967700000000', 0));

        $this->artisan('amial:outbox:drain')
            ->expectsOutputToContain('sent=1 failed=0')
            ->assertSuccessful();

        $this->assertSame('sent', DB::table('messaging_outbox')->value('status'));
    }

    public function test_queue_names_come_from_config_not_hardcoded(): void
    {
        config(['messaging.queues' => [0 => 'critical', 1 => 'money', 2 => 'ops', 3 => 'general']]);

        $transport = $this->app->make(\App\Services\Messaging\Outbox\RegistryOutboxTransport::class);

        $this->assertSame('critical', $transport->queueFor(0));
        $this->assertSame('money', $transport->queueFor(1));
        $this->assertSame('ops', $transport->queueFor(2));
        $this->assertSame('general', $transport->queueFor(3));
    }
}
