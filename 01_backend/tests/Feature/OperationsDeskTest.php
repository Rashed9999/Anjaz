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

    public function test_different_area_cannot_change_issuance_and_support_cannot_move_money(): void
    {
        $data = ['revision'=>0,'scope'=>'issuance:YER','action'=>'pause','reason'=>'Independent test'];
        $this->actingAs($this->officer(),'user')->post(route('admin.amial.operations.policy','withdraw'),$data)->assertForbidden();
        $this->actingAs($this->officer(PlatformRoleService::SUPPORT),'user')
            ->post(route('admin.amial.operations.policy','treasury'),$data)->assertForbidden();
        $this->assertSame([],OperationControl::read('issuance:YER'));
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
