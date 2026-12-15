<?php

namespace App\Services;

use App\Models\CharityCampaign;
use App\Models\CharityOrganization;
use App\Models\CharitySettlement;
use App\Models\Donation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * AMIAL-DONATIONS-001 (v1.2)
 *
 * CharityService — إدارة المنظمات والحملات والتسويات (admin operations).
 */
class CharityService
{
    public function __construct(
        private readonly AuditService $audit,
    ) {}

    /** Bind the owner decision to the exact stored object; never persist the proof. */
    private function ownerSubject(CharityOrganization|CharityCampaign $subject): array
    {
        $attributes = $subject->getRawOriginal();
        ksort($attributes);
        return ['id'=>(int)$subject->id, 'snapshot'=>hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR))];
    }

    private function ownerApprovalFingerprint(User $actor, string $action, CharityOrganization|CharityCampaign $subject, ?string $code, ?string $reason): ?string
    {
        if ($code === null) return null;
        try {
            return app(OwnerDirectiveService::class)->verifyAction($actor, $action, $code, (string)$reason, $this->ownerSubject($subject));
        } catch (\DomainException $e) {
            throw new \RuntimeException('تعذّر التحقق من قرار المالك أو رمز المصادقة', 0, $e);
        }
    }

    private function assertOwnerApproval(User $actor, string $action, CharityOrganization|CharityCampaign $subject, ?string $reason, ?string $fingerprint): bool
    {
        if ($fingerprint === null) return false;
        try {
            app(FourEyesService::class)->assertRegisteredDecision(
                [$subject->created_by_admin_id], $actor, $action, (string)$reason, $this->ownerSubject($subject), $fingerprint
            );
        } catch (\DomainException $e) {
            throw new \RuntimeException('تعذّر التحقق من صلاحية المالك أو تغيّرت بيانات الطلب', 0, $e);
        }
        return true;
    }

    // ============================================================
    // المنظمات
    // ============================================================

    public function createOrganization(array $data, User $admin): CharityOrganization
    {
        return DB::transaction(function () use ($data, $admin) {
            $org = CharityOrganization::create(array_merge($data, [
                'org_ulid' => (string) Str::ulid(),
                'created_by_admin_id' => $admin->id,
                'verification_status' => 'pending_verification',
                'zone_code' => 'SOUTH',
            ]));

            $this->audit->record([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'charity_organization',
                'subject_id' => (string)$org->id,
                'action' => 'CHARITY_ORG_CREATED',
                'decision_code' => 'OK',
                'severity' => 'info',
            ]);

            return $org;
        });
    }

    public function verifyOrganization(CharityOrganization $org, User $admin, ?string $ownerCode = null, ?string $reason = null): CharityOrganization
    {
        $action = 'charity.verify.organization';
        $fingerprint = $this->ownerApprovalFingerprint($admin, $action, $org, $ownerCode, $reason);
        $updated = DB::transaction(function () use ($org, $admin, $fingerprint, $reason, $action) {
            $org = CharityOrganization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $owner = $this->assertOwnerApproval($admin, $action, $org, $reason, $fingerprint);
            if (!$owner && $org->created_by_admin_id && (int) $org->created_by_admin_id === (int) $admin->id) {
                throw new \RuntimeException('لا يجوز لمن أنشأ الجمعية اعتمادها بنفسه');
            }
            if ($org->verification_status === 'verified') return $org;
            $org->update([
                'verification_status' => 'verified',
                'verified_by_admin_id' => $admin->id,
                'verified_at' => now(),
                'rejection_reason' => null,
                'is_active' => true,
            ]);
            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'charity_organization',
                'subject_id' => (string) $org->id,
                'action' => 'CHARITY_ORG_VERIFIED',
                'decision_code' => 'VERIFIED',
                'reason' => $owner ? trim($reason) : null,
                'severity' => 'info',
                'context' => ['owner_directive' => $owner, 'action_key'=>$action, 'execution_mode'=>$owner ? 'owner_direct' : 'independent'],
            ]);
            return $org;
        });
        $org->setRawAttributes($updated->getAttributes(), true);
        return $org;
    }

    public function rejectOrganization(CharityOrganization $org, User $admin, string $reason): CharityOrganization
    {
        $org->update([
            'verification_status' => 'rejected',
            'rejection_reason' => mb_substr($reason, 0, 500),
            'is_active' => false,
        ]);

        $this->audit->record([
            'actor_type' => 'admin',
            'actor_user_id' => $admin->id,
            'subject_type' => 'charity_organization',
            'subject_id' => (string)$org->id,
            'action' => 'CHARITY_ORG_REJECTED',
            'decision_code' => 'REJECTED',
            'reason' => mb_substr($reason, 0, 255),
            'severity' => 'warning',
        ]);

        return $org;
    }

    public function suspendOrganization(CharityOrganization $org, User $admin, string $reason): CharityOrganization
    {
        $updated = DB::transaction(function () use ($org, $admin, $reason) {
            $org = CharityOrganization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $org->update([
            'verification_status' => 'suspended',
            'suspension_reason' => mb_substr($reason, 0, 500),
            'is_active' => false,
        ]);

        // الحملات النشطة → paused
        CharityCampaign::where('org_id', $org->id)
            ->whereIn('status', ['active', 'pending_approval'])
            ->update(['status' => 'paused']);

        $this->audit->recordCritical([
            'actor_type' => 'admin',
            'actor_user_id' => $admin->id,
            'subject_type' => 'charity_organization',
            'subject_id' => (string)$org->id,
            'action' => 'CHARITY_ORG_SUSPENDED',
            'decision_code' => 'SUSPENDED',
            'reason' => mb_substr($reason, 0, 255),
            'severity' => 'critical',
        ]);

            return $org;
        }, 3);
        $org->setRawAttributes($updated->getAttributes(), true);
        return $org;
    }

    // ============================================================
    // الحملات
    // ============================================================

    public function createCampaign(CharityOrganization $org, array $data, User $admin, bool $draft = false): CharityCampaign
    {
        if (!$org->isVerified()) {
            throw new \RuntimeException('Organization must be verified before creating campaigns');
        }

        return DB::transaction(function () use ($org, $data, $admin, $draft) {
            $org = CharityOrganization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            if (!$org->isVerified()) throw new \RuntimeException('Organization must be verified before creating campaigns');
            $campaign = CharityCampaign::create(array_merge($data, [
                'campaign_ulid' => (string) Str::ulid(),
                'created_by_admin_id' => $admin->id,
                'org_id' => $org->id,
                'status' => $draft ? 'draft' : 'pending_approval',
                'current_amount' => '0',
                'platform_fee_collected' => '0',
                'view_count' => 0,
                'donor_count' => 0,
                'zone_code' => 'SOUTH',
            ]));

            CharityOrganization::where('id', $org->id)->increment('total_campaigns');

            $this->audit->record([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'charity_campaign',
                'subject_id' => (string)$campaign->id,
                'action' => 'CHARITY_CAMPAIGN_CREATED',
                'decision_code' => 'OK',
                'severity' => 'info',
            ]);

            return $campaign;
        });
    }

    public function submitCampaignDraft(CharityCampaign $campaign, User $admin): CharityCampaign
    {
        return DB::transaction(function () use ($campaign, $admin) {
            $locked = CharityCampaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') throw new \RuntimeException('الحملة ليست مسودة');
            $org = CharityOrganization::whereKey($locked->org_id)->lockForUpdate()->firstOrFail();
            if (!$org->isVerified()) throw new \RuntimeException('الجمعية غير موثقة');
            if ($locked->deadline_at && $locked->deadline_at->isPast()) throw new \RuntimeException('انتهت فترة الحملة');
            $locked->update(['status' => 'pending_approval', 'created_by_admin_id' => $admin->id]);
            $this->audit->recordCritical([
                'actor_type' => 'admin', 'actor_user_id' => $admin->id,
                'subject_type' => 'charity_campaign', 'subject_id' => (string) $locked->id,
                'action' => 'CHARITY_CAMPAIGN_SUBMITTED', 'decision_code' => 'PENDING_APPROVAL',
                'severity' => 'info',
            ]);
            return $locked;
        });
    }

    public function approveCampaign(CharityCampaign $campaign, User $admin, ?string $ownerCode = null, ?string $reason = null): CharityCampaign
    {
        $action = 'charity.approve.campaign';
        $fingerprint = $this->ownerApprovalFingerprint($admin, $action, $campaign, $ownerCode, $reason);
        $updated = DB::transaction(function () use ($campaign, $admin, $fingerprint, $reason, $action) {
            $org = CharityOrganization::whereKey($campaign->org_id)->lockForUpdate()->first();
            $campaign = CharityCampaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            if (!$org || (int)$org->id !== (int)$campaign->org_id) {
                throw new \RuntimeException('تغيّرت الجمعية المرتبطة بالحملة');
            }
            $owner = $this->assertOwnerApproval($admin, $action, $campaign, $reason, $fingerprint);
            if (!$owner && $campaign->created_by_admin_id && (int) $campaign->created_by_admin_id === (int) $admin->id) {
                throw new \RuntimeException('لا يجوز لمن أنشأ الحملة اعتمادها بنفسه');
            }
            if (!$org->isVerified()) {
                throw new \RuntimeException('لا يمكن اعتماد حملة لجمعية غير موثّقة');
            }
            if (!in_array($campaign->status, ['pending_approval', 'paused'], true)) {
                throw new \RuntimeException('Campaign is not in approvable state');
            }

            $campaign->update([
                'status' => 'active',
                'approved_by_admin_id' => $admin->id,
                'approved_at' => now(),
                'rejection_reason' => null,
            ]);

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'charity_campaign',
                'subject_id' => (string)$campaign->id,
                'action' => 'CHARITY_CAMPAIGN_APPROVED',
                'decision_code' => 'ACTIVE',
                'reason' => $owner ? trim($reason) : null,
                'context' => ['owner_directive' => $owner, 'action_key'=>$action, 'execution_mode'=>$owner ? 'owner_direct' : 'independent'],
                'severity' => 'info',
            ]);

            return $campaign;
        });

        $campaign->setRawAttributes($updated->getAttributes(), true);

        return $campaign;
    }

    public function pauseCampaign(CharityCampaign $campaign, User $admin, string $reason): CharityCampaign
    {
        $updated = DB::transaction(function () use ($campaign, $admin, $reason) {
            $campaign = CharityCampaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            if ($campaign->status !== 'active') {
                throw new \RuntimeException('Only active campaigns can be paused');
            }

            $campaign->update([
                'status' => 'paused',
                'cancellation_reason' => mb_substr($reason, 0, 500),
            ]);

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'charity_campaign',
                'subject_id' => (string)$campaign->id,
                'action' => 'CHARITY_CAMPAIGN_PAUSED',
                'decision_code' => 'PAUSED',
                'reason' => mb_substr($reason, 0, 255),
                'severity' => 'warning',
            ]);

            return $campaign;
        });

        $campaign->setRawAttributes($updated->getAttributes(), true);

        return $campaign;
    }

    /**
     * حذف حملة أُوقفت قبل أن تستقبل أي تبرع.
     *
     * لا نحذف حملةً لها تاريخ مالي: التبرعات وإيصالاتها وقيودها تبقى
     * قابلة للتدقيق، لذلك الحملة التي تلقت مالاً تُوقف فقط ولا تُمحى.
     */
    public function deleteCampaign(CharityCampaign $campaign, User $admin, string $reason): void
    {
        DB::transaction(function () use ($campaign, $admin, $reason) {
            $locked = CharityCampaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'paused') {
                throw new \RuntimeException('يجب إيقاف الحملة قبل حذفها');
            }
            if (Donation::where('campaign_id', $locked->id)->exists()) {
                throw new \RuntimeException('لا يمكن حذف حملة لها تبرعات؛ أبقها موقوفة لحفظ السجل المالي');
            }

            $org = CharityOrganization::whereKey($locked->org_id)->lockForUpdate()->firstOrFail();

            $this->audit->record([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'charity_campaign',
                'subject_id' => (string) $locked->id,
                'action' => 'CHARITY_CAMPAIGN_DELETED',
                'decision_code' => 'DELETED',
                'reason' => mb_substr($reason, 0, 255),
                'severity' => 'warning',
                'context' => [
                    'campaign_ulid' => $locked->campaign_ulid,
                    'organization_id' => $org->id,
                    'title_ar' => $locked->title_ar,
                ],
            ]);

            $locked->delete();
            if ((int) $org->total_campaigns > 0) {
                $org->total_campaigns = (int) $org->total_campaigns - 1;
                $org->save();
            }
        });
    }

    // ============================================================
    // دورة حياة الحملة — الرفض والإلغاء والإغلاق والأرشفة
    //
    // AMIAL-OWNER-CONTROL-360: كانت الحملةُ تُنشأ وتُعتمد وتُوقَف وتُحذف
    // فقط. فحملةٌ معلّقةٌ لا تُرفض إلا بحذفها، وهذا يمحو سببَ الرفض؛
    // وحملةٌ بلغت هدفها تبقى «نشطة» إلى الأبد، فلا يفرّق التقريرُ بين
    // ما انتهى وما ما زال يجمع. ولا يُحذف هنا شيءٌ من التبرعات أو
    // الإيصالات أو القيود: الإلغاءُ يُغلق بابَ التبرّع ولا يمحو تاريخه.
    // ============================================================

    /**
     * تعديل حملةٍ قائمة — **مسودةً وحدها.**
     *
     * AMIAL-OWNER-CONTROL-360 · F: لم يكن في المشروع إجراءُ تعديلٍ لحملةٍ
     * قائمة إطلاقًا؛ فمن أخطأ في مبلغٍ أو عنوانٍ قبل الإرسال لا يملك إلّا
     * حذفَ المسودة وإعادةَ إنشائها — فيضيع رقمُها ورابطُها وسجلُّها.
     *
     * والمسودةُ وحدها تُعدَّل: بعد الإرسال للاعتماد صار للمبلغ والجهة
     * أثرٌ يُراجَع، وتعديلُه صامتًا يهدم معنى الاعتماد. ومن أراد تغييرًا
     * بعد الإرسال أعاده للتصحيح ثم عدّل.
     *
     * وكلُّ تغييرٍ يُكتب في التدقيق **قبل/بعد** للحقول التي مُسّت — لا
     * «عُدّلت الحملة».
     */
    public function updateCampaign(CharityCampaign $campaign, array $data, User $admin, ?string $ownerCode = null): CharityCampaign
    {
        $action = 'charity.edit.campaign';
        $editable = [
            'category_id', 'title_ar', 'description_ar', 'story_md', 'location_ar',
            'target_amount', 'beneficiary_count', 'beneficiary_description_ar',
            'cover_image_url', 'start_at', 'deadline_at', 'is_urgent',
        ];

        $changes = array_intersect_key($data, array_flip($editable));
        if ($changes === []) {
            throw new \RuntimeException('لا حقولَ قابلةً للتعديل في الطلب');
        }

        $reason = trim((string) ($data['reason'] ?? 'تعديل مسودة الحملة'));
        $fingerprint = $this->ownerApprovalFingerprint($admin, $action, $campaign, $ownerCode, $reason);

        $updated = DB::transaction(function () use ($campaign, $admin, $changes, $reason, $action, $fingerprint) {
            $locked = CharityCampaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'draft') {
                throw new \RuntimeException('تُعدَّل المسودة وحدها؛ أعِد الحملة للتصحيح أو أنشئ نسخةً جديدة');
            }

            $org = CharityOrganization::whereKey($locked->org_id)->lockForUpdate()->firstOrFail();
            if (! $org->isVerified()) {
                throw new \RuntimeException('الجمعية غير موثقة — لا تعديل');
            }

            if (array_key_exists('target_amount', $changes)
                && bccomp((string) $changes['target_amount'], '0', 4) <= 0) {
                throw new \RuntimeException('الهدف يجب أن يكون أكبر من صفر');
            }
            if (array_key_exists('deadline_at', $changes) && $changes['deadline_at'] !== null
                && \Illuminate\Support\Carbon::parse($changes['deadline_at'])->isPast()) {
                throw new \RuntimeException('أجلُ الحملة في الماضي — اختر تاريخًا قادمًا');
            }

            $owner = $this->assertOwnerApproval($admin, $action, $locked, $reason, $fingerprint);

            $before = [];
            $after = [];
            foreach ($changes as $field => $value) {
                $old = $locked->getAttribute($field);
                if ((string) $old === (string) $value) {
                    continue;
                }
                $before[$field] = is_scalar($old) || $old === null ? $old : (string) $old;
                $after[$field] = $value;
            }

            if ($after === []) {
                return $locked; // لا شيءَ تغيّر — ولا سطرَ تدقيقٍ لضجيج.
            }

            $locked->update($after);

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'charity_campaign',
                'subject_id' => (string) $locked->id,
                'action' => 'CHARITY_CAMPAIGN_EDITED',
                'decision_code' => 'DRAFT_EDITED',
                'reason' => mb_substr($reason, 0, 255),
                'context' => [
                    'action_key' => $action,
                    'execution_mode' => $owner ? 'owner_direct' : 'independent',
                    'before' => $before,
                    'after' => $after,
                ],
                'severity' => 'info',
            ]);

            return $locked;
        }, 3);

        $campaign->setRawAttributes($updated->getAttributes(), true);

        return $campaign;
    }

    /**
     * إعادة حملةٍ مرفوضة إلى مسودةٍ للتصحيح.
     *
     * AMIAL-OWNER-CONTROL-360 · F: «إعادة للتصحيح» طورٌ في دورة الحياة،
     * وليس رحمةً. فحملةٌ رُفضت لخطأٍ في وصفٍ أو أجلٍ لا تُحذف ولا تبقى
     * مرفوضةً أبدًا: تُعاد مسودةً، فيُصحّح ما رُفض ثم تُرسَل من جديد.
     * وتبقى في السجلّ واقعةُ الرفض الأولى — لا تُمحى بكتابةٍ فوقها.
     */
    public function reopenCampaign(CharityCampaign $campaign, User $admin, string $reason, ?string $ownerCode = null): CharityCampaign
    {
        $action = 'charity.reopen.campaign';
        $reason = trim($reason);
        if ($reason === '') {
            throw new \RuntimeException('سبب إعادة الحملة للتصحيح مطلوب');
        }

        $fingerprint = $this->ownerApprovalFingerprint($admin, $action, $campaign, $ownerCode, $reason);

        $updated = DB::transaction(function () use ($campaign, $admin, $reason, $action, $fingerprint) {
            $locked = CharityCampaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'rejected') {
                throw new \RuntimeException('تُعاد للتصحيح الحملةُ المرفوضة وحدها');
            }

            $org = CharityOrganization::whereKey($locked->org_id)->lockForUpdate()->firstOrFail();
            if (! $org->isVerified()) {
                throw new \RuntimeException('الجمعية غير موثقة — لا تُعاد حملتها للتصحيح');
            }

            $owner = $this->assertOwnerApproval($admin, $action, $locked, $reason, $fingerprint);
            $previousReason = $locked->rejection_reason;

            $locked->update([
                'status' => 'draft',
                'rejection_reason' => null,
            ]);

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'charity_campaign',
                'subject_id' => (string) $locked->id,
                'action' => 'CHARITY_CAMPAIGN_REOPENED',
                'decision_code' => 'DRAFT',
                'reason' => mb_substr($reason, 0, 255),
                'context' => [
                    'action_key' => $action,
                    'execution_mode' => $owner ? 'owner_direct' : 'independent',
                    'previous_rejection_reason' => $previousReason,
                ],
                'severity' => 'info',
            ]);

            return $locked;
        }, 3);

        $campaign->setRawAttributes($updated->getAttributes(), true);

        return $campaign;
    }

    /**
     * رفض حملةٍ معلّقة قبل اعتمادها.
     *
     * الرفضُ لا يمنح صلاحيةً ولا يمسّ مالًا: يُغلق المسار بسببٍ مكتوب،
     * وتبقى الحملةُ في القاعدة ليراها صاحبُها ويعرف لماذا رُفضت.
     */
    public function rejectCampaign(CharityCampaign $campaign, User $admin, string $reason, ?string $ownerCode = null): CharityCampaign
    {
        $action = 'charity.reject.campaign';
        $reason = trim($reason);
        if ($reason === '') {
            throw new \RuntimeException('سبب الرفض مطلوب');
        }

        $fingerprint = $this->ownerApprovalFingerprint($admin, $action, $campaign, $ownerCode, $reason);

        $updated = DB::transaction(function () use ($campaign, $admin, $reason, $action, $fingerprint) {
            $locked = CharityCampaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending_approval') {
                throw new \RuntimeException('لا تُرفض إلا حملةٌ بانتظار الاعتماد');
            }

            $owner = $this->assertOwnerApproval($admin, $action, $locked, $reason, $fingerprint);

            $locked->update([
                'status' => 'rejected',
                'rejection_reason' => mb_substr($reason, 0, 500),
                'approved_by_admin_id' => null,
                'approved_at' => null,
            ]);

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'charity_campaign',
                'subject_id' => (string) $locked->id,
                'action' => 'CHARITY_CAMPAIGN_REJECTED',
                'decision_code' => 'REJECTED',
                'reason' => mb_substr($reason, 0, 255),
                'context' => [
                    'action_key' => $action,
                    'execution_mode' => $owner ? 'owner_direct' : 'independent',
                    'owner_directive' => $owner,
                    'previous_status' => 'pending_approval',
                ],
                'severity' => 'warning',
            ]);

            return $locked;
        }, 3);

        $campaign->setRawAttributes($updated->getAttributes(), true);

        return $campaign;
    }

    /**
     * إلغاء نهائي: يُغلق باب التبرّع ويُبقي كلّ ما جُمِع.
     *
     * **ولا يُستأنف بعده.** ومن يستأنف بعد إلغاءٍ نهائيّ يعيد فتح بابٍ
     * أُغلق بقرار — فيُشترط للاستئناف حالُ `paused` وحدها (وهو ما تفعله
     * `approveCampaign`)، ولا يُقبل `cancelled` فيها.
     *
     * ومصيرُ المال يُكتب في التدقيق قبل الفعل: كم تبرّعاً، وبكم، وكم منه
     * لم يُسوَّ بعد — فلا يُغلق الملفّ ويُنسى حقُّ الجمعية.
     */
    public function cancelCampaign(CharityCampaign $campaign, User $admin, string $reason, ?string $ownerCode = null): CharityCampaign
    {
        $action = 'charity.cancel.campaign';
        $reason = trim($reason);
        if ($reason === '') {
            throw new \RuntimeException('سبب الإلغاء مطلوب');
        }

        $fingerprint = $this->ownerApprovalFingerprint($admin, $action, $campaign, $ownerCode, $reason);

        $updated = DB::transaction(function () use ($campaign, $admin, $reason, $action, $fingerprint) {
            $locked = CharityCampaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            if (!in_array($locked->status, ['active', 'paused'], true)) {
                throw new \RuntimeException('لا تُلغى إلا حملةٌ نشطة أو موقوفة');
            }

            $owner = $this->assertOwnerApproval($admin, $action, $locked, $reason, $fingerprint);

            $money = Donation::where('campaign_id', $locked->id)
                ->selectRaw('COUNT(*) as donation_count, COALESCE(SUM(amount), 0) as total_amount, COALESCE(SUM(CASE WHEN settlement_id IS NULL THEN net_to_charity ELSE 0 END), 0) as unsettled_net')
                ->first();

            $locked->update([
                'status' => 'cancelled',
                'cancellation_reason' => mb_substr($reason, 0, 500),
            ]);

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'charity_campaign',
                'subject_id' => (string) $locked->id,
                'action' => 'CHARITY_CAMPAIGN_CANCELLED',
                'decision_code' => 'CANCELLED',
                'reason' => mb_substr($reason, 0, 255),
                'context' => [
                    'action_key' => $action,
                    'execution_mode' => $owner ? 'owner_direct' : 'independent',
                    'owner_directive' => $owner,
                    'donation_count' => (int) ($money->donation_count ?? 0),
                    'donations_total' => (string) ($money->total_amount ?? '0'),
                    'unsettled_net_to_charity' => (string) ($money->unsettled_net ?? '0'),
                    'reversal_note' => 'التبرعات والإيصالات والقيود تبقى؛ لا يُردّ مالٌ تلقائياً بالإلغاء',
                ],
                'severity' => 'critical',
            ]);

            return $locked;
        }, 3);

        $campaign->setRawAttributes($updated->getAttributes(), true);

        return $campaign;
    }

    /**
     * إغلاق حملةٍ بلغت هدفها أو انتهى أجلُها.
     *
     * الإغلاقُ ليس إلغاءً: لم يُقطع شيءٌ قبل موعده، بل انتهى ما بدأ.
     * ويُشترط أحدُ السببين الحقيقيّين — بلوغ الهدف أو انقضاء الأجل —
     * فلا تُغلق حملةٌ ما زالت تجمع بلا سبب.
     */
    public function closeCampaign(CharityCampaign $campaign, User $admin, string $reason, ?string $ownerCode = null): CharityCampaign
    {
        $action = 'charity.close.campaign';
        $reason = trim($reason);
        if ($reason === '') {
            throw new \RuntimeException('سبب الإغلاق مطلوب');
        }

        $fingerprint = $this->ownerApprovalFingerprint($admin, $action, $campaign, $ownerCode, $reason);

        $updated = DB::transaction(function () use ($campaign, $admin, $reason, $action, $fingerprint) {
            $locked = CharityCampaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            if (!in_array($locked->status, ['active', 'paused'], true)) {
                throw new \RuntimeException('لا تُغلق إلا حملةٌ نشطة أو موقوفة');
            }

            $reachedGoal = (float) $locked->current_amount >= (float) $locked->target_amount;
            $pastDeadline = $locked->deadline_at !== null && $locked->deadline_at->isPast();
            if (!$reachedGoal && !$pastDeadline) {
                throw new \RuntimeException('لا تُغلق حملةٌ لم تبلغ هدفها ولم ينقض أجلها');
            }

            $owner = $this->assertOwnerApproval($admin, $action, $locked, $reason, $fingerprint);

            $locked->update(['status' => 'completed']);

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'charity_campaign',
                'subject_id' => (string) $locked->id,
                'action' => 'CHARITY_CAMPAIGN_CLOSED',
                'decision_code' => 'COMPLETED',
                'reason' => mb_substr($reason, 0, 255),
                'context' => [
                    'action_key' => $action,
                    'execution_mode' => $owner ? 'owner_direct' : 'independent',
                    'reached_goal' => $reachedGoal,
                    'past_deadline' => $pastDeadline,
                    'current_amount' => (string) $locked->current_amount,
                    'target_amount' => (string) $locked->target_amount,
                ],
                'severity' => 'info',
            ]);

            return $locked;
        }, 3);

        $campaign->setRawAttributes($updated->getAttributes(), true);

        return $campaign;
    }

    /**
     * أرشفة حملةٍ انتهت. لا تغيّر حكمًا ولا مالًا، وتُخرجها من قوائم العمل.
     * ولا تُؤرشف حملةٌ نشطة: الأرشفةُ على المنتهي لا على الجاري.
     */
    public function archiveCampaign(CharityCampaign $campaign, User $admin, string $reason, ?string $ownerCode = null): CharityCampaign
    {
        $action = 'charity.archive.campaign';
        $reason = trim($reason);
        if ($reason === '') {
            throw new \RuntimeException('سبب الأرشفة مطلوب');
        }

        $fingerprint = $this->ownerApprovalFingerprint($admin, $action, $campaign, $ownerCode, $reason);

        $updated = DB::transaction(function () use ($campaign, $admin, $reason, $action, $fingerprint) {
            $locked = CharityCampaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            if (!in_array($locked->status, ['completed', 'cancelled', 'rejected'], true)) {
                throw new \RuntimeException('تُؤرشف الحملة المنتهية أو الملغاة أو المرفوضة فقط');
            }

            $owner = $this->assertOwnerApproval($admin, $action, $locked, $reason, $fingerprint);

            $previous = $locked->status;
            $locked->update(['status' => 'archived']);

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'charity_campaign',
                'subject_id' => (string) $locked->id,
                'action' => 'CHARITY_CAMPAIGN_ARCHIVED',
                'decision_code' => 'ARCHIVED',
                'reason' => mb_substr($reason, 0, 255),
                'context' => [
                    'action_key' => $action,
                    'execution_mode' => $owner ? 'owner_direct' : 'independent',
                    'previous_status' => $previous,
                ],
                'severity' => 'info',
            ]);

            return $locked;
        }, 3);

        $campaign->setRawAttributes($updated->getAttributes(), true);

        return $campaign;
    }

    // ============================================================
    // التسويات
    // ============================================================

    /**
     * إنشاء تسوية شهرية لمنظمة.
     *
     * تجمع كل donations المكتملة (status=completed، settlement_id=null) في الفترة
     * وتحسب الـ payable_amount = sum(net_to_charity).
     */
    private function unsettledDonations(CharityOrganization $org, Carbon $periodStart, Carbon $periodEnd): \Illuminate\Database\Eloquent\Builder
    {
        return Donation::where('org_id', $org->id)->pendingSettlement()
            ->whereBetween('donated_at', [$periodStart, $periodEnd]);
    }

    /** Read-only estimate; generation rechecks eligibility under row locks. */
    public function previewSettlement(CharityOrganization $org, Carbon $periodStart, Carbon $periodEnd): array
    {
        $row = $this->unsettledDonations($org, $periodStart, $periodEnd)
            ->selectRaw('COUNT(*) as donation_count, COUNT(DISTINCT campaign_id) as campaign_count, COALESCE(SUM(amount), 0) as total_donations, COALESCE(SUM(platform_fee), 0) as total_platform_fees, COALESCE(SUM(net_to_charity), 0) as payable_amount')
            ->first();
        return [
            'donation_count' => (int) $row->donation_count,
            'campaign_count' => (int) $row->campaign_count,
            'total_donations' => (string) $row->total_donations,
            'total_platform_fees' => (string) $row->total_platform_fees,
            'payable_amount' => (string) $row->payable_amount,
            'zone_code' => $org->zone_code,
        ];
    }

    public function generateSettlement(
        CharityOrganization $org,
        Carbon $periodStart,
        Carbon $periodEnd,
        User $admin,
    ): CharitySettlement {
        if ($periodStart->gte($periodEnd)) {
            throw new \RuntimeException('Period start must be before end');
        }

        return DB::transaction(function () use ($org, $periodStart, $periodEnd, $admin) {
            // اقفل donations لتجنب race
            $donations = $this->unsettledDonations($org, $periodStart, $periodEnd)
                ->lockForUpdate()
                ->get();

            if ($donations->isEmpty()) {
                throw new \RuntimeException('No unsettled donations in this period');
            }

            // Collection::sum يحوّل decimal إلى float؛ التسوية تجمع DECIMAL
            // حصراً بـ BCMath كي لا تضيع كسور المال مع كثرة التبرعات.
            $totalDonations = $this->sumMoney($donations, 'amount');
            $totalFees = $this->sumMoney($donations, 'platform_fee');
            $payableAmount = $this->sumMoney($donations, 'net_to_charity');
            $campaignIds = $donations->pluck('campaign_id')->unique();

            $settlement = CharitySettlement::create([
                'settlement_ulid' => (string) Str::ulid(),
                'org_id' => $org->id,
                'period_start' => $periodStart->toDateString(),
                'period_end' => $periodEnd->toDateString(),
                'donation_count' => $donations->count(),
                'campaign_count' => $campaignIds->count(),
                'total_donations' => $totalDonations,
                'total_platform_fees' => $totalFees,
                'payable_amount' => $payableAmount,
                'status' => 'pending',
                'generated_by_admin_id' => $admin->id,
            ]);

            // علم الـ donations
            Donation::whereIn('id', $donations->pluck('id'))->update([
                'settlement_id' => $settlement->id,
                'status' => 'settled',
            ]);

            $this->audit->record([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'charity_settlement',
                'subject_id' => (string)$settlement->id,
                'action' => 'CHARITY_SETTLEMENT_GENERATED',
                'decision_code' => 'OK',
                'severity' => 'info',
                'context' => [
                    'org_id' => $org->id,
                    'payable' => $payableAmount,
                    'donation_count' => $donations->count(),
                ],
            ]);

            return $settlement;
        });
    }

    public function markSettlementTransferred(
        CharitySettlement $settlement,
        User $admin,
        string $bankReference,
        ?string $notes = null,
    ): CharitySettlement {
        // توافقٌ مع العميل الإداري القديم، لكن بلا باب خلفي يغيّر الحالة
        // من دون دفتر: الحوالة البنكية تمر بمحرك الصرف نفسه.
        return $this->payoutSettlement($settlement, $admin, 'bank', $bankReference, null, $notes);
    }

    /**
     * AMIAL-CHARITY-PAYOUT-001 — **صرفُ التسوية: العهدةُ تُدان فعلاً.**
     *
     * ══════════════════════════════════════════════════════════════
     * كان الصرفُ حقلَ نصّ. `markSettlementTransferred` تكتب رقمَ حوالةٍ
     * وتُدوّن تدقيقاً، **ولا تمسّ الدفتر**. و`CHARITY_ESCROW` — الذي
     * يُدائَن في كلّ تبرّع — لم يكن يُدان في المشروع كلِّه، فالعهدةُ
     * تكبر بلا سقفٍ والالتزامُ لا يُطفأ.
     *
     * وثلاثُ قنواتٍ يسألها من يتسلّم المال:
     *
     *  · `wallet` — إلى محفظة أميال باي: رصيدٌ يزيد فوراً، والقيدُ
     *    مدين العهدة / دائن محفظة المستلم.
     *  · `agent`  — الوكيل يدفع نقداً ورقيّاً من درجه ويأخذ رصيداً
     *    إلكترونيّاً مقابله. نفسُ القيد، والمستلمُ حسابُ الوكيل.
     *  · `bank`   — حوالةٌ بنكيّة: مدين العهدة / دائن حساب المنصّة
     *    البنكيّ (أصلٌ ينقص).
     *
     * **والقيدُ يُربَط بالتسوية** (`payout_journal_entry_id`) — فبلا
     * رابطٍ يبقى الصرفُ رقماً في شاشةٍ لا أثراً يُتتبَّع.
     * ══════════════════════════════════════════════════════════════
     *
     * @param  'bank'|'wallet'|'agent'  $method
     */
    public function payoutSettlement(
        CharitySettlement $settlement,
        User $admin,
        string $method,
        string $reference,
        ?User $recipient = null,
        ?string $notes = null,
        ?string $ownerCode = null,
        ?string $ownerReason = null,
        ?string $expectedAmount = null,
    ): CharitySettlement {
        if (!in_array($method, ['bank', 'wallet', 'agent'], true)) {
            throw new \RuntimeException('قناةُ صرفٍ غير معروفة');
        }
        if ($settlement->status !== 'pending') {
            throw new \RuntimeException('التسوية ليست معلَّقة');
        }
        $self = (int) $settlement->generated_by_admin_id === (int) $admin->id;
        if ($self && (!$admin->isPlatformOwner() || $ownerCode === null)) {
            throw new \RuntimeException('لا يجوز لمن ولّد التسوية صرفها بنفسه دون تحقق المالك');
        }

        $payable = MoneyService::normalize((string) $settlement->payable_amount);
        if (bccomp($payable, '0', 4) <= 0) {
            throw new \RuntimeException('مبلغُ التسوية صفرٌ — لا شيء يُصرَف');
        }

        // **المستلمُ يُطلب لِما يحتاجه، ويُرفض لِما لا يحتاجه.** ولو قُبل
        // مستلمٌ مع الحوالة البنكيّة لظنّ من يقرأ الصفَّ أنّ محفظتَه
        // شُحنت — ولم تُشحن.
        if ($method !== 'bank' && !$recipient) {
            throw new \RuntimeException('لا بدّ من تحديد المستلم لهذه القناة');
        }
        // **العمودُ `type` لا `user_type`.** كُتب `user_type` من الذاكرة فقرأ
        // `null`، و`(int) null !== 1` صحيحٌ دائماً — فكان يرفض **كلَّ** وكيل.
        // حارسٌ واحدٌ كشفه، ولا قراءةٌ كانت لتكشفه.
        if ($method === 'agent' && $recipient && (int) $recipient->type !== AGENT_TYPE) {
            throw new \RuntimeException('الحساب المحدَّد ليس وكيلاً');
        }
        if ($method === 'wallet' && $recipient) {
            $orgPhone = (string) ($settlement->organization?->contact_phone ?? '');
            if ($orgPhone === '' || !in_array((string) $recipient->phone, \App\Support\Phone::variants($orgPhone), true)) {
                throw new \RuntimeException('محفظة الصرف يجب أن تكون مرتبطة برقم الجمعية الموثّق');
            }
        }

        $reason = trim((string) $ownerReason);
        $proof = null;
        if ($self) {
            if ($expectedAmount === null || !preg_match('/^\d{1,20}(?:\.\d{1,4})?$/D', $expectedAmount)
                || bccomp($payable, $expectedAmount, 4) !== 0) {
                throw new \DomainException('STALE_PAYOUT');
            }
            $proof = app(OwnerDirectiveService::class)->verifyCharityPayout(
                $admin, $ownerCode, $reason,
                $this->payoutSubject($settlement, $recipient, $method, $reference)
            );
        }

        return DB::transaction(function () use ($settlement, $admin, $method, $reference, $recipient, $notes, $payable, $proof, $reason) {
            // ══════════════════════════════════════════════════════════
            //  **الفحصُ يُعاد داخل القفل** — القاعدة الأولى، الطبقة التاسعة.
            //
            //  كان فحصُ «معلَّقة» أعلاه **خارج المعاملة وبلا قفل**، وهو
            //  يمرّ في كلّ اختبارٍ متتابعٍ لأنّ لا أحدَ يتحرّك بين
            //  السطرين. وتحت طلبين متزامنين يمرّان معاً:
            //
            //    · `FinancialGuardService::credit` **يشحن الرصيد مرّتين**،
            //    · و`LedgerService::post` يجد المفتاحَ نفسَه فيُرجع القيدَ
            //      القائم **بصمتٍ ولا يرمي**.
            //
            //  فالنتيجة: مالٌ يُخلق من العدم بقيدٍ واحد — **كسرُ حِفظ
            //  المال**، وهو أخطرُ ما يقع في هذا المشروع.
            //
            //  والقفلُ على صفّ التسوية يُسلسل الطلبين، فيرى الثاني حالةَ
            //  الأوّل بعد كتابتها. (كشفه محورُ المعايير في مراجعةٍ آليّة.)
            // ══════════════════════════════════════════════════════════
            $locked = CharitySettlement::whereKey($settlement->id)->lockForUpdate()->first();

            if (! $locked || $locked->status !== 'pending') {
                throw new \RuntimeException('التسوية ليست معلَّقة');
            }

            if ((int) $locked->generated_by_admin_id !== (int) $settlement->generated_by_admin_id
                || (int) $locked->org_id !== (int) $settlement->org_id
                || bccomp((string) $locked->payable_amount, $payable, 4) !== 0
                || $locked->payout_journal_entry_id || $locked->transferred_at) {
                throw new \DomainException('STALE_PAYOUT');
            }
            if ((int) $locked->generated_by_admin_id === (int) $admin->id) {
                if ($proof === null) throw new \DomainException('INDEPENDENT_APPROVAL_REQUIRED');
                $org = CharityOrganization::whereKey($locked->org_id)->lockForUpdate()->firstOrFail();
                if (!$org->is_active || $org->verification_status !== 'verified') {
                    throw new \DomainException('ORG_NOT_VERIFIED');
                }
                if ($recipient) {
                    $recipient = User::whereKey($recipient->id)->lockForUpdate()->firstOrFail();
                    if (!$recipient->is_active || (int) $recipient->id === (int) $admin->id
                        || ($method === 'agent' && (int) $recipient->type !== AGENT_TYPE)
                        || ($method === 'wallet' && (!$org->contact_phone
                            || !in_array((string) $recipient->phone, \App\Support\Phone::variants($org->contact_phone), true)))) {
                        throw new \DomainException('INVALID_PAYOUT_RECIPIENT');
                    }
                }
                app(OwnerDirectiveService::class)->assertCharityPayoutCurrent(
                    $admin, $reason, $this->payoutSubject($locked, $recipient, $method, $reference), $proof
                );
            }
            $settlement = $locked;

            /** @var LedgerService $ledger */
            $ledger = app(LedgerService::class);

            $escrow = $ledger->getOrCreateSystemAccount(
                'CHARITY_ESCROW', 'liability', 'عهدة التبرعات (قبل التسوية)', 'credit');

            if ($method === 'bank') {
                $creditAccount = $ledger->getOrCreateSystemAccount(
                    'TREASURY_BANK', 'asset', 'حساب المنصّة البنكيّ', 'debit')->account_code;
            } else {
                // **الرصيدُ يُشحن قبل القيد وداخل نفس المعاملة** — فلو سقط
                // القيد رُدّت الشحنة معه. والعكسُ يُنتج رصيداً بلا قيد.
                app(FinancialGuardService::class)->credit(
                    $recipient->id, $payable, 'charity_settlement_payout');

                $creditAccount = $ledger->getOrCreateUserWallet($recipient->id)->account_code;
            }

            $entry = $ledger->post(
                sourceType: 'charity_settlement',
                sourceId: $settlement->settlement_ulid,
                description: "صرفُ تسوية تبرّعات #{$settlement->id} عبر {$method}",
                lines: [
                    ['account' => $escrow->account_code, 'direction' => 'debit', 'amount' => $payable],
                    ['account' => $creditAccount, 'direction' => 'credit', 'amount' => $payable],
                ],
                idempotencyKey: 'charity_payout:' . $settlement->settlement_ulid,
                createdByUserId: $admin->id,
                metadata: ['method' => $method, 'reference' => $reference],
            );

            $settlement->update([
                'status' => 'transferred',
                'transferred_at' => now(),
                'bank_transfer_reference' => mb_substr($reference, 0, 100),
                'transfer_notes' => $notes ? mb_substr($notes, 0, 500) : null,
                'transferred_by_admin_id' => $admin->id,
                'payout_method' => $method,
                'payout_user_id' => $recipient?->id,
                'payout_journal_entry_id' => $entry->id,
            ]);

            $auditId = $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'charity_settlement',
                'subject_id' => (string) $settlement->id,
                'action' => 'CHARITY_SETTLEMENT_PAID_OUT',
                'decision_code' => 'PAID',
                'severity' => 'warning',
                'context' => [
                    'method' => $method,
                    'amount' => $payable,
                    'recipient_user_id' => $recipient?->id,
                    'reference' => $reference,
                    'journal_entry_id' => $entry->id,
                    'owner_direct' => $proof !== null,
                    'owner_reason' => $proof !== null ? $reason : null,
                ],
            ]);

            if (!$auditId) throw new \RuntimeException('تعذّر تسجيل تدقيق الصرف');
            return $settlement->refresh();
        });
    }

    private function payoutSubject(CharitySettlement $row, ?User $recipient, string $method, string $reference): array
    {
        return [
            'settlement' => $row->settlement_ulid, 'org' => (int) $row->org_id,
            'maker' => (int) $row->generated_by_admin_id,
            'amount' => MoneyService::normalize((string) $row->payable_amount),
            'method' => $method, 'reference' => $reference,
            'recipient' => $recipient?->id, 'phone' => $recipient?->phone,
        ];
    }

    /** @param \Illuminate\Support\Collection<int, Donation> $donations */
    private function sumMoney($donations, string $column): string
    {
        $total = '0.0000';
        foreach ($donations as $donation) {
            $total = bcadd($total, (string) $donation->{$column}, 4);
        }
        return $total;
    }
}
