<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * AMIAL-PII-ENCRYPTION-001 (v1.3)
 *
 * PiiAccessAuditService — يسجل كل admin access للـ PII.
 *
 * استخدام:
 *   $audit->logAccess(
 *     actorAdmin: auth()->user(),
 *     subjectType: 'user', subjectId: $user->id,
 *     fieldName: 'phone',
 *     accessReason: 'Customer support ticket #12345',
 *     accessType: 'view',
 *   );
 *
 * في كل admin endpoint يعرض PII، استدعِ هذا قبل الـ response.
 */
class PiiAccessAuditService
{
    public function logAccess(
        int $actorUserId,
        string $subjectType,
        int $subjectId,
        string $fieldName,
        string $accessType = 'view',
        ?string $accessReason = null,
        bool $requireRecorded = false,
    ): void {
        $this->logBatchAccess(
            actorUserId: $actorUserId,
            subjectType: $subjectType,
            subjectIds: [$subjectId],
            fieldName: $fieldName,
            accessType: $accessType,
            accessReason: $accessReason,
            requireRecorded: $requireRecorded,
        );
    }

    /**
     * سجلّ كلّ شخص في قراءة قائمة واحدة بإدخال جماعي، ثم شغّل كاشف
     * السحب المكثّف مرة واحدة بدلاً من تشغيل استعلاماته لكل صف.
     *
     * @param array<int, int|string> $subjectIds
     */
    public function logBatchAccess(
        int $actorUserId,
        string $subjectType,
        array $subjectIds,
        string $fieldName,
        string $accessType = 'view',
        ?string $accessReason = null,
        bool $requireRecorded = false,
    ): void {
        $subjectIds = array_values(array_unique(array_map('intval', $subjectIds)));
        if ($subjectIds === []) {
            return;
        }

        $now = now();
        $reason = $accessReason ? mb_substr($accessReason, 0, 500) : null;
        $ip = request()?->ip();
        $userAgent = mb_substr((string) (request()?->userAgent() ?? ''), 0, 500);
        $rows = array_map(static fn (int $subjectId): array => [
            'actor_user_id' => $actorUserId,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'field_name' => $fieldName,
            'access_type' => $accessType,
            'access_reason' => $reason,
            'ip_address' => $ip,
            'user_agent' => $userAgent,
            'created_at' => $now,
        ], $subjectIds);

        $recorded = false;
        try {
            $recorded = DB::table('pii_access_logs')->insert($rows);
            if ($recorded) {
                $burst = $this->checkSuspiciousActivity($actorUserId);
                if ($burst['suspicious']) {
                    app(\App\Services\OpsAlertService::class)->note(
                        'pii.burst.' . $actorUserId . '.' . now()->format('YmdH'),
                        'قراءةٌ مكثّفةٌ لبياناتٍ شخصيّة',
                        sprintf(
                            'الموظّف #%d قرأ %d سجلّاً لبياناتٍ شخصيّة عن %d شخصاً '
                            . 'مختلفاً في الساعة الماضية (الحدّ: %s). '
                            . 'وهذا نمطُ سحبٍ لا استعمال — يُراجَع في '
                            . '«الامتثال والمخاطر ← مراقبة الداخل».',
                            $actorUserId,
                            $burst['access_count_last_hour'],
                            $burst['unique_subjects_last_hour'],
                            $burst['threshold'],
                        ),
                    );
                }
            }
        } catch (\Throwable $e) {
            Log::warning('PII batch audit log failed', [
                'error' => $e->getMessage(),
                'actor' => $actorUserId,
                'field' => $fieldName,
                'subject_count' => count($subjectIds),
            ]);
            if ($requireRecorded && ! $recorded) {
                throw new \DomainException('VAULT_AUDIT_UNAVAILABLE: لا يمكن إتاحة البيانات دون تسجيل الوصول.', 0, $e);
            }
        }

        if ($requireRecorded && ! $recorded) {
            throw new \DomainException('VAULT_AUDIT_UNAVAILABLE: لا يمكن إتاحة البيانات دون تسجيل الوصول.');
        }
    }

    /**
     * تنبيه عند نمط مشبوه (admin قرأ > 50 PII record خلال ساعة).
     */
    public function checkSuspiciousActivity(int $adminId): array
    {
        $hourAgo = now()->subHour();

        $count = DB::table('pii_access_logs')
            ->where('actor_user_id', $adminId)
            ->where('created_at', '>=', $hourAgo)
            ->count();

        $uniqueSubjects = DB::table('pii_access_logs')
            ->where('actor_user_id', $adminId)
            ->where('created_at', '>=', $hourAgo)
            ->distinct('subject_id')
            ->count('subject_id');

        $suspicious = $count > 50 || $uniqueSubjects > 30;

        return [
            'suspicious' => $suspicious,
            'access_count_last_hour' => $count,
            'unique_subjects_last_hour' => $uniqueSubjects,
            'threshold' => 'count>50 OR subjects>30',
        ];
    }
}
