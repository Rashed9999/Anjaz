<?php

namespace Tests\Feature;

use App\Models\Aml\AmlInvestigation;
use App\Models\Aml\AmlUserRiskProfile;
use App\Models\AmialNotification;
use App\Models\EMoney;
use App\Models\KycDocument;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\CustomerActionService;
use App\Services\ApprovalService;
use Illuminate\Support\Facades\Schema;
use App\Services\CustomerStatusResolver;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * AMIAL-CUSTOMER-CENTER-001 — الفصل ٠٢: مركز العملاء.
 *
 * **الشرط الذي يفرضه الفصل حرفياً:** «يجب أن يستطيع موظف خدمة العملاء إدارة
 * العميل **بالكامل من شاشة واحدة** دون الحاجة للانتقال بين أكثر من لوحة».
 *
 * ويشترط أيضاً — وهذه شروطٌ تُختبَر لا تُدَّعى:
 *   • **سجلّ تلقائيّ** لكلّ بحث وكلّ فتح ملفّ وكلّ إجراء.
 *   • **أداء**: فتح الملفّ ≤ ثانية، والبحث ≤ ٥٠٠ms.
 */
class CustomerCenterTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staff = $this->platformAdmin('967770003301');
        $this->customer = User::factory()->create([
            'type' => CUSTOMER_TYPE, 'phone' => '770003302',
            'f_name' => 'أحمد', 'l_name' => 'صالح', 'zone_code' => 'SOUTH',
        ]);
        EMoney::updateOrCreate(['user_id' => $this->customer->id],
            ['current_balance' => '150000', 'held_balance' => '20000', 'zone_code' => 'SOUTH']);
    }

    private function platformAdmin(string $phone): User
    {
        $u = User::factory()->create(['type' => ADMIN_TYPE, 'role' => 'super_admin', 'phone' => $phone]);
        $roleId = DB::table('roles')->whereNull('merchant_user_id')
            ->where('code', 'platform_admin')->value('id');
        DB::table('admin_user_roles')->insert([
            'user_id' => $u->id, 'role_id' => $roleId,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $u->fresh();
    }


    private function platformOperator(string $phone, string $roleCode): User
    {
        $u = User::factory()->create([
            'type' => ADMIN_TYPE, 'role' => 'admin', 'phone' => $phone,
        ]);
        $roleId = DB::table('roles')->whereNull('merchant_user_id')
            ->where('code', $roleCode)->value('id');
        DB::table('admin_user_roles')->insert([
            'user_id' => $u->id, 'role_id' => $roleId,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $u->fresh();
    }

    private function platformOperatorWithPermissions(string $phone, array $permissions): User
    {
        $u = User::factory()->create([
            'type' => ADMIN_TYPE, 'role' => 'admin', 'phone' => $phone,
        ]);
        // Use the same production grant service as the operator screen.
        // Explicit permissions also need a tab-access marker; otherwise
        // User::hasPlatformPermission() intentionally falls back to legacy roles.
        app(\App\Services\PlatformTabAccessService::class)->sync(
            $u,
            [],
            (int) $this->staff->id,
            $permissions,
        );

        return $u->fresh();
    }

    // ── مؤشرات المالك ───────────────────────────────────────────────────

    /** @test */
    public function owner_dashboard_returns_live_aggregates_and_is_not_visible_to_support_only(): void
    {
        User::factory()->create([
            'type' => CUSTOMER_TYPE,
            'phone' => '770003303',
            'f_name' => 'سارة',
            'l_name' => 'محمد',
            'zone_code' => 'NORTH',
            'is_temp_blocked' => 1,
            // Factory default is verified; keep this second dashboard fixture unverified.
            'is_kyc_verified' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($this->staff, 'user')
            ->getJson('/admin/amial/customer/dashboard')
            ->assertOk()
            ->assertJsonPath('meta.total_customers', 2)
            ->assertJsonPath('meta.frozen_customers', 1)
            ->assertJsonPath('meta.kyc_verified_customers', 1)
            ->assertJsonPath('meta.new_customers_30_days', 2);

        $this->assertCount(7, $response->json('meta.registration_trend'));
        $zones = collect($response->json('meta.zones'))->keyBy('zone_code');
        $this->assertSame(1, $zones->get('NORTH')['total'] ?? null);
        $this->assertNotEmpty($response->json('meta.as_of'));

        $support = $this->platformOperator('967770003304', 'platform_support');
        $this->actingAs($support, 'user')
            ->getJson('/admin/amial/customer/dashboard')
            ->assertForbidden();
    }

    /** @test */
    public function overview_does_not_subtract_held_balance_twice_from_available_balance(): void
    {
        $response = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/overview")
            ->assertOk()
            ->assertJsonPath('meta.wallet.current_balance', '150000.0000')
            ->assertJsonPath('meta.wallet.held_balance', '20000.0000')
            ->assertJsonPath('meta.wallet.available_balance', '150000.0000');

        $this->assertSame('reconciled', $response->json('meta.financial_truth.state'),
            'المحفظة المموّلة عند الإنشاء يجب أن تُسجّل بقيد افتتاحي متوازن.');
    }

    // ── شرط الوثيقة: شاشة واحدة ─────────────────────────────────────────

    /** @test */
    public function customer_center_kyc_and_profile_change_queues_mask_phone_and_audit_each_subject(): void
    {
        KycDocument::create([
            'user_id' => $this->customer->id,
            'doc_type' => KycDocument::TYPE_ID_FRONT,
            'encrypted_path' => 'kyc/test-customer-front.enc',
            'original_mime' => 'image/jpeg',
            'size_bytes' => 1024,
            'content_sha256' => str_repeat('a', 64),
            'status' => KycDocument::STATUS_PENDING,
        ]);

        $service = app(\App\Services\Kyc\ProfileChangeRequestService::class);
        $requestId = $service->open(
            $this->customer,
            'residence_governorate',
            $this->staff->id,
            'admin',
            'طلب العميل تحديث محافظة السكن بسبب انتقاله إلى عنوان جديد',
        );
        // Only submitted requests belong in the reviewer queue.
        $service->submit($requestId, $this->customer, 'صنعاء');

        $reviewer = $this->platformOperatorWithPermissions('967770003399', [
            'platform.customers.view',
            'platform.customers.kyc.view',
        ]);

        $kyc = $this->actingAs($reviewer, 'user')
            ->getJson(route('admin.amial.customer.ops.kyc'))
            ->assertOk();
        $kycRow = collect($kyc->json('meta.pending'))->firstWhere('user_id', $this->customer->id);
        $this->assertNotNull($kycRow);
        $this->assertNotSame($this->customer->phone, $kycRow['customer_phone']);

        $changes = $this->getJson(route('admin.amial.customer.ops.changes'))->assertOk();
        $changeRow = collect($changes->json('meta.items'))->firstWhere('user_id', $this->customer->id);
        $this->assertNotNull($changeRow);
        $this->assertNotSame($this->customer->phone, $changeRow['customer_phone']);

        $this->assertDatabaseHas('pii_access_logs', [
            'actor_user_id' => $reviewer->id,
            'subject_type' => 'user',
            'subject_id' => $this->customer->id,
            'field_name' => 'customer_center_kyc_pending',
            'access_type' => 'view',
        ]);
        $this->assertDatabaseHas('pii_access_logs', [
            'actor_user_id' => $reviewer->id,
            'subject_type' => 'user',
            'subject_id' => $this->customer->id,
            'field_name' => 'customer_center_profile_changes',
            'access_type' => 'view',
        ]);
    }

    /** @test */
    public function classic_kyc_queue_masks_phone_and_audits_queue_and_ocr_reads(): void
    {
        $document = KycDocument::create([
            'user_id' => $this->customer->id,
            'doc_type' => KycDocument::TYPE_ID_FRONT,
            'encrypted_path' => 'kyc/classic-queue-front.enc',
            'original_mime' => 'image/jpeg',
            'size_bytes' => 1024,
            'content_sha256' => str_repeat('b', 64),
            'status' => KycDocument::STATUS_PENDING,
        ]);

        $reviewer = $this->platformOperatorWithPermissions('967770003398', [
            'platform.customers.kyc.view',
        ]);

        $queue = $this->actingAs($reviewer, 'user')
            ->getJson(route('admin.amial.kyc.queue'))
            ->assertOk();
        $row = collect($queue->json('data.queue'))->firstWhere('user_id', $this->customer->id);
        $this->assertNotNull($row);
        $this->assertNotSame($this->customer->phone, $row['customer_phone']);

        $this->assertDatabaseHas('pii_access_logs', [
            'actor_user_id' => $reviewer->id,
            'subject_type' => 'user',
            'subject_id' => $this->customer->id,
            'field_name' => 'kyc_document_pending_queue',
            'access_type' => 'view',
        ]);

        $this->getJson(route('admin.amial.kyc.ocr', $document->id))->assertOk();
        $this->assertDatabaseHas('pii_access_logs', [
            'actor_user_id' => $reviewer->id,
            'subject_type' => 'user',
            'subject_id' => $this->customer->id,
            'field_name' => 'kyc_ocr_fields',
            'access_type' => 'view',
        ]);
    }

    /** @test */
    public function profile_change_queue_and_identity_state_are_audited_and_phone_is_masked(): void
    {
        $service = app(\App\Services\Kyc\ProfileChangeRequestService::class);
        $requestId = $service->open(
            $this->customer,
            'residence_governorate',
            $this->staff->id,
            'admin',
            'طلب العميل تحديث محافظة السكن بسبب انتقاله إلى عنوان جديد',
        );
        // Only submitted requests belong in the reviewer queue.
        $service->submit($requestId, $this->customer, 'صنعاء');

        $reviewer = $this->platformOperatorWithPermissions('967770003397', [
            'platform.customers.kyc.view',
        ]);

        $page = $this->actingAs($reviewer, 'user')
            ->get(route('admin.amial.kyc.changes.page'))
            ->assertOk();
        $maskedPhone = app(\App\Services\EncryptionService::class)
            ->maskPhone((string) $this->customer->phone);
        $page->assertDontSee($this->customer->phone)
            ->assertSee($maskedPhone);

        $this->assertDatabaseHas('pii_access_logs', [
            'actor_user_id' => $reviewer->id,
            'subject_type' => 'user',
            'subject_id' => $this->customer->id,
            'field_name' => 'profile_change_requests',
            'access_type' => 'view',
        ]);

        $this->getJson(route('admin.amial.kyc.changes.identity-state', $this->customer->id))
            ->assertOk();
        $this->assertDatabaseHas('pii_access_logs', [
            'actor_user_id' => $reviewer->id,
            'subject_type' => 'user',
            'subject_id' => $this->customer->id,
            'field_name' => 'profile_identity_state',
            'access_type' => 'view',
        ]);
    }

    /** @test */
    public function support_tab_is_readable_by_support_and_ticket_updates_are_audited(): void
    {
        $ticketId = DB::table('support_tickets')->insertGetId([
            'ticket_number' => 'TKT-CC-000001',
            'user_id' => $this->customer->id,
            'opened_by_admin_id' => $this->staff->id,
            'assigned_admin_id' => $this->staff->id,
            'category' => 'other',
            'priority' => 'normal',
            'status' => 'open',
            'subject' => 'اختبار تذكرة مركز العملاء',
            'description' => 'تذكرة اختبار للتحقق من ربط إجراءات الدعم.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $support = $this->platformOperator('967770003305', 'platform_support');
        $this->actingAs($support, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/support")
            ->assertOk()
            ->assertJsonPath('meta.tickets.0.id', $ticketId);

        $this->actingAs($this->staff, 'user')
            ->postJson("/admin/support-center/tickets/{$ticketId}/update", [
                'status' => 'investigating',
                'resolution_note' => 'بدأ الموظف مراجعة البلاغ والتواصل مع العميل لتحديد الحل المناسب.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticketId,
            'status' => 'investigating',
        ]);
        $this->assertDatabaseHas('support_ticket_events', [
            'ticket_id' => $ticketId,
            'event_type' => 'status_changed',
            'new_value' => 'investigating',
        ]);
    }

    /** @test */
    public function risk_requires_aml_permission_while_support_keeps_read_only_device_access(): void
    {
        $risk = $this->platformOperator('967770003306', 'platform_risk');

        $this->actingAs($risk, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/risk")
            ->assertOk();
        $this->actingAs($risk, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/devices")
            ->assertOk();

        $support = $this->platformOperator('967770003307', 'platform_support');
        // دور الدعم يملك صلاحية القراءة فقط للأجهزة؛ لا يملك صلاحية المخاطر.
        $this->actingAs($support, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/risk")
            ->assertForbidden();
        $this->actingAs($support, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/devices")
            ->assertOk();
    }

    /** @test */
    public function all_ten_tabs_answer_from_the_one_screen(): void
    {
        // الشرط الحرفيّ في الفصل. ولو سقط تبويبٌ واحد لعاد الموظّف يقفز بين
        // اللوحات — وهو ما بُنيت هذه الشاشة لإنهائه.
        foreach ([
            'overview', 'wallets', 'transactions', 'devices', 'authentication',
            'kyc', 'risk', 'support', 'notifications', 'audit',
        ] as $tab) {
            $this->actingAs($this->staff, 'user')
                ->getJson("/admin/amial/customer/{$this->customer->id}/tab/{$tab}")
                ->assertOk()
                ->assertJsonPath('success', true);
        }
    }

    /** @test */
    public function devices_tab_exposes_safe_unblock_eligibility_and_owner_controls(): void
    {
        $lastSeen = now()->subMinutes(5);
        $deviceId = DB::table('user_log_histories')->insertGetId([
            'user_id' => $this->customer->id,
            'device_id' => 'DEV-CENTER-0001',
            'device_model' => 'Test Phone',
            'os' => 'Android 15',
            'ip_address' => '10.0.0.2',
            'is_active' => 0,
            'is_trusted' => 0,
            'is_blocked' => 1,
            'blocked_at' => now(),
            'blocked_by_user_id' => $this->staff->id,
            'block_reason' => 'بلاغ أمني قيد المراجعة',
            'last_seen_at' => $lastSeen,
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subMinutes(4),
        ]);
        DB::table('user_log_histories')->insert([
            'user_id' => $this->customer->id,
            'device_id' => 'DEV-CENTER-0002',
            'device_model' => 'Older Phone',
            'os' => 'Android 14',
            'ip_address' => '10.0.0.3',
            'is_active' => 0,
            'is_trusted' => 0,
            'is_blocked' => 0,
            'last_seen_at' => now()->subHours(1),
            'created_at' => now()->subDays(3),
            'updated_at' => now(),
        ]);
        $legacyDeviceId = DB::table('user_log_histories')->insertGetId([
            'user_id' => $this->customer->id,
            'device_id' => 'DEV-CENTER-LEGACY',
            'device_model' => 'Legacy Phone',
            'os' => 'Android 13',
            'ip_address' => '10.0.0.4',
            'is_active' => 0,
            'is_trusted' => 0,
            'is_blocked' => 0,
            'last_seen_at' => null,
            'created_at' => now()->subDays(4),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/devices")
            ->assertOk()
            ->assertJsonPath('meta.devices.0.id', $deviceId)
            ->assertJsonPath('meta.devices.0.is_blocked', true)
            ->assertJsonPath('meta.devices.0.blocked_by_current_actor', true)
            ->assertJsonPath('meta.devices.0.last_seen_at', $lastSeen->toDateTimeString());

        $this->assertArrayNotHasKey('blocked_by_user_id', $response->json('meta.devices.0'),
            'لا نكشف هوية الموظف الذي حظر الجهاز إلى واجهة مركز العملاء.');
        $items = $response->json('meta.devices');
        $legacy = array_values(array_filter($items, fn (array $item) => (int) $item['id'] === $legacyDeviceId))[0] ?? null;
        $this->assertNotNull($legacy);
        $this->assertNull($legacy['last_seen_at'],
            'لا نستخدم updated_at كبديل مضلل عن آخر استعمال للجهاز.');
    }

    /** واجهة مركز العملاء تربط إجراءات الأجهزة بمسارات الخادم المعتمدة ولا تعرضها لغير المخوّل. */
    public function test_customer_center_device_actions_use_existing_guarded_routes(): void
    {
        $view = file_get_contents(resource_path('views/admin-views/amial/customer/index.blade.php'));

        $this->assertStringContainsString("route('admin.support-center.devices.block'", $view);
        $this->assertStringContainsString("route('admin.support-center.devices.unblock'", $view);
        $this->assertStringContainsString("hasPlatformPermission('platform.customers.sessions')", $view);
        $this->assertStringContainsString('js-cc-device-act', $view);
        $this->assertStringContainsString("postUrl(endpoint, {reason: reason.trim()})", $view);
        $this->assertStringContainsString('blocked_by_current_actor', $view);
        $this->assertStringContainsString('cc-owner-dashboard', $view);
        $this->assertStringContainsString("get('/dashboard')", $view);
        $this->assertStringContainsString('limit_states', $view);
        $this->assertStringContainsString('موقوف', $view);
        $this->assertStringContainsString('coverage_state', $view);
        $this->assertStringContainsString('توافر الجداول والمسارات', $view);
        $supportController = file_get_contents(app_path('Http/Controllers/Api/V1/Amial/SupportConsoleController.php'));
        $this->assertStringContainsString('FOUR_EYES_VIOLATION', $supportController);
        $this->assertStringContainsString("route('admin.support-center.tickets.update'", $view);
        $this->assertStringContainsString("hasPlatformPermission('platform.tickets.manage')", $view);
        $this->assertStringContainsString('js-cc-ticket-status', $view);
        $this->assertStringContainsString("route('admin.amial.aml.flagged.approve'", $view);
        $this->assertStringContainsString("route('admin.amial.aml.flagged.reject'", $view);
        $this->assertStringContainsString("hasPlatformPermission('platform.aml.decide')", $view);
        $this->assertStringContainsString('js-cc-flag-review', $view);
        $this->assertStringContainsString('لن يُعاد تنفيذ التحويل المرفوض', $view);
        $this->assertStringContainsString("hasPlatformPermission('platform.transactions.view')", file_get_contents(app_path('Services/CustomerCenterService.php')));
        $this->assertStringContainsString('payment_requests_status', file_get_contents(app_path('Services/CustomerCenterService.php')));
    }

    /** زر «تعديل» القديم لا يعود إلى قالب محذوف؛ يفتح العميل في مركزه الحديث. */
    public function test_legacy_customer_edit_route_opens_the_modern_customer_center(): void
    {
        $this->actingAs($this->staff, 'user')
            ->get("/admin/customer/edit/{$this->customer->id}")
            ->assertRedirect(route('admin.amial.customer.page', ['open' => $this->customer->id]));
    }

    /** طلب إعادة الهوية يجب أن يُعرض ولا ينهار بسبب تاريخٍ نصّيّ من قاعدة البيانات. */
    public function kyc_tab_renders_an_active_kyc_update_request(): void
    {
        $this->customer->forceFill([
            'kyc_update_required' => 1,
            'kyc_update_requested_at' => now(),
        ])->save();

        $response = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/kyc")
            ->assertOk()
            ->assertJsonPath('meta.update_required', true)
            ->assertJsonPath('meta.reconciliation.state', 'update_required');

        $this->assertNotEmpty($response->json('meta.update_requested_at'));
    }

    /** @test */
    public function support_can_trace_money_requests_from_the_customer_file(): void
    {
        $other = User::factory()->create([
            'type' => CUSTOMER_TYPE, 'phone' => '770003399',
            'f_name' => 'سالم', 'l_name' => 'المقطري', 'zone_code' => 'SOUTH',
        ]);
        $request = PaymentRequest::create([
            'request_ulid' => (string) Str::ulid(),
            'short_code' => 'ABC234',
            'requester_user_id' => $this->customer->id,
            'recipient_user_id' => $other->id,
            'recipient_phone' => $other->phone,
            'amount' => '7500.0000',
            'share_method' => PaymentRequest::SHARE_DIRECT,
            'status' => 'paid',
            'paid_by_user_id' => $other->id,
            'paid_transaction_id' => (string) Str::ulid(),
            'paid_at' => now(),
            'expires_at' => now()->addDay(),
            'zone_code' => 'SOUTH',
        ]);

        $row = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/support")
            ->assertOk()->json('meta.payment_requests.0');

        $this->assertSame($request->request_ulid, $row['request_ulid']);
        $this->assertSame('outgoing', $row['direction']);
        $this->assertSame('سالم المقطري', $row['counterparty']);
        $this->assertSame($request->paid_transaction_id, $row['paid_transaction_id']);
    }

    /** @test */
    public function the_available_balance_is_computed_not_left_to_the_operator(): void
    {
        // من يقرأ «الرصيد ١٥٠٠٠٠» ولا يرى «محجوز ٢٠٠٠٠» يعِد العميل بما لا
        // يستطيع أن يعطيه.
        $w = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/overview")
            ->json('meta.wallet');

        $this->assertSame(0, bccomp($w['available_balance'], '150000', 4),
            'المتاح يجب أن يساوي الرصيد التشغيلي بعد نقل المحجوز.');
    }

    // ── الحالة تُحسب ولا تُخزَّن ────────────────────────────────────────

    /** @test */
    public function the_status_follows_the_facts_not_a_stored_column(): void
    {
        $resolver = app(CustomerStatusResolver::class);

        // تجميدٌ من أيّ مسارٍ آخر — بلا لمس أيّ عمود حالة.
        $this->customer->forceFill(['is_temp_blocked' => 1])->save();

        $this->assertSame(CustomerStatusResolver::FROZEN,
            $resolver->resolve($this->customer->fresh())['status'],
            'الحالة لا تتبع الحقيقة — عمودٌ مخزَّن ينحرف عن الواقع');
    }

    /** @test */
    public function the_most_restrictive_status_wins_not_the_latest(): void
    {
        // عميلٌ مدرَجٌ في القائمة السوداء **وهويّته معلّقة** يجب أن يُعرَض
        // «مدرَج»، لا «هويّة معلّقة»: الأخيرة تدعو الموظّف إلى أن يطلب منه
        // مستنداً ويكمل معه، والأولى تقول له قف.
        // القيمة تُضبط صراحةً لا تُترك للافتراضيّ: اختبارٌ يعتمد على
        // افتراضيّ قاعدة البيانات يسقط يوم يتغيّر، ولا يقول لماذا.
        $this->customer->forceFill(['is_kyc_verified' => 0])->save();

        AmlUserRiskProfile::create([
            'user_id' => $this->customer->id, 'current_risk_score' => 90,
            'risk_level' => 'critical', 'manual_override' => 'blacklist',
        ]);

        $out = app(CustomerStatusResolver::class)->resolve($this->customer->fresh());

        $this->assertSame(CustomerStatusResolver::BLACKLISTED, $out['status']);

        // وكلّ الأسباب تُجمع لا الفائز وحده: من يرفع القائمة السوداء ولا
        // يعرف أنّ الهويّة معلّقة أيضاً سيتفاجأ بأنّ الحساب ما زال محدوداً.
        $this->assertGreaterThan(1, count($out['reasons']),
            'عُرض سببٌ واحد — فتبقى بقيّة القيود مخفيّة');
    }

    /**
     * @test
     *
     * AMIAL-KYC-FLAG-001 — علامة التوثيق تُقرأ كما يقرؤها الكود الذي يمنع.
     *
     * **عطلٌ قائم كُشف أثناء بناء هذه الشاشة، وأثرُه يوميّ:**
     *
     * العمود `is_kyc_verified` من نوع `tinyint` وقيمته الافتراضية **٣** لا
     * صفر. والكود الذي يحرس المال يقرؤه `!= 1` — فالتحويل والنزاعات والسحب
     * **ممنوعة** على كلّ عميلٍ جديد.
     *
     * أمّا شاشات الموظّفين فكانت تقرؤه `(bool)`، و٣ صادقةٌ منطقياً — فتعرض
     * «موثَّق ✓» لعميلٍ يمنعه النظام. فيرى موظّف الدعم «موثَّق» ويقول للعميل
     * إنّ مشكلته في مكانٍ آخر، والمانعُ هو الهويّة بعينها.
     */
    public function the_verified_badge_matches_what_the_money_code_enforces(): void
    {
        // لا نعتمد على default المصنع: المصنع الافتراضي يمثل عميلاً مالياً
        // صالحاً، بينما هذا الاختبار يقيس تحديداً حساباً جديداً غير موثق.
        $fresh = User::factory()->tierZero()->create([
            'type' => CUSTOMER_TYPE,
            'phone' => '770003310',
        ]);

        $this->assertNotSame(1, (int) $fresh->is_kyc_verified);

        // الحالة تقول «معلّقة» لا «نشط».
        $out = app(CustomerStatusResolver::class)->resolve($fresh);
        $this->assertContains(CustomerStatusResolver::KYC_PENDING,
            [$out['status']], 'عميلٌ يمنعه النظام يُعرَض غير معلّق الهويّة');

        // ومركز الدعم يقول الشيء نفسه — لا «موثَّق ✓».
        $profile = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/support-center/customers/{$fresh->id}")
            ->assertOk()->json('meta.kyc.is_verified');

        $this->assertFalse($profile,
            'مركز الدعم يعرض «موثَّق» لعميلٍ يمنعه الكود من التحويل');

        // وبالقيمة الحقيقية للتوثيق يصير موثَّقاً في الشاشتين.
        $fresh->forceFill(['is_kyc_verified' => 1])->save();
        $this->assertSame(CustomerStatusResolver::ACTIVE,
            app(CustomerStatusResolver::class)->resolve($fresh->fresh())['status']);
    }

    /** @test */
    public function the_customer_centre_never_calls_a_non_approved_kyc_value_verified(): void
    {
        // القيمة 3 هي «لم يقدّم بعد» في قاعدة البيانات القديمة، وليست موافقة.
        $this->customer->forceFill(['is_kyc_verified' => 3])->save();

        $overview = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/overview")
            ->assertOk()->json('meta.kyc');
        $kyc = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/kyc")
            ->assertOk()->json('meta');

        $this->assertFalse($overview['is_verified']);
        $this->assertFalse($kyc['is_verified']);
        $this->assertSame('not_submitted', $kyc['account_state']);
    }

    /** @test */
    public function kyc_reconciliation_exposes_a_legacy_verified_account_without_documents(): void
    {
        $this->customer->forceFill(['is_kyc_verified' => 1, 'kyc_tier' => 2])->save();

        $kyc = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/kyc")
            ->assertOk()->json('meta');

        $this->assertTrue($kyc['is_verified']);
        $this->assertSame('verified_without_document_record', $kyc['reconciliation']['state']);
        $this->assertSame('warning', $kyc['reconciliation']['severity']);
        $this->assertFalse($kyc['completeness']['complete']);
    }

    /** @test */
    public function kyc_reconciliation_never_treats_complete_documents_as_an_account_approval(): void
    {
        $this->customer->forceFill(['is_kyc_verified' => 0, 'kyc_tier' => 0])->save();
        foreach ([
            KycDocument::TYPE_ID_FRONT,
            KycDocument::TYPE_ID_BACK,
            KycDocument::TYPE_SELFIE,
        ] as $type) {
            KycDocument::create([
                'user_id' => $this->customer->id,
                'doc_type' => $type,
                'encrypted_path' => 'tests/kyc/' . $type,
                'status' => KycDocument::STATUS_APPROVED,
            ]);
        }

        $kyc = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/kyc")
            ->assertOk()->json('meta');

        $this->assertFalse($kyc['is_verified']);
        $this->assertTrue($kyc['completeness']['complete']);
        $this->assertSame('documents_complete_pending_account_decision', $kyc['reconciliation']['state']);
    }

    /** @test */
    public function an_unreconciled_wallet_is_exposed_as_a_financial_exception_not_a_green_balance(): void
    {
        // رصيد المحفظة يُحدَّث مباشرةً هنا عمداً من دون تمرير قيد جديد،
        // فنصنع فرقاً واقعياً بين مصدر التشغيل والدفتر. إخفاؤه خلف بطاقة
        // «الرصيد الحالي» يخلق طمأنينة مالية كاذبة.
        DB::table('e_money')->where('user_id', $this->customer->id)
            ->update(['current_balance' => '140000']);

        $financial = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/overview")
            ->assertOk()->json('meta.financial_truth');

        $this->assertSame('mismatch', $financial['state']);
        // الثلاثةُ بصيغةٍ واحدة — فمقارنةُ رقمين مختلفَي الشكل تُشكّك في
        // الحساب بدل أن تُظهر الفرق.
        $this->assertSame('140000.0000', $financial['operational_balance']);
        $this->assertSame('150000.0000', $financial['ledger_balance']);
        $this->assertSame('-10000.0000', $financial['gap']);
    }

    /** غياب تقييم المخاطر ليس درجة صفرية مطمئنة للموظف. */
    public function an_unassessed_risk_profile_is_not_presented_as_zero_risk(): void
    {
        $overview = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/overview")
            ->assertOk()->json('meta.risk');

        $this->assertSame('unassessed', $overview['state']);
        $this->assertNull($overview['score']);
        $this->assertSame('unassessed', $overview['level']);
        $this->assertNull($overview['override'],
            'غياب سجل تقييم المخاطر لا يعني عدم وجود استثناء؛ يجب أن تبقى قيمة الاستثناء مجهولة.');
    }

    /** @test */
    public function overview_does_not_fabricate_last_active_from_updated_at(): void
    {
        DB::table('users')->where('id', $this->customer->id)->update([
            'last_active_at' => null,
            'updated_at' => now(),
        ]);

        $profile = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/overview")
            ->assertOk()->json('meta.profile');

        $this->assertNull($profile['last_active_at'],
            'تحديث الملف لا يثبت أن العميل كان نشطاً؛ يجب عرض آخر نشاط مسجل فقط.');
    }

    /** @test */
    public function tier_zero_limits_are_labeled_disabled_instead_of_zero_amounts(): void
    {
        $this->customer->forceFill([
            'kyc_tier' => 0,
            'is_phone_verified' => 0,
            'is_kyc_verified' => 0,
        ])->save();

        $limits = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/overview")
            ->assertOk()->json('meta.limits');

        $this->assertSame(0, (int) $limits['tier']);
        $this->assertSame('disabled', $limits['limit_states']['max_balance']);
        $this->assertSame('disabled', $limits['limit_states']['max_annual_total']);
    }

    /** @test */
    public function sanctions_are_not_reported_clear_without_a_screening_log(): void
    {
        $this->customer->forceFill([
            'sanction_checked' => 1,
            'sanction_status' => 'clear',
        ])->save();
        DB::table('sanction_screening_logs')->where('user_id', $this->customer->id)->delete();

        $risk = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/risk")
            ->assertOk()->json('meta');

        $this->assertSame('not_screened', $risk['sanction_status'],
            'قيمة clear المخزنة لا تكفي دون دليل فحص محفوظ.');
    }

    /** @test */
    public function transactions_tab_discloses_its_partial_source_coverage(): void
    {
        $meta = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/transactions")
            ->assertOk()->json('meta');

        $this->assertSame('partial', $meta['coverage_state']);
        $this->assertStringContainsString('transactions', $meta['coverage_note']);
    }

    /** @test */
    public function a_closed_account_outranks_everything_else(): void
    {
        $this->customer->forceFill([
            'lifecycle_state' => 'closed', 'is_temp_blocked' => 1,
        ])->save();

        $this->assertSame(CustomerStatusResolver::CLOSED,
            app(CustomerStatusResolver::class)->resolve($this->customer->fresh())['status']);
    }

    // ── شرط الوثيقة: السجلّ التلقائيّ ───────────────────────────────────

    /** @test */
    public function opening_a_tab_is_logged_automatically(): void
    {
        // الوثيقة: «يسجل النظام تلقائياً: فتح صفحة العميل». ويُسجَّل لكلّ
        // تبويب لا للصفحة وحدها — من يفتح «المخاطر» يطّلع على ما هو أشدّ
        // حساسيةً ممّن يقرأ الرصيد.
        $before = DB::table('pii_access_logs')->count();

        $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/risk")->assertOk();

        $log = DB::table('pii_access_logs')->orderByDesc('id')->first();

        $this->assertGreaterThan($before, DB::table('pii_access_logs')->count(),
            'فُتح تبويب المخاطر بلا تسجيل — والوثيقة تشترطه');
        $this->assertSame($this->staff->id, (int) $log->actor_user_id);
        $this->assertStringContainsString('risk', (string) $log->field_name);
    }

    /** @test */
    public function every_search_is_logged(): void
    {
        // بحثُ موظّفٍ عن أسماء لا علاقة لها بعمله أوّل ما يظهر في مراجعة
        // الأمن الداخليّ — ولا يظهر إن لم يُسجَّل.
        $before = DB::table('pii_access_logs')->where('field_name', 'customer_search')->count();

        $this->actingAs($this->staff, 'user')
            ->getJson('/admin/amial/customer/search?q=أحمد')->assertOk();

        $this->assertSame($before + 1,
            DB::table('pii_access_logs')->where('field_name', 'customer_search')->count(),
            'بحثٌ لم يُسجَّل');
    }

    /** @test */
    public function search_audit_never_keeps_the_raw_phone_and_search_never_returns_non_customers(): void
    {
        $agent = User::factory()->create([
            'type' => AGENT_TYPE, 'phone' => '770003399', 'f_name' => 'عميل مزيف',
        ]);

        $this->actingAs($this->staff, 'user')
            ->getJson('/admin/amial/customer/search?q=770003399')
            ->assertOk()
            ->assertJsonPath('meta.items', []);

        $log = DB::table('pii_access_logs')->where('field_name', 'customer_search')->latest('id')->first();
        $this->assertStringNotContainsString($agent->phone, (string) $log->access_reason);
        $this->assertStringContainsString('fingerprint:', (string) $log->access_reason);
    }

    /** @test */
    public function a_support_operator_cannot_open_customer_tabs_outside_their_capability(): void
    {
        $support = User::factory()->create([
            'type' => ADMIN_TYPE, 'role' => 'admin', 'phone' => '967770003399',
        ]);
        $roleId = DB::table('roles')->whereNull('merchant_user_id')
            ->where('code', 'platform_support')->value('id');
        DB::table('admin_user_roles')->insert([
            'user_id' => $support->id, 'role_id' => $roleId,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($support->fresh(), 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/overview")
            ->assertOk();
        $this->actingAs($support->fresh(), 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/risk")
            ->assertForbidden();
    }

    /** @test القراءة لا تفتح تحقيقات أو تعدّل حدوداً أو تطلب KYC. */
    public function customer_read_permission_never_authorizes_customer_mutations(): void
    {
        $reader = User::factory()->create(['type' => ADMIN_TYPE, 'phone' => '967770003398']);
        $roleId = DB::table('roles')->whereNull('merchant_user_id')->where('code', 'platform_support')->value('id');
        DB::table('admin_user_roles')->insert(['user_id' => $reader->id, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now()]);

        foreach (['escalate_risk', 'update_limits', 'require_kyc'] as $action) {
            $this->actingAs($reader->fresh(), 'user')
                ->withHeader('Idempotency-Key', 'cc-denied-action-' . $action . '-0001')
                ->postJson("/admin/amial/customer/{$this->customer->id}/action", [
                    'action' => $action, 'reason' => 'سبب اختباري مكتوب لمنع تنفيذ تعديل بلا صلاحية',
                ])->assertStatus(422);
        }

        // كتابة ملاحظة صلاحية دعمٍ منفصلة وصريحة، وليست أثراً عرضياً لقراءة
        // الملف. هذا يثبت أن المصفوفة لا تمنع الدعم من عمله المشروع.
        $this->actingAs($reader->fresh(), 'user')
            ->withHeader('Idempotency-Key', 'cc-support-add-note-0000001')
            ->postJson("/admin/amial/customer/{$this->customer->id}/action", [
                'action' => 'add_note', 'reason' => 'ملاحظة دعم موثقة بعد تواصل العميل مع المركز',
            ])->assertOk();
        $this->assertDatabaseHas('customer_notes', ['user_id' => $this->customer->id, 'author_id' => $reader->id]);
    }

    // ── شرط الوثيقة: الأداء ─────────────────────────────────────────────

    /** @test */
    public function opening_the_profile_stays_under_one_second(): void
    {
        // شرطٌ صريح في الفصل. ويتحقّق بأنّ التبويبات تُحمَّل عند الضغط لا
        // عند الفتح — فزمنُ الفتح ليس مجموع أبطئها.
        //
        // (والقياس هنا تقريبيّ بطبيعته — قاعدة اختبارٍ لا إنتاج — لكنّه يمسك
        // الانحدار الفادح: استعلامٌ يمرّ على كلّ العملاء بدل واحد.)
        $start = microtime(true);

        $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/overview")->assertOk();

        $elapsed = microtime(true) - $start;

        $this->assertLessThan(1.0, $elapsed,
            sprintf('فتح الملفّ استغرق %.2f ثانية — والوثيقة تشترط ≤ ١', $elapsed));
    }

    /** @test */
    public function search_stays_under_half_a_second(): void
    {
        User::factory()->count(40)->create(['type' => CUSTOMER_TYPE]);

        $start = microtime(true);
        $this->actingAs($this->staff, 'user')
            ->getJson('/admin/amial/customer/search?q=77000')->assertOk();
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(0.5, $elapsed,
            sprintf('البحث استغرق %.3f ثانية — والوثيقة تشترط ≤ ٠٫٥', $elapsed));
    }

    // ── الإجراءات ───────────────────────────────────────────────────────

    /** @test */
    public function no_action_runs_without_a_written_reason(): void
    {
        // إجراءاتٌ تُتّخذ تحت ضغط مكالمة ويُراجعها بعد شهرٍ من لم يحضرها.
        $this->expectException(DomainException::class);
        app(CustomerActionService::class)->run($this->customer, $this->staff, 'freeze', 'لا');
    }

    /** @test */
    public function a_staff_member_cannot_act_on_their_own_account(): void
    {
        // موظّفو المنصّة عملاء فيها. ومن يرفع تجميداً عن نفسه أو يوسّع حدوده
        // بيده يُبطل كلّ ضابطٍ فوقه.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/FOUR_EYES_VIOLATION/');

        app(CustomerActionService::class)->run(
            $this->staff, $this->staff, 'freeze', 'محاولة تجميد حسابي الشخصيّ للاختبار',
        );
    }

    /** @test */
    public function unfreezing_creates_a_second_person_approval_and_does_not_restore_access_immediately(): void
    {
        $this->customer->forceFill(['is_temp_blocked' => 1])->save();

        $out = app(CustomerActionService::class)->run(
            $this->customer, $this->staff, 'unfreeze',
            'اكتمل فحص البلاغ ونحتاج اعتماد مشرف مختلف لفك التجميد',
        );

        $this->assertTrue($out['approval_required']);
        $this->assertSame(1, (int) $this->customer->fresh()->is_temp_blocked);
        $this->assertDatabaseHas('approval_requests', [
            'subject_user_id' => $this->customer->id,
            'action_type' => 'unfreeze_wallet',
            'status' => 'pending',
        ]);
    }

    /** @test */
    public function revoke_sessions_revokes_refresh_tokens_even_when_access_token_was_already_revoked(): void
    {
        DB::table('oauth_access_tokens')->insert([
            'id' => 'tok_customer_center_already_revoked',
            'user_id' => $this->customer->id,
            'client_id' => 1,
            'revoked' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('oauth_refresh_tokens')->insert([
            'id' => 'ref_customer_center_still_active',
            'access_token_id' => 'tok_customer_center_already_revoked',
            'revoked' => false,
        ]);

        $out = app(CustomerActionService::class)->run(
            $this->customer,
            $this->staff,
            'revoke_sessions',
            'طلب العميل إلغاء الجلسات بعد فقدان جهازه',
        );

        $this->assertSame(0, $out['context']['revoked_access_tokens']);
        $this->assertSame(1, $out['context']['revoked_refresh_tokens']);
        $this->assertDatabaseHas('oauth_refresh_tokens', [
            'id' => 'ref_customer_center_still_active',
            'revoked' => true,
        ]);
    }

    /** @test */
    public function the_customer_action_endpoint_cannot_target_an_agent_or_employee(): void
    {
        $agent = User::factory()->create(['type' => AGENT_TYPE, 'phone' => '770003411']);

        $this->actingAs($this->staff, 'user')
            ->withHeader('Idempotency-Key', 'cc-agent-target-guard-000001')
            ->postJson("/admin/amial/customer/{$agent->id}/action", [
                'action' => 'freeze',
                'reason' => 'اختبار منع توجيه إجراء العميل نحو وكيل',
            ])->assertNotFound();
    }

    /** @test */
    public function escalating_to_risk_opens_a_real_case_not_a_log_line(): void
    {
        // زرٌّ يكتب «صُعِّد» ولا يُنشئ شيئاً يجعل الموظّف يظنّ أنّه سلّم
        // المسألة وهي لم تصل أحداً.
        $out = app(CustomerActionService::class)->run(
            $this->customer, $this->staff, 'escalate_risk',
            'نمط تحويلات غير معتاد أبلغ عنه فريق الدعم',
        );

        $case = AmlInvestigation::where('subject_user_id', $this->customer->id)->first();

        $this->assertNotNull($case, 'صُعِّد إلى المخاطر ولم تُفتح قضيّة');
        $this->assertSame('high', $case->priority);
        $this->assertStringContainsString($case->case_number, $out['message']);

        // والسبب يصير دليلاً في الخطّ الزمنيّ لا سطراً في سجلٍّ منفصل.
        $this->assertGreaterThanOrEqual(2, $case->events()->count(),
            'لم يُضَف سبب التصعيد إلى ملفّ القضية');
    }

    /** @test */
    public function marking_deceased_requires_a_second_person_before_freezing_the_account(): void
    {
        // تعليمٌ بلا مراجعة مستقلة يترك موظفاً واحداً قادراً على خلق حالة
        // قانونية نهائية. maker يفتح معاملة فقط؛ checker هو من يثبتها ويجمد.
        $out = app(CustomerActionService::class)->run(
            $this->customer, $this->staff, 'mark_deceased',
            'وردت شهادة وفاة من ذوي العميل عبر فرع عدن',
        );

        $fresh = $this->customer->fresh();
        $this->assertTrue($out['approval_required']);
        $this->assertNotSame('deceased', $fresh->lifecycle_state);
        $this->assertSame(0, (int) $fresh->is_temp_blocked);
    }

    /** @test */
    public function a_closed_account_is_not_reopened_from_this_screen(): void
    {
        EMoney::where('user_id', $this->customer->id)->update([
            'current_balance' => '0', 'held_balance' => '0', 'pending_balance' => '0',
        ]);
        DB::table('ledger_accounts')->where('owner_user_id', $this->customer->id)->update([
            'current_balance' => '0',
        ]);
        $out = app(CustomerActionService::class)->run(
            $this->customer, $this->staff, 'close', 'طلب العميل إغلاق حسابه نهائياً',
        );

        $this->assertTrue($out['approval_required']);
        $this->assertDatabaseHas('approval_requests', [
            'subject_user_id' => $this->customer->id,
            'action_type' => 'close_customer', 'status' => 'pending',
        ]);

        // لا يُغلق عند إنشاء الطلب؛ تنفيذه حصراً في ApprovalService بعد
        // اعتماد موظف مختلف.
        $this->assertNotSame('closed', $this->customer->fresh()->lifecycle_state);
        $this->customer->forceFill(['lifecycle_state' => 'closed'])->save();

        $this->expectException(DomainException::class);
        app(CustomerActionService::class)->run(
            $this->customer->fresh(), $this->staff, 'activate', 'محاولة إعادة الفتح',
        );
    }

    /** @test الرصيد أو الحجز أو تحقيق AML مفتوح يمنع إغلاق الحساب قبل الاعتماد. */
    public function closing_a_customer_with_unsettled_money_fails_preflight(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/CLOSURE_PREFLIGHT_FAILED/');

        app(CustomerActionService::class)->run(
            $this->customer, $this->staff, 'close', 'طلب إغلاق لكن المحفظة لم تدخل مرحلة التسوية بعد',
        );
    }

    /** @test تعليم الوفاة لا يغير حالة العميل عند ضغط maker وحده. */
    public function deceased_marking_creates_a_reviewable_case_and_second_person_request(): void
    {
        $out = app(CustomerActionService::class)->run(
            $this->customer, $this->staff, 'mark_deceased',
            'استلمنا شهادة وفاة أصلية من الورثة وتحتاج مراجعة مستقلة',
        );

        $this->assertTrue($out['approval_required']);
        $request = DB::table('approval_requests')->where('subject_user_id', $this->customer->id)
            ->where('action_type', 'mark_customer_deceased')->latest('id')->first();
        $this->assertNotNull($request);
        $this->assertDatabaseHas('customer_death_cases', [
            'approval_request_id' => $request->id, 'status' => 'pending_review',
        ]);
        $this->assertNotSame('deceased', $this->customer->fresh()->lifecycle_state);
    }

    /** @test */
    public function deceased_request_fails_closed_when_legal_case_schema_is_unavailable(): void
    {
        Schema::shouldReceive('hasTable')
            ->andReturnUsing(static fn (string $table): bool => $table === 'customer_death_cases'
                ? false
                : DB::connection()->getSchemaBuilder()->hasTable($table));

        try {
            app(CustomerActionService::class)->run(
                $this->customer,
                $this->staff,
                'mark_deceased',
                'وردت شهادة وفاة وتحتاج مراجعة قانونية مستقلة',
            );
            $this->fail('A death approval must not be created without its legal case table.');
        } catch (DomainException $e) {
            $this->assertSame('CUSTOMER_DEATH_CASE_SCHEMA_UNAVAILABLE', $e->getMessage());
        }

        $this->assertDatabaseMissing('approval_requests', [
            'subject_user_id' => $this->customer->id,
            'action_type' => 'mark_customer_deceased',
        ]);
    }

    /** @test */
    public function deceased_approval_cannot_mutate_the_customer_without_its_matching_pending_case(): void
    {
        app(CustomerActionService::class)->run(
            $this->customer,
            $this->staff,
            'mark_deceased',
            'استلمنا شهادة وفاة أصلية وتحتاج مراجعة مستقلة',
        );

        $request = DB::table('approval_requests')
            ->where('subject_user_id', $this->customer->id)
            ->where('action_type', 'mark_customer_deceased')
            ->latest('id')
            ->firstOrFail();

        DB::table('customer_death_cases')
            ->where('approval_request_id', $request->id)
            ->delete();

        $checker = $this->platformAdmin('967770003399');

        try {
            app(ApprovalService::class)->approve($checker, (int) $request->id, 'تمت مراجعة المستندات');
            $this->fail('Approval must fail when the matching legal case is missing.');
        } catch (DomainException $e) {
            $this->assertSame('CUSTOMER_DEATH_CASE_MISSING', $e->getMessage());
        }

        $this->assertDatabaseHas('approval_requests', ['id' => $request->id, 'status' => 'pending']);
        $this->assertNotSame('deceased', $this->customer->fresh()->lifecycle_state);
    }

    /** @test القضية المفتوحة تستقبل دليل التصعيد الثاني بدلاً من إنشاء قضايا مكررة. */
    public function repeated_risk_escalation_links_the_existing_open_case(): void
    {
        app(CustomerActionService::class)->run(
            $this->customer, $this->staff, 'escalate_risk', 'نمط تحويلات غير معتاد أبلغ عنه فريق الدعم',
        );
        app(CustomerActionService::class)->run(
            $this->customer->fresh(), $this->staff, 'escalate_risk', 'ورد بلاغ إضافي يثبت استمرار النمط نفسه',
        );

        $this->assertSame(1, AmlInvestigation::where('subject_user_id', $this->customer->id)->open()->count());
    }

    /** الإيقاف المؤقت حالة صريحة لا اسم آخر للخمول. */
    public function suspending_a_customer_uses_the_suspended_state(): void
    {
        app(CustomerActionService::class)->run(
            $this->customer, $this->staff, 'suspend',
            'إيقاف مؤقت حتى تنتهي مراجعة البلاغ التشغيلي',
        );

        $fresh = $this->customer->fresh();
        $this->assertSame('suspended', $fresh->lifecycle_state);
        $this->assertSame(CustomerStatusResolver::SUSPENDED,
            app(CustomerStatusResolver::class)->resolve($fresh)['status']);
    }

    /** @test */
    public function a_daily_limit_above_the_monthly_one_is_refused(): void
    {
        // يمرّ في الحفظ ويُربك في التنفيذ — فيُمنع عند المصدر.
        $this->expectException(DomainException::class);

        app(CustomerActionService::class)->run(
            $this->customer, $this->staff, 'update_limits',
            'رفع حدود العميل بناءً على نشاطه التجاريّ',
            ['max_daily_total' => '900000', 'max_monthly_total' => '500000'],
        );
    }

    /** @test */
    public function a_customer_limit_override_does_not_touch_the_tier(): void
    {
        // هذا اختبار استثناء مالي كبير؛ اجعله على مستوى يسمح بالسقف المطلوب
        // حتى نختبر الاستثناء نفسه لا منع Tier 0.
        $this->customer->forceFill([
            'kyc_tier' => 3,
            'is_phone_verified' => 1,
            'is_kyc_verified' => 1,
        ])->save();

        // تعديلُ حدّ الفئة يغيّر حدود كلّ من فيها. ومن أراد استثناء عميلٍ
        // واحد فسيغيّر حدود الآلاف بلا أن ينتبه.
        app(CustomerActionService::class)->run(
            $this->customer, $this->staff, 'update_limits',
            'استثناء لعميل تاجر بحجم نشاط مرتفع',
            ['max_single_transaction' => '900000'],
        );

        $limits = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/overview")
            ->json('meta.limits');

        $this->assertTrue($limits['has_override']);
        $this->assertSame('900000', $limits['max_single_transaction']);

        // وعميلٌ آخر في الفئة نفسها لم يتأثّر.
        $other = User::factory()->create(['type' => CUSTOMER_TYPE, 'phone' => '770003399']);
        $otherLimits = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$other->id}/tab/overview")
            ->json('meta.limits');

        $this->assertFalse($otherLimits['has_override'], 'تسرّب الاستثناء إلى عميل آخر');
    }

    /** @test */
    public function changing_one_limit_keeps_the_customer_other_explicit_limits(): void
    {
        $this->customer->forceFill([
            'kyc_tier' => 3,
            'is_phone_verified' => 1,
            'is_kyc_verified' => 1,
            'limit_override' => [
                'max_daily_total' => '500000',
                'max_monthly_total' => '3000000',
            ],
        ])->save();

        app(CustomerActionService::class)->run(
            $this->customer->fresh(), $this->staff, 'update_limits',
            'تعديل سقف العملية فقط بعد مراجعة النشاط',
            ['max_single_transaction' => '400000'],
        );

        $override = $this->customer->fresh()->limit_override;
        $this->assertSame('400000', $override['max_single_transaction']);
        $this->assertSame('500000', $override['max_daily_total']);
        $this->assertSame('3000000', $override['max_monthly_total']);
    }

    /** @test */
    public function every_action_lands_in_the_audit_trail_as_critical(): void
    {
        app(CustomerActionService::class)->run(
            $this->customer, $this->staff, 'freeze', 'اشتباه في نشاط الحساب بعد بلاغ',
        );

        $row = DB::table('audit_decisions')
            ->where('action', 'CUSTOMER_FREEZE')->orderByDesc('id')->first();

        $this->assertNotNull($row, 'إجراءٌ على حساب عميل بلا أثر في التدقيق');
        $this->assertSame('critical', (string) $row->severity,
            'مسٌّ بحساب عميل سُجّل بدرجةٍ أقلّ من حرجة');
    }

    // ── التدقيق لكلّ عميل ───────────────────────────────────────────────

    /** @test */
    public function the_audit_tab_merges_three_sources_into_one_timeline(): void
    {
        // القصّة لا تُقرأ إن وُزّعت على ثلاثة جداول يقلّبها الموظّف بيده.
        app(CustomerActionService::class)->run(
            $this->customer, $this->staff, 'freeze', 'تجميد بعد بلاغ من العميل نفسه',
        );

        $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/overview")->assertOk();

        $items = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/audit")
            ->json('meta.items');

        $sources = array_unique(array_column($items, 'source'));
        $meta = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/audit")
            ->json('meta');

        $this->assertContains('قرار', $sources, 'قرارات الموظّفين غائبة عن الخطّ الزمنيّ');
        $this->assertContains('اطّلاع', $sources, 'سجلّ من اطّلع على الملفّ غائب');
        $this->assertNotContains('اطّلاع', array_column($meta['event_items'], 'source'),
            'سجلّ الاطلاع يجب ألا يختلط بأحداث وقرارات العميل');
        $this->assertContains('اطّلاع', array_column($meta['access_items'], 'source'),
            'يجب فصل سجلّ الاطلاع في مجموعة مستقلة');
    }

    // ── الصلاحية ────────────────────────────────────────────────────────

    /** @test */
    public function the_centre_requires_the_customers_view_permission(): void
    {
        $plain = User::factory()->create([
            'type' => ADMIN_TYPE, 'role' => 'super_admin', 'phone' => '967770003398',
        ]);

        $this->actingAs($plain, 'user')->get('/admin/amial/customer')->assertStatus(403);
    }

    /** @test */
    public function the_page_opens_and_is_linked_from_the_sidebar(): void
    {
        $response = $this->actingAs($this->staff, 'user')
            ->get('/admin/amial/customer')
            ->assertOk();

        $response->assertSee('cc-customer-tabs')
            ->assertSee('tio-dashboard')
            ->assertSee('تحديث المؤشرات');

        $this->assertStringContainsString(
            "route('admin.amial.customer.page')",
            file_get_contents(resource_path('views/admin-views/amial/partials/_sidebar.blade.php')),
            'الشاشة تعمل ولا رابط لها',
        );
    }

    /** @test */
    public function overview_does_not_bypass_the_permissions_of_other_customer_tabs(): void
    {
        AmlUserRiskProfile::create([
            'user_id' => $this->customer->id,
            'manual_override' => 'blacklist',
            'override_reason' => 'سبب مراجعة AML اختباري',
        ]);
        $this->customer->forceFill([
            'declared_legal_name' => 'اسم قانوني معلن',
            'verified_legal_name' => 'اسم قانوني موثق',
            'legal_name_status' => 'identity_verified',
        ])->save();
        $support = $this->platformOperator('967770003390', 'platform_support');

        $meta = $this->actingAs($support, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/overview")
            ->assertOk()
            ->json('meta');

        $this->assertSame('restricted', $meta['wallet']['status']);
        $this->assertSame('restricted', $meta['financial_truth']['state']);
        $this->assertSame('restricted', $meta['kyc']['status']);
        $this->assertSame('restricted', $meta['risk']['state']);
        $this->assertSame('restricted', $meta['limits']['state']);
        $this->assertSame('restricted', $meta['profile']['legal_name_status']);
        $this->assertSame('', $meta['profile']['declared_legal_name']);
        $this->assertSame('', $meta['profile']['verified_legal_name']);
        $this->assertNull($meta['counters']['open_investigations']);
        $this->assertNull($meta['counters']['pending_kyc_docs']);
        // دعم العملاء يملك صلاحية عرض الأجهزة، لذلك يظهر العداد دون صلاحيات الحظر.
        $this->assertSame(0, $meta['counters']['blocked_devices']);
        $this->assertSame('REQUIRES_REVIEW', $meta['status']['status']);
        $this->assertSame('يتطلب مراجعة إدارية', $meta['status']['label']);
        $this->assertStringNotContainsString('القائمة السوداء', implode(' ', $meta['status']['reasons']));
        $this->assertStringNotContainsString('مكافحة غسل الأموال', implode(' ', $meta['status']['reasons']));

        $ownerMeta = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/overview")
            ->assertOk()->json('meta');
        $this->assertSame('BLACKLISTED', $ownerMeta['status']['status']);
        $this->assertSame('identity_verified', $ownerMeta['profile']['legal_name_status']);
        $this->assertSame('اسم قانوني موثق', $ownerMeta['profile']['verified_legal_name']);
    }

    /** @test */
    public function authentication_uses_the_real_pin_field_and_masks_ip_without_pii_permission(): void
    {
        $support = $this->platformOperator('967770003391', 'platform_support');
        $roleId = DB::table('roles')->whereNull('merchant_user_id')
            ->where('code', 'platform_support')->value('id');
        $permissions = DB::table('permissions')
            ->whereIn('code', ['platform.customers.pii.reveal', 'platform.customers.security.view'])
            ->pluck('id', 'code');

        DB::table('role_permissions')
            ->where('role_id', $roleId)
            ->where('permission_id', $permissions['platform.customers.pii.reveal'])
            ->delete();
        DB::table('role_permissions')->updateOrInsert([
            'role_id' => $roleId,
            'permission_id' => $permissions['platform.customers.security.view'],
        ], ['created_at' => now(), 'updated_at' => now()]);

        DB::table('users')->where('id', $this->customer->id)->update([
            'transaction_pin' => Hash::make('4821'),
            'requires_pin_setup' => false,
            'pin_failed_attempts' => 2,
        ]);
        DB::table('account_security_events')->insert([
            [
                'user_id' => $this->customer->id,
                'event_type' => 'LOGIN_FAILED',
                'ip_address' => '203.0.113.42',
                'note' => 'محاولة دخول فاشلة',
                'severity' => 'warning',
                'created_at' => now(),
            ],
            [
                'user_id' => $this->customer->id,
                'event_type' => 'PIN_CHANGED',
                'ip_address' => '203.0.113.43',
                'note' => 'تغيير PIN',
                'severity' => 'info',
                'created_at' => now()->subMinute(),
            ],
        ]);

        $meta = $this->actingAs($support->fresh(), 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/authentication")
            ->assertOk()
            ->json('meta');

        $this->assertTrue($meta['pin']['is_set'], 'يجب قراءة transaction_pin الفعلي لا حقول PIN القديمة');
        $this->assertFalse($meta['pin']['requires_setup']);
        $this->assertCount(1, $meta['failed_attempts']);
        $this->assertCount(0, $meta['other'], 'لا يجوز تكرار LOGIN_FAILED في فئتين');
        $this->assertNotSame('203.0.113.42', $meta['failed_attempts'][0]['ip'],
            'عنوان IP الكامل يجب أن يُحجب دون صلاحية PII');

        $privileged = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/authentication")
            ->assertOk()
            ->json('meta');
        $this->assertSame('203.0.113.42', $privileged['failed_attempts'][0]['ip']);
    }

    /** @test */
    public function family_fund_balances_are_shared_and_only_active_members_can_see_them(): void
    {
        $fundId = DB::table('family_funds')->insertGetId([
            'fund_ulid' => (string) Str::ulid(),
            'name' => 'صندوق الأسرة',
            'owner_user_id' => $this->customer->id,
            'balance' => '50000.0000',
            'held_balance' => '5000.0000',
            'zone_code' => 'SOUTH',
            'status' => 'active',
            'require_owner_approval_for_disbursement' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $activeMember = User::factory()->create(['type' => CUSTOMER_TYPE, 'phone' => '770003455']);
        DB::table('family_fund_members')->insert([
            'fund_id' => $fundId,
            'user_id' => $activeMember->id,
            'role' => 'member',
            'status' => 'active',
            'total_contributed' => '12000.0000',
            'total_disbursed' => '2000.0000',
            'invited_at' => now(),
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $invited = User::factory()->create(['type' => CUSTOMER_TYPE, 'phone' => '770003456']);
        DB::table('family_fund_members')->insert([
            'fund_id' => $fundId,
            'user_id' => $invited->id,
            'role' => 'viewer',
            'status' => 'invited',
            'total_contributed' => '0.0000',
            'total_disbursed' => '0.0000',
            'invited_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $ownerRows = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/wallets")
            ->assertOk()->json('meta.wallets');
        $ownerFund = collect($ownerRows)->firstWhere('kind', 'shared');
        $this->assertNotNull($ownerFund, 'يجب أن يرى مالك الصندوق صندوقه حتى إن لم يوجد صف عضوية منفصل');
        $this->assertSame('مالك الصندوق', $ownerFund['member_role']);
        $this->assertSame('50000.0000', $ownerFund['balance']);
        $this->assertSame('رصيد جماعي — ليس رصيداً شخصياً', $ownerFund['ownership_label']);

        $memberRows = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$activeMember->id}/tab/wallets")
            ->assertOk()->json('meta.wallets');
        $memberFund = collect($memberRows)->firstWhere('kind', 'shared');
        $this->assertSame('12000.0000', $memberFund['total_contributed']);
        $this->assertSame('2000.0000', $memberFund['total_disbursed']);

        $invitedRows = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$invited->id}/tab/wallets")
            ->assertOk()->json('meta.wallets');
        $this->assertNull(collect($invitedRows)->firstWhere('kind', 'shared'),
            'الدعوة غير المقبولة لا تمنح رؤية رصيد الصندوق');
        $personal = collect($invitedRows)->firstWhere('kind', 'personal');
        $this->assertNull($personal['balance'],
            'غياب محفظة تشغيلية لا يجوز عرضه كرصيد صفري مؤكد');
    }

    /** @test */
    public function transactions_tab_uses_cursor_pagination_without_silently_truncating_history(): void
    {
        for ($i = 0; $i < 3; $i++) {
            DB::table('transactions')->insert([
                'transaction_id' => (string) Str::ulid(),
                'user_id' => $this->customer->id,
                'transaction_type' => 'send_money',
                'debit' => '100.00',
                'credit' => '0.00',
                'balance' => (string) (1000 - ($i * 100)),
                'from_user_id' => $this->customer->id,
                'to_user_id' => null,
                'created_at' => now()->subMinutes($i),
                'updated_at' => now()->subMinutes($i),
            ]);
        }

        $first = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/transactions?limit=2")
            ->assertOk()->json('meta');

        $this->assertCount(2, $first['items']);
        $this->assertTrue($first['has_more']);
        $this->assertNotNull($first['next_cursor']);

        $second = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/transactions?limit=2&cursor={$first['next_cursor']}")
            ->assertOk()->json('meta');

        $this->assertCount(1, $second['items']);
        $this->assertFalse($second['has_more']);
        $this->assertNotSame($first['items'][0]['row_id'], $second['items'][0]['row_id']);
    }

    /** @test */
    public function an_approved_but_expired_kyc_document_is_not_presented_as_usable(): void
    {
        $document = KycDocument::create([
            'user_id' => $this->customer->id,
            'doc_type' => 'national_id_front',
            'encrypted_path' => 'encrypted/test-document',
            'status' => KycDocument::STATUS_APPROVED,
            'document_expires_at' => today()->subDay()->toDateString(),
        ]);

        $meta = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/kyc")
            ->assertOk()->json('meta');

        $row = collect($meta['documents'])->firstWhere('id', $document->id);
        $this->assertNotNull($row);
        $this->assertFalse($row['is_usable']);
        $this->assertSame('معتمد لكن منتهي', $row['status_label']);
    }

    /** @test */
    public function notification_tab_distinguishes_creation_from_provider_acceptance_and_reading(): void
    {
        $notification = AmialNotification::create([
            'user_id' => $this->customer->id,
            'type' => 'payment_request_received',
            'title' => 'طلب أموال جديد',
            'body' => 'تم استلام طلب أموال',
        ]);
        DB::table('notification_delivery_logs')->insert([
            'user_id' => $this->customer->id,
            'notification_id' => $notification->id,
            'channel' => 'fcm',
            'status' => 'provider_accepted',
            'attempt' => 1,
            'http_status' => 200,
            'accepted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $meta = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/notifications")
            ->assertOk()->json('meta');

        $this->assertSame('طلب أموال', $meta['items'][0]['type']);
        $this->assertSame('قبله مزود الخدمة', $meta['items'][0]['delivery_label']);
        $this->assertSame('fcm', $meta['items'][0]['delivery_channel']);
        $this->assertArrayHasKey('created_at', $meta['items'][0]);
        $this->assertArrayHasKey('is_read', $meta['items'][0]);
    }

    /** @test */
    public function customer_actions_require_a_client_key_and_replay_without_duplicate_notes(): void
    {
        $url = "/admin/amial/customer/{$this->customer->id}/action";
        $payload = [
            'action' => 'add_note',
            'reason' => 'ملاحظة دعم متكررة لا يجب حفظها مرتين',
        ];

        $this->actingAs($this->staff, 'user')
            ->postJson($url, $payload)
            ->assertStatus(400)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_REQUIRED');

        $key = 'cc-customer-action-replay-000001';
        $first = $this->actingAs($this->staff, 'user')
            ->withHeader('Idempotency-Key', $key)
            ->postJson($url, $payload)
            ->assertOk();

        $second = $this->actingAs($this->staff, 'user')
            ->withHeader('Idempotency-Key', $key)
            ->postJson($url, $payload)
            ->assertOk()
            ->assertHeader('X-Idempotent-Replay', '1');

        $this->assertSame($first->json('meta'), $second->json('meta'));
        $this->assertDatabaseCount('customer_notes', 1);
        $this->assertDatabaseHas('customer_notes', [
            'user_id' => $this->customer->id,
            'author_id' => $this->staff->id,
        ]);
    }


    /** @test */
    public function customer_action_screen_sends_an_idempotency_key_and_reuses_it_for_retries(): void
    {
        $view = file_get_contents(resource_path('views/admin-views/amial/customer/index.blade.php'));

        $this->assertStringContainsString('const pendingIdempotencyKeys = new Map();', $view);
        $this->assertSame(2, substr_count($view, "'Idempotency-Key': idempotencyKey"),
            'كل مساري POST في مركز العملاء يجب أن يرسلا مفتاح منع التكرار');
        $this->assertStringContainsString('idempotencyFor(requestUrl, requestBody)', $view);
        $this->assertStringContainsString('idempotencyFor(url, requestBody)', $view);
        $this->assertStringContainsString('pendingIdempotencyKeys.get(fingerprint)', $view);
        $this->assertStringContainsString('pendingIdempotencyKeys.delete(fingerprint)', $view);
    }

    /** @test */
    public function risk_tab_includes_flags_where_customer_is_the_counterparty(): void
    {
        $other = User::factory()->create([
            'type' => CUSTOMER_TYPE,
            'phone' => '770003499',
        ]);
        DB::table('aml_flagged_transactions')->insert([
            'flag_ulid' => (string) Str::ulid(),
            'transaction_ulid' => null,
            'transaction_type' => 'send_money',
            'actor_user_id' => $other->id,
            'counterparty_user_id' => $this->customer->id,
            'amount' => '2500.0000',
            'total_risk_score' => '72.00',
            'triggered_rules' => json_encode([['code' => 'TEST_RULE', 'score' => 72]]),
            'initial_decision' => 'hold',
            'current_status' => 'pending_review',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $meta = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/risk")
            ->assertOk()->json('meta');

        $this->assertCount(1, $meta['flagged']);
        $this->assertSame('counterparty', $meta['flagged'][0]['customer_role']);
        $this->assertSame('الطرف المقابل', $meta['flagged'][0]['customer_role_label']);
    }


    /** @test */
    public function search_by_transaction_reference_returns_customer_sender_and_recipient(): void
    {
        $sender = User::factory()->create([
            'type' => CUSTOMER_TYPE, 'phone' => '770003491',
        ]);
        $recipient = User::factory()->create([
            'type' => CUSTOMER_TYPE, 'phone' => '770003492',
        ]);
        DB::table('transactions')->insert([
            'user_id' => $sender->id,
            'transaction_type' => 'send_money',
            'transaction_id' => 'TX-CUSTOMER-CENTER-SEARCH-001',
            'debit' => '500.0000',
            'credit' => '0.0000',
            'balance' => '1000.0000',
            'from_user_id' => $sender->id,
            'to_user_id' => $recipient->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $items = $this->actingAs($this->staff, 'user')
            ->getJson('/admin/amial/customer/search?q=TX-CUSTOMER-CENTER-SEARCH-001')
            ->assertOk()->json('meta.items');

        $ids = array_column($items, 'id');
        $this->assertContains($sender->id, $ids);
        $this->assertContains($recipient->id, $ids,
            'البحث بمرجع العملية يجب أن يجد العميل المستلم أيضاً، لا منشئ الحركة فقط');
    }


    /** @test */
    public function customer_search_does_not_reveal_kyc_status_without_kyc_permission(): void
    {
        $this->customer->forceFill(['is_kyc_verified' => 1])->save();
        $support = $this->platformOperator('967770003393', 'platform_support');

        $items = $this->actingAs($support, 'user')
            ->getJson('/admin/amial/customer/search?q=770003302')
            ->assertOk()->json('meta.items');

        $this->assertCount(1, $items);
        $this->assertNull($items[0]['is_kyc_verified']);
    }


    /** @test */
    public function restricted_kyc_review_hides_personal_sections_from_general_kyc_viewers(): void
    {
        $document = KycDocument::create([
            'user_id' => $this->customer->id,
            'doc_type' => 'national_id_front',
            'encrypted_path' => 'encrypted/restricted-kyc-document',
            'status' => KycDocument::STATUS_APPROVED,
        ]);
        app(\App\Services\Kyc\KycPrivacyService::class)
            ->choose($this->customer, 'restricted_review');

        $compliance = $this->platformOperator('967770003394', 'platform_compliance');
        $meta = $this->actingAs($compliance, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/kyc")
            ->assertOk()->json('meta');

        $this->assertTrue($meta['documents_hidden']);
        $this->assertCount(0, $meta['documents']);
        $this->assertTrue($meta['privacy']['hidden']);
        $this->assertTrue($meta['contact_verification']['hidden']);
        $this->assertTrue($meta['residence']['hidden']);
        $this->assertTrue($meta['identity_expiry']['hidden']);
        $this->assertTrue($meta['regulatory_profile']['hidden']);
        $this->assertSame([], $meta['regulatory_profile']['fields']);
        $this->assertTrue($meta['profile_change_requests_hidden']);
        $this->assertSame([], $meta['profile_change_requests']);
        $this->assertTrue($meta['registration_dossiers_hidden']);
        $this->assertSame([], $meta['registration_dossiers']);
        $this->assertSame('restricted_review', $meta['reconciliation']['state']);

        $ownerMeta = $this->actingAs($this->staff, 'user')
            ->getJson("/admin/amial/customer/{$this->customer->id}/tab/kyc")
            ->assertOk()->json('meta');
        $this->assertFalse($ownerMeta['documents_hidden']);
        $this->assertCount(1, $ownerMeta['documents']);
        $this->assertFalse($ownerMeta['regulatory_profile']['hidden']);
        $this->assertNotNull($document->id);
    }


    /** @test */
    public function restricted_profile_change_requests_are_hidden_from_general_kyc_queue(): void
    {
        $service = app(\App\Services\Kyc\ProfileChangeRequestService::class);
        $requestId = $service->open(
            $this->customer,
            'job_title',
            $this->staff->id,
            'admin',
            'تحديث المسمى الوظيفي بناءً على طلب العميل',
        );
        $service->submit($requestId, $this->customer, 'مدير عمليات');
        app(\App\Services\Kyc\KycPrivacyService::class)
            ->choose($this->customer, 'restricted_review');

        $compliance = $this->platformOperator('967770003395', 'platform_compliance');
        $this->assertSame([], $service->pendingQueueForReviewer($compliance));
        try {
            $service->decide($requestId, $compliance, true);
            $this->fail('لا يجوز حسم طلب عميل في مراجعة مقيدة دون صلاحية القرار المقيد.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('KYC_RESTRICTED_DECIDE_REQUIRED', $e->getMessage());
        }

        $hidden = $this->actingAs($compliance, 'user')
            ->getJson('/admin/amial/customer/ops/changes')
            ->assertOk()->json('meta.items');
        $this->assertSame([], $hidden);

        $visible = $this->actingAs($this->staff, 'user')
            ->getJson('/admin/amial/customer/ops/changes')
            ->assertOk()->json('meta.items');
        $this->assertCount(1, $visible);
        $this->assertSame($this->customer->id, $visible[0]['user_id']);
    }

    public function test_owner_unblocks_device_without_granting_trust_or_session(): void
    {
        $owner = $this->staff;
        config(['amial.control_owner_id'=>$owner->id]);
        $owner->forceFill(['two_factor_enabled'=>true,'two_factor_confirmed_at'=>now(),'two_factor_secret'=>'test-encrypted-secret'])->save();
        $this->mock(\App\Services\TwoFactorAuthService::class,function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn(true);
        });
        $device = \App\Models\UserLogHistory::create([
            'user_id'=>$this->customer->id,'device_id'=>'OWNER-UNBLOCK-TEST','is_blocked'=>true,
            'is_active'=>false,'is_trusted'=>false,'blocked_at'=>now(),'blocked_by_user_id'=>$owner->id,
            'block_reason'=>'Test block pending review',
        ]);
        $url = route('admin.support-center.devices.unblock',$device->id);
        $reason = ['reason'=>'Verified customer device block review'];
        $this->actingAs($owner->fresh(),'user')->postJson($url,$reason)
            ->assertStatus(422)->assertJsonPath('code','FOUR_EYES_VIOLATION');
        $this->postJson($url,$reason+['owner_code'=>'123456'])->assertOk();
        $this->assertDatabaseHas('user_log_histories',['id'=>$device->id,'is_blocked'=>0,'is_active'=>0,'is_trusted'=>0]);
        $this->assertDatabaseHas('audit_decisions',['action'=>'SUPPORT_UNBLOCK_DEVICE','subject_id'=>(string)$this->customer->id,'actor_user_id'=>$owner->id]);
    }

}
