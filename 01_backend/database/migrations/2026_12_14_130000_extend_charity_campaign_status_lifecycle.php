<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-OWNER-CONTROL-360 · دورة حياة الحملة.
 *
 * كانت الحالات ستّاً: draft · pending_approval · active · paused · completed · cancelled.
 * فلا يوجد في المخطّط مكانٌ لـ«مرفوضة» ولا لـ«مؤرشفة» — ورفضُ حملةٍ معلّقة
 * كان يستلزم حذفها كي لا تبقى عالقةً، والحذفُ يمحو السجلّ. والحملةُ المنتهية
 * لا تُؤرشف، فتبقى تملأ قوائم العمل إلى الأبد.
 *
 * فالحالتان تُضافان، والأعمدةُ والقيودُ لا تُمسّ. وتوسيعُ enum بالقيمة في
 * نهايته لا يُبطل صفًّا قائمًا ولا يحتاج إعادة كتابة بيانات.
 */
return new class extends Migration
{
    private const COLUMN = "ENUM('draft','pending_approval','active','paused','completed','cancelled','rejected','archived')";

    public function up(): void
    {
        if (!Schema::hasTable('charity_campaigns')) {
            return;
        }

        DB::statement('ALTER TABLE charity_campaigns MODIFY COLUMN status '
            .self::COLUMN." NOT NULL DEFAULT 'draft'");
    }

    public function down(): void
    {
        if (!Schema::hasTable('charity_campaigns')) {
            return;
        }

        // لا يُضيّق enum وقد صار فيه صفوفٌ يحمل القيمتين الجديدتين: التضييق
        // يحوّل تلك الصفوف إلى '' أو يرفض، وكلاهما إتلافُ سجلّ تشغيليّ.
        $used = DB::table('charity_campaigns')
            ->whereIn('status', ['rejected', 'archived'])
            ->exists();

        if ($used) {
            throw new RuntimeException(
                'AMIAL-OWNER-CONTROL-360: campaigns use rejected/archived; refusing to shrink the enum'
            );
        }

        DB::statement('ALTER TABLE charity_campaigns MODIFY COLUMN status '
            ."ENUM('draft','pending_approval','active','paused','completed','cancelled') NOT NULL DEFAULT 'draft'");
    }
};
