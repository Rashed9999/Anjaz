<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-OTP-INVITATION-001 — **فصلُ الدعوة عن الرمز.**
 *
 * كان الحسابُ المعتمد من موثّق يبقى قابلاً للتفعيل بلا نافذةٍ محدّدة،
 * فمُلِّئ الفراغُ بتمديد صلاحية الرمز نفسه إلى ٧٢ ساعة — وهذا خطأ:
 * رمزٌ من ستة أرقام يعيش ٧٢ ساعة بابٌ مفتوحٌ للتقاطعه.
 *
 * الفصلُ الصحيح: **الدعوة** ٧٢ ساعة (هذا العمود)، **والرمز** ٣٠٠ ثانية
 * دائماً. وداخل نافذة الدعوة يُطلب رمزٌ جديد متى شاء العميل، بلا إعادة
 * تسجيلٍ ولا إعادة اعتماد.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'activation_invitation_expires_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->timestamp('activation_invitation_expires_at')->nullable()->after('requires_pin_setup');
                $table->index('activation_invitation_expires_at');
            });
        }

        // الحساباتُ المعتمدة التي لم تُفعَّل بعد لا تُقفل بالهجرة: تُمنح
        // نافذةً كاملةً من وقت التطبيق، فلا يخسر أحدٌ حسابه بسبب النشر.
        DB::table('users')
            ->where('requires_pin_setup', 1)
            ->whereNull('activation_invitation_expires_at')
            ->update(['activation_invitation_expires_at' => now()->addHours(72)]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'activation_invitation_expires_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropIndex(['activation_invitation_expires_at']);
                $table->dropColumn('activation_invitation_expires_at');
            });
        }
    }
};
