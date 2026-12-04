<?php

namespace App\Services\Otp;

use App\Support\Phone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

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
    /** غرضُ المسارات القديمة في السجلّ المركزي. */
    public const PURPOSE_PHONE_OWNERSHIP = 'phone_ownership';

    /**
     * يُصدر رمزاً: يمرّ أولاً على **الميزانية المشتركة** (٣/١٥د · ١٠/٢٤س ·
     * حظر ٣٠د)، ثم يكتب صفّاً في `otp_challenges` (السجلّ المركزي) وصفّاً
     * مرآةً في `phone_verifications` (للتوافق مع الشاشات القائمة).
     *
     * @throws \RuntimeException برمز الرفض من `OtpIssuanceBudget`
     */
    public function issue(
        string $phone,
        string $code,
        string $purpose = self::PURPOSE_PHONE_OWNERSHIP,
        ?int $userId = null,
        string $channel = 'sms',
    ): string {
        $identifier = '+' . Phone::canonical($phone);
        $release = null;

        try {
            return DB::transaction(function () use ($phone, $code, $purpose, $userId, $channel, $identifier, &$release): string {
                $now = now();

                // قفلُ الهوية والمستخدم والعدّ داخل الميزانية نفسها.
                $release = app(OtpIssuanceBudget::class)->check($identifier, $purpose, $userId);

            DB::table('otp_challenges')
                ->where('identifier', $identifier)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->update([
                    'consumed_at' => $now,
                    'delivery_status' => 'superseded',
                    'updated_at' => $now,
                ]);

            $challengeId = (string) Str::ulid();
            $hash = Hash::make($code);

            DB::table('otp_challenges')->insert([
                'challenge_id' => $challengeId,
                'user_id' => $userId,
                'identifier' => $identifier,
                'channel' => $channel,
                'purpose' => $purpose,
                'token_hash' => $hash,
                'expires_at' => $now->copy()->addSeconds(OtpIssuanceBudget::TTL_SECONDS),
                'resend_available_at' => $now->copy()->addSeconds(OtpIssuanceBudget::RESEND_SECONDS),
                'attempts' => 0,
                'max_attempts' => OtpIssuanceBudget::MAX_ATTEMPTS,
                'delivery_status' => 'pending',
                'requested_by_type' => $userId === null ? 'anonymous' : 'user',
                'requested_by_id' => $userId,
                'meta' => json_encode(['legacy' => 'phone_verifications'], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // المرآةُ القديمة تحمل البصمة نفسها، ولا تحمل الرمز أبداً.
            DB::table('phone_verifications')->updateOrInsert(
                ['phone' => $phone],
                $this->columnsFor($hash),
            );

            // **حدث الإصدار داخل المعاملة نفسها**: إن تعذّر تسجيله تراجع
            // الإصدار كلّه، فلا رمزَ يصل بلا أثر أمني.
            app(\App\Services\AuditService::class)->recordCritical([
                'actor_type' => $userId === null ? 'anonymous' : 'user',
                'actor_user_id' => $userId,
                'subject_type' => $userId === null ? 'otp_identifier' : 'user',
                'subject_id' => $userId === null ? hash('sha256', $identifier) : (string) $userId,
                'action' => 'OTP_ISSUED',
                'decision_code' => strtoupper($purpose),
                'severity' => 'info',
                'context' => [
                    'challenge_id' => $challengeId,
                    'channel' => $channel,
                    'purpose' => $purpose,
                    'identifier_hash' => hash('sha256', $identifier),
                ],
            ]);

            return $challengeId;
            });
        } finally {
            if ($release !== null) {
                $release();
            }
        }
    }

    /** يُغلق آخر تحقّقٍ ناجح في السجلّ المركزي **وفي المرآة** (منع إعادة الاستخدام). */
    public function consume(string $phone, string $purpose = self::PURPOSE_PHONE_OWNERSHIP): void
    {
        $identifier = '+' . Phone::canonical($phone);

        DB::table('otp_challenges')
            ->where('identifier', $identifier)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now(), 'delivery_status' => 'consumed', 'updated_at' => now()]);

        // المرآةُ القديمة تحمل بصمةً صالحة؛ إغلاقُ السجلّ وحده لا يمنع
        // إعادةَ استخدامها من مسارٍ يقرأ الجدول مباشرة.
        DB::table('phone_verifications')
            ->whereIn('phone', Phone::variants($phone))
            ->update(['otp' => null, 'code_hash' => null, 'updated_at' => now()]);

        app(\App\Services\AuditService::class)->recordCritical([
            'actor_type' => 'user',
            'subject_type' => 'otp_identifier',
            'subject_id' => hash('sha256', $identifier),
            'action' => 'OTP_CONSUMED',
            'decision_code' => strtoupper($purpose),
            'severity' => 'info',
            'context' => ['purpose' => $purpose, 'identifier_hash' => hash('sha256', $identifier)],
        ]);
    }

    /**
     * الأعمدة التي تُكتب مع رمز جديد (تُصفّر عدّادات الحظر السابقة).
     *
     * @return array<string, mixed>
     */
    public function columns(string $code): array
    {
        return $this->columnsFor(Hash::make($code));
    }

    /**
     * @return array<string, mixed>
     */
    private function columnsFor(string $hash): array
    {
        return [
            'otp' => null,
            'code_hash' => $hash,
            'otp_hit_count' => 0,
            'is_temp_blocked' => 0,
            'temp_block_time' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /** Verify and consume the most recently issued code across phone spellings. */
    public function verify(string $phone, string $code): array
    {
        return DB::transaction(function () use ($phone, $code) {
            $variants = Phone::variants($phone);
            $rows = DB::table('phone_verifications')->whereIn('phone', $variants)
                ->orderByDesc('created_at')->orderByDesc('id')->lockForUpdate()->get();
            $row = $rows->first();
            if (!$row) {
                return ['state' => 'missing'];
            }
            $records = DB::table('phone_verifications')->whereIn('id', $rows->pluck('id'));
            if (!$row->created_at || now()->subSeconds(OtpIssuanceBudget::TTL_SECONDS)->gte($row->created_at)) {
                $records->delete();
                return ['state' => 'expired'];
            }
            if ($row->is_temp_blocked || $row->otp_hit_count >= OtpIssuanceBudget::MAX_ATTEMPTS) {
                return ['state' => 'locked'];
            }
            $hash = (string) ($row->code_hash ?? '');
            $matches = $hash !== '' ? Hash::check($code, $hash)
                : ($code !== '' && hash_equals((string) $row->otp, $code));
            if (!$matches) {
                $hits = $row->otp_hit_count + 1;
                $locked = $hits >= OtpIssuanceBudget::MAX_ATTEMPTS;
                $changes = ['otp_hit_count' => $hits, 'updated_at' => now()];
                if ($locked) {
                    $changes += ['otp' => null, 'code_hash' => null, 'is_temp_blocked' => 1, 'temp_block_time' => now()];
                }
                $records->update($changes);
                return ['state' => $locked ? 'locked' : 'invalid', 'remaining' => OtpIssuanceBudget::MAX_ATTEMPTS - $hits];
            }

            $records->delete();
            $this->consume($phone);
            return ['state' => 'verified'];
        }, 3);
    }
}
