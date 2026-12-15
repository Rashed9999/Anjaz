<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ReviewQueueController;
use App\Http\Middleware\PlatformPermissionMiddleware;
use App\Models\User;
use App\Services\PlatformRoleService;
use App\Services\PlatformTabAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReviewQueueTest extends TestCase
{
    use RefreshDatabase;

    /**
     * AMIAL-OWNER-CONTROL-360 — **حدُّ المعدّل حارسٌ أمنيّ، لا يُخفَّض لأجل اختبار.**
     *
     * دورةُ «كلّ المجالات» تُرسل قراراتٍ أكثر من ١٢ في الدقيقة فتضرب الحدّ
     * (429) — وهو يعمل كما يجب. فالاختبارُ يمسح العدّاد بين الدورات كما لو
     * مرّت دقيقة، ولا يمسّ الحدَّ نفسه.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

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

        $decisionRoute = $routes->getByName('admin.amial.review.decide');
        $decisionSets = PlatformPermissionMiddleware::routePermissionSets($decisionRoute->gatherMiddleware());
        $expectedDecisionSets = [];
        foreach (ReviewQueueController::AREAS as [$title, $read, $change]) {
            $expectedDecisionSets[] = ['platform.'.$read, 'platform.approvals.decide'];
        }
        $this->assertSame($expectedDecisionSets, $decisionSets);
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
    public function test_review_queue_supports_defer_request_info_and_independent_approve_or_reject(): void
    {
        $maker = $this->manager();
        $checker = $this->manager();
        $url = route('admin.amial.review.save', 'delivery');
        $due = today()->addDays(3)->toDateString();
        $ledgerBefore = DB::table('ledger_journal_entries')->count();

        $this->actingAs($maker, 'user')->post($url, [
            'reference'=>'CASE-APPROVE-1','revision'=>0,'owner_id'=>$maker->id,
            'due_on'=>$due,'action'=>'open','note'=>'Open the review case for independent assessment',
        ])->assertRedirect();

        $approvedId = DB::table('operation_files')->where('area','review_delivery')
            ->where('reference','CASE-APPROVE-1')->value('id');
        $this->assertNotNull($approvedId);

        $decisionUrl = route('admin.amial.review.decide', ['area'=>'delivery','id'=>$approvedId]);
        // The maker cannot approve their own review file, even with admin permissions.
        $this->actingAs($maker, 'user')->post($decisionUrl, [
            'revision'=>1,'decision'=>'approve','note'=>'Attempt self approval of this review case',
        ])->assertForbidden();

        $this->actingAs($maker, 'user')->post($url, [
            'reference'=>'CASE-APPROVE-1','revision'=>1,'owner_id'=>$maker->id,
            'due_on'=>today()->addDays(5)->toDateString(),'action'=>'defer',
            'note'=>'Defer until the requested evidence is available',
        ])->assertRedirect();
        $this->assertDatabaseHas('operation_files', ['id'=>$approvedId,'state'=>'deferred','revision'=>2]);

        $this->actingAs($maker, 'user')->post($url, [
            'reference'=>'CASE-APPROVE-1','revision'=>2,'owner_id'=>$maker->id,
            'due_on'=>today()->addDays(6)->toDateString(),'action'=>'request_info',
            'note'=>'Request the missing review details from the assigned operator',
        ])->assertRedirect();
        $this->assertDatabaseHas('operation_files', ['id'=>$approvedId,'state'=>'awaiting_evidence','revision'=>3]);

        $this->actingAs($checker, 'user')->post($decisionUrl, [
            'revision'=>3,'decision'=>'approve','note'=>'Independent reviewer approves the review outcome',
        ])->assertRedirect();
        $this->assertDatabaseHas('operation_files', ['id'=>$approvedId,'state'=>'approved','revision'=>4]);
        $this->assertDatabaseHas('operation_file_events', ['file_id'=>$approvedId,'action'=>'approve']);

        $this->actingAs($checker, 'user')->post($url, [
            'reference'=>'CASE-APPROVE-1','revision'=>4,'owner_id'=>$maker->id,
            'due_on'=>$due,'action'=>'follow','note'=>'Try to change a final review decision',
        ])->assertSessionHasErrors('revision');

        $this->actingAs($maker, 'user')->post($url, [
            'reference'=>'CASE-REJECT-1','revision'=>0,'owner_id'=>$maker->id,
            'due_on'=>$due,'action'=>'open','note'=>'Open a second review case for rejection testing',
        ])->assertRedirect();
        $rejectedId = DB::table('operation_files')->where('area','review_delivery')
            ->where('reference','CASE-REJECT-1')->value('id');

        $rejectionUrl = route('admin.amial.review.decide', ['area'=>'delivery','id'=>$rejectedId]);
        $this->actingAs($checker, 'user')->post($rejectionUrl, [
            'revision'=>1,'decision'=>'reject','note'=>'Reject the review outcome with a documented reason',
        ])->assertRedirect();
        $this->assertDatabaseHas('operation_files', ['id'=>$rejectedId,'state'=>'rejected','revision'=>2]);
        $this->assertDatabaseHas('operation_file_events', ['file_id'=>$rejectedId,'action'=>'reject']);

        // Review decisions never post, refund, release, or otherwise move money.
        $this->assertSame($ledgerBefore, DB::table('ledger_journal_entries')->count());
    }

    public function test_only_the_review_case_maker_can_cancel_an_open_review_case(): void
    {
        $maker = $this->manager();
        $other = $this->manager();
        $url = route('admin.amial.review.save', 'delivery');
        $due = today()->addDays(2)->toDateString();

        $this->actingAs($maker, 'user')->post($url, [
            'reference'=>'CASE-CANCEL-1','revision'=>0,'owner_id'=>$maker->id,
            'due_on'=>$due,'action'=>'open','note'=>'Open a review case which may be withdrawn by its maker',
        ])->assertRedirect();

        $this->actingAs($other, 'user')->post($url, [
            'reference'=>'CASE-CANCEL-1','revision'=>1,'owner_id'=>$maker->id,
            'due_on'=>$due,'action'=>'cancel','note'=>'Attempt cancellation by someone other than the maker',
        ])->assertForbidden();

        $this->actingAs($maker, 'user')->post($url, [
            'reference'=>'CASE-CANCEL-1','revision'=>1,'owner_id'=>$maker->id,
            'due_on'=>$due,'action'=>'cancel','note'=>'The original maker withdraws the review request',
        ])->assertRedirect();

        $id = DB::table('operation_files')->where('area','review_delivery')
            ->where('reference','CASE-CANCEL-1')->value('id');
        $this->assertDatabaseHas('operation_files', ['id'=>$id,'state'=>'cancelled','revision'=>2]);
    }

    public function test_approval_requires_the_explicit_approval_permission_even_when_area_is_writable(): void
    {
        $maker = $this->manager();
        $operator = User::factory()->create(['type'=>ADMIN_TYPE,'is_active'=>1]);
        // Direct grants switch this account to the same per-permission mode used
        // by the production operator-access screen. Do not mix role grants with
        // manually inserted rows: User::hasPlatformPermission intentionally reads
        // one authoritative source per operator.
        app(PlatformTabAccessService::class)->sync(
            $operator, [], $maker->id,
            ['platform.audit.view','platform.ops.retry'],
        );
        $operator = $operator->fresh();
        $this->assertTrue($operator->hasPlatformPermission('platform.audit.view'));
        $this->assertTrue($operator->hasPlatformPermission('platform.ops.retry'));
        $this->assertTrue(ReviewQueueController::allowed($operator, 'coverage', true));
        $this->assertFalse($operator->hasPlatformPermission('platform.approvals.decide'));

        $url = route('admin.amial.review.save', 'coverage');
        $due = today()->addDays(2)->toDateString();
        $this->actingAs($maker, 'user')->post($url, [
            'reference'=>'CASE-RBAC-1','revision'=>0,'owner_id'=>$maker->id,
            'due_on'=>$due,'action'=>'open','note'=>'Open a coverage review for permission testing',
        ])->assertRedirect();

        $decisionUrl = route('admin.amial.review.decide', ['area'=>'coverage','id'=>DB::table('operation_files')->where('area','review_coverage')->where('reference','CASE-RBAC-1')->value('id')]);
        $this->actingAs($operator, 'user')->post($decisionUrl, [
            'revision'=>1,'decision'=>'approve','note'=>'Attempt approval without the explicit decision permission',
        ])->assertForbidden();

        $id = DB::table('operation_files')->where('area','review_coverage')
            ->where('reference','CASE-RBAC-1')->value('id');
        $this->assertDatabaseHas('operation_files', ['id'=>$id,'state'=>'investigating','revision'=>1]);
    }

    public function test_supervisor_can_decide_with_read_and_approval_permissions_without_area_write(): void
    {
        $maker = $this->manager();
        $checker = User::factory()->create(['type'=>ADMIN_TYPE,'is_active'=>1]);
        app(PlatformRoleService::class)->assign($checker, PlatformRoleService::SUPERVISOR);
        $checker->refresh();
        $this->assertTrue($checker->hasPlatformPermission('platform.audit.view'));
        $this->assertTrue($checker->hasPlatformPermission('platform.approvals.decide'));
        $this->assertFalse($checker->hasPlatformPermission('platform.ops.retry'));

        $this->actingAs($maker, 'user')->post(route('admin.amial.review.save','coverage'), [
            'reference'=>'CASE-SUPERVISOR-1','revision'=>0,'owner_id'=>$maker->id,
            'due_on'=>today()->addDays(2)->toDateString(),'action'=>'open',
            'note'=>'Open a coverage review for independent supervisor decision',
        ])->assertRedirect();
        $id = DB::table('operation_files')->where('area','review_coverage')
            ->where('reference','CASE-SUPERVISOR-1')->value('id');

        $this->actingAs($checker, 'user')->post(
            route('admin.amial.review.decide',['area'=>'coverage','id'=>$id]),
            ['revision'=>1,'decision'=>'approve','note'=>'Supervisor approves after independent review'],
        )->assertRedirect();

        $this->assertDatabaseHas('operation_files', ['id'=>$id,'state'=>'approved','revision'=>2]);
    }

    public function test_review_case_without_a_recorded_maker_cannot_be_decided(): void
    {
        $checker = $this->manager();
        $id = DB::table('operation_files')->insertGetId([
            'area'=>'review_coverage',
            'reference'=>'LEGACY-NO-MAKER',
            'owner_id'=>$checker->id,
            'state'=>'investigating',
            'revision'=>1,
            'due_on'=>today()->addDay()->toDateString(),
            'created_at'=>now(),
            'updated_at'=>now(),
        ]);

        $this->actingAs($checker, 'user')->post(
            route('admin.amial.review.decide',['area'=>'coverage','id'=>$id]),
            ['revision'=>1,'decision'=>'approve','note'=>'Attempt to decide a case without maker evidence'],
        )->assertForbidden();

        $this->assertDatabaseHas('operation_files', ['id'=>$id,'state'=>'investigating','revision'=>1]);
    }

    public function test_owner_can_decide_own_documentary_review_in_all_registered_areas(): void
    {
        // AMIAL-OWNER-CONTROL-360 — **تشخيصٌ صريح قبل الحلقة**: إن لم يكن وضع
        // الحوكمة SOLO فالقرار المباشر مرفوض، وكان الفشل يظهر كتحويلٍ صامتٍ
        // إلى الخلف ثم «الصفّ لم يتغيّر» — رسالةٌ لا تدلّ على سببها.
        $this->assertSame('solo', app(\App\Services\OwnerGovernanceService::class)->state()['mode'],
            'وضع حوكمة المالك ليس SOLO في هذه البيئة — فالقرار المباشر مرفوض قبل رمز المالك.');

        $owner = $this->manager();
        config(['amial.control_owner_id' => $owner->id]);
        $owner->forceFill(['two_factor_enabled'=>true,'two_factor_confirmed_at'=>now(),'two_factor_secret'=>'test-encrypted-secret'])->save();
        $this->mock(\App\Services\TwoFactorAuthService::class, function ($mock) use ($owner) {
            $mock->shouldReceive('verify')->withArgs(fn ($u,$code) => $u->id === $owner->id && $code === '123456')
                ->times(count(ReviewQueueController::AREAS))->andReturn(true);
        });
        $this->assertEqualsCanonicalizing(array_keys(ReviewQueueController::AREAS), \App\Services\OwnerActionPolicy::REVIEW_AREAS);
        $ledger = DB::table('ledger_journal_entries')->count();
        foreach (array_keys(ReviewQueueController::AREAS) as $area) {
            Cache::flush(); // دقيقةٌ جديدة — الحدُّ الأمنيّ باقٍ كما هو
            $this->actingAs($owner->fresh(),'user')->post(route('admin.amial.review.save',$area), [
                'reference'=>'OWNER-REVIEW','revision'=>0,'owner_id'=>$owner->id,'due_on'=>today()->toDateString(),
                'action'=>'open','note'=>'Open owner documentary review for verification',
            ])->assertRedirect();
            $id = DB::table('operation_files')->where('area','review_'.$area)->where('reference','OWNER-REVIEW')->value('id');
            $this->assertNotNull($id);
            $this->get(route('admin.amial.review.index',['area'=>$area,'file'=>$id]))->assertOk()->assertSee('name="owner_code"',false);
            $url = route('admin.amial.review.decide',['area'=>$area,'id'=>$id]);
            $data = ['revision'=>1,'decision'=>'approve','note'=>'Owner confirms documentary review result'];
            $this->post($url,$data)->assertForbidden();
            $this->post($url,$data+['owner_code'=>'123456'])
                ->assertRedirect()
                ->assertSessionHasNoErrors(); // يكشف سبب الرفض بدل تحويلٍ صامت
            $this->assertDatabaseHas('operation_files',['id'=>$id,'state'=>'approved','revision'=>2]);
            $this->assertDatabaseHas('audit_decisions',['subject_type'=>'operation_file','subject_id'=>(string)$id,'action'=>'REVIEW_APPROVE','actor_user_id'=>$owner->id]);
        }
        $this->assertSame($ledger,DB::table('ledger_journal_entries')->count());
    }

    public function test_staff_cannot_use_owner_code_and_invalid_code_is_not_flashed(): void
    {
        $owner = $this->manager();
        $staff = $this->manager();
        config(['amial.control_owner_id'=>$owner->id]);
        $owner->forceFill(['two_factor_enabled'=>true,'two_factor_confirmed_at'=>now(),'two_factor_secret'=>'test-encrypted-secret'])->save();
        $this->mock(\App\Services\TwoFactorAuthService::class, function ($mock) use ($owner) {
            $mock->shouldReceive('verify')->withArgs(fn ($u,$code) => $u->id === $owner->id && $code === '000000')->once()->andReturn(false);
        });
        $this->actingAs($owner->fresh(),'user')->post(route('admin.amial.review.save','leadership'), [
            'reference'=>'OWNER-DENY','revision'=>0,'owner_id'=>$owner->id,'due_on'=>today()->toDateString(),
            'action'=>'open','note'=>'Open documentary decision for negative testing',
        ])->assertRedirect();
        $id = DB::table('operation_files')->where('area','review_leadership')->where('reference','OWNER-DENY')->value('id');
        $url = route('admin.amial.review.decide',['area'=>'leadership','id'=>$id]);
        $data = ['revision'=>1,'decision'=>'reject','note'=>'Attempt to reject documentary review','owner_code'=>'000000'];
        $this->actingAs($staff,'user')->post($url,$data)->assertForbidden();
        $this->actingAs($owner->fresh(),'user')->post($url,$data)
            ->assertSessionHasErrors('owner_code');
        $this->assertNull(session()->getOldInput('owner_code'));
        $this->assertDatabaseHas('operation_files',['id'=>$id,'state'=>'investigating','revision'=>1]);
    }
    public function test_owner_review_rolls_back_when_critical_audit_fails(): void
    {
        $owner = $this->manager();
        config(['amial.control_owner_id'=>$owner->id]);
        $owner->forceFill(['two_factor_enabled'=>true,'two_factor_confirmed_at'=>now(),'two_factor_secret'=>'test-encrypted-secret'])->save();
        $this->mock(\App\Services\TwoFactorAuthService::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn(true);
        });
        $this->actingAs($owner->fresh(),'user')->post(route('admin.amial.review.save','leadership'), [
            'reference'=>'OWNER-AUDIT-ROLLBACK','revision'=>0,'owner_id'=>$owner->id,'due_on'=>today()->toDateString(),
            'action'=>'open','note'=>'Open a case for critical audit failure testing',
        ])->assertRedirect();
        $id = DB::table('operation_files')->where('area','review_leadership')->where('reference','OWNER-AUDIT-ROLLBACK')->value('id');
        $this->partialMock(\App\Services\AuditService::class, function ($mock) {
            $mock->shouldReceive('recordCritical')->once()->andThrow(new \RuntimeException('AUDIT_PERSISTENCE_FAILED'));
        });
        $this->post(route('admin.amial.review.decide',['area'=>'leadership','id'=>$id]), [
            'revision'=>1,'decision'=>'approve','note'=>'Owner approves the documentary outcome','owner_code'=>'123456',
        ])->assertStatus(500);
        $this->assertDatabaseHas('operation_files',['id'=>$id,'state'=>'investigating','revision'=>1]);
        $this->assertSame(1,DB::table('operation_file_events')->where('file_id',$id)->count());
    }

    public function test_owner_can_cancel_or_close_another_staff_review_with_step_up_only(): void
    {
        $staff = $this->manager();
        $owner = $this->manager();
        config(['amial.control_owner_id'=>$owner->id]);
        $owner->forceFill(['two_factor_enabled'=>true,'two_factor_confirmed_at'=>now(),'two_factor_secret'=>'test-encrypted-secret'])->save();
        $this->mock(\App\Services\TwoFactorAuthService::class, function ($mock) {
            $mock->shouldReceive('verify')->twice()->andReturn(true);
        });
        foreach (['cancel'=>'cancelled','close'=>'closed'] as $action=>$state) {
            $url = route('admin.amial.review.save','leadership');
            $base = ['reference'=>'OWNER-LIFECYCLE-'.$action,'owner_id'=>$staff->id,
                'due_on'=>today()->toDateString(),'note'=>'Documentary case lifecycle owner decision'];
            $this->actingAs($staff,'user')->post($url,$base+['revision'=>0,'action'=>'open'])->assertRedirect();
            $id = DB::table('operation_files')->where('area','review_leadership')->where('reference',strtoupper($base['reference']))->value('id');
            $this->actingAs($owner->fresh(),'user')->post($url,$base+['revision'=>1,'action'=>$action])->assertForbidden();
            $this->post($url,$base+['revision'=>1,'action'=>$action,'owner_code'=>'123456'])->assertRedirect();
            $this->assertDatabaseHas('operation_files',['id'=>$id,'state'=>$state,'revision'=>2,'owner_id'=>$staff->id]);
        }
    }

}
