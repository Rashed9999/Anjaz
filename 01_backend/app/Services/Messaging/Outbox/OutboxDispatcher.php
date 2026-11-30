<?php

namespace App\Services\Messaging\Outbox;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Fenced claim, explicit send boundary, conservative ambiguous-delivery recovery. */
final class OutboxDispatcher
{
    public const MAX_ATTEMPTS = 5;
    public const MAX_BACKOFF_MINUTES = 60;

    public function claim(int $limit = 50): Collection
    {
        return DB::transaction(function () use ($limit): Collection {
            $rows = DB::table('messaging_outbox')->where('status', 'pending')
                ->where(function ($q): void {
                    $q->whereNull('available_at')->orWhere('available_at', '<=', now());
                })->orderBy('priority')->orderBy('id')->limit(max(1, min(500, $limit)))
                ->lockForUpdate()->get();

            foreach ($rows as $row) {
                $row->claim_token = (string) Str::uuid();
                DB::table('messaging_outbox')->where('id', $row->id)->update([
                    'status' => 'dispatched', 'claim_token' => $row->claim_token, 'updated_at' => now(),
                ]);
            }
            return $rows;
        });
    }

    public function beginSend(int $id, string $token): bool
    {
        return DB::table('messaging_outbox')->where('id', $id)->where('claim_token', $token)
            ->where('status', 'dispatched')->update(['status' => 'sending', 'updated_at' => now()]) === 1;
    }

    /** Legacy "sent" status means positive transport acknowledgment, not handset delivery. */
    public function markSent(int $id, string $token): bool
    {
        return DB::table('messaging_outbox')->where('id', $id)->where('claim_token', $token)
            ->whereIn('status', ['sending', 'uncertain'])->update([
                'status' => 'sent', 'sent_at' => now(), 'last_error' => null,
                'claim_token' => null, 'updated_at' => now(),
            ]) === 1;
    }

    /** Only for a known pre-send rejection; ambiguity must never enter retry. */
    public function markFailed(int $id, string $token, string $error): string
    {
        return DB::transaction(function () use ($id, $token, $error): string {
            $row = DB::table('messaging_outbox')->where('id', $id)->where('claim_token', $token)
                ->where('status', 'sending')->lockForUpdate()->first(['attempts']);
            if ($row === null) {
                return 'stale';
            }
            $attempts = (int) $row->attempts + 1;
            $dead = $attempts >= self::MAX_ATTEMPTS;
            $backoff = min(self::MAX_BACKOFF_MINUTES, 2 ** ($attempts - 1));
            DB::table('messaging_outbox')->where('id', $id)->where('claim_token', $token)->update([
                'status' => $dead ? 'dead' : 'pending', 'attempts' => $attempts,
                'last_error' => $error === 'TRANSPORT_FAILED' ? $error : 'PRE_SEND_REJECTED',
                'available_at' => $dead ? null : now()->addMinutes($backoff),
                'claim_token' => null, 'updated_at' => now(),
            ]);
            return $dead ? 'dead' : 'retry';
        });
    }

    public function markUncertain(int $id, string $token): void
    {
        DB::table('messaging_outbox')->where('id', $id)->where('claim_token', $token)
            ->where('status', 'sending')->update([
                'status' => 'uncertain', 'last_error' => 'DELIVERY_UNKNOWN', 'updated_at' => now(),
            ]);
    }

    public function reclaimStale(int $minutes = 10): int
    {
        $cutoff = now()->subMinutes(max(1, $minutes));
        return DB::transaction(function () use ($cutoff): int {
            $pending = DB::table('messaging_outbox')->where('status', 'dispatched')
                ->where('updated_at', '<=', $cutoff)->update([
                    'status' => 'pending', 'claim_token' => null, 'updated_at' => now(),
                ]);
            $uncertain = DB::table('messaging_outbox')->where('status', 'sending')
                ->where('updated_at', '<=', $cutoff)->update([
                    'status' => 'uncertain', 'last_error' => 'DELIVERY_UNKNOWN', 'updated_at' => now(),
                ]);
            return $pending + $uncertain;
        });
    }
}
