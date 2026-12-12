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
    public const SEND_MONEY = 'send_money';
    public const CASH_OUT = 'cash_out';
    public const CASH_IN = 'cash_in';
    public const PAYMENT_REQUESTS = 'payment_requests';
    public const FAMILY_FUND = 'family_fund';
    public const DONATIONS = 'donations';
    public const BILL_PAY = 'bill_pay';
    public const WHATSAPP_BOT = 'whatsapp_bot';

    public const CONNECTED_KEYS = [
        self::SAFE_PAYMENT,
        self::SEND_MONEY,
        self::CASH_OUT,
        self::CASH_IN,
        self::PAYMENT_REQUESTS,
        self::FAMILY_FUND,
        self::DONATIONS,
        self::BILL_PAY,
        self::WHATSAPP_BOT,
    ];

    public const MODE_RUNNING = 'RUNNING';
    public const MODE_PAUSE_NEW = 'PAUSE_NEW';
    public const MODE_MAINTENANCE = 'MAINTENANCE';
    public const MODE_EMERGENCY_LOCK = 'EMERGENCY_LOCK';

    public const VALID_MODES = [
        self::MODE_RUNNING,
        self::MODE_PAUSE_NEW,
        self::MODE_MAINTENANCE,
        self::MODE_EMERGENCY_LOCK,
    ];

    public const NONE = 'none';
    public const SHARED = 'shared';
    public const EXCLUSIVE = 'exclusive';

    public static function normalizeMode(string $mode): string
    {
        $upper = strtoupper(trim($mode));

        return match ($upper) {
            'RUNNING', 'ENABLED' => self::MODE_RUNNING,
            'PAUSE_NEW', 'DRAIN_ONLY' => self::MODE_PAUSE_NEW,
            'MAINTENANCE' => self::MODE_MAINTENANCE,
            'EMERGENCY_LOCK' => self::MODE_EMERGENCY_LOCK,
            default => throw new InvalidArgumentException('SERVICE_CONTROL_INVALID_MODE'),
        };
    }

    public function isConnectedKey(string $key): bool
    {
        return in_array($key, self::CONNECTED_KEYS, true);
    }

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
     * Unified fail-closed intake admission check for any connected service.
     * A missing or disabled flag, missing/invalid policy, or DB failure never
     * authorizes new intake. Existing held-fund lifecycle is governed separately.
     */
    public function admissionDenial(string $featureKey, string $lockMode = self::NONE): ?string
    {
        $flag = $this->withLock(
            DB::table('feature_flags')->where('key', $featureKey),
            $lockMode,
        )->first(['enabled']);

        if (! $flag || ! (bool) $flag->enabled) {
            return 'FEATURE_UNDER_MAINTENANCE';
        }

        $policy = $this->policy($featureKey, $lockMode);
        if (! $policy || ! in_array($policy->mode, self::VALID_MODES, true)) {
            return 'FEATURE_INTAKE_PAUSED';
        }

        return match ($policy->mode) {
            self::MODE_RUNNING => null,
            self::MODE_PAUSE_NEW => 'FEATURE_INTAKE_PAUSED',
            self::MODE_MAINTENANCE => 'FEATURE_UNDER_MAINTENANCE',
            self::MODE_EMERGENCY_LOCK => 'FEATURE_EMERGENCY_LOCKED',
            default => 'FEATURE_INTAKE_PAUSED',
        };
    }

    public function assertAdmissionOpen(string $featureKey, string $lockMode = self::SHARED): void
    {
        try {
            $denial = $this->admissionDenial($featureKey, $lockMode);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Service admission guard unavailable', [
                'feature' => $featureKey,
                'exception' => get_class($e),
            ]);
            throw new \DomainException('FEATURE_GUARD_UNAVAILABLE', 0, $e);
        }

        if ($denial !== null) {
            throw new \DomainException($denial);
        }
    }

    public function intakeOpen(string $featureKey, string $lockMode = self::NONE): bool
    {
        return $this->admissionDenial($featureKey, $lockMode) === null;
    }

    public function safePaymentAdmissionDenial(string $lockMode = self::NONE): ?string
    {
        return $this->admissionDenial(self::SAFE_PAYMENT, $lockMode);
    }

    public function safePaymentIntakeOpen(string $lockMode = self::NONE): bool
    {
        return $this->safePaymentAdmissionDenial($lockMode) === null;
    }

    /** Reject an absent or invalid intake policy at the admin boundary. */
    public function requireIntakePolicy(string $key, string $lockMode = self::EXCLUSIVE): object
    {
        $policy = $this->policy($key, $lockMode);
        if (! $policy || ! in_array($policy->mode, self::VALID_MODES, true)) {
            throw new \DomainException('CONTROL_POLICY_NOT_READY');
        }

        return $policy;
    }
}
