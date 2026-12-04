<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * AMIAL-VAULT-RBAC-001 — صلاحيات الأرشيف المصرفي والخزنة الرقمية (AMIAL VAULT).
 *
 * فصلٌ صارم بين القراءة والكتابة:
 * - المدقّق (`platform_auditor`) يحصل على صلاحيتَي القراءة وتنزيل الوثائق فقط،
 *   ولا يُمنح أي صلاحية تحرس مسار كتابة (POST/PUT/DELETE).
 * - فرض التجميد القانوني والتصدير يخضعان للموافقة الثنائية عبر `ApprovalService`.
 */
return new class extends Migration
{
    /** @var array<string, array{0:string, 1:string, 2:list<string>}> */
    private const GRANTS = [
        'platform.vault.view' => [
            'عرض مركز الأرشيف المصرفي وآلة الزمن ومستكشف الأموال',
            'vault_read',
            ['platform_admin', 'platform_finance', 'platform_compliance', 'platform_auditor', 'platform_supervisor'],
        ],
        'platform.vault.documents.download' => [
            'تنزيل وثائق الخزنة الرقمية المختومة (يُسجَّل)',
            'vault_read',
            ['platform_admin', 'platform_finance', 'platform_compliance', 'platform_auditor'],
        ],
        'platform.vault.legal_hold.request' => [
            'طلب فرض أو رفع تجميد قانوني على سجل مؤرشف',
            'vault_write',
            ['platform_admin', 'platform_compliance'],
        ],
        'platform.vault.export.request' => [
            'طلب تصدير حزمة أرشيفية خاضعة للموافقة الثنائية',
            'vault_write',
            ['platform_admin', 'platform_finance', 'platform_compliance'],
        ],
        'platform.vault.integrity.run' => [
            'تشغيل جولة فحص سلامة الأرشيف والبصمات الرقمية',
            'vault_write',
            ['platform_admin', 'platform_compliance'],
        ],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::GRANTS as $code => [$label, $category, $roleCodes]) {
            DB::table('permissions')->updateOrInsert(
                ['code' => $code],
                [
                    'label_ar' => $label,
                    'category' => $category,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );

            $permId = DB::table('permissions')->where('code', $code)->value('id');
            if ($permId === null) {
                continue;
            }

            $keep = DB::table('roles')
                ->whereNull('merchant_user_id')
                ->whereIn('code', $roleCodes)
                ->pluck('id');

            DB::table('role_permissions')
                ->where('permission_id', $permId)
                ->whereNotIn('role_id', $keep->all() ?: [0])
                ->delete();

            foreach ($keep as $roleId) {
                DB::table('role_permissions')->updateOrInsert(
                    ['role_id' => $roleId, 'permission_id' => $permId],
                    ['created_at' => $now, 'updated_at' => $now]
                );
            }
        }
    }

    public function down(): void
    {
        $codes = array_keys(self::GRANTS);
        $permIds = DB::table('permissions')->whereIn('code', $codes)->pluck('id');
        if ($permIds->isNotEmpty()) {
            DB::table('role_permissions')->whereIn('permission_id', $permIds)->delete();
            DB::table('permissions')->whereIn('id', $permIds)->delete();
        }
    }
};
