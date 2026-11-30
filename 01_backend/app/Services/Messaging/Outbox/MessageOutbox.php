<?php

namespace App\Services\Messaging\Outbox;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * AMIAL-MSG-OUTBOX-001 — الكتابة الوحيدة في `messaging_outbox`.
 *
 * القاعدة الحاكمة: **داخل معاملةٍ فقط**. الإرسال خارج معاملة يعني رسالةً
 * قد تسبق التزام العملية المالية التي تتحدّث عنها.
 */
final class MessageOutbox
{
    public const PRIORITY_CRITICAL = 0; // رموز تحقق وتنبيهات أمنية
    public const PRIORITY_FINANCIAL = 1;
    public const PRIORITY_OPERATIONAL = 2;
    public const PRIORITY_GENERAL = 3;

    /**
     * @param array<string,mixed> $payload
     * @return string معرّف الرسالة (يُستعمل مفتاح idempotency عند المزوّد)
     */
    public function enqueue(
        string $channel,
        string $template,
        array $payload = [],
        ?string $recipient = null,
        int $priority = self::PRIORITY_GENERAL,
    ): string {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('OUTBOX_REQUIRES_TRANSACTION');
        }

        if (! in_array($channel, ['sms', 'email', 'whatsapp', 'push', 'in_app'], true)) {
            throw new RuntimeException('OUTBOX_UNKNOWN_CHANNEL');
        }

        $priority = max(self::PRIORITY_CRITICAL, min(self::PRIORITY_GENERAL, $priority));
        $messageId = (string) Str::ulid();
        $now = now();

        DB::table('messaging_outbox')->insert([
            'message_id' => $messageId,
            'channel' => $channel,
            'priority' => $priority,
            'template' => mb_substr($template, 0, 64),
            'recipient' => $recipient === null ? null : mb_substr($recipient, 0, 191),
            'payload' => $payload === [] ? null : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $messageId;
    }
}
