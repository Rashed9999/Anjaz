<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\SecurityAlertsController;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * AMIAL-OWNER-CONTROL-360 · J — **التنبيهُ الأمنيّ يُفتح ويُغلق بأثر.**
 *
 * قبل هذه الدفعة: `security_alerts` تُكتب، ولوحة القيادة تعدّ `status=new`،
 * **ولا كودَ يحوّل الحالة**. فكلّ تنبيهٍ يبقى جديدًا إلى الأبد، وعدّادُ
 * «يتطلب انتباهك» لا ينزل — فيتعلّم صاحبُ المنصّة تجاهلَه.
 */
class SecurityAlertLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function alert(string $status = 'new'): int
    {
        $admin = User::factory()->create(['type' => 0, 'is_active' => 1]);

        return (int) DB::table('security_alerts')->insertGetId([
            'admin_id' => $admin->id,
            'alert_type' => 'insider_login_from_new_ip',
            'severity' => 'high',
            'details' => json_encode(['ip' => '10.0.0.7'], JSON_THROW_ON_ERROR),
            'status' => $status,
            'alert_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function actor(): User
    {
        return User::factory()->create(['type' => 0, 'is_active' => 1]);
    }

    private function httpPost(User $actor, array $payload = []): Request
    {
        $request = Request::create('/admin/amial/sentinel/alerts/1/resolve', 'POST', $payload);
        $request->setUserResolver(fn () => $actor);

        return $request;
    }

    public function test_acknowledging_an_alert_moves_it_out_of_the_attention_counter(): void
    {
        $id = $this->alert('new');
        $actor = $this->actor();

        app(SecurityAlertsController::class)->acknowledge($this->httpPost($actor), $id);

        $row = DB::table('security_alerts')->where('id', $id)->first();
        $this->assertSame('acknowledged', $row->status);
        $this->assertSame($actor->id, (int) $row->acknowledged_by);
        $this->assertNotNull($row->acknowledged_at);

        $this->assertDatabaseHas('audit_decisions', [
            'action' => 'SECURITY_ALERT_ACKNOWLEDGED',
            'decision_code' => 'ACKNOWLEDGED',
        ]);
    }

    public function test_resolving_requires_a_written_reason(): void
    {
        $id = $this->alert('acknowledged');
        $actor = $this->actor();

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        app(SecurityAlertsController::class)->resolve($this->httpPost($actor, []), $id);
    }

    public function test_resolving_writes_the_decision_and_the_audit(): void
    {
        $id = $this->alert('acknowledged');
        $actor = $this->actor();

        app(SecurityAlertsController::class)->resolve(
            $this->httpPost($actor, ['note' => 'فُحص الاتصال: جهاز موظف جديد موثّق، لا اختراق.']),
            $id,
        );

        $this->assertSame('resolved', DB::table('security_alerts')->where('id', $id)->value('status'));

        $row = DB::table('audit_decisions')->where('action', 'SECURITY_ALERT_RESOLVED')->first();
        $this->assertNotNull($row);
        $this->assertStringContainsString('جهاز موظف جديد', (string) $row->reason);
    }

    public function test_a_stale_transition_is_refused_without_touching_the_row(): void
    {
        $id = $this->alert('resolved');
        $actor = $this->actor();

        app(SecurityAlertsController::class)->acknowledge($this->httpPost($actor), $id);

        // الحالة لم تتغيّر، ولم يُكتب أثرٌ كاذب.
        $this->assertSame('resolved', DB::table('security_alerts')->where('id', $id)->value('status'));
        $this->assertSame(0, DB::table('audit_decisions')->where('action', 'SECURITY_ALERT_ACKNOWLEDGED')->count());
    }

    public function test_a_resolved_alert_can_be_reopened_by_a_written_reason(): void
    {
        $id = $this->alert('resolved');
        $actor = $this->actor();

        app(SecurityAlertsController::class)->reopen(
            $this->httpPost($actor, ['note' => 'تكرّر الاتصال نفسه من عنوان جديد — يُعاد فتح الحادث.']),
            $id,
        );

        $this->assertSame('new', DB::table('security_alerts')->where('id', $id)->value('status'));
        $this->assertDatabaseHas('audit_decisions', ['action' => 'SECURITY_ALERT_REOPENED']);
    }

    public function test_if_the_critical_audit_fails_the_transition_rolls_back(): void
    {
        $id = $this->alert('acknowledged');
        $actor = $this->actor();

        $this->mock(AuditService::class, function ($mock) {
            $mock->shouldReceive('recordCritical')->andThrow(new \RuntimeException('AUDIT_PERSISTENCE_FAILED'));
        });

        try {
            app(SecurityAlertsController::class)->resolve($this->httpPost($actor, ['note' => 'إغلاقٌ بلا أثر']), $id);
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('AUDIT_PERSISTENCE_FAILED', $e->getMessage());
        }

        $this->assertSame('acknowledged', DB::table('security_alerts')->where('id', $id)->value('status'),
            'انتقل التنبيه رغم فشل أثره الحرج');
    }
}
