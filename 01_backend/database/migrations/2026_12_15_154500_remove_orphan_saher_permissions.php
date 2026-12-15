<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * These four legacy codes are not referenced by the live Saher routes,
     * controllers, or PlatformAccessTabs registry. Live equivalents are
     * saher.findings.view, saher.evidence.view, saher.scan.run and
     * saher.findings.suppress. Keeping unused grants creates false access
     * expectations and leaves the owner unable to resolve them by registry.
     *
     * code => [label, category, role codes to restore on rollback]
     */
    private const ORPHANS = [
        'saher.financial.view' => [
            'عرض نتائج ثوابت النزاهة الماليّة', 'saher',
            ['platform_admin', 'platform_finance', 'platform_auditor'],
        ],
        'saher.guards.view' => [
            'عرض جرد الحرّاس والأسطح غير المحروسة', 'saher',
            ['platform_admin', 'platform_security', 'platform_auditor'],
        ],
        'saher.findings.acknowledge' => [
            'الإقرار باكتشاف وتغيير حالته', 'saher_act',
            ['platform_admin', 'platform_security'],
        ],
        'saher.baseline.manage' => [
            'إنشاء خطّ أساس وتفعيله', 'saher_act',
            ['platform_admin'],
        ],
    ];

    public function up(): void
    {
        $ids = DB::table('permissions')
            ->whereIn('code', array_keys(self::ORPHANS))
            ->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        DB::table('role_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }

    public function down(): void
    {
        $now = now();

        foreach (self::ORPHANS as $code => [$label, $category, $roleCodes]) {
            DB::table('permissions')->updateOrInsert(
                ['code' => $code],
                ['label_ar' => $label, 'category' => $category,
                    'created_at' => $now, 'updated_at' => $now],
            );

            $permissionId = DB::table('permissions')->where('code', $code)->value('id');
            if ($permissionId === null) {
                continue;
            }

            $roleIds = DB::table('roles')
                ->whereNull('merchant_user_id')
                ->whereIn('code', $roleCodes)
                ->pluck('id');

            foreach ($roleIds as $roleId) {
                DB::table('role_permissions')->updateOrInsert(
                    ['role_id' => $roleId, 'permission_id' => $permissionId],
                    ['created_at' => $now, 'updated_at' => $now],
                );
            }
        }
    }
};
