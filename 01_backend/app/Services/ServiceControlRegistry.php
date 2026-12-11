<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/**
 * Canonical reader of the existing versioned intake policies.
 * Only explicitly wired services may be treated as operational controls.
 * Never use cached policy for financial admission.
 */
final class ServiceControlRegistry
{
    public const SAFE_PAYMENT = 'safe_payment';

    public function policyTableExists(): bool
    {
        return Schema::hasTable('control_center_policies');
    }

    public function policy(string $key, bool $lock = false): ?object
    {
        if ($lock && DB::transactionLevel() === 0) {
            throw new LogicException('SERVICE_CONTROL_LOCK_REQUIRES_TRANSACTION');
        }

        if (! $this->policyTableExists()) {
            return null;
        }

        $query = DB::table('control_center_policies')->where('feature_key', $key);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * Preserve the existing pre-migration compatibility behavior.
     * Once the table exists, missing/invalid policy fails closed.
     * Callers still enforce the existing feature, authorization and ledger guards.
     */
    public function safePaymentIntakeOpen(bool $lock = false): bool
    {
        if (! $this->policyTableExists()) {
            return true;
        }

        return $this->policy(self::SAFE_PAYMENT, $lock)?->mode === 'RUNNING';
    }
}
