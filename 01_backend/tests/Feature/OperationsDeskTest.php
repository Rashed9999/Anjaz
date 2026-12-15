<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\OperationsDeskController;
use App\Models\User;
use App\Services\OperationControl;
use App\Services\OperationReminderService;
use App\Services\PlatformRoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OperationsDeskTest extends TestCase
{
    use RefreshDatabase;

    private function officer(string $role = PlatformRoleService::ADMIN): User
    {
        $actor = User::factory()->create(['type'=>ADMIN_TYPE,'is_active'=>1]);
        app(PlatformRoleService::class)->assign($actor,$role);
        return $actor->refresh();
    }

    /** The configured owner deliberately has no employee RBAC role. */
    private function platformOwner(): User
    {
        $owner = User::factory()->create(['type'=>ADMIN_TYPE,'is_active'=>1]);
        config(['amial.control_owner_id'=>$owner->id]);
        DB::table('operational_settings')->updateOrInsert(
            ['key'=>\App\Services\OwnerGovernanceService::KEY],
            [
                'value_json'=>json_encode('solo', JSON_THROW_ON_ERROR),
                'version'=>1,
                'updated_by'=>$owner->id,
                'reason'=>'Test configures solo owner mode',
                'created_at'=>now(),
                'updated_at'=>now(),
            ],
        );
        return $owner->refresh();
    }

    public function test_operational_queues_render_for_an_authorized_admin(): void
    {
        $actor = $this->officer();
        $this->actingAs($actor,'user');
        foreach (OperationsDeskController::AREAS as $area=>$definition) {
            $this->assertTrue($actor->hasPlatformPermission('platform.'.$definition[2]),$area);
            $this->get(route('admin.amial.operations.index',$area))->assertOk()->assertSee('operations-desk',false);
        }
    }

    public function test_pause_blocks_both_channels_and_restart_requires_a_different_signer(): void
    {
        $maker = $this->officer();
        $checker = $this->officer();
        $url = route('admin.amial.operations.policy','withdraw');
        $data = ['scope'=>'withdraw:all','reason'=>'Cash desk incident'];
        $this->actingAs($maker,'user')->post($url,$data+['action'=>'pause','revision'=>0])->assertRedirect();
        foreach (['customer','merchant','7'] as $channel) {
            try {
                OperationControl::withdraw($channel,'12.00');
                $this->fail('Channel accepted during pause');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('operation',$e->errors());
            }
        }
        $this->post($url,$data+['action'=>'propose','revision'=>1,'cap'=>'100.50'])->assertRedirect();
        $approval = $data+['action'=>'approve','revision'=>2];
        $this->post($url,$approval)->assertForbidden();
        $this->assertTrue(OperationControl::read('withdraw:all')['paused']);
        $this->actingAs($checker,'user')->post($url,$approval)->assertRedirect();
        OperationControl::withdraw('customer','100.50');
        $this->post($url,$approval)->assertSessionHasErrors('revision');
        $this->expectException(ValidationException::class);
        OperationControl::withdraw('customer','100.51');
    }

    public function test_solo_owner_can_approve_and_reject_own_policy_with_action_bound_step_up(): void
    {
        $owner = $this->platformOwner();
        $this->assertSame(0, DB::table('admin_user_roles')->where('user_id',$owner->id)->count());
        $owner->forceFill(['two_factor_enabled'=>true,'two_factor_confirmed_at'=>now(),'two_factor_secret'=>'test-encrypted-secret'])->save();
        $this->mock(\App\Services\TwoFactorAuthService::class,fn ($mock) => $mock->shouldReceive('verify')->twice()->andReturn(true));
        $url = route('admin.amial.operations.policy','withdraw');
        $data = ['scope'=>'withdraw:all','reason'=>'Owner approves operational limits'];
        $this->actingAs($owner,'user')->post($url,$data+['action'=>'pause','revision'=>0])->assertRedirect();
        $this->post($url,$data+['action'=>'propose','revision'=>1,'cap'=>'100'])->assertRedirect();

        // Solo mode never turns owner authority into an unauthenticated click.
        $this->post($url,$data+['action'=>'approve','revision'=>2])
            ->assertSessionHasErrors('owner_code');
        $this->assertTrue(OperationControl::read('withdraw:all')['paused']);

        $this->post($url,$data+['action'=>'approve','revision'=>2,'owner_code'=>'123456'])->assertRedirect();
        $settings = OperationControl::read('withdraw:all');
        $this->assertFalse($settings['paused'] ?? false);
        $this->assertSame('100', $settings['cap'] ?? null);

        // A later proposal is independently rejected; the active settings remain unchanged.
        $this->post($url,$data+['action'=>'propose','revision'=>3,'cap'=>'120'])->assertRedirect();
        $this->post($url,$data+['action'=>'reject','revision'=>4,'owner_code'=>'ABCD-1234'])->assertRedirect();
        $settings = OperationControl::read('withdraw:all');
        $this->assertFalse($settings['paused'] ?? false);
        $this->assertSame('100', $settings['cap'] ?? null);
        $this->assertDatabaseHas('operation_controls',['scope'=>'withdraw:all','revision'=>5,'proposal'=>null]);
        $this->assertDatabaseHas('audit_decisions', [
            'actor_user_id'=>$owner->id, 'subject_type'=>'operation_control',
            'subject_id'=>'withdraw:all', 'action'=>'OPERATION_POLICY', 'decision_code'=>'APPROVE',
        ]);
    }

    public function test_solo_owner_sees_approve_and_reject_controls_for_own_proposal(): void
    {
        $owner = $this->platformOwner();
        $this->assertSame(0, DB::table('admin_user_roles')->where('user_id',$owner->id)->count());
        $owner->forceFill([
            'two_factor_enabled'=>true,
            'two_factor_confirmed_at'=>now(),
            'two_factor_secret'=>'test-encrypted-secret',
        ])->save();

        OperationControl::change(
            'withdraw:all', $owner, 0, 'propose', 'Owner proposes operational limits',
            ['paused'=>false, 'cap'=>'100']
        );

        $this->actingAs($owner,'user')
            ->get(route('admin.amial.operations.index','withdraw'))
            ->assertOk()
            ->assertSee('owner_code', false)
            ->assertSee('اعتماد المقترح بقرار المالك')
            ->assertSee('رفض المقترح بقرار المالك');
    }

    public function test_different_area_cannot_change_issuance_and_support_cannot_move_money(): void
    {
        $data = ['revision'=>0,'scope'=>'issuance:YER','action'=>'pause','reason'=>'Independent test'];
        $this->actingAs($this->officer(),'user')->post(route('admin.amial.operations.policy','withdraw'),$data)->assertForbidden();
        $this->actingAs($this->officer(PlatformRoleService::SUPPORT),'user')
            ->post(route('admin.amial.operations.policy','treasury'),$data)->assertForbidden();
        $this->assertSame([],OperationControl::read('issuance:YER'));
    }

    public function test_read_only_auditor_cannot_write_in_any_operations_area(): void
    {
        $actor = $this->officer(PlatformRoleService::AUDITOR);
        $this->actingAs($actor, 'user');

        foreach (array_keys(OperationsDeskController::AREAS) as $area) {
            $this->postJson(route('admin.amial.operations.policy', $area), [])->assertForbidden();
        }
        foreach (array_keys(OperationsDeskController::AREAS) as $area) {
            $this->postJson(route('admin.amial.operations.note', ['area'=>$area, 'id'=>1]), [])->assertForbidden();
        }
        $this->assertDatabaseCount('operation_controls', 0);
        $this->assertDatabaseCount('operation_files', 0);
    }

    public function test_direct_grants_require_both_area_permissions_and_do_not_cross_areas(): void
    {
        $admin = $this->officer();
        $reader = $this->officer(PlatformRoleService::SUPPORT);
        $writer = $this->officer(PlatformRoleService::SUPPORT);
        $grants = app(\App\Services\PlatformTabAccessService::class);
        $grants->sync($reader, [], $admin->id, ['platform.money.view']);
        $grants->sync($writer, [], $admin->id, ['platform.money.view', 'platform.money.move']);

        $policy = route('admin.amial.operations.policy', 'counter');
        $note = route('admin.amial.operations.note', ['area'=>'counter', 'id'=>1]);
        $this->actingAs($reader->refresh(), 'user')->postJson($policy, [])->assertForbidden();
        $this->postJson($note, [])->assertForbidden();

        $this->actingAs($writer->refresh(), 'user')->postJson($policy, [])->assertUnprocessable();
        $this->postJson($note, [])->assertUnprocessable();
        $this->postJson(route('admin.amial.operations.policy', 'funds'), [])->assertForbidden();
        $this->postJson(route('admin.amial.operations.note', ['area'=>'funds', 'id'=>1]), [])->assertForbidden();

        $this->actingAs($admin, 'user')->postJson(route('admin.amial.operations.policy', 'not-a-real-area'), [])->assertNotFound();
        $this->assertDatabaseCount('operation_controls', 0);
        $this->assertDatabaseCount('operation_files', 0);
    }

    public function test_route_scan_reports_actual_area_permission_pairs(): void
    {
        $middleware = \App\Http\Middleware\PlatformPermissionMiddleware::class;
        $routes = app('router')->getRoutes();

        foreach (['policy', 'note', 'handover', 'evidence'] as $action) {
            $sets = $middleware::routePermissionSets($routes->getByName('admin.amial.operations.'.$action)->gatherMiddleware());
            $this->assertCount(count(OperationsDeskController::AREAS), $sets);
            $this->assertContains(['platform.money.view', 'platform.treasury.issue'], $sets);
            $this->assertContains(['platform.aml.investigate', 'platform.aml.decide'], $sets);
            $this->assertContains(['platform.recovery.view', 'platform.recovery.approve'], $sets);
            foreach ($sets as $pair) {
                $this->assertCount(2, $pair);
            }
        }
    }

    public function test_repeated_schedule_ticks_create_one_task_without_posting_money(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(13));
        DB::table('operation_controls')->insert(['scope'=>'partner:22','settings'=>json_encode(['frequency'=>'daily','at'=>'12:00'])]);
        $count = DB::table('ledger_journal_entries')->count();
        $job = app(OperationReminderService::class);
        $job->run();
        $job->run();
        $this->assertSame(1,DB::table('operation_alerts')->where('area','partners')->count());
        $this->assertSame($count,DB::table('ledger_journal_entries')->count());
    }
}
