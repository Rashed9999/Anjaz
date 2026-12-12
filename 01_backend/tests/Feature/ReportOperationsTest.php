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
        $this->post($url, ['operation' => 'save', 'frequency' => 'off', 'local_time' => '08:00'])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('report_digests', ['user_id' => $owner->id, 'next_run' => null]);
        $this->actingAs($this->operator(), 'user')->get($url.'.csv')->assertNotFound();
    }

    public function test_support_operator_cannot_run_reconciliation_or_export(): void
    {
        $this->actingAs($this->operator('platform_support'), 'user');
        $this->postJson(self::BASE.'/match-now', ['reason' => 'طلب فحص دون صلاحية كافية'])->assertForbidden();
        $this->getJson(self::BASE.'/digest.csv')->assertForbidden();
    }
}
