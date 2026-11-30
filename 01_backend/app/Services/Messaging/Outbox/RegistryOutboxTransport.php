<?php

namespace App\Services\Messaging\Outbox;

use App\Services\Messaging\ProviderRegistry;
use Throwable;

/**
 * AMIAL-MSG-OUTBOX-003 — الناقلُ الافتراضي فوق سجلّ المزوّدين.
 *
 * لا ينشئ منظومةً موازية: يستعمل `ProviderRegistry` نفسه. والبريد ما زال
 * خارج السجلّ (فجوة موثّقة في المحور الثالث)، فتُعلَن رسائلُه فشلاً ظاهراً
 * بدل ادّعاء النجاح.
 */
final class RegistryOutboxTransport implements OutboxTransport
{
    public function __construct(private readonly ProviderRegistry $registry) {}

    public function send(object $row): bool
    {
        $channel = (string) ($row->channel ?? '');
        $recipient = (string) ($row->recipient ?? '');
        $payload = json_decode((string) ($row->payload ?? '{}'), true) ?: [];
        $text = (string) ($payload['text'] ?? '');

        if ($recipient === '' || $text === '') {
            return false;
        }

        if (! in_array($channel, ['sms', 'whatsapp'], true)) {
            return false; // بريد/دفع/داخلي: لم تُوحَّد بعد — فشلٌ صريح لا صامت.
        }

        try {
            return $this->registry->sendOtp($channel, $recipient, $text) === 'success';
        } catch (Throwable) {
            return false;
        }
    }

    public function queueFor(int $priority): string
    {
        return match (true) {
            $priority <= 0 => 'p0',
            $priority === 1 => 'p1',
            $priority === 2 => 'p2',
            default => 'p3',
        };
    }
}
