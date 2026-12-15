<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * AMIAL-OPERATOR-RBAC-004 — إسناد الأدوار: الصفحة التي بدونها لا يعمل الفصل.
 *
 * **الفجوة التي كشفها بناء الحراسة نفسها:** الهجرة تُسند دور مدير المنصّة
 * لحسابات الإدارة القائمة فلا تُقفل اللوحة على مالكها. أمّا الحساب الذي
 * يُنشأ **بعدها** فيولد بلا دور — والافتراض منعٌ لا سماح.
 *
 * وذلك صحيحٌ أمنياً وقاتلٌ عملياً بلا هذه الصفحة: يُضاف موظّف دعم فلا يفتح
 * شيئاً، ولا سبيل إلى منحه إلا بكتابة صفٍّ في قاعدة البيانات يدوياً. (ظهرت
 * الفجوة حين سقطت اختبارات الدعم القائمة بعد التحصين — وكان يمكن أن تظهر
 * على خادم الإنتاج بدلاً منها.)
 *
 * **وإسناد الصلاحية فعلٌ أخطر من استعمالها:** من يمنح دور مدير المنصّة يمنح
 * كل شيء دفعةً واحدة. فالضوابط هنا أشدّ ممّا في الصفحات الأخرى.
 */
class OperatorRolesAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private function roleId(string $code): int
    {
        return (int) DB::table('roles')->whereNull('merchant_user_id')
            ->where('code', $code)->value('id');
    }

    private function operator(?string $roleCode = null): User
    {
        $user = User::factory()->create(['type' => 0, 'zone_code' => 'SOUTH']);
        if ($roleCode) {
            DB::table('admin_user_roles')->insert([
                'user_id' => $user->id, 'role_id' => $this->roleId($roleCode),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $user->fresh();
    }

    // ── العمل الأساسي ──────────────────────────────────────────────────

    public function test_a_new_operator_starts_with_nothing_and_can_be_granted_a_role(): void
    {
        $admin = $this->operator('platform_admin');
        $newbie = $this->operator();

        $this->assertFalse($newbie->hasPlatformPermission('platform.customers.view'),
            'الحساب الجديد يبدأ بصلاحيات — الافتراض يجب أن يكون المنع');

        $this->actingAs($admin, 'user')
            ->post("/admin/amial/ops/roles/{$newbie->id}",
                ['role_ids' => [$this->roleId('platform_support')]])
            ->assertRedirect();

        $this->assertTrue(User::find($newbie->id)->hasPlatformPermission('platform.customers.view'),
            'مُنح الدور ولم تصل الصلاحية — الصفحة بلا أثر');
    }

    public function test_an_active_operator_cannot_be_left_with_zero_roles(): void
    {
        $admin = $this->operator('platform_admin');
        $support = $this->operator('platform_support');

        $this->actingAs($admin, 'user')
            ->post("/admin/amial/ops/roles/{$support->id}", ['role_ids' => []])
            ->assertRedirect()
            ->assertSessionHasErrors('role_ids');

        $this->assertTrue(User::find($support->id)->hasPlatformPermission('platform.customers.view'),
            'حساب إدارة نشط بلا دور يظلّ حالةً غامضة لا ينبغي أن ينشئها المسار');
    }

    public function test_two_roles_can_be_granted_at_once(): void
    {
        $admin = $this->operator('platform_admin');
        $user = $this->operator();

        $this->actingAs($admin, 'user')->post("/admin/amial/ops/roles/{$user->id}", [
            'role_ids' => [$this->roleId('platform_support'), $this->roleId('platform_maintenance')],
        ])->assertRedirect();

        $fresh = User::find($user->id);
        $this->assertTrue($fresh->hasPlatformPermission('platform.customers.view'));
        $this->assertTrue($fresh->hasPlatformPermission('platform.ops.retry'));
    }

    // ── الضوابط ────────────────────────────────────────────────────────

    /** المالك ليس موظفاً ولا يحتاج platform_admin كي تظهر أدوات PIN. */
    public function test_configured_owner_sees_pin_controls_without_employee_admin_role(): void
    {
        $owner = $this->operator();
        config(['amial.control_owner_id' => $owner->id]);
        $employee = $this->operator('platform_support');

        $this->assertTrue($owner->isPlatformOwner());
        $this->assertSame(0, DB::table('admin_user_roles')->where('user_id', $owner->id)->count());

        $this->actingAs($owner, 'user')
            ->get(route('admin.amial.ops.roles.index'))
            ->assertOk()
            ->assertSee('own-login-pin-card', false)
            ->assertSee('إعادة إصدار PIN')
            ->assertSee('حساب المالك لا يُعامل كموظف');

        $this->assertNotSame($owner->id, $employee->id);
    }

    /** الدعم لا يمنح أدواراً — وإلّا منح نفسه ما يشاء. */
    public function test_a_support_agent_cannot_open_or_change_roles(): void
    {
        $support = $this->operator('platform_support');

        $this->actingAs($support, 'user')->get('/admin/amial/ops/roles')->assertStatus(403);

        $this->actingAs($support, 'user')
            ->post("/admin/amial/ops/roles/{$support->id}",
                ['role_ids' => [$this->roleId('platform_admin')]])
            ->assertStatus(403);

        $this->assertFalse(User::find($support->id)->hasPlatformPermission('platform.settings.update'),
            'موظّف دعم رقّى نفسه إلى مدير منصّة');
    }

    /** ولا الإشراف — الرقابة لا تمنح صلاحيات. */
    public function test_a_supervisor_cannot_change_roles(): void
    {
        $this->actingAs($this->operator('platform_supervisor'), 'user')
            ->get('/admin/amial/ops/roles')->assertStatus(403);
    }

    /**
     * من يسحب دوره عن نفسه يُقفل الباب وهو داخله.
     *
     * ولا أحد يفتحه له إن كان المدير الوحيد — فالمنع هنا يحمي من خطأ لا
     * تراجع عنه إلا بكتابة صفٍّ في قاعدة البيانات يدوياً.
     */
    public function test_an_admin_cannot_strip_their_own_admin_role(): void
    {
        $admin = $this->operator('platform_admin');

        // مديرٌ ثانٍ عمداً: بدونه تُمسك الحالةَ قاعدةُ «لا تُترك بلا مدير»،
        // فيمرّ الاختبار لسبب آخر ويبدو حارساً وهو لا يفحص شيئاً. (اكتُشف
        // بنزع الحارس المقصود — فمرّ الاختبار كما هو.)
        $this->operator('platform_admin');

        $this->actingAs($admin, 'user')
            ->post("/admin/amial/ops/roles/{$admin->id}",
                ['role_ids' => [$this->roleId('platform_support')]])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertTrue(User::find($admin->id)->hasPlatformPermission('platform.settings.update'),
            'أقفل المدير الباب على نفسه');
    }

    /** ولا تبقى المنصّة بلا مدير واحد على الأقلّ. */
    public function test_the_last_admin_cannot_be_demoted_by_another_admin(): void
    {
        $onlyAdmin = $this->operator('platform_admin');
        $second = $this->operator('platform_admin');

        // بمديرَين: خفضُ أحدهما إلى دور تشغيل آخر مسموح، لا إلى «لا دور».
        $this->actingAs($onlyAdmin, 'user')
            ->post("/admin/amial/ops/roles/{$second->id}", ['role_ids' => [$this->roleId('platform_support')]])
            ->assertRedirect();
        $this->assertFalse(User::find($second->id)->hasPlatformPermission('platform.settings.update'));
        $this->assertTrue(User::find($second->id)->hasPlatformPermission('platform.customers.view'));

        // وبمديرٍ واحد: يُمنع
        $newbie = $this->operator();
        DB::table('admin_user_roles')->insert([
            'user_id' => $newbie->id, 'role_id' => $this->roleId('platform_support'),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($onlyAdmin, 'user')
            ->post("/admin/amial/ops/roles/{$onlyAdmin->id}", ['role_ids' => []])
            ->assertSessionHas('error');

        $this->assertTrue(User::find($onlyAdmin->id)->hasPlatformPermission('platform.settings.update'));
    }

    /** لا يقبل المسار دور تاجر حتى لو كان معرّفه صحيحاً في جدول roles. */
    public function test_a_non_platform_role_id_is_rejected_without_touching_assignments(): void
    {
        $admin = $this->operator('platform_admin');
        $support = $this->operator('platform_support');
        $foreignRole = DB::table('roles')->insertGetId([
            'code' => 'merchant_injected_role',
            'label_ar' => 'دور تاجر مزوّر',
            'merchant_user_id' => 999999,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($admin, 'user')
            ->post("/admin/amial/ops/roles/{$support->id}", ['role_ids' => [$foreignRole]])
            ->assertRedirect()
            ->assertSessionHasErrors('role_ids');

        $this->assertSame([$this->roleId('platform_support')], DB::table('admin_user_roles')
            ->where('user_id', $support->id)->pluck('role_id')->map(fn ($id) => (int) $id)->all());
    }

    /** حساب عميل لا يُمنح أدوار منصّة ولو أُرسل معرّفه. */
    public function test_a_customer_account_cannot_be_given_a_platform_role(): void
    {
        $admin = $this->operator('platform_admin');
        $customer = User::factory()->create(['type' => 2, 'zone_code' => 'SOUTH']);

        $this->actingAs($admin, 'user')
            ->post("/admin/amial/ops/roles/{$customer->id}",
                ['role_ids' => [$this->roleId('platform_admin')]])
            ->assertSessionHas('error');

        $this->assertFalse(User::find($customer->id)->hasPlatformPermission('platform.settings.update'),
            'حساب عميل صار مدير منصّة');
    }

    // ── الأثر ──────────────────────────────────────────────────────────

    /** كل منح وسحب يُكتب باسم فاعله — إسناد الصلاحية أخطر من استعمالها. */
    public function test_every_change_is_written_to_the_audit_trail(): void
    {
        $admin = $this->operator('platform_admin');
        $user = $this->operator();

        $this->actingAs($admin, 'user')->post("/admin/amial/ops/roles/{$user->id}",
            ['role_ids' => [$this->roleId('platform_support')]])->assertRedirect();

        $this->assertDatabaseHas('audit_decisions', [
            'actor_user_id' => $admin->id,
            'subject_type' => 'operator',
            'subject_id' => (string) $user->id,
            'action' => 'roles_changed',
            'severity' => 'critical',
        ]);
    }

    /** ويُسجَّل من منح الدور في الصفّ نفسه — للسؤال السريع بلا بحث في السجلّ. */
    public function test_the_granter_is_recorded_on_the_assignment(): void
    {
        $admin = $this->operator('platform_admin');
        $user = $this->operator();

        $this->actingAs($admin, 'user')->post("/admin/amial/ops/roles/{$user->id}",
            ['role_ids' => [$this->roleId('platform_support')]])->assertRedirect();

        $this->assertSame($admin->id, (int) DB::table('admin_user_roles')
            ->where('user_id', $user->id)->value('granted_by_user_id'));
    }

    /**
     * AMIAL-OWNER-CONTROL-360 · I — **لا ترقيةَ ذاتية.**
     *
     * كان المسموح سحبَ دور المدير عن النفس ممنوعًا، أمّا إضافةُ أيّ دورٍ
     * آخر فمفتوحة. فمن يملك platform.staff.manage يجمع لنفسه صلاحياتٍ
     * لم يمنحها له أحد. والامتياز يُمنح من حسابٍ آخر.
     */
    public function test_an_admin_cannot_grant_themselves_another_role(): void
    {
        $admin = $this->operator('platform_admin');
        $before = DB::table('admin_user_roles')->where('user_id', $admin->id)->pluck('role_id')->sort()->values()->all();

        $response = $this->actingAs($admin, 'user')
            ->post("/admin/amial/ops/roles/{$admin->id}", [
                'role_ids' => [$this->roleId('platform_admin'), $this->roleId('platform_support')],
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');

        $after = DB::table('admin_user_roles')->where('user_id', $admin->id)->pluck('role_id')->sort()->values()->all();
        $this->assertSame($before, $after, 'تغيّرت أدوار الموظّف عن نفسه — يجب أن يمنعها الخادم');
    }
}
