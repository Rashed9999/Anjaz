<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-OTP-HASH-001 — **لا رمزَ صريحاً في `phone_verifications`.**
 *
 * المسارات القديمة (تسجيل العميل، مركز التحقق، الويب) كانت تكتب الرمز
 * في عمود `otp` كما هو. من قرأ الجدول — نسخةُ قاعدةٍ، سجلُّ استعلام، أو
 * حسابُ قراءةٍ — صار يملك رمزاً صالحاً.
 *
 * يُضاف `code_hash` ويبقى `otp` فارغاً للصفوف الجديدة. القارئ يقبل
 * الصفوف القديمة مرّةً واحدةً ثم يمسح رمزها، فلا تنكسر جلسةٌ جارية أثناء
 * النشر ولا يبقى سرٌّ مكتوباً بعده.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('phone_verifications', 'code_hash')) {
            Schema::table('phone_verifications', function (Blueprint $table): void {
                $table->string('code_hash', 255)->nullable()->after('otp');
            });
        }

        // الرموز القديمة قصيرة العمر؛ تُمسح فوراً بدل انتظار انتهائها.
        DB::table('phone_verifications')->whereNotNull('otp')->update(['otp' => null]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('phone_verifications', 'code_hash')) {
            Schema::table('phone_verifications', function (Blueprint $table): void {
                $table->dropColumn('code_hash');
            });
        }
    }
};
