<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-OWNER-CONTROL-360 · K — **الإرسالُ حالةٌ تُقاس، لا حدثٌ صامت.**
 *
 * كان تعديلُ إشعارٍ يُعيد إرسالَه إلى كلّ هاتف: من صحّح حرفًا في عنوانٍ
 * أرسل الإشعارَ مرّةً ثانية، ولا شيءَ في الصفّ يقول إن أُرسل ولا متى ولا كم.
 * وهذه الأعمدةُ تجعل الإرسالَ واقعةً مُسجَّلة: زمنَه، وعدده، ومن أطلقه،
 * ونتيجةَ بوّابة الإشعارات — فيُفرَّق بين «حُفظ» و«أُرسل».
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('notifications')) {
            return;
        }

        Schema::table('notifications', function (Blueprint $table) {
            if (!Schema::hasColumn('notifications', 'sent_at')) {
                $table->timestamp('sent_at')->nullable()->after('receiver');
            }
            if (!Schema::hasColumn('notifications', 'send_count')) {
                $table->unsignedInteger('send_count')->default(0)->after('sent_at');
            }
            if (!Schema::hasColumn('notifications', 'last_send_result')) {
                $table->string('last_send_result', 16)->nullable()->after('send_count');
            }
            if (!Schema::hasColumn('notifications', 'last_sent_by_admin_id')) {
                $table->unsignedBigInteger('last_sent_by_admin_id')->nullable()->after('last_send_result');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('notifications')) {
            return;
        }

        // سجلُّ إرسالٍ أُثبت لا يُمحى بتراجُع هجرة.
        if (\Illuminate\Support\Facades\DB::table('notifications')->where('send_count', '>', 0)->exists()) {
            throw new RuntimeException(
                'AMIAL-OWNER-CONTROL-360: notifications were already broadcast; refusing to drop delivery tracking'
            );
        }

        Schema::table('notifications', function (Blueprint $table) {
            foreach (['sent_at', 'send_count', 'last_send_result', 'last_sent_by_admin_id'] as $column) {
                if (Schema::hasColumn('notifications', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
