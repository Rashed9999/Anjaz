<?php

namespace App\Services\Muwathaq;

use App\Models\MuwathaqAccountOpeningApplication;
use App\Models\User;
use App\Services\Messaging\Providers\Sms\PrivateSmsGateProvider;
use App\Support\Phone;
use App\Services\Otp\OtpIssuanceBudget;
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

        $release = null;

        try {
            [$id, $code, $seconds] = DB::transaction(function () use ($user, $identifier, $purpose, $applicationUlid, &$release): array {
                $now = now();
                try {
                    $release = app(OtpIssuanceBudget::class)->check($identifier, $purpose, (int) $user->id);
                } catch (\RuntimeException $e) {
                    throw new DomainException('تعذر طلب رمز جديد الآن. يرجى المحاولة لاحقاً.', 0, $e);
                }

            DB::table('otp_challenges')->where('user_id', $user->id)
                ->where('identifier', $identifier)->where('purpose', $purpose)
                ->whereNull('consumed_at')->update([
                    'consumed_at' => $now, 'delivery_status' => 'superseded', 'updated_at' => $now,
                ]);

            $code = (string) random_int(100000, 999999);
            $id = (string) Str::ulid();
            // الرمز ٣٠٠ ثانية على كل القنوات؛ الدعوة وحدها ٧٢ ساعة.
            $seconds = OtpIssuanceBudget::TTL_SECONDS;
            DB::table('otp_challenges')->insert([
                'challenge_id' => $id, 'user_id' => $user->id,
                'identifier' => $identifier, 'channel' => 'sms', 'purpose' => $purpose,
                'token_hash' => Hash::make($code),
                'expires_at' => $now->copy()->addSeconds($seconds),
                'resend_available_at' => $now->copy()->addSeconds(OtpIssuanceBudget::RESEND_SECONDS),
                'attempts' => 0, 'max_attempts' => OtpIssuanceBudget::MAX_ATTEMPTS, 'delivery_status' => 'pending',
                'requested_by_type' => 'opening', 'requested_by_id' => $user->id,
                'meta' => json_encode(['application_ulid' => $applicationUlid], JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ]);

            return [$id, $code, $seconds];
            });
        } finally {
            if ($release !== null) {
                $release();
            }
        }

        // Transport outside the transaction; no OTP, phone, or credential is logged.
        // False can mean an unconfirmed asynchronous send, not a definitive failure.
        $result = $provider->sendTrackedOtp($identifier, $code);
        $sent = in_array($result['state'], ['sent', 'delivered'], true);
        // Persist the provider reference, but never overwrite a challenge
        // which was consumed, locked or superseded during transport.
        DB::table('otp_challenges')->where('challenge_id', $id)->update([
            'provider_message_id' => $result['message_id'],
        ]);
        DB::table('otp_challenges')->where('challenge_id', $id)
            ->whereNull('consumed_at')->whereNull('verified_at')
            ->where('delivery_status', 'pending')->update([
                'delivery_status' => $result['state'],
                'updated_at' => now(),
            ]);

        return [
            'challenge_id' => $id,
            'expires_in_seconds' => $seconds,
            'resend_after_seconds' => OtpIssuanceBudget::RESEND_SECONDS,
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
        if ((int) $row->attempts >= min(OtpIssuanceBudget::MAX_ATTEMPTS, (int) $row->max_attempts)) {
            return new DomainException('تم تجاوز محاولات التحقق. اطلب رمزاً جديداً.');
        }
        if (Carbon::parse($row->expires_at)->lessThanOrEqualTo(now())
            || Carbon::parse($row->created_at)->addSeconds(OtpIssuanceBudget::TTL_SECONDS)->lessThanOrEqualTo(now())) {
            DB::table('otp_challenges')->where('id', $row->id)->update([
                'consumed_at' => now(), 'delivery_status' => 'expired', 'updated_at' => now(),
            ]);
            return new DomainException('انتهت صلاحية الرمز. اطلب رمزاً جديداً.');
        }
        if (! preg_match('/^[0-9]{6}$/D', $code) || ! Hash::check($code, (string) $row->token_hash)) {
            $attempts = (int) $row->attempts + 1;
            DB::table('otp_challenges')->where('id', $row->id)->update([
                'attempts' => $attempts,
                'consumed_at' => $attempts >= min(OtpIssuanceBudget::MAX_ATTEMPTS, (int) $row->max_attempts) ? now() : null,
                'delivery_status' => $attempts >= min(OtpIssuanceBudget::MAX_ATTEMPTS, (int) $row->max_attempts) ? 'locked' : $row->delivery_status,
                'updated_at' => now(),
            ]);
            return new DomainException($attempts >= min(OtpIssuanceBudget::MAX_ATTEMPTS, (int) $row->max_attempts) ? 'تجاوزت عدد المحاولات. اطلب رمزاً جديداً.' : 'رمز الهاتف غير صحيح.');
        }

        DB::table('otp_challenges')->where('id', $row->id)->update([
            'verified_at' => now(), 'consumed_at' => now(), 'updated_at' => now(),
        ]);
        return null;
    }
}
