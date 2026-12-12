<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PlatformRoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReviewQueueTest extends TestCase
{
    use RefreshDatabase;

    private function manager(): User
    {
        $actor = User::factory()->create(['type'=>ADMIN_TYPE,'is_active'=>1]);
        app(PlatformRoleService::class)->assign($actor,PlatformRoleService::ADMIN);
        return $actor->refresh();
    }

    public function test_duplicate_and_stale_updates_cannot_change_the_review_or_post_money(): void
    {
        $actor = $this->manager();
        $this->actingAs($actor,'user');
        $url = route('admin.amial.review.save','delivery');
        $params = ['reference'=>'OTP-100','revision'=>0,'owner_id'=>$actor->id,'due_on'=>today()->toDateString(),
            'action'=>'open','note'=>'Investigate delivery delay'];
        $count = DB::table('ledger_journal_entries')->count();
        $this->post($url,$params)->assertRedirect();
        $this->post($url,$params)->assertSessionHasErrors('reference');
        $id = DB::table('operation_files')->where('area','review_delivery')->where('reference','OTP-100')->value('id');
        $this->assertNotNull($id);
        $this->get(route('admin.amial.review.index',['area'=>'delivery','file'=>$id]))->assertOk()->assertSee('OTP-100');
        $this->get(route('admin.amial.review.index',['area'=>'switches','file'=>$id]))->assertNotFound();
        $params['revision'] = 1;
        $params['action'] = 'close';
        $this->actingAs($this->manager(),'user')->post($url,$params)->assertForbidden();
        $this->actingAs($actor,'user')->post($url,$params)->assertRedirect();
        $this->post($url,$params)->assertSessionHasErrors('revision');
        $this->assertDatabaseHas('operation_files',['id'=>$id,'state'=>'closed','revision'=>2]);
        $this->assertSame(2,DB::table('operation_file_events')->where('file_id',$id)->count());
        $this->assertSame($count,DB::table('ledger_journal_entries')->count());
    }

    public function test_unknown_area_and_staff_without_permission_are_denied(): void
    {
        $this->actingAs($this->manager(),'user')->get(route('admin.amial.review.index','unknown'))->assertForbidden();
        $staff = User::factory()->create(['type'=>ADMIN_TYPE,'is_active'=>1]);
        app(PlatformRoleService::class)->assign($staff,PlatformRoleService::SUPPORT);
        $this->actingAs($staff->refresh(),'user')->post(route('admin.amial.review.save','delivery'),[])->assertForbidden();
    }
}
