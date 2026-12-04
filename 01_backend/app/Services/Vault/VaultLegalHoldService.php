<?php

namespace App\Services\Vault;

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Models\Vault\ArchiveLegalHold;
use App\Services\ApprovalService;
use App\Services\AuditService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * AMIAL-VAULT-HOLD-001 — خدمة التجميد القانوني والرقابي للسجلات (Legal Hold).
 *
 * تخضع حصراً لمبدأ العينين الأربع عبر `ApprovalService` الموحّدة: لا يستطيع
 * موظف الامتثال تفعيل أو رفع تجميد قانوني بمفرده (SELF_APPROVAL_FORBIDDEN).
 */
class VaultLegalHoldService
{
    private const ALLOWED_SUBJECTS = [
        'user',
        'transaction',
        'journal_entry',
        'archive_document',
        'agent_profile',
    ];

    public function __construct(
        private readonly AuditService $audit,
    ) {}

    public function requestPlaceHold(
        User $maker,
        string $subjectType,
        string|int $subjectId,
        string $reasonAr,
        ?string $caseReference = null,
        ?int $subjectOwnerUserId = null,
    ): ArchiveLegalHold {
        if (! in_array($subjectType, self::ALLOWED_SUBJECTS, true)) {
            throw new DomainException("VAULT_INVALID_HOLD_SUBJECT: نوع السجل ({$subjectType}) غير مدعوم للتجميد القانوني.");
        }
        if (mb_strlen(trim($reasonAr)) < 5) {
            throw new DomainException('VAULT_HOLD_REASON_REQUIRED: سبب التجميد القانوني إلزامي (5 أحرف على الأقل).');
        }

        $targetUserId = $subjectType === 'user'
            ? (int) $subjectId
            : ($subjectOwnerUserId ?: (int) $maker->id);

        return DB::transaction(function () use (
            $maker,
            $subjectType,
            $subjectId,
            $reasonAr,
            $caseReference,
            $targetUserId
        ): ArchiveLegalHold {
            $hold = ArchiveLegalHold::create([
                'hold_ulid' => (string) Str::ulid(),
                'subject_type' => $subjectType,
                'subject_id' => (string) $subjectId,
                'status' => 'pending_approval',
                'reason_ar' => trim($reasonAr),
                'case_reference' => $caseReference ? trim($caseReference) : null,
                'placed_by_user_id' => $maker->id,
            ]);

            $approval = app(ApprovalService::class)->submit(
                maker: $maker,
                actionType: 'vault_legal_hold_place',
                subjectUserId: $targetUserId,
                reason: trim($reasonAr),
                payload: [
                    'hold_id' => (int) $hold->id,
                    'hold_ulid' => $hold->hold_ulid,
                    'subject_type' => $subjectType,
                    'subject_id' => (string) $subjectId,
                ],
            );

            $hold->update(['place_approval_request_id' => $approval->id]);

            return $hold->fresh();
        });
    }

    public function requestReleaseHold(
        User $maker,
        ArchiveLegalHold $hold,
        string $reasonAr,
    ): ApprovalRequest {
        if ($hold->status !== 'active') {
            throw new DomainException('VAULT_HOLD_NOT_ACTIVE: لا يمكن طلب رفع تجميد غير نشط.');
        }
        if (mb_strlen(trim($reasonAr)) < 5) {
            throw new DomainException('VAULT_HOLD_REASON_REQUIRED: سبب رفع التجميد القانوني إلزامي.');
        }

        $targetUserId = $hold->subject_type === 'user'
            ? (int) $hold->subject_id
            : (int) $maker->id;

        return DB::transaction(function () use ($maker, $hold, $reasonAr, $targetUserId): ApprovalRequest {
            $approval = app(ApprovalService::class)->submit(
                maker: $maker,
                actionType: 'vault_legal_hold_release',
                subjectUserId: $targetUserId,
                reason: trim($reasonAr),
                payload: [
                    'hold_id' => (int) $hold->id,
                    'hold_ulid' => $hold->hold_ulid,
                ],
            );

            $hold->update(['release_approval_request_id' => $approval->id]);

            return $approval;
        });
    }

    public function activateFromApproval(ApprovalRequest $req, User $checker): void
    {
        $holdId = (int) ($req->payload['hold_id'] ?? 0);
        $hold = ArchiveLegalHold::where('id', $holdId)->lockForUpdate()->firstOrFail();

        $hold->update([
            'status' => 'active',
            'placed_at' => now(),
        ]);

        $this->audit->record([
            'actor_type' => 'admin',
            'actor_user_id' => $checker->id,
            'subject_type' => $hold->subject_type,
            'subject_id' => (string) $hold->subject_id,
            'action' => 'VAULT_LEGAL_HOLD_ACTIVATED',
            'decision_code' => 'LEGAL_HOLD_ACTIVE',
            'reason' => $hold->reason_ar,
            'severity' => 'critical',
            'context' => [
                'hold_ulid' => $hold->hold_ulid,
                'case_reference' => $hold->case_reference,
                'maker_admin_id' => (int) $hold->placed_by_user_id,
            ],
        ]);
    }

    public function releaseFromApproval(ApprovalRequest $req, User $checker): void
    {
        $holdId = (int) ($req->payload['hold_id'] ?? 0);
        $hold = ArchiveLegalHold::where('id', $holdId)->lockForUpdate()->firstOrFail();

        $hold->update([
            'status' => 'released',
            'released_by_user_id' => $checker->id,
            'released_at' => now(),
        ]);

        $this->audit->record([
            'actor_type' => 'admin',
            'actor_user_id' => $checker->id,
            'subject_type' => $hold->subject_type,
            'subject_id' => (string) $hold->subject_id,
            'action' => 'VAULT_LEGAL_HOLD_RELEASED',
            'decision_code' => 'LEGAL_HOLD_RELEASED',
            'reason' => (string) $req->reason,
            'severity' => 'warning',
            'context' => [
                'hold_ulid' => $hold->hold_ulid,
            ],
        ]);
    }

    public function hasActiveHold(string $subjectType, string|int $subjectId): bool
    {
        return ArchiveLegalHold::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', (string) $subjectId)
            ->where('status', 'active')
            ->exists();
    }
}
