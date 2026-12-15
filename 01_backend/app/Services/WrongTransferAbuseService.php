<?php
namespace App\Services;

use App\Models\User;
use App\Models\WrongTransferClaim;
use Illuminate\Support\Facades\DB;

/** Restrictions are scoped to automatic claim holds, never wallet confiscation. */
final class WrongTransferAbuseService
{
    public function current(int $id): array {
        $r = DB::table('wrong_transfer_abuse_accounts')->where('user_id', $id)->first();
        return ['state' => $r?->state ?? 'clear', 'reason' => $r?->reason, 'reviewed_at' => $r?->reviewed_at];
    }

    public function listing(): array {
        return DB::table('wrong_transfer_abuse_accounts')->whereIn('state', ['review', 'restricted'])
            ->select('wrong_transfer_abuse_accounts.*')->selectSub(WrongTransferClaim::query()
                ->select('transaction_id')->whereColumn('claimant_user_id', 'wrong_transfer_abuse_accounts.user_id')
                ->latest('id')->limit(1), 'transaction_id')->orderByDesc('updated_at')->limit(100)->get()->all();
    }

    // Caller holds claimant user lock. Count distinct transfers, not retries.
    public function assess(int $id, int $recipient, string $transactionId): array {
        $r = DB::table('wrong_transfer_abuse_accounts')->where('user_id', $id)->first();
        $base = WrongTransferClaim::where('claimant_user_id', $id)->where('transaction_id', '!=', $transactionId);
        if ($r?->reviewed_at) $base->where('created_at', '>', $r->reviewed_at);
        $day = (clone $base)->where('created_at', '>=', now()->subDay())->distinct()->count('transaction_id') + 1;
        $week = (clone $base)->where('created_at', '>=', now()->subDays(7))->distinct()->count('transaction_id') + 1;
        $pair = (clone $base)->where('recipient_user_id', $recipient)->where('created_at', '>=', now()->subDays(30))->distinct()->count('transaction_id') + 1;
        $state = $r?->state ?? 'clear';
        if ($state === 'clear' && ($week >= 3 || $pair >= 2)) {
            $state = 'review';
            $this->save($id, $state, 'تكرار مطالبات يستلزم المراجعة، وليس إثبات احتيال', null, $r?->reviewed_at);
            app(AuditService::class)->recordCritical([
                'actor_type' => 'system', 'subject_type' => 'user', 'subject_id' => (string) $id,
                'action' => 'WRONG_TRANSFER_ABUSE_REVIEW_REQUIRED', 'decision_code' => 'REVIEW',
                'severity' => 'notice', 'context' => ['day' => $day, 'week' => $week, 'pair' => $pair],
            ]);
        }
        return ['state' => $state, 'claims_24h' => $day, 'claims_7d' => $week,
            'same_pair_30d' => $pair, 'frequency_warning' => $day >= 2];
    }

    private function save(int $id, string $state, string $reason, ?string $ulid, $reviewed): void {
        $q = DB::table('wrong_transfer_abuse_accounts')->where('user_id', $id);
        $values = ['state' => $state, 'reason' => $reason, 'last_claim_ulid' => $ulid,
            'reviewed_at' => $reviewed, 'updated_at' => now()];
        if ($q->exists()) $q->update($values);
        else DB::table('wrong_transfer_abuse_accounts')->insert($values + ['user_id' => $id, 'created_at' => now()]);
    }

    public function review(WrongTransferClaim $claim, User $actor, string $decision, string $note): void {
        DB::transaction(function () use ($claim, $actor, $decision, $note) {
            $id = (int) $claim->claimant_user_id;
            User::whereKey($id)->lockForUpdate()->firstOrFail();
            $claim = WrongTransferClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            if (!$actor->fresh()?->hasPlatformPermission('platform.disputes.decide')
                || in_array((int) $actor->id, [$id, (int) $claim->recipient_user_id], true)
                || mb_strlen(trim($note)) < 15) throw new \DomainException('غير مصرح أو سبب غير كاف.');
            $current = $this->current($id);
            $state = match ($decision) {
                'clear' => 'clear',
                'review' => $current['state'] === 'restricted' ? 'restricted' : 'review',
                'confirmed_abuse' => 'review',
                default => throw new \DomainException('قرار غير معروف'),
            };
            if ($decision === 'confirmed_abuse') {
                $svc = app(WrongTransferRecoveryService::class);
                $evidence = $svc->evidence($claim);
                if ($claim->status !== WrongTransferClaim::REJECTED || !$evidence)
                    throw new \DomainException('يلزم رفض المطالبة بعد التحقيق وتوثيق الأدلة.');
                foreach ($evidence as $e) $svc->verifiedEvidence($claim, $e->reference);
                if (DB::table('wrong_transfer_abuse_findings')->where('claim_id', $claim->id)->exists())
                    throw new \DomainException('سبق تسجيل نتيجة هذه المطالبة.');
                DB::table('wrong_transfer_abuse_findings')->insert(['claim_id' => $claim->id, 'user_id' => $id,
                    'actor_id' => $actor->id, 'note' => $note, 'evidence_ids' => json_encode(array_map(fn ($e) => $e->id, $evidence)),
                    'created_at' => now()]);
                $count = DB::table('wrong_transfer_abuse_findings')->where('user_id', $id)
                    ->where('created_at', '>=', now()->subDays(90))->count();
                if ($count >= 2 || $current['state'] === 'restricted') $state = 'restricted';
            }
            $this->save($id, $state, $note, $claim->claim_ulid, now());
            app(AuditService::class)->recordCritical([
                'actor_type' => 'admin', 'actor_user_id' => $actor->id, 'subject_type' => 'user', 'subject_id' => (string) $id,
                'action' => 'WRONG_TRANSFER_ABUSE_REVIEW', 'decision_code' => strtoupper($state),
                'severity' => 'notice', 'context' => ['claim' => $claim->claim_ulid, 'decision' => $decision, 'note' => $note, 'previous' => $current],
            ]);
        }, 3);
    }
}
