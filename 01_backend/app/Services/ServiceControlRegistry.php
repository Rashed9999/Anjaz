<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Live admission authority for explicitly connected services.
 * Financial admission and administrative changes use the primary DB.
 * Lock order: feature flag, policy, then business/approval rows.
 * Financial readers share locks; policy changes require exclusive locks.
 */
final class ServiceControlRegistry
{
    public const SAFE_PAYMENT = 'safe_payment';
    public const NONE = 'none';
    public const SHARED = 'shared';
    public const EXCLUSIVE = 'exclusive';

    private function withLock(Builder $query, string $lockMode): Builder
    {
        if (! in_array($lockMode, [self::NONE, self::SHARED, self::EXCLUSIVE], true)) {
            throw new InvalidArgumentException('SERVICE_CONTROL_INVALID_LOCK_MODE');
        }
        if ($lockMode !== self::NONE && DB::transactionLevel() === 0) {
            throw new LogicException('SERVICE_CONTROL_LOCK_REQUIRES_TRANSACTION');
        }

        $query->useWritePdo();

        return match ($lockMode) {
            self::SHARED => $query->sharedLock(),
            self::EXCLUSIVE => $query->lockForUpdate(),
            default => $query,
        };
    }

    public function policy(string $key, string $lockMode = self::NONE): ?object
    {
        return $this->withLock(
            DB::table('control_center_policies')->where('feature_key', $key),
            $lockMode,
        )->first();
    }

    /**
     * A missing or disabled flag, missing/invalid policy, or DB failure never
     * authorizes intake. Existing payment lifecycle is governed separately.
     * Never query schema metadata or fall back to open on the money path.
     */
    public function safePaymentAdmissionDenial(string $lockMode = self::NONE): ?string
    {
        $flag = $this->withLock(
            DB::table('feature_flags')->where('key', self::SAFE_PAYMENT),
            $lockMode,
        )->first(['enabled']);

        if (! $flag || ! (bool) $flag->enabled) {
            return 'FEATURE_UNDER_MAINTENANCE';
        }

        return $this->policy(self::SAFE_PAYMENT, $lockMode)?->mode === 'RUNNING'
            ? null
            : 'FEATURE_INTAKE_PAUSED';
    }

    public function safePaymentIntakeOpen(string $lockMode = self::NONE): bool
    {
        return $this->safePaymentAdmissionDenial($lockMode) === null;
    }

    /** Reject an absent or invalid legacy intake policy at the admin boundary. */
    public function requireIntakePolicy(string $key, string $lockMode = self::EXCLUSIVE): object
    {
        $policy = $this->policy($key, $lockMode);
        if (! $policy || ! in_array($policy->mode, ['RUNNING', 'PAUSE_NEW'], true)) {
            throw new \DomainException('CONTROL_POLICY_NOT_READY');
        }
        return $policy;
    }
}
