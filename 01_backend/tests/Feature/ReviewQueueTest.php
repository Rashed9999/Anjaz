<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ReviewQueueController;
use App\Http\Middleware\PlatformPermissionMiddleware;
use App\Services\PlatformTabAccessService;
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
        $this->actingAs($this->manager(),'user')->get(route('admin.amial.review.index','unknown'))->assertNotFound();
        $this->postJson(route('admin.amial.review.save', 'unknown'), ['area'=>'delivery'])->assertNotFound();
        $staff = User::factory()->create(['type'=>ADMIN_TYPE,'is_active'=>1]);
        app(PlatformRoleService::class)->assign($staff,PlatformRoleService::SUPPORT);
        $this->actingAs($staff->refresh(),'user')->post(route('admin.amial.review.save','delivery'),[])->assertForbidden();
    }

    public function test_review_route_guards_cover_each_section_and_all_required_permissions(): void
    {
        $routes = app('router')->getRoutes();
        $this->assertCount(15, ReviewQueueController::AREAS);
        foreach (['index' => false, 'save' => true] as $action => $write) {
            $route = $routes->getByName('admin.amial.review.'.$action);
            $sets = PlatformPermissionMiddleware::routePermissionSets($route->gatherMiddleware());
            $expected = [];
            foreach (ReviewQueueController::AREAS as $area => [$title, $read, $change]) {
                $codes = ['platform.'.$read];
                if ($write && $change !== $read) {
                    $codes[] = 'platform.'.$change;
                }
                $expected[] = $codes;
                $selector = $write ? PlatformPermissionMiddleware::REVIEW_WRITE : PlatformPermissionMiddleware::REVIEW_READ;
                $this->assertSame($codes, PlatformPermissionMiddleware::requiredPermissions($selector, $area));
            }
            $this->assertSame($expected, $sets);
        }
    }

    public function test_review_save_requires_read_and_write_for_the_url_area_before_validation(): void
    {
        $admin = $this->manager();
        $service = app(PlatformTabAccessService::class);
        $read = 'platform.customers.view';
        $write = 'platform.customers.limits.update';
        $url = route('admin.amial.review.save', 'limits');
        foreach ([[$read], [$write], [$read, $write]] as $codes) {
            $staff = User::factory()->create(['type'=>ADMIN_TYPE, 'is_active'=>1]);
            app(PlatformRoleService::class)->assign($staff, PlatformRoleService::SUPPORT);
            $service->sync($staff, [], $admin->id, $codes);
            $this->actingAs($staff->refresh(), 'user');
            if (count($codes) === 1) {
                $this->postJson($url, [])->assertForbidden()->assertJsonPath('code', 'PERMISSION_DENIED');
            } else {
                $this->postJson($url, [])->assertUnprocessable();
                $this->postJson(route('admin.amial.review.save', 'identity'), ['area'=>'limits'])
                    ->assertForbidden()->assertJsonPath('meta.required', 'platform.customers.freeze');
            }
        }
        $this->assertDatabaseCount('operation_files', 0);
        $this->assertDatabaseCount('operation_file_events', 0);
    }
}
