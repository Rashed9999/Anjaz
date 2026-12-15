<?php

namespace Tests\Feature;

use App\Models\Aml\AmlRule;
use App\Models\SentinelEvent;
use App\Models\User;
use App\Services\AmlRulesCacheService;
use App\Services\ControlCenterService;
use App\Services\OpsAlertService;
use App\Services\PlatformRoleService;
use App\Services\RuntimeConfigService;
use App\Services\ServiceControlRegistry;
use Database\Seeders\FeatureFlagsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

class OperationalControlPlaneV2Test extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\StartsWithOpenServices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FeatureFlagsSeeder::class);
    }

    private function operator(string $role = 'platform_admin'): User
    {
        $admin = User::factory()->create([
            'type' => ADMIN_TYPE,
            'role' => 'admin',
            'is_active' => true,
        ]);
        app(PlatformRoleService::class)->assign($admin, $role);

        return $admin->refresh();
    }

    public function test_runtime_config_encrypts_secrets_overlays_config_records_history_and_resolves_alert_defect(): void
    {
        $admin = $this->operator();

        // Seed an open ops.alert_channel_missing defect like live production had
        app(OpsAlertService::class)->note(
            OpsAlertService::NO_CHANNEL_KEY,
            'لا قناة إنذار خارجية مضبوطة',
            'اختبار إغلاق العطل تلقائياً عند ضبط بريد الإنذار من اللوحة'
        );
        $fp = hash('sha256', 'ops|' . OpsAlertService::NO_CHANNEL_KEY);
        $this->assertDatabaseHas('system_errors', ['fingerprint' => $fp, 'status_flag' => 'open']);

        $secretKey = 're_live_SuperSecretResendToken9876';

        $this->actingAs($admin, 'user')
            ->get('/admin/amial/runtime-settings')
            ->assertOk()
            ->assertSee('الإعدادات التشغيلية الحيّة وتطبيق العميل');

        $this->actingAs($admin, 'user')
            ->postJson('/admin/amial/runtime-settings', [
                'settings' => [
                    'messaging.resend.api_key' => $secretKey,
                    'muwathaq.tier_upgrade_mode' => 'canary',
                    'muwathaq.tier_upgrade_accounts' => '10002001, 10002002',
                    'app.show_bill_pay_card' => '0',
                    'app.customer_min_version' => '1.4.0',
                    'alerts.ops_emails' => 'ops@amialpay.com',
                ],
                'reason' => 'تفعيل بريد الإنذارات وضبط وضع ترقية موثّق التجريبي',
            ])
            ->assertOk()
            ->assertJsonPath('code', 'SAVED');

        // 1. Live config overlay applied immediately
        $this->assertSame($secretKey, config('amial_otp.resend.api_key'));
        $this->assertSame($secretKey, config('amial_transaction_mail.resend.api_key'));
        $this->assertSame('canary', config('muwathaq.tier_upgrade_mode'));
        $this->assertSame(['10002001', '10002002'], config('muwathaq.tier_upgrade_accounts'));
        $this->assertSame(['ops@amialpay.com'], config('amial.reconciliation.alert_emails'));

        // 2. Ciphertext stored in DB — never plaintext — and catalog masks it
        $rawRow = DB::table('operational_settings')->where('key', 'messaging.resend.api_key')->first();
        $this->assertNotNull($rawRow);
        $this->assertNull($rawRow->value_json);
        $this->assertNotEmpty($rawRow->secret_ciphertext);
        $this->assertStringNotContainsString($secretKey, (string) $rawRow->secret_ciphertext);
        $this->assertSame('••••9876', $rawRow->secret_hint);

        $catalog = app(RuntimeConfigService::class)->catalogForAdmin('messaging')['messaging'];
        $resendCatalogRow = collect($catalog)->firstWhere('key', 'messaging.resend.api_key');
        $this->assertTrue($resendCatalogRow['configured']);
        $this->assertNull($resendCatalogRow['value']);
        $this->assertSame('••••9876', $resendCatalogRow['secret_hint']);

        // 3. Submitting blank secret preserves existing encrypted secret
        $this->actingAs($admin, 'user')
            ->postJson('/admin/amial/runtime-settings', [
                'group' => 'messaging',
                'settings' => [
                    'messaging.resend.api_key' => '',
                    'messaging.resend.from_name' => 'أميال باي الرسمي',
                ],
                'reason' => 'تحديث اسم المرسل مع الإبقاء على مفتاح Resend المشفّر',
            ])
            ->assertOk();

        $this->assertSame($secretKey, config('amial_otp.resend.api_key'));
        $this->assertSame('أميال باي الرسمي', config('amial_otp.resend.from_name'));

        // 4. Versioned history + critical audit + auto-resolved ops.alert_channel_missing
        $this->assertDatabaseHas('operational_setting_histories', [
            'setting_key' => 'muwathaq.tier_upgrade_mode',
            'version' => 1,
            'after_summary' => 'canary',
        ]);
        $this->assertDatabaseHas('audit_decisions', [
            'subject_type' => 'operational_setting',
            'subject_id' => 'messaging.resend.api_key',
            'action' => 'OPERATIONAL_SETTING_UPDATED',
        ]);
        $this->assertDatabaseHas('system_errors', [
            'fingerprint' => $fp,
            'status_flag' => 'resolved',
        ]);
    }

    public function test_quick_donations_control_tracks_pending_pause_and_reopening(): void
    {
        $this->openServicesForTest('donations');
        $maker = $this->operator();
        $checker = $this->operator();
        $read = function () use ($maker): array {
            $response = $this->actingAs($maker, 'user')
                ->getJson('/admin/amial/control-center/quick')
                ->assertOk()->assertJsonPath('canRequest', true);

            return collect($response->json('services'))->firstWhere('key', 'donations');
        };

        $service = $read();
        $this->assertSame('RUNNING', $service['mode']);
        foreach (['PAUSE_NEW', 'RUNNING'] as $mode) {
            $id = $this->postJson($service['url'], [
                'mode' => $mode,
                'reason' => 'اختبار تغيير استقبال التبرعات من صفحة الخدمة',
            ])->assertStatus(202)->json('request_id');
            $pending = $read();
            $this->assertSame($service['mode'], $pending['mode']);
            $this->assertEquals($id, $pending['pending']);
            $this->actingAs($checker, 'user')->postJson(
                "/admin/amial/control-center/approvals/{$id}",
                ['decision' => 'approve', 'reason' => 'اعتماد قرار تشغيل التبرعات بعد المراجعة']
            )->assertOk()->assertJsonPath('code', 'APPROVED');
            $service = $read();
            $this->assertNull($service['pending']);
            $this->assertSame($mode, $service['mode']);
            $this->assertSame($mode === 'RUNNING', app(ServiceControlRegistry::class)->intakeOpen('donations'));
        }
    }

    public function test_all_nine_launch_services_are_connected_and_enforce_modes_at_http_and_transaction_layers(): void
    {
        $maker = $this->operator();
        $checker = $this->operator();
        $controls = app(ControlCenterService::class);

        $guarded = $controls->guardedFeatures();
        foreach (ServiceControlRegistry::CONNECTED_KEYS as $expectedKey) {
            $this->assertContains($expectedKey, $guarded, "Expected {$expectedKey} to be connected to live route guard.");
        }
        $this->assertNotContains('receipts', $guarded);
        $this->assertNotContains('merchant_payment', $guarded);

        // Put send_money into EMERGENCY_LOCK via 2-person Maker-Checker
        $res = $this->actingAs($maker, 'user')->postJson(
            '/admin/amial/control-center/features/send_money',
            [
                'mode' => 'EMERGENCY_LOCK',
                'reason' => 'إيقاف طارئ مؤقت لتحويلات المحافظ أثناء التحقق من مطابقة التسويات',
            ]
        )->assertStatus(202)->assertJsonPath('code', 'PENDING');

        $reqId = (int) $res->json('request_id');

        // Self-approval blocked
        $this->actingAs($maker, 'user')->postJson(
            "/admin/amial/control-center/approvals/{$reqId}",
            ['decision' => 'approve', 'reason' => 'محاولة اعتماد ذاتي يجب أن تُرفض']
        )->assertStatus(409)->assertJsonPath('code', 'SELF_APPROVAL_FORBIDDEN');

        // Checker approves
        $this->actingAs($checker, 'user')->postJson(
            "/admin/amial/control-center/approvals/{$reqId}",
            ['decision' => 'approve', 'reason' => 'اعتماد المشرف الثاني لقفل الطوارئ المؤقت على التحويلات']
        )->assertOk()->assertJsonPath('code', 'APPROVED');

        $this->assertDatabaseHas('control_center_policies', [
            'feature_key' => 'send_money',
            'mode' => 'EMERGENCY_LOCK',
            'revision' => 2,
        ]);

        // Direct registry transaction guard blocks send_money
        $registry = app(ServiceControlRegistry::class);
        $this->assertSame('FEATURE_EMERGENCY_LOCKED', $registry->admissionDenial('send_money'));

        // HTTP intake route blocks customer send-money at boundary with 503 FEATURE_EMERGENCY_LOCKED
        $customer = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => true]);
        Passport::actingAs($customer, [], 'api');
        $this->postJson('/api/v1/amial/transfer/initiate', [
            'recipient_phone' => '777123456',
            'amount' => '1000',
            'pin' => '1234',
        ], ['Idempotency-Key' => 'test-idem-send-money-1'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'FEATURE_EMERGENCY_LOCKED');

        // Non-financial channel whatsapp_bot applies directly without 2nd approver and blocks PIN intake
        $this->actingAs($maker, 'user')->postJson(
            '/admin/amial/control-center/features/whatsapp_bot',
            [
                'mode' => 'PAUSE_NEW',
                'reason' => 'تعليق استقبال أوامر بوت واتساب مؤقتاً لصيانة القوالب',
            ]
        )->assertOk()->assertJsonPath('code', 'APPLIED');

        $this->postJson('/wa/pin/testtoken123', ['pin' => '1234'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'FEATURE_INTAKE_PAUSED');
    }

    public function test_otp_gateway_admin_configures_provider_with_write_only_secrets_and_updates_otp_policy(): void
    {
        $admin = $this->operator();

        // Activating ultramsg without required token must fail validation (422)
        $this->actingAs($admin, 'user')
            ->postJson('/admin/amial/otp/providers/whatsapp/ultramsg', [
                'status' => true,
                'fields' => ['instance_id' => 'instance999', 'token' => ''],
                'reason' => 'محاولة تفعيل بدون رمز سري',
            ])
            ->assertStatus(422);

        // Save with secret token
        $resp = $this->actingAs($admin, 'user')
            ->postJson('/admin/amial/otp/providers/whatsapp/ultramsg', [
                'status' => true,
                'fields' => [
                    'instance_id' => 'instance999',
                    'token' => 'ultra_secret_tok_5544',
                    'otp_template' => 'رمز أميال: #OTP#',
                ],
                'reason' => 'تفعيل بوابة UltraMsg الاحتياطية لرموز واتساب',
            ])
            ->assertOk();

        // Response never discloses raw secret token
        $this->assertStringNotContainsString('ultra_secret_tok_5544', $resp->getContent());

        // Resaving with blank token keeps existing token intact
        $this->actingAs($admin, 'user')
            ->postJson('/admin/amial/otp/providers/whatsapp/ultramsg', [
                'status' => true,
                'fields' => [
                    'instance_id' => 'instance999',
                    'token' => '',
                    'otp_template' => 'رمز التحقق المحدث: #OTP#',
                ],
                'reason' => 'تحديث نص قالب الرسالة دون المساس بالسر',
            ])
            ->assertOk();

        $gateways = $this->actingAs($admin, 'user')
            ->getJson('/admin/amial/otp/gateways')
            ->assertOk();
        $this->assertStringNotContainsString('ultra_secret_tok_5544', $gateways->getContent());

        // Update OTP channel routing & 72h window via /admin/amial/otp/policy
        $this->actingAs($admin, 'user')
            ->postJson('/admin/amial/otp/policy', [
                'settings' => [
                    'otp.account_activation_channel' => 'whatsapp,sms,email',
                    'otp.activation_invitation_hours' => 96,
                ],
                'reason' => 'تمديد نافذة تفعيل الحساب إلى 96 ساعة وإضافة واتساب كخيار أول',
            ])
            ->assertOk();

        $this->assertSame('whatsapp,sms,email', config('amial_otp.account_activation_channel'));
        $this->assertSame(96, config('amial_otp.activation_invitation_hours'));
    }

    public function test_public_app_config_supports_etag_304_and_never_leaks_secrets(): void
    {
        $admin = $this->operator();

        app(RuntimeConfigService::class)->updateMany([
            'app.customer_min_version' => '2.1.0',
            'app.force_update_enabled' => true,
            'app.show_bill_pay_card' => false,
            'messaging.smsgate.password' => 'TopSecretSmsGatePass123!',
        ], 'إعدادات إصدار التطبيق وإخفاء الفواتير', $admin->id);

        $first = $this->getJson('/api/v1/app-config')
            ->assertOk()
            ->assertJsonPath('data.min_version', '2.1.0')
            ->assertJsonPath('data.force_update', true)
            ->assertJsonPath('data.cards.bill_pay', false)
            ->assertJsonPath('data.services.safe_payment.intake_open', true);

        $this->assertStringNotContainsString('TopSecretSmsGatePass123!', $first->getContent());
        $etag = (string) $first->headers->get('ETag');
        $this->assertNotEmpty($etag);

        // Conditional request returns 304 Not Modified
        $this->withHeaders(['If-None-Match' => $etag])
            ->get('/api/v1/app-config')
            ->assertStatus(304);

        // Closing customer registration blocks backend contract endpoint (503)
        app(RuntimeConfigService::class)->updateMany([
            'app.customer_registration_open' => false,
        ], 'تجميد مؤقت لطلبات فتح الحسابات الجديدة أثناء المراجعة', $admin->id);

        $this->getJson('/api/v1/auth/account-opening/contract?account_type=customer&gender=male')
            ->assertStatus(503)
            ->assertJsonPath('code', 'CUSTOMER_REGISTRATION_PAUSED');
    }

    public function test_aml_rule_threshold_and_shadow_mode_update_invalidates_cache_and_audits(): void
    {
        $admin = $this->operator();

        $rule = AmlRule::create([
            'code' => 'MAX_SINGLE_TX_HARD',
            'name_ar' => 'الحد الأعلى للعملية الواحدة',
            'description_ar' => 'منع العمليات المتجاوزة للسقف المفرد',
            'rule_type' => 'amount_threshold',
            'applies_to' => 'send_money,cash_out',
            'parameters' => ['threshold_amount' => 50000],
            'action_on_match' => 'block',
            'risk_score_contribution' => 90,
            'priority' => 10,
            'is_active' => true,
            'shadow_mode' => true,
        ]);

        // Warm cache first
        $cachedBefore = app(AmlRulesCacheService::class)->getRulesForType('send_money');
        $this->assertTrue((bool) $cachedBefore->firstWhere('code', 'MAX_SINGLE_TX_HARD')?->shadow_mode);

        $this->actingAs($admin, 'user')
            ->patchJson("/admin/amial/aml/rules/{$rule->id}", [
                'parameters' => ['threshold_amount' => 2500000],
                'shadow_mode' => false,
                'action_on_match' => 'hold',
                'reason' => 'رفع السقف بما يلائم الريال اليمني وإخراج القاعدة من وضع الظل',
            ])
            ->assertOk()
            ->assertJsonPath('code', 'UPDATED');

        // Cache invalidated — immediate fresh read sees new threshold & active enforcement
        $cachedAfter = app(AmlRulesCacheService::class)->getRulesForType('send_money');
        $updated = $cachedAfter->firstWhere('code', 'MAX_SINGLE_TX_HARD');
        $this->assertNotNull($updated);
        $this->assertFalse((bool) $updated->shadow_mode);
        $this->assertSame(2500000, $updated->parameters['threshold_amount']);
        $this->assertSame('hold', $updated->action_on_match);

        $this->assertDatabaseHas('audit_decisions', [
            'subject_type' => 'aml_rule',
            'subject_id' => (string) $rule->id,
            'action' => 'AML_RULE_UPDATED',
        ]);
    }

    public function test_sentinel_whitelist_and_policy_controls_clear_internal_proxy_noise(): void
    {
        $admin = $this->operator();

        SentinelEvent::create([
            'ip_address' => '10.0.1.1',
            'method' => 'POST',
            'path' => 'api/v1/internal/muwathaq/reviewer-audit-events',
            'severity' => 'warning',
            'threat_score' => 45,
            'signatures' => ['EMPTY_UA'],
        ]);
        $this->assertSame(1, SentinelEvent::where('ip_address', '10.0.1.1')->count());

        $this->actingAs($admin, 'user')
            ->postJson('/admin/amial/sentinel/whitelist', [
                'ip_address' => '10.0.1.1',
                'clear_events' => true,
                'reason' => 'استثناء خادم الوكيل الداخلي لجسر موثّق ومسح الضوضاء السابقة',
            ])
            ->assertOk()
            ->assertJsonPath('code', 'IP_WHITELISTED');

        $this->assertContains('10.0.1.1', config('security_sentinel.whitelist_ips'));
        $this->assertSame(0, SentinelEvent::where('ip_address', '10.0.1.1')->count());

        $this->actingAs($admin, 'user')
            ->postJson('/admin/amial/sentinel/policy', [
                'enabled' => true,
                'mode' => 'block',
                'warning_threshold' => 45,
                'block_threshold' => 85,
                'whitelist_ips' => '10.0.1.1, 10.0.1.2',
                'auto_block_enabled' => true,
                'auto_block_threshold' => 6,
                'reason' => 'تفعيل وضع الحظر الفعلي بعد استثناء الخوادم الداخلية',
            ])
            ->assertOk()
            ->assertJsonPath('code', 'SENTINEL_POLICY_UPDATED');

        $this->assertSame('block', config('security_sentinel.mode'));
        $this->assertSame(85, config('security_sentinel.block_threshold'));
    }

    public function test_customer_center_reissues_expired_72h_activation_invitation_with_audit(): void
    {
        $admin = $this->operator();
        $customer = User::factory()->create([
            'type' => CUSTOMER_TYPE,
            'is_active' => true,
            'activation_invitation_expires_at' => now()->subHours(12),
        ]);

        $url = "/admin/amial/customer/{$customer->id}/action";
        $payload = [
            'action' => 'reissue_activation',
            'reason' => 'انتهت مهلة التفعيل للعميل وطلب تمديد الدعوة هاتفياً مع الدعم',
        ];

        $this->actingAs($admin, 'user')
            ->postJson($url, $payload)
            ->assertStatus(400)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_REQUIRED');

        $this->assertDatabaseMissing('audit_decisions', [
            'subject_type' => 'user',
            'subject_id' => (string) $customer->id,
            'action' => 'CUSTOMER_REISSUE_ACTIVATION',
        ]);

        $this->postJson($url, $payload, [
            'Idempotency-Key' => (string) \Illuminate\Support\Str::ulid(),
        ])->assertOk();

        $customer->refresh();
        $this->assertNotNull($customer->activation_invitation_expires_at);
        $this->assertTrue(\Illuminate\Support\Carbon::parse($customer->activation_invitation_expires_at)->isFuture());

        $this->assertDatabaseHas('audit_decisions', [
            'subject_type' => 'user',
            'subject_id' => (string) $customer->id,
            'action' => 'CUSTOMER_REISSUE_ACTIVATION',
        ]);
    }

    public function test_manual_checks_are_audited_and_do_not_mask_missing_nightly_runs(): void
    {
        $this->actingAs($this->operator(), 'user');
        $before = DB::table('reconciliation_runs')->count();
        foreach (['wallets', 'full'] as $scope) {
            $this->postJson('/admin/amial/ledger/reconciliation/run', [
                'scope' => $scope, 'reason' => 'Investigate a reported discrepancy',
            ])->assertOk()->assertJsonStructure(['meta' => ['checked', 'diverged', 'status']]);
            $this->assertDatabaseHas('audit_decisions', [
                'action' => 'MANUAL_RECONCILIATION', 'subject_id' => $scope,
            ]);
        }
        $this->assertSame($before, DB::table('reconciliation_runs')->count());
    }

    public function test_manual_check_rejects_missing_reason_and_unauthorized_operator(): void
    {
        $url = '/admin/amial/ledger/reconciliation/run';
        $this->actingAs($this->operator('platform_support'), 'user')
            ->postJson($url, ['scope' => 'full', 'reason' => 'check settlement'])->assertForbidden();
        $this->actingAs($this->operator(), 'user')
            ->postJson($url, ['scope' => 'wallets'])->assertUnprocessable();
        $this->assertDatabaseMissing('audit_decisions', ['action' => 'MANUAL_RECONCILIATION']);
    }

    public function test_recurring_incident_cannot_be_closed_from_a_stale_page(): void
    {
        $id = DB::table('system_errors')->insertGetId([
            'fingerprint' => hash('sha256', 'incident-test'), 'exception' => 'example',
            'message' => 'test', 'status_flag' => 'open', 'occurrences' => 2,
        ]);
        $this->actingAs($this->operator(), 'user');
        $url = '/admin/amial/system/errors/'.$id;
        $body = ['previous' => 'open', 'note' => 'Verified repair manually', 'status_flag' => 'resolved'];
        $this->postJson($url, $body + ['occurrences' => 1])->assertStatus(409)->assertJsonPath('code', 'STALE_INCIDENT');
        $this->assertDatabaseHas('system_errors', ['id' => $id, 'status_flag' => 'open']);
        $this->postJson($url, $body + ['occurrences' => 2])->assertOk();
        $this->assertDatabaseHas('audit_decisions', ['action' => 'SYSTEM_ERROR_STATUS_CHANGED']);
    }

    public function test_stale_dashboard_cannot_request_a_service_change(): void
    {
        $this->openServicesForTest('donations');
        $this->actingAs($this->operator(), 'user');
        $services = $this->getJson('/admin/amial/control-center/quick')->assertOk()->json('services');
        $service = collect($services)->firstWhere('key', 'donations');
        DB::table('control_center_policies')->where('feature_key', 'donations')->increment('revision');
        $this->postJson($service['url'], [
            'mode' => 'PAUSE_NEW', 'expected_revision' => $service['revision'],
            'reason' => 'Investigate an outdated campaign report',
        ])->assertStatus(409)->assertJsonPath('code', 'STALE_CONTROL');
        $this->assertDatabaseMissing('control_center_requests', ['feature_key' => 'donations', 'status' => 'pending']);
    }

    public function test_only_requester_can_cancel_and_no_later_approval_can_change_intake(): void
    {
        $this->openServicesForTest('donations');
        $maker = $this->operator();
        $checker = $this->operator();
        $base = '/admin/amial/control-center';
        $reason = ['reason'=>'إلغاء طلب التجربة دون تغيير استقبال التبرعات'];
        $id = $this->actingAs($maker, 'user')->postJson("$base/features/donations",
            $reason + ['mode'=>'PAUSE_NEW'])->assertStatus(202)->json('request_id');
        $row = collect($this->getJson("$base/quick")->assertOk()->json('services'))->firstWhere('key','donations');
        $this->assertTrue($row['request']['can_cancel']);
        $this->assertSame('PAUSE_NEW', $row['request']['desired_mode']);
        $this->get("$base/emergency")->assertOk()->assertSee('إلغاء طلبي');
        $url = "$base/approvals/$id";
        $this->actingAs($checker, 'user')->postJson("$url/cancel", $reason)->assertForbidden();
        $this->actingAs($maker, 'user')->postJson("$url/cancel", $reason)->assertOk()->assertJsonPath('code','CANCELLED');
        $this->postJson("$url/cancel", $reason)->assertStatus(409);
        $this->actingAs($checker, 'user')->postJson($url, $reason + ['decision'=>'approve'])->assertStatus(409);
        $this->assertTrue(app(ServiceControlRegistry::class)->intakeOpen('donations'));
        $this->assertDatabaseHas('control_center_events', ['request_id'=>$id, 'action'=>'CANCELLED']);
    }

    public function test_verified_owner_stops_and_reopens_intake_without_waiting_for_a_checker(): void
    {
        $this->openServicesForTest('donations');
        $owner = $this->operator();
        $other = $this->operator();
        config(['amial.control_owner_id'=>$owner->id]);
        $auth = app(\App\Services\TwoFactorAuthService::class);
        $secret = $auth->generateSecret();
        $owner->forceFill([
            'two_factor_enabled'=>true, 'two_factor_confirmed_at'=>now(),
            'two_factor_secret'=>app(\App\Services\EncryptionService::class)->encrypt($secret),
        ])->save();
        $url = '/admin/amial/control-center/features/donations';
        $reason = ['reason'=>'إيقاف استقبال التبرعات لحين مراجعة مطابقة الحساب'];
        $pause = $reason + ['expected_revision'=>1, 'mode'=>'PAUSE_NEW'];
        $id = $this->actingAs($other,'user')->postJson($url,$pause)->assertStatus(202)->json('request_id');
        $code = $auth->generateTotp($secret);
        $this->postJson($url,$pause + ['owner_code'=>$code])->assertForbidden();
        $this->actingAs($owner,'user')->postJson($url,$pause + ['owner_code'=>$code])
            ->assertOk()->assertJsonPath('code','APPLIED');
        $this->assertDatabaseHas('control_center_requests',['id'=>$id,'status'=>'superseded']);
        $registry = app(ServiceControlRegistry::class);
        $this->assertSame('FEATURE_INTAKE_PAUSED',$registry->admissionDenial('donations'));
        $resume = $reason + ['mode'=>'RUNNING','expected_revision'=>2];
        $this->postJson($url,$resume)->assertStatus(422);
        $this->postJson($url,$resume + ['owner_code'=>$code])->assertStatus(422);
        $next = $auth->generateTotp($secret, time()+30);
        $this->postJson($url,$resume + ['owner_code'=>$next])->assertOk()->assertJsonPath('code','APPLIED');
        $this->assertTrue($registry->intakeOpen('donations'));
        $this->assertDatabaseMissing('control_center_requests', ['feature_key'=>'donations','status'=>'pending']);
        $this->assertDatabaseHas('control_center_policies', ['feature_key'=>'donations','mode'=>'RUNNING','revision'=>3]);
    }
    public function test_owner_can_cancel_staff_control_request_without_changing_service(): void
    {
        $this->openServicesForTest('donations');
        $maker = $this->operator();
        $owner = $this->operator();
        config(['amial.control_owner_id'=>$owner->id]);
        $owner->forceFill(['two_factor_enabled'=>true,'two_factor_confirmed_at'=>now(),'two_factor_secret'=>'test-encrypted-secret'])->save();
        $this->mock(\App\Services\TwoFactorAuthService::class,function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn(true);
        });
        $base = '/admin/amial/control-center';
        $reason = ['reason'=>'إلغاء طلب التغيير بعد مراجعة المالك دون تغيير الخدمة'];
        $id = $this->actingAs($maker,'user')->postJson("$base/features/donations",$reason+['mode'=>'PAUSE_NEW'])
            ->assertStatus(202)->json('request_id');
        $this->actingAs($owner->fresh(),'user')->postJson("$base/approvals/$id/cancel",$reason)->assertForbidden();
        $this->postJson("$base/approvals/$id/cancel",$reason+['owner_code'=>'123456'])->assertOk();
        $this->assertDatabaseHas('control_center_requests',['id'=>$id,'status'=>'cancelled','reviewed_by'=>$owner->id]);
        $this->assertTrue(app(ServiceControlRegistry::class)->intakeOpen('donations'));
    }

    public function test_owner_decides_pending_service_request_with_bound_proof(): void
    {
        $this->openServicesForTest('donations');
        $maker = $this->operator();
        $owner = $this->operator();
        config(['amial.control_owner_id'=>$owner->id]);
        $owner->forceFill(['two_factor_enabled'=>true,'two_factor_confirmed_at'=>now(),'two_factor_secret'=>'test-encrypted-secret'])->save();
        $this->mock(\App\Services\TwoFactorAuthService::class,fn ($mock) => $mock->shouldReceive('verify')->once()->andReturn(true));
        $base = '/admin/amial/control-center';
        $reason = ['reason'=>'اعتماد تغيير الخدمة بعد مراجعة المالك للطلب'];
        $id = $this->actingAs($maker,'user')->postJson("$base/features/donations",$reason+['mode'=>'PAUSE_NEW'])
            ->assertStatus(202)->json('request_id');
        $this->actingAs($owner->fresh(),'user')->postJson("$base/approvals/$id",$reason+['decision'=>'approve','owner_code'=>'123456'])
            ->assertOk()->assertJsonPath('code','APPROVED');
        $this->assertDatabaseHas('control_center_requests',['id'=>$id,'status'=>'approved','reviewed_by'=>$owner->id]);
        $this->assertFalse(app(ServiceControlRegistry::class)->intakeOpen('donations'));
    }

}
