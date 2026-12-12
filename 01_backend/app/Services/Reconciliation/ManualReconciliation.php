<?php

namespace App\Services\Reconciliation;

use App\Services\AuditService;
use Illuminate\Support\Facades\DB;

final class ManualReconciliation
{
    public const LOCK = 'amial:manual-reconciliation';

    public function __construct(
        private readonly ReconciliationService $service,
        private readonly AuditService $audit,
    ) {}

    /** A null result indicates another manual check owns the lock. */
    public function run(int $actorId, string $scope, string $reason): ?array
    {
        abort_unless(in_array($scope, ['wallets', 'full'], true), 422);
        abort_unless(\Illuminate\Support\Facades\Schema::hasTable('reconciliation_cases'), 503);
        $lock = \Illuminate\Support\Facades\Cache::lock(self::LOCK, 1800);
        if (!$lock->get()) {
            return null;
        }

        try {
            // Manual checks never refresh the nightly scheduler's freshness timestamp.
            return DB::transaction(function () use ($actorId, $scope, $reason) {
                $full = $scope === 'full';
                $result = $full ? $this->service->run() : ['wallets' => $this->service->wallets()];
                $summary = [
                    'checked' => $result['wallets']['checked'],
                    'diverged' => $result['wallets']['diverged'],
                    'status' => $result['status'] ?? ($result['wallets']['diverged'] ? 'diverged' : 'clean'),
                ];
                $this->audit->recordCritical([
                    'actor_type' => 'admin',
                    'actor_user_id' => $actorId,
                    'subject_type' => 'reconciliation',
                    'subject_id' => $scope,
                    'action' => 'MANUAL_RECONCILIATION',
                    'decision_code' => strtoupper($summary['status']),
                    'reason' => $reason,
                    'severity' => 'warning',
                    'context' => $summary,
                ]);

                return $summary;
            });
        } finally {
            $lock->release();
        }
    }
}
