<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ApprovalService;
use App\Services\LedgerService;
use App\Services\PlatformRoleService;
use App\Services\Vault\DigitalVaultService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * AMIAL-VAULT-ADMIN-TEST-001 — اختبارات مركز الأرشيف المصرفي وصلاحيات RBAC الصارمة.
 */
class AmialVaultAdminCenterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
    }

    private function operatorWithRole(string $roleCode): User
    {
        $user = User::factory()->create([
            'type' => ADMIN_TYPE,
            'role' => 'admin',
            'zone_code' => 'SOUTH',
        ]);
        app(PlatformRoleService::class)->assign($user, $roleCode);

        return $user->fresh();
    }

    /** @test */
    public function auditor_can_view_vault_and_download_sealed_documents_but_cannot_execute_any_write_action(): void
    {
        $auditor = $this->operatorWithRole(PlatformRoleService::AUDITOR);
        $customer = User::factory()->create(['type' => CUSTOMER_TYPE]);

        $doc = app(DigitalVaultService::class)->depositContent(
            category: 'statement',
            titleAr: 'كشف حساب رقابي مختوم',
            subjectType: 'user',
            subjectId: $customer->id,
            sourceType: 'statement',
            sourceId: 'STMT-AUD-1',
            rawBytes: 'SEALED-PDF-CONTENT',
            mimeType: 'application/pdf',
            extension: 'pdf',
        );

        // القراءة مسموحة للمدقق
        $this->actingAs($auditor, 'user')
            ->get(route('admin.amial.vault.index'))
            ->assertOk()
            ->assertSee('AMIAL VAULT');

        // تنزيل الوثيقة المختومة مسموح للمدقق ويُسجَّل في سجل الوصول
        $download = $this->actingAs($auditor, 'user')
            ->get(route('admin.amial.vault.documents.download', ['ulid' => $doc->vault_ulid]));
        $download->assertOk();
        $this->assertSame('SEALED-PDF-CONTENT', $download->getContent());
        $this->assertDatabaseHas('pii_access_logs', [
            'actor_user_id' => $auditor->id,
            'subject_type' => 'archive_document',
            'subject_id' => $doc->id,
            'access_type' => 'download',
        ]);

        // جميع مسارات الكتابة محظورة (403) على المدقق الداخلي
        $this->actingAs($auditor, 'user')
            ->post(route('admin.amial.vault.legal-holds.store'), [
                'subject_type' => 'user',
                'subject_id' => (string) $customer->id,
                'reason_ar' => 'محاولة كتابة من مدقق',
            ])
            ->assertForbidden();

        $this->actingAs($auditor, 'user')
            ->post(route('admin.amial.vault.exports.store'), [
                'scope_type' => 'customer_360',
                'target_ref' => (string) $customer->id,
                'format' => 'pdf',
                'reason_ar' => 'محاولة تصدير من مدقق',
            ])
            ->assertForbidden();

        $this->actingAs($auditor, 'user')
            ->post(route('admin.amial.vault.integrity.run'), ['scope' => 'full'])
            ->assertForbidden();
    }

    /** @test */
    public function unified_search_masks_phone_by_default_and_reveals_only_with_pii_permission(): void
    {
        $customer = User::factory()->create([
            'type' => CUSTOMER_TYPE,
            'f_name' => 'سالم',
            'l_name' => 'الأرشيف',
            'phone' => '967771234567',
        ]);

        $auditor = $this->operatorWithRole(PlatformRoleService::AUDITOR);
        $this->assertFalse($auditor->hasPlatformPermission('platform.customers.pii.reveal'));

        $maskedHtml = $this->actingAs($auditor, 'user')
            ->get(route('admin.amial.vault.index', ['q' => (string) $customer->id]))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('967771234567', $maskedHtml);
        $this->assertStringContainsString('967••••67', $maskedHtml);

        $admin = $this->operatorWithRole(PlatformRoleService::ADMIN);
        $this->assertTrue($admin->hasPlatformPermission('platform.customers.pii.reveal'));

        $revealedHtml = $this->actingAs($admin, 'user')
            ->get(route('admin.amial.vault.index', ['q' => (string) $customer->id]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('967771234567', $revealedHtml);
    }

    /** @test */
    public function admin_center_renders_time_machine_money_flow_and_executes_four_eyes_workflows(): void
    {
        $maker = $this->operatorWithRole(PlatformRoleService::COMPLIANCE);
        $checker = $this->operatorWithRole(PlatformRoleService::ADMIN);
        $customer = User::factory()->create(['type' => CUSTOMER_TYPE]);

        // ترحيل قيد متوازن في الدفتر لاختبار آلة الزمن ومستكشف الأموال من الواجهة
        $ledger = app(LedgerService::class);
        $walletAcc = $ledger->getOrCreateAccount(
            'CUST_TM_UI_' . $customer->id,
            'محفظة عميل اختبار الواجهة',
            'liability',
            $customer->id,
            'YER'
        );
        $cashAcc = $ledger->getOrCreateAccount(
            'PLAT_CASH_UI',
            'خزينة المنصة',
            'asset',
            null,
            'YER'
        );

        $entry = $ledger->postBalanced(
            sourceType: 'agent_deposit',
            sourceId: 'TX-VAULT-UI-1',
            lines: [
                ['account_id' => $cashAcc->id, 'direction' => 'debit', 'amount' => '75000.0000'],
                ['account_id' => $walletAcc->id, 'direction' => 'credit', 'amount' => '75000.0000'],
            ],
            idempotencyKey: 'vault-ui-test-1',
            descriptionAr: 'إيداع اختبار الأرشيف',
        );

        // ١. آلة الزمن المالية من الواجهة
        $this->actingAs($maker, 'user')
            ->get(route('admin.amial.vault.index', [
                'tm_user_id' => $customer->id,
                'tm_as_of' => now()->addMinute()->format('Y-m-d H:i:s'),
            ]))
            ->assertOk()
            ->assertSee('75000.0000');

        // ٢. مستكشف حركة الأموال يعرض الطبقتين (المثبتة والتحليلية) بوضوح
        $this->actingAs($maker, 'user')
            ->get(route('admin.amial.vault.index', ['flow_ref' => $entry->entry_ulid]))
            ->assertOk()
            ->assertSee('proven_accounting')
            ->assertSee('analytical_heuristic')
            ->assertSee($entry->entry_ulid);

        // ٣. طلب فرض تجميد قانوني من الواجهة -> ينتظر موافقة موظف ثانٍ ثم يُفعَّل
        $this->actingAs($maker, 'user')
            ->post(route('admin.amial.vault.legal-holds.store'), [
                'subject_type' => 'user',
                'subject_id' => (string) $customer->id,
                'case_reference' => 'CASE-2026-99',
                'reason_ar' => 'تحقيق رقابي على الحساب',
            ])
            ->assertRedirect(route('admin.amial.vault.index'));

        $hold = DB::table('archive_legal_holds')->where('subject_id', (string) $customer->id)->first();
        $this->assertNotNull($hold);
        $this->assertSame('pending_approval', $hold->status);

        app(ApprovalService::class)->approve($checker, (int) $hold->place_approval_request_id, 'اعتماد التجميد');
        $this->assertSame('active', DB::table('archive_legal_holds')->where('id', $hold->id)->value('status'));

        // ٤. طلب تصدير حزمة أرشيفية خاضع للموافقة الثنائية
        $this->actingAs($maker, 'user')
            ->post(route('admin.amial.vault.exports.store'), [
                'scope_type' => 'customer_360',
                'target_ref' => (string) $customer->id,
                'format' => 'pdf',
                'reason_ar' => 'نسخة رقابية رسمية لملف العميل',
            ])
            ->assertRedirect(route('admin.amial.vault.index'));

        $export = DB::table('report_exports')->where('report_type', 'vault_package')->first();
        $this->assertNotNull($export);
        $this->assertSame('pending', $export->status);
        $this->assertNotNull($export->approval_request_id);

        app(ApprovalService::class)->approve($checker, (int) $export->approval_request_id, 'اعتماد التصدير');
        $this->assertSame('ready', DB::table('report_exports')->where('id', $export->id)->value('status'));

        // ٥. تشغيل جولة فحص السلامة من الواجهة
        $this->actingAs($maker, 'user')
            ->post(route('admin.amial.vault.integrity.run'), ['scope' => 'ledger_zero_sum'])
            ->assertRedirect(route('admin.amial.vault.index'));

        $this->assertDatabaseHas('archive_integrity_runs', [
            'scope' => 'ledger_zero_sum',
            'status' => 'passed',
            'mismatch_count' => 0,
        ]);
    }
}
