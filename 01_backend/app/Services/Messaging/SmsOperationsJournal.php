<?php

namespace App\Services\Messaging;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class SmsOperationsJournal
{
    public function summary(): ?array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('sms_operations_events')) {
            return null;
        }
        $counts = DB::table('sms_operations_events')->where('created_at', '>=', now()->subDay())
            ->select('event')->selectRaw('COUNT(*) AS total')->groupBy('event')->pluck('total', 'event');
        $result = [];
        foreach (['started', 'sent', 'delivered', 'failed', 'unknown'] as $event) {
            $result[$event] = (int) ($counts[$event] ?? 0);
        }
        return $result;
    }

    public function start(string $templateVersion): ?string
    {
        if (! config('messaging.private_sms.journal_enabled', false)) {
            return null;
        }
        if (DB::transactionLevel() !== 0) {
            throw new \RuntimeException('SMS_JOURNAL_REQUIRES_COMMITTED_CONTEXT');
        }
        $id = (string) Str::ulid();
        // If explicitly enabled, require the start record before an external send.
        DB::table('sms_operations_events')->insert([
            'attempt_id' => $id, 'event' => 'started',
            'template_version' => $templateVersion, 'created_at' => now(),
        ]);
        return $id;
    }

    public function finish(?string $id, array $result, int $durationMs): void
    {
        if ($id === null) {
            return;
        }
        $state = in_array($result['state'] ?? null, ['sent', 'delivered', 'failed', 'unknown'], true)
            ? $result['state'] : 'unknown';
        try {
            DB::table('sms_operations_events')->insert([
                'attempt_id' => $id, 'event' => $state,
                'provider_reference_hash' => is_string($result['message_id'] ?? null)
                    ? hash('sha256', $result['message_id']) : null,
                'duration_ms' => max(0, min(2147483647, $durationMs)),
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // A missing outcome is detectable from the start record. Never
            // cause a second external send by throwing after transport.
            Log::critical('smsgate.journal.outcome_write_failed');
        }
    }
}
