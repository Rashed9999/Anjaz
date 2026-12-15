<?php

namespace App\Services;

/**
 * Explicit solo-owner decision policy. Classification is not authorization.
 * Guarded actions require their dedicated, action-bound proof handlers; they
 * are never opened by the generic direct-action path.
 * Hard invariants cannot be waived by this registry or by an owner credential.
 */
final class OwnerActionPolicy
{
    public const OWNER_DIRECT = 'direct';
    public const OWNER_GUARDED = 'guarded';
    public const HARD_INVARIANT = 'hard_invariant';

    /** Guarded financial approvals may be owner-decided only through a dedicated action-bound step-up proof in solo mode. */
    public const GUARDED_SOLO_APPROVALS = ['profit_distribution', 'profit_distribution_paid'];

    public static function supportsGuardedSoloApproval(string $actionType): bool
    {
        return in_array($actionType, self::GUARDED_SOLO_APPROVALS, true);
    }

    public const APPROVAL_LEVELS = [
        'unfreeze_wallet' => self::OWNER_DIRECT,
        'reset_pin' => self::OWNER_DIRECT,
        'close_customer' => self::OWNER_DIRECT,
        'clear_security_hold' => self::OWNER_GUARDED,
        'treasury_issuance' => self::OWNER_GUARDED,
        'profit_distribution' => self::OWNER_GUARDED,
        'profit_distribution_paid' => self::OWNER_GUARDED,
        'mark_customer_deceased' => self::HARD_INVARIANT,
        'vault_legal_hold_place' => self::HARD_INVARIANT,
        'vault_legal_hold_release' => self::HARD_INVARIANT,
        'vault_export' => self::HARD_INVARIANT,
    ];

    // Documentary decisions only; never an authorization for the domain action.
    public const REVIEW_AREAS = [
        'delivery', 'access', 'limits', 'coverage', 'period', 'charities',
        'switches', 'security', 'identity', 'pricing', 'trace', 'integrity',
        'oversight', 'archive', 'leadership',
    ];

    public static function level(string $action): ?string
    {
        if ($action === OwnerGovernanceService::CHANGE) return self::OWNER_DIRECT;
        if ($action === 'profit.distribution.owner') return self::OWNER_GUARDED;
        if (in_array($action, ['treasury.issue.funded', 'wrong_transfer.resolve.claim', 'charity.payout.settlement'], true)) return self::OWNER_GUARDED;
        // سياسةُ توزيع الأرباح قرارٌ ماليّ: مالكٌ بإثباتٍ مرتبطٍ بالطلب.
        if ($action === 'profit.settings.update') return self::OWNER_DIRECT;
        $parts = explode('.', $action);
        if (count($parts) !== 3) {
            return null;
        }
        [$domain, $operation, $subject] = $parts;
        if ($domain === 'approval' && array_key_exists($subject, self::APPROVAL_LEVELS)) {
            return match ($operation) {
                'approve' => self::APPROVAL_LEVELS[$subject],
                // Rejecting a pending request never grants the requested authority.
                'reject' => self::OWNER_DIRECT,
                default => null,
            };
        }
        if ($domain === 'review' && in_array($operation, ['approve', 'reject', 'cancel', 'close'], true)
            && in_array($subject, self::REVIEW_AREAS, true)) {
            return self::OWNER_DIRECT;
        }
        if ($domain === 'charity' && in_array($operation.'.'.$subject, [
            'verify.organization', 'approve.campaign', 'edit.campaign', 'reject.campaign', 'reopen.campaign',
            'cancel.campaign', 'close.campaign', 'archive.campaign',
        ], true)) {
            return self::OWNER_DIRECT;
        }
        // Rejecting a legacy profile request does not change the account or approve KYC.
        if ($domain === 'operation' && array_key_exists($subject, OperationControl::LABELS)) {
            // A solo owner may approve or reject operational-policy proposals
            // only through the action-bound TOTP proof enforced by the controller
            // and revalidated against the locked proposal in OperationControl.
            return match ($operation) {
                'approve', 'reject' => self::OWNER_DIRECT,
                default => null,
            };
        }
        if ($action === 'profile.reject.change') return self::OWNER_DIRECT;
        if ($action === 'profile.approve.change') return self::OWNER_GUARDED;
        // Removing a device block does not grant trust or a session.
        if ($action === 'security.unblock.device') {
            return self::OWNER_DIRECT;
        }
        // The admission registry is authoritative for connected service keys.
        // A new mode is not implicitly authorized: these four are explicit.
        if ($domain === 'service' && in_array($subject, ServiceControlRegistry::CONNECTED_KEYS, true)
            && in_array($operation, ['running', 'pause_new', 'maintenance', 'emergency_lock', 'cancel', 'approve', 'reject'], true)) {
            return self::OWNER_DIRECT;
        }
        return null;
    }

    public static function permission(string $action): string
    {
        self::assertSolo($action);
        return match (true) {
            str_starts_with($action, 'service.'), $action === OwnerGovernanceService::CHANGE => 'platform.settings.update',
            $action === 'profit.settings.update' => 'platform.treasury.issue',
            $action === 'security.unblock.device' => 'platform.customers.sessions',
            default => 'platform.approvals.decide',
        };
    }

    public static function permitsSolo(string $action): bool
    {
        return self::level($action) === self::OWNER_DIRECT;
    }

    public static function assertSolo(string $action): void
    {
        if (!self::permitsSolo($action)) {
            throw new \DomainException('INDEPENDENT_APPROVAL_REQUIRED');
        }
    }

    /** Preserve the existing support API contract. */
    public static function legacyApprovalPolicy(): array
    {
        return array_map(static fn (string $level) => $level === self::OWNER_DIRECT ? 'direct' : 'independent', self::APPROVAL_LEVELS);
    }
}
