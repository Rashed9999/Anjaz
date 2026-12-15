<?php
namespace App\Services;

use App\Models\User;
use App\Models\WrongTransferClaim;
use Illuminate\Support\Facades\DB;

/** No future balance seizure by default, including pre-existing receivables. */
final class WrongTransferProtectionService
{
    // No environment or owner override: consent alone does not prove eligible funds.
    public const COLLECTION_BLOCKER = 'FUNDING_PROVENANCE_AND_LEGAL_BASIS_REQUIRED';

    private function row(WrongTransferClaim $claim) {
        return DB::table('wrong_transfer_protections')->where('claim_id', $claim->id);
    }

    public function snapshot(WrongTransferClaim $claim): array {
        $r = $this->row($claim)->first();
        return ['state' => 'paused', 'automatic_collection_available' => false,
            'collection_blocker' => self::COLLECTION_BLOCKER,
            'legacy_authorization' => $r?->state === 'authorized', 'pending' => (bool) ($r?->pending ?? false),
            'objection' => $r?->objection, 'daily_cap' => (string) ($r?->daily_cap ?? '0'),
            'protected_floor' => (string) ($r?->protected_floor ?? '0'),
            'authorized_at' => null, 'revision' => $r?->updated_at];
    }

    public function assertNoPendingObjection(WrongTransferClaim $claim): void {
        if ($this->snapshot($claim)['pending']) throw new \DomainException('يجب مراجعة الاعتراض قبل اعتماد الاسترداد.');
    }

    private function change(WrongTransferClaim $claim, User $actor, string $event, string $note, callable $values, bool $admin = false): void {
        DB::transaction(function () use ($claim, $actor, $event, $note, $values, $admin) {
            $claim = WrongTransferClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            $actor = $actor->fresh();
            if (!$actor || ($admin ? (!$actor->hasPlatformPermission('platform.disputes.decide')
                || in_array((int) $actor->id, [(int) $claim->claimant_user_id, (int) $claim->recipient_user_id], true))
                : (int) $actor->id !== (int) $claim->recipient_user_id)) throw new \DomainException('غير مصرح.');
            $r = $this->row($claim)->first();
            $changes = $values($claim, $r);
            if ($r) $this->row($claim)->update($changes + ['updated_at' => now()]);
            else DB::table('wrong_transfer_protections')->insert($changes + ['claim_id' => $claim->id, 'created_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->recordCritical([
                'actor_type' => $admin ? 'admin' : 'user', 'actor_user_id' => $actor->id,
                'subject_type' => 'wrong_transfer_claim', 'subject_id' => $claim->claim_ulid,
                'action' => 'WRONG_TRANSFER_'.strtoupper($event), 'decision_code' => 'RECORDED',
                'severity' => 'notice', 'context' => ['note' => $note, 'changes' => $changes],
            ]);
            app(WrongTransferNoticeService::class)->both($claim, $event, '0');
        }, 3);
    }

    public function object(WrongTransferClaim $claim, User $actor, string $reason): void {
        $this->change($claim, $actor, 'objection', $reason, function ($c, $r) use ($reason) {
            if (!in_array($c->status, [...WrongTransferClaim::LIVE, WrongTransferClaim::RECOVERED], true)
                || ($r?->pending ?? false)) throw new \DomainException('لا يمكن فتح اعتراض مكرر أو على مطالبة مغلقة.');
            return ['pending' => true, 'objection' => $reason, 'state' => 'paused', 'authorized_at' => null];
        });
    }

    public function review(WrongTransferClaim $claim, User $actor, string $note): void {
        $this->change($claim, $actor, 'objection_reviewed', $note, function ($c, $r) {
            if (!$r?->pending) throw new \DomainException('لا يوجد اعتراض معلق.');
            $recovery = app(WrongTransferRecoveryService::class);
            $evidence = $recovery->evidence($c);
            if (!$evidence) throw new \DomainException('سجل أدلة التحقيق أولاً.');
            foreach ($evidence as $row) $recovery->verifiedEvidence($c, $row->reference);
            return ['pending' => false, 'state' => 'paused', 'authorized_at' => null];
        }, true);
    }

    public function pause(WrongTransferClaim $claim, User $actor, string $note, bool $admin = false): void {
        $this->change($claim, $actor, 'collection_paused', $note, fn () => ['state' => 'paused', 'authorized_at' => null], $admin);
    }

    /** No legacy or new consent can enable unclassified balance deductions. */
    public function authorize(WrongTransferClaim $claim, User $actor, string $cap, string $floor, string $expectedDue): void
    {
        throw new \DomainException(self::COLLECTION_BLOCKER);
    }

    public function collectible(WrongTransferClaim $claim, string $available, string $due): string
    {
        return '0.0000';
    }

    public function recordCollection(WrongTransferClaim $claim, string $amount): void
    {
        throw new \DomainException(self::COLLECTION_BLOCKER);
    }
}
