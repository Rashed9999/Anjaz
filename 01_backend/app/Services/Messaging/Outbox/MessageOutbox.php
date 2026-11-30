<?php

namespace App\Services\Messaging\Outbox;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Transactional, encrypted notification intent. Existing OTP issuance remains synchronous. */
final class MessageOutbox
{
    public const PRIORITY_CRITICAL = 0;
    public const PRIORITY_FINANCIAL = 1;
    public const PRIORITY_OPERATIONAL = 2;
    public const PRIORITY_GENERAL = 3;

    /** Financial callers supply an immutable event + recipient + channel key. */
    public function enqueue(
        string $channel,
        string $template,
        array $payload = [],
        ?string $recipient = null,
        int $priority = self::PRIORITY_GENERAL,
        ?string $idempotencyKey = null,
    ): string {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('OUTBOX_REQUIRES_TRANSACTION');
        }
        if (! in_array($channel, ['sms', 'email', 'whatsapp', 'push', 'in_app'], true)) {
            throw new RuntimeException('OUTBOX_UNKNOWN_CHANNEL');
        }
        if ($priority < 0 || $priority > 3 || $template === '' || mb_strlen($template) > 64) {
            throw new RuntimeException('OUTBOX_INVALID_METADATA');
        }
        if ($idempotencyKey !== null && (trim($idempotencyKey) === '' || strlen($idempotencyKey) > 255)) {
            throw new RuntimeException('OUTBOX_INVALID_IDEMPOTENCY_KEY');
        }
        if ($priority === self::PRIORITY_FINANCIAL && $idempotencyKey === null) {
            throw new RuntimeException('OUTBOX_FINANCIAL_IDEMPOTENCY_REQUIRED');
        }

        $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $recipientCiphertext = $recipient === null ? null : Crypt::encryptString($recipient);
        $payloadCiphertext = Crypt::encryptString($encoded);
        $key = (string) config('app.key');
        $dedupe = $idempotencyKey === null ? null : hash_hmac('sha256', 'outbox-key:' . $idempotencyKey, $key);
        $fingerprint = $dedupe === null ? null : hash_hmac('sha256',
            json_encode([$channel, $template, $recipient, $priority, $encoded], JSON_THROW_ON_ERROR), $key);
        $messageId = (string) Str::ulid();
        $now = now();

        try {
            DB::table('messaging_outbox')->insert([
                'message_id' => $messageId,
                'channel' => $channel,
                'priority' => $priority,
                'template' => $template,
                'recipient_ciphertext' => $recipientCiphertext,
                'payload_ciphertext' => $payloadCiphertext,
                'dedupe_key' => $dedupe,
                'dedupe_fingerprint' => $fingerprint,
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            if ($dedupe === null) {
                throw $e;
            }
            $existing = DB::table('messaging_outbox')->where('dedupe_key', $dedupe)->lockForUpdate()->first();
            if ($existing === null) {
                throw $e;
            }
            if (! hash_equals((string) $existing->dedupe_fingerprint, (string) $fingerprint)) {
                throw new RuntimeException('OUTBOX_IDEMPOTENCY_CONFLICT');
            }
            return (string) $existing->message_id;
        }

        return $messageId;
    }
}
