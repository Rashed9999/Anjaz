<?php

namespace Tests\Feature;

use App\Models\CharityCampaign;
use App\Models\CharityCategory;
use App\Models\CharityOrganization;
use App\Models\Donation;
use App\Models\User;
use App\Services\CharityService;
use App\Services\OwnerActionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * AMIAL-OWNER-CONTROL-360 — دورة حياة الحملة: رفض · إلغاء · إغلاق · أرشفة.
 *
 * الحرّاس هنا على القيود التي لا تُرى بفتح الشاشة:
 *   - الرفض لا يُحوّل حملةً نشطة، ولا يمحي تبرّعًا.
 *   - الإلغاء يُغلق الباب ولا يمحو السجلّ المالي، ولا يُستأنف بعده.
 *   - الإغلاق لا يقع بلا سببٍ حقيقيّ (هدفٌ بلُغ أو أجلٌ انقضى).
 *   - الأرشفة على المنتهي وحده، لا على الجاري.
 *   - كلّ فعلٍ حرجٍ يترك أثرًا في سجلّ التدقيق.
 */
class CharityCampaignLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private CharityService $service;
    private User $admin;
    private CharityOrganization $org;
    private CharityCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->service = app(CharityService::class);
        $this->admin = User::factory()->create();

        $this->category = CharityCategory::updateOrCreate(['code' => 'medical'], [
            'code' => 'medical', 'name_ar' => 'علاج', 'sort_order' => 1, 'is_active' => true,
        ]);

        $this->org = CharityOrganization::create([
            'org_ulid' => 'CHLIFE0001000000000000000A',
            'name_ar' => 'منظمة دورة الحياة',
            'license_number' => 'LIC-LIFE-001',
            'description_ar' => 'وصف',
            'contact_phone' => '+967100000088',
            'verification_status' => 'pending_verification',
            'is_active' => true,
            'zone_code' => 'SOUTH',
        ]);
        $this->service->verifyOrganization($this->org, $this->admin);
    }

    private function campaign(string $status, array $overrides = []): CharityCampaign
    {
        return CharityCampaign::create(array_merge([
            'campaign_ulid' => strtoupper((string) \Illuminate\Support\Str::ulid()),
            'org_id' => $this->org->id,
            'category_id' => $this->category->id,
            'title_ar' => 'حملة اختبار',
            'description_ar' => 'وصف كافٍ للاختبار',
            'target_amount' => '1000.0000',
            'current_amount' => '0.0000',
            'platform_fee_collected' => '0.0000',
            'status' => $status,
            'zone_code' => 'SOUTH',
            'created_by_admin_id' => $this->admin->id,
        ], $overrides));
    }

    private function donation(CharityCampaign $campaign, string $amount = '100.0000'): Donation
    {
        return Donation::create([
            'donation_ulid' => strtoupper((string) \Illuminate\Support\Str::ulid()),
            'campaign_id' => $campaign->id,
            'org_id' => $this->org->id,
            'donor_user_id' => $this->admin->id,
            'wallet_transaction_id' => 'CHLIFE'.strtoupper(bin2hex(random_bytes(6))),
            'amount' => $amount,
            'platform_fee' => '2.0000',
            'net_to_charity' => bcsub($amount, '2.0000', 4),
            'status' => 'completed',
            'donated_at' => now(),
            'zone_code' => 'SOUTH',
        ]);
    }

    public function test_reject_pending_campaign_keeps_record_and_reason(): void
    {
        $campaign = $this->campaign('pending_approval');

        $this->service->rejectCampaign($campaign, $this->admin, 'المستندات غير مكتملة ولا يجوز الاعتماد');

        $this->assertDatabaseHas('charity_campaigns', [
            'id' => $campaign->id,
            'status' => 'rejected',
        ]);
        $this->assertStringContainsString('المستندات', (string) $campaign->fresh()->rejection_reason);
        $this->assertDatabaseHas('audit_decisions', [
            'subject_type' => 'charity_campaign',
            'subject_id' => (string) $campaign->id,
            'action' => 'CHARITY_CAMPAIGN_REJECTED',
        ]);
    }

    public function test_cannot_reject_a_campaign_that_is_not_pending(): void
    {
        $campaign = $this->campaign('active');

        $this->expectException(\RuntimeException::class);
        $this->service->rejectCampaign($campaign, $this->admin, 'سببٌ كافٍ للرفض');
    }

    public function test_cancel_closes_intake_but_preserves_donations_and_blocks_resume(): void
    {
        $campaign = $this->campaign('active', ['current_amount' => '100.0000']);
        $donation = $this->donation($campaign);

        $this->service->cancelCampaign($campaign, $this->admin, 'إلغاء نهائي بقرار المالك لسببٍ تشغيلي');

        $this->assertSame('cancelled', $campaign->fresh()->status);
        // المال محفوظ: التبرّع والإيصال لا يُحذفان بالإلغاء.
        $this->assertDatabaseHas('donations', ['id' => $donation->id, 'status' => 'completed']);

        // ولا يُعاد فتح الباب بإجراء «الاستئناف» نفسه.
        $this->expectException(\RuntimeException::class);
        $this->service->approveCampaign($campaign->fresh(), $this->admin);
    }

    public function test_cancel_records_money_fate_in_critical_audit(): void
    {
        $campaign = $this->campaign('paused', ['current_amount' => '300.0000']);
        $this->donation($campaign, '300.0000');

        $this->service->cancelCampaign($campaign, $this->admin, 'إلغاءٌ بعد توقّفٍ لسببٍ تشغيلي');

        $row = \DB::table('audit_decisions')
            ->where('subject_type', 'charity_campaign')
            ->where('subject_id', (string) $campaign->id)
            ->where('action', 'CHARITY_CAMPAIGN_CANCELLED')
            ->first();

        $this->assertNotNull($row);
        $context = json_decode((string) $row->context, true);
        $this->assertSame(1, $context['donation_count']);
        $this->assertSame('300.0000', (string) $context['donations_total']);
        $this->assertArrayHasKey('unsettled_net_to_charity', $context);
    }

    public function test_close_requires_goal_reached_or_deadline_passed(): void
    {
        $campaign = $this->campaign('active', ['current_amount' => '10.0000', 'deadline_at' => now()->addMonth()]);

        try {
            $this->service->closeCampaign($campaign, $this->admin, 'إغلاقٌ مبكرٌ بلا سببٍ حقيقيّ');
            $this->fail('أُغلقت حملةٌ لم تبلغ هدفها ولم ينقض أجلها');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('هدفها', $e->getMessage());
        }

        $campaign->update(['current_amount' => '1000.0000']);
        $this->service->closeCampaign($campaign->fresh(), $this->admin, 'بلغت الحملة هدفها المعلن');
        $this->assertSame('completed', $campaign->fresh()->status);
    }

    public function test_close_accepts_expired_deadline(): void
    {
        $campaign = $this->campaign('active', [
            'current_amount' => '10.0000',
            'deadline_at' => now()->subDay(),
        ]);

        $this->service->closeCampaign($campaign, $this->admin, 'انقضى أجل الحملة المعلن');

        $this->assertSame('completed', $campaign->fresh()->status);
        $this->assertDatabaseHas('audit_decisions', [
            'subject_id' => (string) $campaign->id,
            'action' => 'CHARITY_CAMPAIGN_CLOSED',
        ]);
    }

    public function test_archive_only_for_terminal_campaigns(): void
    {
        $active = $this->campaign('active');

        try {
            $this->service->archiveCampaign($active, $this->admin, 'أرشفة حملةٍ ما زالت تجمع');
            $this->fail('أُرشفت حملةٌ نشطة');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('المنتهية', $e->getMessage());
        }

        $cancelled = $this->campaign('cancelled');
        $this->service->archiveCampaign($cancelled, $this->admin, 'أرشفة حملةٍ ملغاةٍ بعد انتهاء أثرها');

        $this->assertSame('archived', $cancelled->fresh()->status);
    }

    public function test_policy_classifies_new_lifecycle_actions_as_owner_direct(): void
    {
        foreach ([
            'charity.reject.campaign',
            'charity.cancel.campaign',
            'charity.close.campaign',
            'charity.archive.campaign',
        ] as $key) {
            $this->assertSame(
                OwnerActionPolicy::OWNER_DIRECT,
                OwnerActionPolicy::level($key),
                "المفتاح $key غير مصنَّف"
            );
        }
    }

    public function test_draft_campaign_can_be_edited_with_before_after_audit(): void
    {
        $draft = $this->campaign('draft', ['title_ar' => 'العنوان القديم', 'target_amount' => '1000.0000']);

        $this->service->updateCampaign($draft, [
            'title_ar' => 'العنوان الجديد',
            'target_amount' => '2500.0000',
            'reason' => 'تصحيح الهدف قبل الإرسال للاعتماد',
        ], $this->admin);

        $fresh = $draft->fresh();
        $this->assertSame('العنوان الجديد', $fresh->title_ar);
        $this->assertSame('2500.0000', (string) $fresh->target_amount);

        $row = \DB::table('audit_decisions')
            ->where('subject_type', 'charity_campaign')
            ->where('subject_id', (string) $draft->id)
            ->where('action', 'CHARITY_CAMPAIGN_EDITED')
            ->first();

        $this->assertNotNull($row);
        $context = json_decode((string) $row->context, true);
        $this->assertSame('العنوان القديم', $context['before']['title_ar']);
        $this->assertSame('العنوان الجديد', $context['after']['title_ar']);
        $this->assertArrayHasKey('target_amount', $context['after']);
    }

    public function test_only_drafts_can_be_edited(): void
    {
        $active = $this->campaign('active');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('المسودة وحدها');
        $this->service->updateCampaign($active, ['title_ar' => 'تغييرٌ بعد الاعتماد'], $this->admin);
    }

    public function test_edit_rejects_a_past_deadline(): void
    {
        $draft = $this->campaign('draft');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('الماضي');
        $this->service->updateCampaign($draft, ['deadline_at' => now()->subDay()->toDateString()], $this->admin);
    }

    public function test_policy_classifies_campaign_edit_as_owner_direct(): void
    {
        $this->assertSame(OwnerActionPolicy::OWNER_DIRECT, OwnerActionPolicy::level('charity.edit.campaign'));
    }

    public function test_rejected_campaign_can_be_returned_to_draft_for_correction(): void
    {
        $campaign = $this->campaign('pending_approval');
        $this->service->rejectCampaign($campaign, $this->admin, 'وصفٌ ناقص يحتاج تصحيحًا من الجمعية');

        $this->service->reopenCampaign($campaign->fresh(), $this->admin, 'صحّحت الجمعية الوصف وأعادته للمراجعة');

        $fresh = $campaign->fresh();
        $this->assertSame('draft', $fresh->status);
        $this->assertNull($fresh->rejection_reason);

        $row = \DB::table('audit_decisions')
            ->where('subject_id', (string) $campaign->id)
            ->where('action', 'CHARITY_CAMPAIGN_REOPENED')
            ->first();

        $this->assertNotNull($row);
        $context = json_decode((string) $row->context, true);
        $this->assertStringContainsString('وصفٌ ناقص', (string) $context['previous_rejection_reason']);
    }

    public function test_only_rejected_campaigns_can_be_reopened(): void
    {
        $active = $this->campaign('active');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('المرفوضة وحدها');
        $this->service->reopenCampaign($active, $this->admin, 'إعادةٌ بلا رفضٍ سابق');
    }

    public function test_reopen_is_classified_owner_direct(): void
    {
        $this->assertSame(OwnerActionPolicy::OWNER_DIRECT, OwnerActionPolicy::level('charity.reopen.campaign'));
    }
}
