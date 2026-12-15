<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Server-configured owner step-up. Never accepts ownership from request data. */
final class OwnerDirectiveService
{
    public function verify(User $actor, string $permission, string $code, string $reason): string
    {
        $owner = $actor->fresh();
        if (!$owner || !$owner->isPlatformOwner() || !$owner->hasPlatformPermission($permission)) {
            throw new DomainException('OWNER_FORBIDDEN');
        }
        if (mb_strlen(trim($reason)) < 10 || mb_strlen($reason) > ($permission === 'platform.settings.update' ? 1000 : 500)) {
            throw new DomainException('OWNER_REASON_REQUIRED');
        }
        $code = strtoupper(trim($code));
        $validCodeShape = preg_match('/^(?:[0-9]{6}|[A-F0-9]{4}-[A-F0-9]{4})$/D', $code) === 1;
        if (!$owner->two_factor_enabled || !$owner->two_factor_confirmed_at
            || !$owner->two_factor_secret || !$validCodeShape) {
            throw new DomainException('OWNER_CODE_INVALID');
        }
        try {
            $valid = app(TwoFactorAuthService::class)->verify($owner, $code);
        } catch (\RuntimeException $e) {
            throw new DomainException('OWNER_VERIFY_UNAVAILABLE', 0, $e);
        }
        if (!$valid) throw new DomainException('OWNER_CODE_INVALID');
        return hash('sha256', (string) $owner->two_factor_secret);
    }

    /**
     * Request-local proof bound to a registered action, actor, reason and exact
     * server-selected subject snapshot. Never expose or persist this proof.
     */
    public function verifyAction(User $actor, string $action, string $code, string $reason, array $subject): string
    {
        OwnerActionPolicy::assertSolo($action);
        $revision = app(OwnerGovernanceService::class)->assertDirective($action);
        $fingerprint = $this->verify($actor, OwnerActionPolicy::permission($action), $code, $reason);
        return $this->actionProof($fingerprint, $actor, $action, $reason, $subject, $revision);
    }

    /** Recheck against the locked subject and current owner inside the transaction. */
    public function assertActionCurrent(User $actor, string $action, string $reason, array $subject, string $proof): void
    {
        OwnerActionPolicy::assertSolo($action);
        if (DB::transactionLevel() === 0) {
            throw new DomainException('OWNER_FORBIDDEN');
        }
        $owner = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
        $fingerprint = $this->currentFingerprint($owner, OwnerActionPolicy::permission($action));
        $revision = app(OwnerGovernanceService::class)->assertDirective($action, true);
        if (!hash_equals($this->actionProof($fingerprint, $actor, $action, $reason, $subject, $revision), $proof)) {
            throw new DomainException('OWNER_FORBIDDEN');
        }
    }

    // Dedicated guarded proof. Never usable by the general direct-action API.
    public function verifyFundedIssuance(User $actor, string $code, string $reason, array $subject): string
    {
        $action = 'treasury.issue.funded';
        $revision = app(OwnerGovernanceService::class)->assertDirective($action);
        $fingerprint = $this->verify($actor,'platform.treasury.issue',$code,$reason);
        return $this->actionProof($fingerprint,$actor,$action,$reason,$subject,$revision);
    }

    public function assertFundedIssuanceCurrent(User $actor, string $reason, array $subject, string $proof): void
    {
        if (DB::transactionLevel() === 0) throw new DomainException('OWNER_FORBIDDEN');
        $owner = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
        $fingerprint = $this->currentFingerprint($owner,'platform.treasury.issue');
        $revision = app(OwnerGovernanceService::class)->assertDirective('treasury.issue.funded',true);
        if (!hash_equals($this->actionProof($fingerprint,$actor,'treasury.issue.funded',$reason,$subject,$revision),$proof)) {
            throw new DomainException('OWNER_FORBIDDEN');
        }
    }

    public function verifyCharityPayout(User $actor, string $code, string $reason, array $subject): string
    {
        $action = 'charity.payout.settlement';
        $revision = app(OwnerGovernanceService::class)->assertDirective($action);
        $fingerprint = $this->verify($actor,'platform.money.move',$code,$reason);
        return $this->actionProof($fingerprint,$actor,$action,$reason,$subject,$revision);
    }

    public function assertCharityPayoutCurrent(User $actor, string $reason, array $subject, string $proof): void
    {
        if (DB::transactionLevel() === 0) throw new DomainException('OWNER_FORBIDDEN');
        $owner = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
        $fingerprint = $this->currentFingerprint($owner,'platform.money.move');
        $revision = app(OwnerGovernanceService::class)->assertDirective('charity.payout.settlement',true);
        if (!hash_equals($this->actionProof($fingerprint,$actor,'charity.payout.settlement',$reason,$subject,$revision),$proof)) {
            throw new DomainException('OWNER_FORBIDDEN');
        }
    }

    /**
     * Dedicated guarded proof for the two platform-profit approval actions.
     * It is not accepted by generic direct-action endpoints.
     */
    public function verifyProfitDistributionApproval(User $actor, ApprovalRequest $request, string $code, string $reason): string
    {
        $this->assertProfitDistributionRequest($request);
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) {
            throw new DomainException('OWNER_REASON_REQUIRED');
        }
        $revision = app(OwnerGovernanceService::class)->assertDirective('profit.distribution.owner');
        $fingerprint = $this->verify($actor, 'platform.treasury.issue', $code, $reason);

        return $this->actionProof(
            $fingerprint,
            $actor,
            'profit.distribution.owner',
            $reason,
            $this->profitDistributionSubject($request),
            $revision
        );
    }

    /**
     * Lock the owner and solo-governance revision before locking the approval
     * row. This preserves the owner -> governance -> approval lock order.
     */
    public function lockProfitDistributionApprovalContext(User $actor): array
    {
        if (DB::transactionLevel() === 0) {
            throw new DomainException('OWNER_FORBIDDEN');
        }

        $owner = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
        $fingerprint = $this->currentFingerprint($owner, 'platform.treasury.issue');
        $revision = app(OwnerGovernanceService::class)->assertDirective('profit.distribution.owner', true);

        return ['fingerprint' => $fingerprint, 'revision' => $revision];
    }

    /** Rebind the proof to the locked approval payload and current solo-mode revision. */
    public function assertProfitDistributionApprovalCurrent(
        User $actor,
        ApprovalRequest $request,
        string $reason,
        string $proof,
        array $context
    ): void {
        if (DB::transactionLevel() === 0 || !isset($context['fingerprint'], $context['revision'])) {
            throw new DomainException('OWNER_FORBIDDEN');
        }

        $this->assertProfitDistributionRequest($request);
        $expected = $this->actionProof(
            (string) $context['fingerprint'],
            $actor,
            'profit.distribution.owner',
            trim($reason),
            $this->profitDistributionSubject($request),
            (int) $context['revision']
        );

        if (!hash_equals($expected, $proof)) {
            throw new DomainException('OWNER_FORBIDDEN');
        }
    }

    private function assertProfitDistributionRequest(ApprovalRequest $request): void
    {
        if (!OwnerActionPolicy::supportsGuardedSoloApproval((string) $request->action_type)
            || $request->status !== 'pending'
            || ($request->expires_at && $request->expires_at->isPast())) {
            throw new DomainException('PROFIT_APPROVAL_REQUIRED');
        }
    }

    private function profitDistributionSubject(ApprovalRequest $request): array
    {
        return [
            'id' => (int) $request->id,
            'action_type' => (string) $request->action_type,
            'subject_user_id' => (int) $request->subject_user_id,
            'maker_admin_id' => (int) $request->maker_admin_id,
            'status' => (string) $request->status,
            'expires_at' => $request->expires_at?->toISOString(),
            'payload' => $request->payload,
            'request_reason' => (string) $request->reason,
        ];
    }

    public function verifyRecovery(User $actor, string $code, string $reason, array $subject): string
    {
        $fingerprint = $this->verify($actor, 'platform.disputes.decide', $code, $reason);
        return $this->actionProof($fingerprint, $actor, 'wrong_transfer.resolve.claim', $reason, $subject, app(OwnerGovernanceService::class)->state()['revision']);
    }

    public function assertRecoveryCurrent(User $actor, string $reason, array $subject, string $proof): void
    {
        if (DB::transactionLevel() === 0) throw new DomainException('OWNER_FORBIDDEN');
        $owner = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
        $fingerprint = $this->currentFingerprint($owner, 'platform.disputes.decide');
        $revision = app(OwnerGovernanceService::class)->state(true)['revision'];
        if (!hash_equals($this->actionProof($fingerprint, $actor, 'wrong_transfer.resolve.claim', $reason, $subject, $revision), $proof)) {
            throw new DomainException('OWNER_FORBIDDEN');
        }
    }

    private function actionProof(string $fingerprint, User $actor, string $action, string $reason, array $subject, int $revision): string
    {
        return hash_hmac('sha256', json_encode([(int) $actor->id, $action, $reason, $subject, $revision], JSON_THROW_ON_ERROR), $fingerprint);
    }

    /** Call inside the transaction before executing the locked decision. */
    public function assertCurrent(User $actor, string $permission, string $fingerprint): void
    {
        $owner = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
        if (!hash_equals($fingerprint, $this->currentFingerprint($owner, $permission))) {
            throw new DomainException('OWNER_FORBIDDEN');
        }
    }

    private function currentFingerprint(User $owner, string $permission): string
    {
        if (!$owner->isPlatformOwner() || !$owner->hasPlatformPermission($permission)
            || !$owner->two_factor_enabled || !$owner->two_factor_confirmed_at
            || !$owner->two_factor_secret) {
            throw new DomainException('OWNER_FORBIDDEN');
        }
        return hash('sha256', (string) $owner->two_factor_secret);
    }
}
