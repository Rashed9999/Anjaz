<?php

namespace Tests\Feature;

use App\Services\Messaging\Outbox\MessageOutbox;
use App\Services\Messaging\Outbox\OutboxConsumer;
use App\Services\Messaging\Outbox\OutboxDispatcher;
use App\Services\Messaging\Outbox\RegistryOutboxTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class OutboxSafetyRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function queue(string $key = 'event-1', string $text = 'Private transfer notice'): string
    {
        return DB::transaction(fn () => app(MessageOutbox::class)
            ->enqueue('email', 'transfer_notice', ['text' => $text], 'recipient@example.test', 1, $key));
    }

    public function test_sensitive_fields_are_encrypted_and_idempotency_is_stable(): void
    {
        $id = $this->queue();
        $this->assertSame($id, $this->queue());
        $this->assertSame(1, DB::table('messaging_outbox')->count());
        $row = DB::table('messaging_outbox')->first();
        $this->assertNull($row->payload);
        $this->assertNull($row->recipient);
        $this->assertStringNotContainsString('Private transfer notice', $row->payload_ciphertext);
        $this->assertStringNotContainsString('recipient@example.test', $row->recipient_ciphertext);
        $this->assertSame('recipient@example.test', Crypt::decryptString($row->recipient_ciphertext));
        $this->assertSame('Private transfer notice', json_decode(Crypt::decryptString($row->payload_ciphertext), true)['text']);
    }

    public function test_conflicting_reuse_of_financial_event_key_is_rejected(): void
    {
        $this->queue();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OUTBOX_IDEMPOTENCY_CONFLICT');
        $this->queue('event-1', 'different text');
    }

    public function test_financial_notice_requires_event_key(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OUTBOX_FINANCIAL_IDEMPOTENCY_REQUIRED');
        DB::transaction(fn () => app(MessageOutbox::class)->enqueue('email', 'transfer_notice', [], null, 1));
    }

    public function test_old_worker_cannot_send_after_its_claim_is_reclaimed(): void
    {
        $this->queue();
        $dispatcher = app(OutboxDispatcher::class);
        $old = $dispatcher->claim()->first();
        DB::table('messaging_outbox')->update(['updated_at' => now()->subMinutes(11)]);
        $dispatcher->reclaimStale();
        $new = $dispatcher->claim()->first();
        $this->assertFalse($dispatcher->beginSend($old->id, $old->claim_token));
        $this->assertTrue($dispatcher->beginSend($new->id, $new->claim_token));
        $this->assertFalse($dispatcher->markSent($old->id, $old->claim_token));
    }

    public function test_stale_send_is_quarantined_not_replayed(): void
    {
        $this->queue();
        $dispatcher = app(OutboxDispatcher::class);
        $row = $dispatcher->claim()->first();
        $this->assertTrue($dispatcher->beginSend($row->id, $row->claim_token));
        DB::table('messaging_outbox')->update(['updated_at' => now()->subMinutes(11)]);
        $dispatcher->reclaimStale();
        $this->assertSame('uncertain', DB::table('messaging_outbox')->value('status'));
        $this->assertCount(0, $dispatcher->claim());
        $this->assertTrue($dispatcher->markSent($row->id, $row->claim_token));
        $this->assertSame('sent', DB::table('messaging_outbox')->value('status'));
    }

    public function test_real_registry_transports_email_free_text_not_otp_template(): void
    {
        config(['amial_otp.resend.api_key' => 'test-key', 'amial_otp.resend.api_url' => 'https://api.resend.com/emails']);
        Http::fake(['api.resend.com/*' => Http::response(['id' => 'test-message'], 200)]);
        $this->queue();
        $result = app(OutboxConsumer::class)->drain();
        $this->assertSame(1, $result['sent']);
        Http::assertSent(fn ($request) => $request['text'] === 'Private transfer notice'
            && $request['to'] === ['recipient@example.test']
            && $request['subject'] !== 'رمز التحقق — أميال باي');
        $this->assertSame('sent', DB::table('messaging_outbox')->value('status'));
    }

    public function test_ambiguous_provider_result_does_not_retry(): void
    {
        config(['amial_otp.resend.api_key' => 'test-key', 'amial_otp.resend.api_url' => 'https://api.resend.com/emails']);
        Http::fake(['api.resend.com/*' => Http::response([], 503)]);
        $this->queue();
        $result = app(OutboxConsumer::class)->drain();
        $this->assertSame(1, $result['uncertain']);
        $this->assertSame('uncertain', DB::table('messaging_outbox')->value('status'));
        app(OutboxConsumer::class)->drain();
        Http::assertSentCount(1);
    }

    public function test_plaintext_legacy_row_is_not_sent_by_real_transport(): void
    {
        config(['amial_otp.resend.api_key' => 'test-key']);
        Http::fake();
        $this->assertFalse(app(RegistryOutboxTransport::class)->send((object) [
            'channel' => 'email', 'template' => 'notice', 'recipient' => 'recipient@example.test',
            'payload' => '{"text":"legacy"}',
        ]));
        Http::assertNothingSent();
    }
}
