<?php

namespace App\Services\Messaging\Outbox;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * AMIAL-MSG-OUTBOX-002 — **السحبُ بالأولوية، والفشلُ بتباعدٍ أسّي.**
 *
 * لا يُرسل المستهلك رسالةً لم تُسحب له (claim) داخل معاملة، فلا يعمل
 * عاملان على الرسالة نفسها. والفشل يعيد الجدولة بتباعدٍ متضاعف حتى حدٍّ
 * ثم يُعلن `dead` بدل أن يدور إلى الأبد.
 */
final class OutboxDispatcher
{
    public const MAX_ATTEMPTS = 5;
    public const MAX_BACKOFF_MINUTES = 60;

    /** @return Collection<int,object> */
    public function claim(int $limit = 50): Collection
    {
        return DB::transaction(function () use ($limit): Collection {
            $rows = DB::table('messaging_outbox')
                ->where('status', 'pending')
                ->where(function ($q): void {
                    $q->whereNull('available_at')->orWhere('available_at', '<=', now());
                })
                ->orderBy('priority')->orderBy('id')
                ->limit($limit)
                ->lockForUpdate()
                ->get();

            if ($rows->isNotEmpty()) {
                DB::table('messaging_outbox')->whereIn('id', $rows->pluck('id'))->update([
                    'status' => 'dispatched',
                    'updated_at' => now(),
                ]);
            }

            return $rows;
        });
    }

    public function markSent(int $id): void
    {
        DB::table('messaging_outbox')->where('id', $id)->update([
            'status' => 'sent',
            'sent_at' => now(),
            'last_error' => null,
            'updated_at' => now(),
        ]);
    }

    /** يعيد الجدولة بتباعدٍ أسّي، أو يُعلنها ميتة بعد الحدّ. */
    public function markFailed(int $id, string $error): string
    {
        $row = DB::table('messaging_outbox')->where('id', $id)->first(['attempts']);
        $attempts = (int) ($row->attempts ?? 0) + 1;
        $dead = $attempts >= self::MAX_ATTEMPTS;

        $backoff = min(self::MAX_BACKOFF_MINUTES, 2 ** ($attempts - 1));

        DB::table('messaging_outbox')->where('id', $id)->update([
            'status' => $dead ? 'dead' : 'pending',
            'attempts' => $attempts,
            'last_error' => mb_substr($error, 0, 255),
            'available_at' => $dead ? null : now()->addMinutes($backoff),
            'updated_at' => now(),
        ]);

        return $dead ? 'dead' : 'retry';
    }

    /**
     * AMIAL-MSG-OUTBOX-005 — **لا رسالةَ تعلق أبداً في `dispatched`.**
     *
     * لو مات العامل بعد السحب وقبل الإثبات، بقيت الرسالة `dispatched` إلى
     * الأبد ولا يعيد أحد محاولتها. تُعاد إلى `pending` بعد مهلة.
     */
    public function reclaimStale(int $minutes = 10): int
    {
        return DB::table('messaging_outbox')
            ->where('status', 'dispatched')
            ->where('updated_at', '<=', now()->subMinutes(max(1, $minutes)))
            ->update(['status' => 'pending', 'updated_at' => now()]);
    }
}
