<?php

namespace App\Services\Muwathaq;

use App\Models\MuwathaqAccountOpeningApplication;
use App\Models\User;
use App\Services\Messaging\Providers\Sms\PrivateSmsGateProvider;
use App\Support\Phone;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Per-application SMS proof. Reuses the audited OTP challenge/issuance-lock tables;
 * it never treats an email challenge or a demo/pilot code as proof of a phone.
 */
final class OpeningPhoneOtpService
{
    public const PURPOSE_OPENING = 'opening_phone';
    public const PURPOSE_ACTIVATION = 'account_activation';

    public function issueOpening(MuwathaqAccountOpeningApplication $application): array
    {
        if ($application->isFinal() || $application->evidences()->where('kind', 'phone')->exists()) {
            throw new DomainException('لا يمكن طلب رمز لهذا الملف.');
        }

        return $this->issue($application->user, self::PURPOSE_OPENING, (string) $application->application_ulid);
    }

    public function issueActivation(User $user, string $applicationUlid): array
    {
        if (! $user->is_active || (int) $user->type !== CUSTOMER_TYPE
            || ! (bool) ($user->requires_pin_setup ?? false)) {
            throw new DomainException('رمز تفعيل الهاتف غير متاح لهذا الحساب.');
        }

        if (! in_array('sms', app(\App\Services\Otp\EmailOtpService::class)->channelsFor(self::PURPOSE_ACTIVATION), true)) {
            throw new DomainException('تفعيل الحساب بالرسائل غير متاح حالياً.');
        }
        return $this->issue($user, self::PURPOSE_ACTIVATION, $applicationUlid);
    }

    private function issue(User $user, string $purpose, string $applicationUlid): array
    {
        $provider = app(PrivateSmsGateProvider::class);
        if (! $provider->isEnabled()) {
            throw new DomainException('التحقق بالرسائل غير متاح حالياً. حاول لاحقاً أو تواصل مع الدعم.');
        }

        $canonical = Phone::canonical((string) $user->phone);
        if (! preg_match('/^9677[0-9]{8}$/', $canonical)) {
            throw new DomainException('رقم الهاتف غير صالح للتحقق.');
        }
        $identifier = '+'.$canonical;

        [$id, $code, $seconds] = DB::transaction(function () use ($user, $identifier, $purpose, $applicationUlid): array {
            $now = now();
            $key = hash('sha256', $identifier."\0".$purpose."\0".$applicationUlid);
            DB::table('otp_issuance_locks')->insertOrIgnore([
                'key' => $key, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('otp_issuance_locks')->where('key', $key)->lockForUpdate()->first();

            $recent = DB::table('otp_challenges')
                ->where('user_id', $user->id)->where('identifier', $identifier)
                ->where('purpose', $purpose)->orderByDesc('id')->lockForUpdate()->first();

            if ($recent && $recent->resend_available_at && Carbon::parse($recent->resend_available_at)->isFuture()) {
                throw new DomainException('يمكن طلب رمز جديد بعد انتهاء مهلة إعادة الإرسال.');
            }

            DB::table('otp_challenges')->where('user_id', $user->id)
                ->where('identifier', $identifier)->where('purpose', $purpose)
                ->whereNull('consumed_at')->update([
                    'consumed_at' => $now, 'delivery_status' => 'superseded', 'updated_at' => $now,
                ]);

            $code = (string) random_int(100000, 999999);
            $id = (string) Str::ulid();
            $seconds = $purpose === self::PURPOSE_OPENING ? 300 : 600;
            DB::table('otp_challenges')->insert([
                'challenge_id' => $id, 'user_id' => $user->id,
                'identifier' => $identifier, 'channel' => 'sms', 'purpose' => $purpose,
                'token_hash' => Hash::make($code),
                'expires_at' => $now->copy()->addSeconds($seconds),
                'resend_available_at' => $now->copy()->addSeconds(60),
                'attempts' => 0, 'max_attempts' => 5, 'delivery_status' => 'pending',
                'requested_by_type' => 'opening', 'requested_by_id' => $user->id,
                'meta' => json_encode(['application_ulid' => $applicationUlid], JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ]);

            return [$id, $code, $seconds];
        });

        // Transport outside the transaction; no OTP, phone, or credential is logged.
        // False can mean an unconfirmed asynchronous send, not a definitive failure.
        $sent = $provider->sendOtp($identifier, $code);
        DB::table('otp_challenges')->where('challenge_id', $id)->update([
            'delivery_status' => $sent ? 'sent' : 'unknown',
            'updated_at' => now(),
        ]);

        return [
            'challenge_id' => $id,
            'expires_in_seconds' => $seconds,
            'resend_after_seconds' => 60,
            'delivery_status' => $sent ? 'sent' : 'unconfirmed',
        ];
    }

    /**
     * Must run under the caller's database transaction. Returns an error object
     * rather than throwing, so failed-attempt counters commit even on rejection.
     */
    public function consumeOpening(MuwathaqAccountOpeningApplication $application, string $code): ?DomainException
    {
        $canonical = Phone::canonical((string) $application->user->phone);
        $row = DB::table('otp_challenges')
            ->where('user_id', $application->user_id)
            ->where('identifier', '+'.$canonical)
            ->where('purpose', self::PURPOSE_OPENING)
            ->orderByDesc('id')->lockForUpdate()->first();

        if (! $row || $row->consumed_at || $row->verified_at) {
            return new DomainException('لا يوجد رمز هاتف نشط. اطلب رمزاً جديداً.');
        }
        $meta = json_decode((string) ($row->meta ?? '{}'), true) ?: [];
        if (($meta['application_ulid'] ?? null) !== (string) $application->application_ulid) {
            return new DomainException('هذا الرمز لا يخص طلب فتح الحساب.');
        }
        if ((int) $row->attempts >= (int) $row->max_attempts) {
            return new DomainException('تم تجاوز محاولات التحقق. اطلب رمزاً جديداً.');
        }
        if (Carbon::parse($row->expires_at)->isPast()) {
            DB::table('otp_challenges')->where('id', $row->id)->update([
                'consumed_at' => now(), 'delivery_status' => 'expired', 'updated_at' => now(),
            ]);
            return new DomainException('انتهت صلاحية الرمز. اطلب رمزاً جديداً.');
        }
        if (! preg_match('/^[0-9]{6}$/D', $code) || ! Hash::check($code, (string) $row->token_hash)) {
            $attempts = (int) $row->attempts + 1;
            DB::table('otp_challenges')->where('id', $row->id)->update([
                'attempts' => $attempts,
                'consumed_at' => $attempts >= 5 ? now() : null,
                'delivery_status' => $attempts >= 5 ? 'locked' : $row->delivery_status,
                'updated_at' => now(),
            ]);
            return new DomainException($attempts >= 5 ? 'تجاوزت عدد المحاولات. اطلب رمزاً جديداً.' : 'رمز الهاتف غير صحيح.');
        }

        DB::table('otp_challenges')->where('id', $row->id)->update([
            'verified_at' => now(), 'consumed_at' => now(), 'updated_at' => now(),
        ]);
        return null;
    }
}
