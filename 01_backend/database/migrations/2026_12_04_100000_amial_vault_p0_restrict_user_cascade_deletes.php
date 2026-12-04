<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-VAULT-P0-001 — منع الفقدان الصامت للإيصالات وسجلات التوثيق والامتثال عند حذف مستخدم.
 *
 * تحوّل جميع علاقات `ON DELETE CASCADE` المرتبطة بـ `users(id)` في الجداول
 * المالية والرقابية إلى `ON DELETE RESTRICT` حتى ترفض قاعدة البيانات ذاتها
 * أي حذف فيزيائي يمسح الأثر المالي أو الجنائي للحساب.
 */
return new class extends Migration
{
    /** @var array<int, array{0:string, 1:string}> */
    private const PROTECTED_RELATIONS = [
        ['receipts', 'user_id'],
        ['account_recovery_requests', 'user_id'],
        ['muwathaq_account_opening_applications', 'user_id'],
        ['muwathaq_review_requests', 'user_id'],
        ['kyc_ai_reviews', 'user_id'],
        ['aml_user_risk_profiles', 'user_id'],
        ['aml_rule_evaluations', 'actor_user_id'],
        ['agent_profiles', 'user_id'],
    ];

    public function up(): void
    {
        $driver = DB::getDriverName();

        foreach (self::PROTECTED_RELATIONS as [$table, $column]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $this->replaceMysqlForeignRule($table, $column, 'RESTRICT');
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $blueprint->dropForeign([$column]);
                $blueprint->foreign($column)->references('id')->on('users')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        // لا نعيد تفعيل CASCADE في التراجع الإنتاجي حفاظاً على السجلات المالية،
        // لكن في بيئات الاختبار نسمح بعكس القيد عند طلب التراجع الصريح.
        $driver = DB::getDriverName();

        foreach (self::PROTECTED_RELATIONS as [$table, $column]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $this->replaceMysqlForeignRule($table, $column, 'CASCADE');
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $blueprint->dropForeign([$column]);
                $blueprint->foreign($column)->references('id')->on('users')->cascadeOnDelete();
            });
        }
    }

    private function replaceMysqlForeignRule(string $table, string $column, string $targetRule): void
    {
        $constraints = DB::select(
            "SELECT kcu.CONSTRAINT_NAME AS name, rc.DELETE_RULE AS delete_rule
             FROM information_schema.KEY_COLUMN_USAGE kcu
             JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
               ON rc.CONSTRAINT_SCHEMA = kcu.TABLE_SCHEMA
              AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
              AND rc.TABLE_NAME = kcu.TABLE_NAME
             WHERE kcu.TABLE_SCHEMA = DATABASE()
               AND kcu.TABLE_NAME = ?
               AND kcu.COLUMN_NAME = ?
               AND kcu.REFERENCED_TABLE_NAME = 'users'",
            [$table, $column]
        );

        $needsAdd = empty($constraints);

        foreach ($constraints as $row) {
            if (strtoupper((string) $row->delete_rule) === $targetRule) {
                continue;
            }
            $fkName = str_replace('`', '``', (string) $row->name);
            $safeTable = str_replace('`', '``', $table);
            DB::statement("ALTER TABLE `{$safeTable}` DROP FOREIGN KEY `{$fkName}`");
            $needsAdd = true;
        }

        if ($needsAdd) {
            $fkName = 'fk_vault_' . substr(md5($table . '_' . $column), 0, 12) . '_users';
            $safeTable = str_replace('`', '``', $table);
            $safeCol = str_replace('`', '``', $column);
            DB::statement(
                "ALTER TABLE `{$safeTable}` ADD CONSTRAINT `{$fkName}` "
                . "FOREIGN KEY (`{$safeCol}`) REFERENCES `users` (`id`) ON DELETE {$targetRule}"
            );
        }
    }
};
