<?php

namespace App\Services;

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\Otp\EmailOtpService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-INSIDER-001 — خدمة Maker-Checker (أربع عيون).
 *
 * القواعد الصلبة:
 *   1. لا اعتماد ذاتي للموظف؛ قرار المالك الموثّق فقط وفق سياسة الإجراء الصريحة.
 *   2. الطلب صالح 24 ساعة ثم ينتهي تلقائياً.
 *   3. التنفيذ يحدث ذرّياً لحظة الاعتماد، وأي فشل يُعلَّم failed (لا تنفيذ جزئي).
 *   4. كل خطوة (طلب/اعتماد/رفض) تُسجَّل في سجل التدقيق المُسلسَل.
 */
class ApprovalService
{
    public const EXPIRY_HOURS = 24;

    // Compatibility alias; the central registry owns the classification.
    public const OWNER_APPROVAL_POLICY = OwnerActionPolicy::APPROVAL_LEVELS;

    public function ownerMayApprove(ApprovalRequest $request): bool
    {
        if (OwnerActionPolicy::permitsSolo('approval.approve.'.$request->action_type)) {
            return true;
        }

        return OwnerActionPolicy::supportsGuardedSoloApproval((string) $request->action_type)
            && app(OwnerGovernanceService::class)->allowsDirect();
    }

    private function ownerSubject(ApprovalRequest $request, string $identity = '', string $handoff = ''): array
    {
        return [
            'id' => (int) $request->id,
            'subject_user_id' => (int) $request->subject_user_id,
            'maker_admin_id' => (int) $request->maker_admin_id,
            'status' => $request->status,
            'expires_at' => $request->expires_at?->toISOString(),
            'payload' => $request->payload,
            'request_reason' => $request->reason,
            'identity_digest' => hash('sha256', $identity),
            'handoff_digest' => hash('sha256', $handoff),
        ];
    }

    private function ownerFingerprint(User $actor, ApprovalRequest $request, string $decision, ?string $code, ?string $note, string $identity = '', string $handoff = ''): ?string
    {
        if ($code === null) return null;
        if ($decision === 'approve' && OwnerActionPolicy::supportsGuardedSoloApproval((string) $request->action_type)) {
            return app(OwnerDirectiveService::class)->verifyProfitDistributionApproval(
                $actor, $request, (string) $code, (string) $note
            );
        }
        if ($decision === 'approve' && (int) $request->subject_user_id === (int) $actor->id) {
            throw new \DomainException('OWNER_FORBIDDEN');
        }
        return app(OwnerDirectiveService::class)->verifyAction(
            $actor, 'approval.'.$decision.'.'.$request->action_type, $code, (string) $note,
            $this->ownerSubject($request, $identity, $handoff)
        );
    }

    public function __construct(
        private readonly AuditService $audit,
        private readonly AccountClosureService $closures,
    ) {}

    /** يفتح طلب موافقة. يعيد الطلب المُنشأ. */
    public function submit(
        User $maker,
        string $actionType,
        int $subjectUserId,
        string $reason,
        array $payload = [],
    ): ApprovalRequest {
        if (!in_array($actionType, ApprovalRequest::ACTIONS, true)) {
            throw new \InvalidArgumentException("إجراء غير خاضع للموافقات: {$actionType}");
        }

        $request = DB::transaction(function () use ($maker, $actionType, $subjectUserId, $reason, $payload) {
            return ApprovalRequest::create([
                'request_number' => ApprovalRequest::nextRequestNumber(),
                'action_type' => $actionType,
                'subject_user_id' => $subjectUserId,
                'maker_admin_id' => $maker->id,
                'reason' => $reason,
                'payload' => $payload ?: null,
                'status' => 'pending',
                'expires_at' => now()->addHours(self::EXPIRY_HOURS),
            ]);
        });

        $this->audit->record([
            'actor_type' => 'admin',
            'actor_user_id' => $maker->id,
            'subject_type' => 'user',
            'subject_id' => (string) $subjectUserId,
            'action' => 'APPROVAL_REQUESTED',
            'decision_code' => strtoupper($actionType),
            'reason' => $reason,
            'severity' => 'notice',
            'context' => ['request_number' => $request->request_number],
        ]);

        return $request;
    }

    /**
     * اعتماد + تنفيذ ذرّي.
     * @throws \DomainException SELF_APPROVAL_FORBIDDEN | NOT_PENDING | EXPIRED
     */
    public function approve(User $checker, int $requestId, ?string $note = null, string $identity = '', string $handoff = '', ?string $ownerCode = null): ApprovalRequest
    {
        $probe = ApprovalRequest::findOrFail($requestId);
        if ($probe->status === 'pending' && $probe->expires_at && $probe->expires_at->isPast()) {
            DB::transaction(function () use ($requestId) {
                ApprovalRequest::where('id', $requestId)->where('status', 'pending')
                    ->update(['status' => 'expired', 'decided_at' => now()]);
            });
            throw new \DomainException('EXPIRED');
        }

        if ($ownerCode !== null && !$this->ownerMayApprove($probe)) {
            throw new \DomainException('INDEPENDENT_APPROVAL_REQUIRED');
        }
        $ownerProfitApproval = $ownerCode !== null
            && OwnerActionPolicy::supportsGuardedSoloApproval((string) $probe->action_type);
        $fingerprint = $this->ownerFingerprint($checker, $probe, 'approve', $ownerCode, $note, $identity, $handoff);
        try {
            return $this->approveTx($checker, $requestId, $note, $identity, $handoff, $fingerprint, $ownerProfitApproval);
        } catch (\DomainException $e) {
            throw $e;
        } catch (\Throwable $e) {
            DB::transaction(function () use ($requestId, $checker, $e) {
                ApprovalRequest::where('id', $requestId)->where('status', 'pending')->update([
                    'status' => 'failed',
                    'checker_admin_id' => $checker->id,
                    'checker_note' => mb_substr('تنفيذ فاشل: ' . $e->getMessage(), 0, 500),
                    'decided_at' => now(),
                ]);
            });
            throw $e;
        }
    }

    /** المعاملة الرئيسية: قفل + فحوصات + تنفيذ + اعتماد — ذرّياً. */
    private function approveTx(User $checker, int $requestId, ?string $note, string $identity, string $handoff, ?string $fingerprint, bool $ownerProfitApproval = false): ApprovalRequest
    {
        return DB::transaction(function () use ($checker, $requestId, $note, $identity, $handoff, $fingerprint, $ownerProfitApproval) {
            // Lock owner and governance before the approval row for guarded solo-profit decisions.
            $ownerProfitContext = $ownerProfitApproval
                ? app(OwnerDirectiveService::class)->lockProfitDistributionApprovalContext($checker)
                : null;

            /** @var ApprovalRequest $req */
            $req = ApprovalRequest::where('id', $requestId)->lockForUpdate()->firstOrFail();

            if ($req->status !== 'pending') {
                throw new \DomainException('NOT_PENDING');
            }
            if ($ownerProfitApproval) {
                if ($fingerprint === null || $ownerProfitContext === null) {
                    throw new \DomainException('OWNER_FORBIDDEN');
                }
                app(OwnerDirectiveService::class)->assertProfitDistributionApprovalCurrent(
                    $checker, $req, (string) $note, $fingerprint, $ownerProfitContext
                );
            } elseif ($fingerprint !== null) {
                if ((int) $req->subject_user_id === (int) $checker->id) throw new \DomainException('OWNER_FORBIDDEN');
                app(FourEyesService::class)->assertRegisteredDecision(
                    [$req->maker_admin_id], $checker, 'approval.approve.'.$req->action_type, (string) $note,
                    $this->ownerSubject($req, $identity, $handoff), $fingerprint
                );
            } elseif ((int) $req->maker_admin_id === (int) $checker->id) {
                throw new \DomainException('SELF_APPROVAL_FORBIDDEN');
            }
            if ($req->expires_at && $req->expires_at->isPast()) {
                throw new \DomainException('EXPIRED');
            }

            $this->execute($req, $checker, $identity, $handoff, $ownerProfitApproval, $fingerprint, (string) $note, $ownerProfitContext);

            $req->update([
                'status' => 'approved',
                'checker_admin_id' => $checker->id,
                'checker_note' => $note,
                'decided_at' => now(),
                'executed_at' => now(),
            ]);

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $checker->id,
                'subject_type' => 'user',
                'subject_id' => (string) $req->subject_user_id,
                'action' => 'APPROVAL_GRANTED',
                'decision_code' => strtoupper($req->action_type),
                'reason' => $note ?: 'معتمد',
                'severity' => 'warning',
                'context' => [
                    'request_number' => $req->request_number,
                    'maker_admin_id' => $req->maker_admin_id,
                    'owner_directive' => $fingerprint !== null,
                    'owner_guarded_step_up' => $ownerProfitApproval,
                    'execution_mode' => $ownerProfitApproval ? 'owner_guarded_step_up' : ($fingerprint !== null ? 'owner_direct' : 'independent'),
                    'action_key' => 'approval.approve.'.$req->action_type,
                ],
            ]);

            return $req->fresh();
        });
    }

    /** رفض الطلب (بدون تنفيذ). */
    public function reject(User $checker, int $requestId, string $note, ?string $ownerCode = null): ApprovalRequest
    {
        $fingerprint = $ownerCode === null ? null : $this->ownerFingerprint(
            $checker, ApprovalRequest::findOrFail($requestId), 'reject', $ownerCode, $note
        );
        return DB::transaction(function () use ($checker, $requestId, $note, $fingerprint) {
            /** @var ApprovalRequest $req */
            $req = ApprovalRequest::where('id', $requestId)->lockForUpdate()->firstOrFail();

            if ($req->status !== 'pending') {
                throw new \DomainException('NOT_PENDING');
            }
            if ($fingerprint !== null) {
                app(FourEyesService::class)->assertRegisteredDecision(
                    [$req->maker_admin_id], $checker, 'approval.reject.'.$req->action_type, $note, $this->ownerSubject($req), $fingerprint
                );
            } elseif ((int) $req->maker_admin_id === (int) $checker->id) {
                throw new \DomainException('SELF_APPROVAL_FORBIDDEN');
            }

            $req->update([
                'status' => 'rejected',
                'checker_admin_id' => $checker->id,
                'checker_note' => $note,
                'decided_at' => now(),
            ]);

            if ($req->action_type === 'vault_legal_hold_place' && Schema::hasTable('archive_legal_holds')) {
                $holdId = (int) ($req->payload['hold_id'] ?? 0);
                if ($holdId > 0) {
                    DB::table('archive_legal_holds')
                        ->where('id', $holdId)
                        ->where('status', 'pending_approval')
                        ->update(['status' => 'rejected', 'updated_at' => now()]);
                }
            }

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $checker->id,
                'subject_type' => 'user',
                'subject_id' => (string) $req->subject_user_id,
                'action' => 'APPROVAL_REJECTED',
                'decision_code' => strtoupper($req->action_type),
                'reason' => $note,
                'severity' => 'notice',
                'context' => ['request_number' => $req->request_number, 'owner_directive' => $fingerprint !== null,
                    'execution_mode' => $fingerprint !== null ? 'owner_direct' : 'independent',
                    'action_key' => 'approval.reject.'.$req->action_type],
            ]);

            return $req->fresh();
        });
    }

    /** التنفيذ الفعلي للإجراء المعتمد. */
    private function execute(ApprovalRequest $req, User $checker, string $identity, string $handoff, bool $ownerProfitApproval = false, ?string $ownerProfitProof = null, ?string $ownerProfitReason = null, ?array $ownerProfitContext = null): void
    {
        $user = in_array($req->action_type, ['reset_pin', 'clear_security_hold'], true)
            ? User::whereKey($req->subject_user_id)->lockForUpdate()->firstOrFail()
            : User::findOrFail($req->subject_user_id);

        match ($req->action_type) {
            'unfreeze_wallet' => tap($user, function (User $u) {
                $u->is_temp_blocked = false;
                $u->temp_block_time = null;
                $u->save();
            }),

            'clear_security_hold' => tap($user, function (User $u) use ($req) {
                if (!in_array($u->security_hold_reason, ['pin_recovery_after_password_reset', 'pin_recovery_cooldown'], true)
                    || $u->security_hold_reason !== ($req->payload['hold_reason'] ?? null)
                    || !$u->security_hold_until?->isFuture()
                    || $u->security_hold_until->toIso8601String() !== ($req->payload['hold_until'] ?? null)) {
                    throw new \DomainException('SECURITY_HOLD_CHANGED');
                }
                $u->forceFill([
                    'security_hold_until' => null,
                    'security_hold_reason' => null,
                ])->save();
            }),

            // AMIAL-PIN-RECOVERY-002 — موظف الدعم لا يصفّر PIN ولا يرى بديلاً له.
            // بعد اعتماد موظف ثانٍ يولّد الخادم OTP عشوائياً ويرسله إلى البريد
            // الموثّق للعميل مباشرة. يبقى PIN الحالي كما هو حتى يثبت العميل
            // ملكية البريد ثم يختار PIN جديداً بنفسه من endpoint الاستعادة.
            'reset_pin' => tap($user, function (User $u) use ($req, $checker, $identity, $handoff) {
                if (!PinRecoveryIdentity::matches($u, $identity) || strlen($handoff) !== 24) {
                    throw new \DomainException('PIN_RECOVERY_IDENTITY_REQUIRED');
                }
                $email = mb_strtolower(trim((string) $u->email));
                if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new \DomainException('PIN_RECOVERY_EMAIL_REQUIRED');
                }
                if (! app(EmailIdentityService::class)->matchesVerifiedUser($u, $email)) {
                    throw new \DomainException('PIN_RECOVERY_EMAIL_NOT_VERIFIED');
                }
                if ((string) config('amial_otp.pin_recovery_channel', 'email') !== 'email') {
                    throw new \DomainException('PIN_RECOVERY_EMAIL_DISABLED');
                }

                $issued = app(EmailOtpService::class)->issue(
                    email: $email,
                    purpose: EmailOtpService::PURPOSE_PIN_RECOVERY,
                    userId: (int) $u->id,
                    requestedByType: 'admin',
                    requestedById: (int) $checker->id,
                    meta: [
                        'handoff_hash' => hash('sha256', $handoff),
                        'approval_request_id' => (int) $req->id,
                        'approval_request_number' => (string) $req->request_number,
                        'maker_admin_id' => (int) $req->maker_admin_id,
                        'reason' => mb_substr((string) $req->reason, 0, 500),
                    ],
                    afterCommit: true,
                    phone: (string) $u->phone,
                );

                // نُبقي فقط معرّف التحدّي وحالة الإرسال والبريد المقنّع؛ لا OTP.
                $payload = (array) ($req->payload ?? []);
                $payload['pin_recovery'] = [
                    'challenge_id' => $issued['challenge_id'],
                    'masked_email' => $issued['masked_email'],
                    'delivery_status' => $issued['delivery_status'],
                    'expires_in_seconds' => $issued['expires_in_seconds'],
                ];
                $req->payload = $payload;
                $req->save();
            }),

            'close_customer' => $this->closures->close($user, $req->reason, (int) $checker->id),

            'profit_distribution', 'profit_distribution_paid' => app(PlatformProfitDistributionService::class)->execute($req, $checker, $ownerProfitApproval, $ownerProfitProof, $ownerProfitReason, $ownerProfitContext),

            'treasury_issuance' => app(\App\Services\PlatformTreasuryService::class)
                ->issueAdminFloat(
                    amount: (string) (($req->payload['amount'] ?? '0')),
                    actor: $checker,
                    reference: (string) ($req->payload['reference'] ?? ''),
                    reason: (string) $req->reason,
                    idempotencyKey: null,
                    fundingSource: (string) ($req->payload['funding_source'] ?? 'treasury_supply'),
                ),

            'mark_customer_deceased' => $this->markCustomerDeceased($req, $checker, $user),

            'vault_legal_hold_place' => app(\App\Services\Vault\VaultLegalHoldService::class)
                ->activateFromApproval($req, $checker),

            'vault_legal_hold_release' => app(\App\Services\Vault\VaultLegalHoldService::class)
                ->releaseFromApproval($req, $checker),

            'vault_export' => $this->approveVaultExport($req),

            default => throw new \InvalidArgumentException("منفّذ غير معروف: {$req->action_type}"),
        };
    }

    /**
     * A deceased-state approval is valid only when its matching legal case exists
     * and is still pending. Never mark the account deceased without that record.
     */
    private function markCustomerDeceased(ApprovalRequest $req, User $checker, User $user): void
    {
        if (! Schema::hasTable('customer_death_cases')) {
            throw new \DomainException('CUSTOMER_DEATH_CASE_SCHEMA_UNAVAILABLE');
        }

        $case = DB::table('customer_death_cases')
            ->where('approval_request_id', $req->id)
            ->where('customer_user_id', $user->id)
            ->lockForUpdate()
            ->first();

        if (! $case) {
            throw new \DomainException('CUSTOMER_DEATH_CASE_MISSING');
        }
        if ($case->status !== 'pending_review') {
            throw new \DomainException('CUSTOMER_DEATH_CASE_NOT_PENDING');
        }
        if ((int) $case->opened_by !== (int) $req->maker_admin_id) {
            throw new \DomainException('CUSTOMER_DEATH_CASE_MAKER_MISMATCH');
        }

        $user->forceFill([
            'lifecycle_state' => 'deceased',
            'lifecycle_changed_at' => now(),
            'lifecycle_reason' => mb_substr($req->reason, 0, 1000),
            'is_temp_blocked' => 1,
        ])->save();

        $updated = DB::table('customer_death_cases')
            ->where('id', $case->id)
            ->where('status', 'pending_review')
            ->update([
                'status' => 'confirmed',
                'reviewer_id' => $checker->id,
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            throw new \DomainException('CUSTOMER_DEATH_CASE_UPDATE_FAILED');
        }
    }

    private function approveVaultExport(ApprovalRequest $req): void
    {
        $exportId = (int) ($req->payload['export_id'] ?? 0);
        if ($exportId > 0 && Schema::hasTable('report_exports')) {
            DB::table('report_exports')
                ->where('id', $exportId)
                ->update([
                    'approval_request_id' => $req->id,
                    // Approval is not file generation. Keep pending until a real
                    // sealed artifact is produced by a dedicated export worker.
                    'status' => 'pending',
                    'error_message' => 'Approved; archive export generation is not yet available.',
                    'updated_at' => now(),
                ]);
        }
    }
}
