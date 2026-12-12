<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PlatformRoleService;
use App\Services\Reporting\ReportDigestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReportOperationsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/admin/amial/reporting-center';

    private function operator(string $role = 'platform_admin'): User
    {
        $user = User::factory()->create(['type' => ADMIN_TYPE, 'role' => 'admin', 'is_active' => true]);
        app(PlatformRoleService::class)->assign($user, $role);

        return $user->refresh();
    }

    public function test_review_actions_are_connected_and_stale_updates_cannot_close_a_case(): void
    {
        $this->actingAs($this->operator(), 'user');
        $this->get(self::BASE)->assertOk()->assertSee('إجراءات التشغيل')->assertSee('data-manage-topic', false);
        $this->get(self::BASE.'?legacy=1')->assertOk()->assertSee('حفظ الجدولة');
        $input = ['topic' => 'liquidity', 'reference' => 'YER-2026-12-10', 'note' => 'مراجعة التغطية بالريال اليمني'];
        $this->post(self::BASE.'/reviews', $input + ['state' => 'open', 'revision' => 0])->assertSessionHas('success');
        $this->post(self::BASE.'/reviews', $input + ['state' => 'closed', 'revision' => 1])->assertStatus(409);
        $this->post(self::BASE.'/reviews', $input + ['state' => 'investigating', 'revision' => 1])->assertSessionHas('success');
        $this->post(self::BASE.'/reviews', $input + ['state' => 'closed', 'revision' => 1])->assertSessionHasErrors('review');
        $this->assertDatabaseHas('report_reviews', ['state' => 'investigating', 'revision' => 2]);
        $this->post(self::BASE.'/reviews', $input + ['state' => 'closed', 'revision' => 2])->assertSessionHas('success');
        $this->assertDatabaseHas('report_reviews', ['state' => 'closed', 'revision' => 3]);
    }

    public function test_digest_is_personal_can_run_on_schedule_and_can_be_stopped(): void
    {
        $owner = $this->operator();
        $this->actingAs($owner, 'user');
        $url = self::BASE.'/digest';
        $this->post($url, ['operation' => 'save', 'frequency' => 'daily', 'local_time' => '08:00'])
            ->assertSessionHas('success');
        DB::table('report_digests')->where('user_id', $owner->id)->update(['next_run' => now()->subMinute()]);
        app(ReportDigestService::class)->runDue();
        $row = DB::table('report_digests')->where('user_id', $owner->id)->first();
        $this->assertNull($row->failed_at);
        $this->assertSame(now('Asia/Aden')->subDay()->toDateString(), decrypt($row->summary)['to']);
        $this->get($url.'.csv')->assertOk();
        $this->get($url.'.xlsx')->assertOk();
        $pdf = $this->get($url.'.pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $pdf->assertHeader('Content-Length', (string) strlen($pdf->getContent()));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertSame($pdf->getContent(), $this->get($url.'.pdf')->assertOk()->getContent());
        $this->post($url, ['operation' => 'save', 'frequency' => 'off', 'local_time' => '08:00'])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('report_digests', ['user_id' => $owner->id, 'next_run' => null]);
        $this->actingAs($this->operator(), 'user')->get($url.'.csv')->assertNotFound();
    }

    public function test_currency_limits_are_versioned_and_only_emit_on_level_change(): void
    {
        $this->actingAs($this->operator(), 'user');
        $url = self::BASE.'/liquidity-watch';
        $input = [
            'currency' => 'YER', 'enabled' => 1, 'external' => 0, 'revision' => 0,
            'warning_pct' => 110, 'critical_pct' => 100, 'reason' => 'ضبط مراقبة تغطية الريال اليمني',
        ];
        $this->postJson($url, array_replace($input, ['critical_pct' => 110]))->assertUnprocessable();
        $this->post($url, $input)->assertSessionHas('watch_saved', 'YER');
        $this->post($url, $input)->assertSessionHasErrors('watch');
        $reports = $this->mock(\App\Services\Reporting\CashLiquidityReportService::class);
        $reports->shouldReceive('liquidityPosition')->times(3)->andReturn(
            ['by_currency' => [['currency' => 'YER', 'external_wallet_coverage_ratio' => '105.00']]],
            ['by_currency' => [['currency' => 'YER', 'external_wallet_coverage_ratio' => '101.00']]],
            ['by_currency' => [['currency' => 'YER', 'external_wallet_coverage_ratio' => '99.99']]],
        );
        $alerts = $this->mock(\App\Services\OpsAlertService::class);
        $alerts->shouldReceive('note')->twice();
        $alerts->shouldNotReceive('raise');
        $watch = app(\App\Services\Reporting\LiquidityWatchService::class);
        $watch->check();
        $watch->check();
        $this->assertDatabaseHas('liquidity_watches', ['currency' => 'YER', 'level' => 'warning']);
        $watch->check();
        $this->assertDatabaseHas('liquidity_watches', ['currency' => 'YER', 'level' => 'critical']);
        $this->post($url, array_replace($input, ['revision' => 1, 'enabled' => 0]))->assertSessionHas('success');
        $watch->check();
    }

    public function test_tier_form_rejects_a_stale_limit_snapshot(): void
    {
        $admin = $this->operator();
        $service = app(\App\Services\KycTierService::class);
        $row = DB::table('kyc_tier_limits')->where('tier', 1)->first();
        if (! $row) {
            DB::table('kyc_tier_limits')->insert([
                'tier' => 1, 'name_ar' => 'المستوى الأول', 'max_balance' => '100',
                'max_single_transaction' => '10', 'max_daily_total' => '20',
                'max_monthly_total' => '50', 'max_annual_total' => '0',
                'allowed_features' => '[]', 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $expected = $service->getLimits(1);
        $expected['max_balance'] = '9999999999999999';
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('تغيّرت سياسة المستوى');
        $service->updateTierPolicy(1, [
            'max_balance' => '100', 'max_single_transaction' => '10', 'max_daily_total' => '20',
            'max_monthly_total' => '50', 'max_annual_total' => '0',
        ], $admin, 'اختبار رفض تحديث قديم للحدود', $expected);
    }

    public function test_support_operator_cannot_run_reconciliation_or_export(): void
    {
        $this->actingAs($this->operator('platform_support'), 'user');
        $this->postJson(self::BASE.'/match-now', ['reason' => 'طلب فحص دون صلاحية كافية'])->assertForbidden();
        foreach (['csv', 'pdf', 'xlsx'] as $format) {
            $this->getJson(self::BASE.'/digest.'.$format)->assertForbidden();
        }
        $this->postJson(self::BASE.'/liquidity-watch')->assertForbidden();
    }

    public function test_manual_report_and_ledger_share_lock_and_leave_nightly_history_untouched(): void
    {
        $this->actingAs($this->operator(), 'user');
        $url = self::BASE.'/match-now';
        $input = ['reason' => 'Verify a settlement exception'];
        $count = DB::table('reconciliation_runs')->count();
        $lock = \Illuminate\Support\Facades\Cache::lock(\App\Services\Reconciliation\ManualReconciliation::LOCK, 60);
        $this->assertTrue($lock->get());
        try {
            $this->post($url, $input)->assertSessionHasErrors('match');
        } finally {
            $lock->release();
        }
        $this->post($url, $input)->assertSessionHas('success');
        $this->assertSame($count, DB::table('reconciliation_runs')->count());
        $this->assertDatabaseHas('audit_decisions', ['action' => 'MANUAL_RECONCILIATION', 'subject_id' => 'full']);
    }
}
