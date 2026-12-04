<?php

namespace App\Services\Muwathaq;

use App\Models\User;
use App\Services\AuditService;
use App\Services\Otp\EmailOtpService;
use App\Services\Messaging\ProviderRegistry;
use RuntimeException;
use Illuminate\Support\Facades\DB;

/**
 * رسالة ما بعد اعتماد موثّق = **رمز التفعيل عبر SMS أولاً أو البريد عند فشل SMS**: الحساب أُنشئ بكلمة مرور عشوائية، فيفتح صاحبه التطبيق ← «تفعيل الحساب»
 * ويُدخل بريدَه المقيّد حاليًا بالحساب والرمزَ الواصلَ هنا ثم يختار كلمة مرور وPIN (`POST /auth/activate`)، فلا «نسيت كلمة المرور» ولا صفحةَ ويب.
 * الرمز يُصدَر عبر `EmailOtpService` (غرض `account_activation`، صلاحيته خمس دقائق) فيرث عدّاد المحاولات والتجزئة والقفل.
 * ملاحظة: السماح بحساب دون بريد يحتاج عقد تسجيل/تفعيل خاص في موثّق وأميال باي؛ لا يستبدله تغيير قناة الرسالة.
 */
class MuwathaqWelcomeEmailService
{
    public const KIND_LABELS = ['customer' => 'حسابك', 'merchant' => 'حساب منشأتك', 'agent' => 'حساب نقطتك'];

    /** @throws RuntimeException عند تعذّر الإرسال ليُعاد من المهمة (RESEND_API_KEY_MISSING لا يُعاد). */
    public function send(User $user, string $kind, string $applicationUlid): string
    {
        // Route activation OTP via the purpose-specific SMS-first policy.
        // If the SMS provider is unavailable, EmailOtpService tries email next.
        $email = mb_strtolower(trim((string) $user->email));
        $otp = app(EmailOtpService::class);
        $channels = $otp->channelsFor(EmailOtpService::PURPOSE_ACCOUNT_ACTIVATION);
        $smsEnabled = app(\App\Services\Messaging\Providers\Sms\PrivateSmsGateProvider::class)->isEnabled()
            && in_array('sms', $channels, true);
        if ($kind === 'customer' && ($email === '' || $smsEnabled)) {
            // No invented email: a customer without a mailbox gets a genuine
            // private-SMSGate challenge addressed to the registered phone.
            $meta = app(OpeningPhoneOtpService::class)->issueActivation($user, $applicationUlid);
            app(AuditService::class)->record([
                'actor_type' => 'system', 'actor_user_id' => null,
                'subject_type' => 'user', 'subject_id' => (string) $user->id,
                'action' => 'MUWATHAQ_WELCOME_SMS_REQUESTED',
                'decision_code' => $meta['delivery_status'] === 'sent' ? 'SENT' : 'UNCONFIRMED',
                'severity' => 'info',
                'context' => ['application_ulid' => $applicationUlid, 'challenge_id' => $meta['challenge_id']],
            ]);
            // A separate email challenge is issued only if the customer explicitly requests it.
            return $meta['challenge_id'];
        }
        if ($kind === 'customer' && ! in_array('email', $channels, true)) {
            throw new RuntimeException('OTP_DELIVERY_FAILED');
        }
        $channels = $channels ?: ['email'];
        if (in_array('email', $channels, true) && (string) config('amial_otp.resend.api_key', '') === '') {
            $phoneChannels = array_diff($channels, ['email']);
            $registry = app(ProviderRegistry::class);
            $canSendToPhone = trim((string) $user->phone) !== ''
                && array_filter($phoneChannels, fn (string $channel) => $registry->enabledFor($channel) !== []);
            if (!$canSendToPhone) {
                throw new RuntimeException('RESEND_API_KEY_MISSING');
            }
        }
        $meta = $otp->issue(
            email: $email,
            purpose: EmailOtpService::PURPOSE_ACCOUNT_ACTIVATION,
            userId: (int) $user->id,
            requestedByType: 'system',
            requestedById: null,
            meta: ['application_ulid' => $applicationUlid, 'kind' => $kind],
            phone: (string) $user->phone,
            emailOnlyForActivation: $kind === 'customer',
        );
        $channel = (string) DB::table('otp_challenges')->where('challenge_id', $meta['challenge_id'])->value('channel');
        $confirmed = $meta['delivery_status'] === 'sent';
        app(AuditService::class)->record([
            'actor_type' => 'system', 'actor_user_id' => null, 'subject_type' => 'user', 'subject_id' => (string) $user->id,
            'action' => $confirmed
                ? ($channel === 'sms' ? 'MUWATHAQ_WELCOME_SMS_SENT' : 'MUWATHAQ_WELCOME_EMAIL_SENT')
                : 'MUWATHAQ_WELCOME_SMS_REQUESTED',
            'decision_code' => $confirmed ? 'SENT' : 'UNCONFIRMED', 'severity' => 'info',
            'context' => ['application_ulid' => $applicationUlid, 'challenge_id' => $meta['challenge_id'], 'channel' => $channel],
        ]);

        return $meta['challenge_id'];
    }
}
