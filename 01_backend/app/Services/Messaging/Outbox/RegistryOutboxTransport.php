<?php

namespace App\Services\Messaging\Outbox;

use App\Services\Messaging\Contracts\SupportsFreeText;
use App\Services\Messaging\ProviderRegistry;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

final class RegistryOutboxTransport implements OutboxTransport
{
    public function __construct(private readonly ProviderRegistry $registry) {}

    public function send(object $row): bool
    {
        $channel = (string) ($row->channel ?? '');
        // Never use an OTP template for financial free text, or queue a live OTP
        // beyond its challenge lifetime.
        if (! in_array($channel, ['email', 'whatsapp', 'sms'], true)
            || str_contains(strtolower((string) ($row->template ?? '')), 'otp')) {
            return false;
        }
        if (empty($row->recipient_ciphertext) || empty($row->payload_ciphertext)) {
            return false;
        }
        $recipient = Crypt::decryptString((string) $row->recipient_ciphertext);
        $payload = json_decode(Crypt::decryptString((string) $row->payload_ciphertext), true, 512, JSON_THROW_ON_ERROR);
        $text = is_array($payload) && is_string($payload['text'] ?? null) ? trim($payload['text']) : '';
        if ($recipient === '' || $text === '') {
            return false;
        }
        foreach ($this->registry->enabledFor($channel) as $provider) {
            if (! $provider instanceof SupportsFreeText) {
                continue;
            }
            // A legacy false may be a timeout after acceptance. Do not fall
            // back or retry a possibly sent message.
            if (! $provider->sendText($recipient, $text)) {
                throw new RuntimeException('OUTBOX_DELIVERY_UNKNOWN');
            }
            return true;
        }
        return false; // No network attempt was made.
    }

    public function queueFor(int $priority): string
    {
        $priority = max(0, min(3, $priority));
        return (string) (config('messaging.queues')[$priority] ?? 'p' . $priority);
    }
}
