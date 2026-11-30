<?php

namespace App\Services\Otp;

use App\Support\Phone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * AMIAL-OTP-HASH-001 — الكتابة والقراءة الوحيدة لرموز `phone_verifications`.
 *
 * المسارات القديمة (تسجيل العميل عبر التطبيق والويب، ومركز التحقق) كانت
 * تكتب الرمز صريحاً وتقارنه بـ`hash_equals`. هنا:
 *
 * - الكتابة: `otp` يبقى فارغاً، والرمز يُخزَّن مُجزّأً في `code_hash`.
 * - القراءة: تقبل الصفوف القديمة مرّةً واحدةً ثم تمسح رمزها، فلا تنكسر
 *   جلسةٌ جارية أثناء النشر ولا يبقى سرٌّ مكتوباً بعده.
 *
 * ولا تُنشئ هذه الخدمة منظومةً موازية: الغرض منها سدّ تسريب التخزين في
 * المسارات القائمة إلى أن تُوحَّد على `otp_challenges`.
 */
final class PhoneVerificationCode
{
    /**
     * الأعمدة التي تُكتب مع رمز جديد (تُصفّر عدّادات الحظر السابقة).
     *
     * @return array<string, mixed>
     */
    public function columns(string $code): array
    {
        return [
            'otp' => null,
            'code_hash' => Hash::make($code),
            'otp_hit_count' => 0,
            'is_temp_blocked' => 0,
            'temp_block_time' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /** هل يطابق الرمزُ المُدخل هذا الصف؟ ويُمسح السرُّ بعد المطابقة. */
    public function matches(?object $row, string $code): bool
    {
        if (! $row) {
            return false;
        }

        $code = trim($code);
        if ($code === '') {
            return false;
        }

        $hash = (string) ($row->code_hash ?? '');
        if ($hash !== '') {
            return Hash::check($code, $hash);
        }

        $legacy = (string) ($row->otp ?? '');
        if ($legacy !== '' && hash_equals($legacy, $code)) {
            // صفٌّ كُتب قبل الهجرة: يُقبل مرّةً واحدةً ثم لا يبقى صريحاً.
            DB::table('phone_verifications')->where('id', $row->id)->update([
                'otp' => null,
                'code_hash' => null,
                'updated_at' => now(),
            ]);
            $row->otp = null;

            return true;
        }

        return false;
    }

    /** الصفُّ الذي يطابق الرقم والرمز، أو `null`. */
    public function find(string $phone, string $code): ?object
    {
        $rows = DB::table('phone_verifications')
            ->whereIn('phone', Phone::variants($phone))
            ->get();

        foreach ($rows as $row) {
            if ($this->matches($row, $code)) {
                return $row;
            }
        }

        return null;
    }
}
