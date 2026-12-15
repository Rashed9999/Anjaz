<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OperationControl
{
    public const LABELS = [
        'issuance' => 'إصدار الخزينة بالريال',
        'source' => 'مصدر تمويل',
        'withdraw' => 'استقبال كل طلبات السحب',
        'method' => 'وسيلة سحب',
        'deposit' => 'إيداع وكيل',
        'cashout' => 'سحب وكيل',
        'partner' => 'تسويات شريك',
        'agent' => 'تسويات وكيل',
        'contribute' => 'الإيداع في الصندوق',
        'disburse' => 'السحب من الصندوق',
        'transfer' => 'تحويل معلّق تحت مراجعة الامتثال',
        'fund_tx' => 'طلب صرف من صندوق',
        'escrow' => 'حجز نزاع الدفع الآمن',
        'payout' => 'تعليق تنفيذ طلب سحب',
    ];

    public static function row(string $scope): object
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Control changes require a transaction');
        }
        DB::table('operation_controls')->insertOrIgnore(['scope' => $scope, 'created_at' => now()]);
        return DB::table('operation_controls')->where('scope', $scope)->lockForUpdate()->firstOrFail();
    }

    public static function read(string $scope): array
    {
        $query = DB::table('operation_controls')->useWritePdo()->where('scope', $scope);
        $value = DB::transactionLevel() ? $query->sharedLock()->value('settings') : $query->value('settings');
        return json_decode($value ?? '{}', true, 512, JSON_THROW_ON_ERROR);
    }

    public static function check(string $scope, ?string $amount = null): array
    {
        $rule = self::read($scope);
        $blocked = $rule['paused'] ?? false;
        if (isset($rule['until'])) {
            $blocked = $blocked && today()->toDateString() <= $rule['until'];
        }
        if ($blocked) {
            throw ValidationException::withMessages(['operation' => 'العملية معلّقة بقرار إداري. راجع مسؤول المتابعة.']);
        }
        if (isset($rule['opens'], $rule['closes'])) {
            $time = now()->format('H:i');
            [$start, $end] = [$rule['opens'], $rule['closes']];
            if ($start < $end ? ($time < $start || $time >= $end) : ($time < $start && $time >= $end)) {
                throw ValidationException::withMessages(['operation' => 'الطلب خارج ساعات العمل المسموحة.']);
            }
        }
        if ($amount !== null && isset($rule['cap']) && bccomp($amount, $rule['cap'], 4) > 0) {
            throw ValidationException::withMessages(['operation' => 'المبلغ يتجاوز سقف العملية المعتمد.']);
        }

        return $rule;
    }

    public static function withdraw(string $method, string $amount): void
    {
        self::check('withdraw:all', $amount);
        self::check('method:'.$method, $amount);
    }

    public static function treasury(string $source, string $amount): void
    {
        $limits = self::check('issuance:YER', $amount);
        self::check('source:'.$source, $amount);
        if (isset($limits['daily'])) {
            $issued = DB::table('ledger_journal_entries')->useWritePdo()
                ->where('source_type', 'treasury_issuance')->where('currency', 'YER')
                ->where('posted_at', '>=', today())->sum('total_amount');
            if (bccomp(bcadd((string) $issued, $amount, 4), $limits['daily'], 4) > 0) {
                throw ValidationException::withMessages(['operation' => 'تجاوز سقف الإصدار اليومي.']);
            }
        }
    }

    public static function decisionSubject(string $scope, object $row): array
    {
        return ['scope'=>$scope,'revision'=>(int)$row->revision,'maker'=>(int)$row->maker,
            'settings'=>$row->settings,'proposal'=>$row->proposal];
    }

    public static function change(string $scope, User $actor, int $revision, string $action, string $reason, array $values = [], ?string $ownerProof = null): void
    {
        DB::transaction(function () use ($scope, $actor, $revision, $action, $reason, $values, $ownerProof) {
            $row = self::row($scope);
            if ((int) $row->revision !== $revision) {
                throw ValidationException::withMessages(['revision' => 'تغيّرت السياسة. حدّث الصفحة.']);
            }
            $before = json_decode($row->settings ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            $changes = ['revision' => $revision + 1, 'updated_at' => now(), 'reason' => $reason,
                'proposal' => null, 'maker' => null];
            if ($action === 'pause') {
                $changes['settings'] = json_encode(['paused' => true] + $values + array_diff_key($before, ['until'=>1]), JSON_THROW_ON_ERROR);
            } elseif ($action === 'propose') {
                if ($row->proposal !== null) {
                    throw ValidationException::withMessages(['proposal' => 'هناك مقترح ينتظر المراجعة.']);
                }
                $changes['proposal'] = json_encode($values, JSON_THROW_ON_ERROR);
                $changes['maker'] = $actor->id;
            } else {
                abort_unless(in_array($action, ['approve','reject'], true) && $row->proposal !== null, 422);
                if ($ownerProof !== null) {
                    abort_unless(in_array($action, ['approve', 'reject'], true), 403);
                    $kind = explode(':', $scope, 2)[0];
                    app(OwnerDirectiveService::class)->assertActionCurrent($actor, 'operation.'.$action.'.'.$kind,
                        $reason, self::decisionSubject($scope, $row), $ownerProof);
                } else {
                    abort_if((int) $row->maker === (int) $actor->id, 403);
                }
                abort_unless($actor->hasPlatformPermission('platform.approvals.decide'), 403);
                if ($action === 'approve') {
                    $changes['settings'] = $row->proposal;
                }
            }
            DB::table('operation_controls')->where('scope', $scope)->update($changes);
            app(AuditService::class)->recordCritical([
                'actor_type'=>'admin', 'actor_user_id'=>$actor->id, 'subject_type'=>'operation_control',
                'subject_id'=>$scope, 'action'=>'OPERATION_POLICY', 'decision_code'=>strtoupper($action),
                'severity'=>'critical', 'reason'=>$reason,
                'context'=>['before'=>$before, 'after'=>json_decode($changes['settings'] ?? $row->settings ?? '{}', true),
                    'execution_mode'=>$ownerProof !== null ? 'owner_direct' : 'standard',
                    'maker'=>$row->maker, 'proposal'=>$changes['proposal'] ?? $row->proposal, 'revision'=>$revision + 1],
            ]);
        }, 3);
    }
}
