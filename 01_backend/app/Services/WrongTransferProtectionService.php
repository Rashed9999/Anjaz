<?php
namespace App\Services;

use App\Models\User;
use App\Models\WrongTransferClaim;
use Illuminate\Support\Facades\DB;

/** No future balance seizure by default, including pre-existing receivables. */
final class WrongTransferProtectionService
{
    private function row(WrongTransferClaim $claim) {
        return DB::table('wrong_transfer_protections')->where('claim_id', $claim->id);
    }

    public function snapshot(WrongTransferClaim $claim): array {
        $r = $this->row($claim)->first();
        return ['state' => $r?->state ?? 'paused', 'pending' => (bool) ($r?->pending ?? false),
            'objection' => $r?->objection, 'daily_cap' => (string) ($r?->daily_cap ?? '0'),
            'protected_floor' => (string) ($r?->protected_floor ?? '0'),
            'authorized_at' => $r?->authorized_at, 'revision' => $r?->updated_at];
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
            if (!app(WrongTransferRecoveryService::class)->evidence($c)) throw new \DomainException('سجل أدلة التحقيق أولاً.');
            return ['pending' => false, 'state' => 'paused', 'authorized_at' => null];
        }, true);
    }

    public function pause(WrongTransferClaim $claim, User $actor, string $note, bool $admin = false): void {
        $this->change($claim, $actor, 'collection_paused', $note, fn () => ['state' => 'paused', 'authorized_at' => null], $admin);
    }

    public function authorize(WrongTransferClaim $claim, User $actor, string $cap, string $floor, string $expectedDue): void {
        $cap = MoneyService::normalize($cap); $floor = MoneyService::normalize($floor);
        $this->change($claim, $actor, 'collection_authorized', 'تفويض المستلم المحدود القابل للإلغاء', function ($c, $r) use ($cap, $floor, $expectedDue) {
            if ($c->status !== WrongTransferClaim::RECOVERED || ($r?->pending ?? false)
                || !MoneyService::isPositive($cap) || !MoneyService::isPositive($floor)
                || !MoneyService::eq($c->outstanding(), $expectedDue) || !MoneyService::isPositive($c->outstanding())) {
                throw new \DomainException('لا يمكن تفويض التحصيل بهذه الشروط.');
            }
            return ['state' => 'authorized', 'daily_cap' => $cap, 'protected_floor' => $floor, 'authorized_at' => now()];
        });
    }

    // Called under the claim and wallet locks in the financial transaction.
    public function collectible(WrongTransferClaim $claim, string $available, string $due): string {
        $r = $this->row($claim)->first();
        if (!$r || $r->state !== 'authorized' || $r->pending || !$r->authorized_at) return '0.0000';
        $today = now()->toDateString();
        $spent = $r->collection_day === $today ? (string) $r->collected_today : '0';
        $limit = MoneyService::sub($r->daily_cap, $spent);
        $free = MoneyService::sub($available, $r->protected_floor);
        if (!MoneyService::isPositive($limit) || !MoneyService::isPositive($free)) return '0.0000';
        $take = $due;
        foreach ([$limit, $free] as $max) if (MoneyService::compare($take, $max) > 0) $take = $max;
        return $take;
    }

    public function recordCollection(WrongTransferClaim $claim, string $amount): void {
        $r = $this->row($claim)->first();
        $today = now()->toDateString();
        $this->row($claim)->update(['collection_day' => $today,
            'collected_today' => MoneyService::add($r->collection_day === $today ? $r->collected_today : '0', $amount),
            'updated_at' => now()]);
    }
}
