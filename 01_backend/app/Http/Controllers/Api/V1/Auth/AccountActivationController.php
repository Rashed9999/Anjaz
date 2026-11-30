<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditService;
use App\Services\EmailIdentityService;
use App\Services\Otp\EmailOtpService;
use App\Services\Muwathaq\OpeningPhoneOtpService;
use App\Support\Phone;
use App\Services\TransactionPinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * تفعيل حسابٍ اعتمده موثّق — من داخل التطبيق: البريد + رمز التفعيل الواصل عند الاعتماد، ثم كلمة مرور وPIN في خطوةٍ واحدة،
 * ويُعاد للعميل ما يعيده الدخول العاديّ فيفتح حسابه دون صفحة ويب ودون «نسيت كلمة المرور».
 *
 * الأمان: الحساب مؤهَّل فقط إن كان معتمداً من موثّق وبريده غير موثَّق بعد (`findMuwathaqProvisionedOwner`)؛ والرمز عبر
 * `EmailOtpService` (تجزئة · عدّاد محاولات · قفل · استعمال واحد)؛ ونجاح الرمز هو إثبات ملكية البريد. ردّ الرفض واحدٌ
 * لا يفرّق بين بريدٍ مجهول وحسابٍ مفعَّل ورمزٍ خاطئ، فلا يُستعمل المسار للتحقق من وجود الحسابات.
 */
class AccountActivationController extends Controller
{
    public function __construct(
        private readonly EmailOtpService $otp,
        private readonly TransactionPinService $pins,
        private readonly AuditService $audit,
        private readonly EmailIdentityService $identities,
    ) {}

    /** Public resend without account enumeration; SMSGate must be explicitly enabled. */
    public function requestPhoneCode(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), ['phone' => 'required|string|max:20']);
        if ($v->fails()) {
            return $this->fail('VALIDATION_FAILED', 'أدخل رقم هاتف صحيحاً.', 422, $v->errors()->toArray());
        }
        $user = $this->pendingPhoneOwner((string) $request->input('phone'));
        if ($user !== null) {
            $application = DB::table('muwathaq_account_opening_applications')
                ->where('user_id', $user->id)->where('origin', 'muwathaq')
                ->where('status', 'approved')->orderByDesc('id')->first(['application_ulid']);
            if ($application !== null) {
                try {
                    app(OpeningPhoneOtpService::class)->issueActivation($user, (string) $application->application_ulid);
                } catch (\DomainException $e) {
                    // Identical public response for existing/missing accounts.
                }
            }
        }
        return new JsonResponse([
            'success' => true, 'code' => 'OTP_ACCEPTED',
            'message' => 'إذا كان الحساب معتمداً فسيصلك رمز عبر الرسائل. إذا لم يعد رقمك متاحاً ولم تسجّل بريداً موثقاً، تواصل مع الدعم.',
            'errors' => (object) [], 'meta' => (object) [],
        ]);
    }

    public function complete(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'email' => 'nullable|required_without:phone|email|max:255',
            'phone' => 'nullable|required_without:email|string|max:20',
            'otp' => 'required|digits:6',
            'password' => 'required|string|min:8|max:64|confirmed',
            'pin' => 'required|digits_between:4,6|confirmed',
        ]);
        if ($v->fails()) {
            return $this->fail('VALIDATION_FAILED', 'تحقّق من البريد والرمز وكلمة المرور ورمز PIN.', 422, $v->errors()->toArray());
        }
        $purpose = EmailOtpService::PURPOSE_ACCOUNT_ACTIVATION;
        if ($this->otp->channelsFor($purpose) === []) {
            return $this->fail('ACTIVATION_DISABLED', 'تفعيل الحساب غير مفعّل حالياً.', 409);
        }

        $email = $this->identities->normalize((string) $request->input('email'));
        if ($email !== '' && trim((string) $request->input('phone')) !== '') {
            return $this->invalid();
        }
        $phoneOnly = $email === '';
        $owner = $phoneOnly
            ? $this->pendingPhoneOwner((string) $request->input('phone'))
            : $this->identities->findMuwathaqProvisionedOwner($email);
        $identifier = $phoneOnly && $owner
            ? '+'.Phone::canonical((string) $owner->phone)
            : $email;
        $challengeId = $owner ? (string) (DB::table('otp_challenges')
            ->where('identifier', $identifier)->where('purpose', $purpose)->where('user_id', $owner->id)
            ->whereNull('consumed_at')->where('expires_at', '>', now())
            ->orderByDesc('id')->value('challenge_id') ?? '') : '';
        if (! $owner || $challengeId === '' || ((int) $owner->type === CUSTOMER_TYPE && ! (bool) $owner->requires_pin_setup)) {
            return $this->invalid();
        }

        // **الدعوةُ ٧٢ ساعة، والرمزُ ٥ دقائق.** انتهاءُ الدعوة لا يُلغي
        // الحساب المعتمد ولا يُلزم التسجيل من جديد؛ يُقال السبب صراحةً.
        if (Schema::hasColumn('users', 'activation_invitation_expires_at')
            && $owner->activation_invitation_expires_at !== null
            && \Illuminate\Support\Carbon::parse($owner->activation_invitation_expires_at)->isPast()) {
            return $this->fail(
                'ACTIVATION_INVITATION_EXPIRED',
                'انتهت مهلة دعوة التفعيل. تواصل مع الدعم لإعادة إصدار الدعوة — حسابك المعتمد محفوظ.',
                410,
            );
        }

        $password = (string) $request->input('password');
        try {
            $this->otp->verifyAndConsume($challengeId, $identifier, $purpose, (string) $request->input('otp'), function (object $row) use ($owner, $request, $password, $phoneOnly): void {
                $user = User::whereKey($row->user_id)->lockForUpdate()->first();
                if (! $user || ! $user->is($owner)
                    || ((int) $user->type === CUSTOMER_TYPE && ! (bool) $user->requires_pin_setup)
                    || ((int) $user->type === CUSTOMER_TYPE && ! $phoneOnly && $row->channel !== 'email')
                    || ($phoneOnly
                        ? ($this->pendingPhoneOwner((string) $user->phone)?->is($user) !== true || $row->channel !== 'sms')
                        : $this->identities->findMuwathaqProvisionedOwner((string) $row->identifier)?->is($user) !== true)) {
                    throw new RuntimeException('EMAIL_IDENTITY_CHANGED');
                }
                $user->password = Hash::make($password);
                $this->pins->setPin($user, (string) $request->input('pin'));
                // SMS proves only the phone; it must never verify an optional email.
                if ((string) $row->channel === 'sms') {
                    $user->is_phone_verified = 1;
                    $user->save();
                } elseif ((string) $row->channel === 'email') {
                    $meta = json_decode((string) ($row->meta ?? '{}'), true) ?: [];
                    if (! empty($meta['activation_phone_attempted'])) {
                        // One code may have been sent on two channels. Accept it
                        // for activation, but never infer mailbox ownership.
                        $user->save();
                    } else {
                    $this->identities->authorizeMutation($user, function () use ($user): void {
                        $user->is_email_verified = 1;
                        if (Schema::hasColumn('users', 'email_verified_at')) {
                            $user->email_verified_at = now();
                        }
                        $user->save();
                    });
                    }
                } else {
                    throw new RuntimeException('INVALID_ACTIVATION_CHANNEL');
                }
                $this->audit->record([
                    'actor_type' => 'user', 'actor_user_id' => $user->id, 'subject_type' => 'user', 'subject_id' => (string) $user->id,
                    'action' => (string) $row->channel === 'sms' ? 'ACCOUNT_ACTIVATED_BY_SMS_CODE' : 'ACCOUNT_ACTIVATED_BY_EMAIL_CODE',
                    'decision_code' => 'ACTIVATED', 'severity' => 'info',
                    'context' => ['challenge_id' => $row->challenge_id],
                ]);
            });
        } catch (\InvalidArgumentException $e) {
            return $this->fail('WEAK_PIN', $e->getMessage(), 422);
        } catch (RuntimeException) {
            return $this->invalid();
        }

        // عميل: يفتح حسابه بحمولة الدخول نفسها (LOGIN_OK) — يمرّ بالمتحكم ذاته فلا يتشعّب شكل الجواب.
        // تاجر/وكيل: التفعيل تمّ ويدخلان من بوابتيهما.
        $user = $owner->fresh();
        if ((int) $user->type === CUSTOMER_TYPE) {
            // الطلب JSON: `duplicate()` لا يبدّل جسمه، فيصل الدخول بلا role. نستبدل محتوى النسخة نفسها (مصدر الإدخال الفعليّ).
            $login = $request->duplicate();
            $login->replace(['role' => 'customer', 'phone' => (string) $user->phone, 'password' => $password]);
            $login->setUserResolver(fn () => null);
            $resp = app(UnifiedAuthController::class)->login($login);
            if ($resp->getStatusCode() === 200) {
                return $resp;
            }
            // التفعيل نجح؛ تعذّر الدخول التلقائي (قفل/جهاز) — يدخل العميل بهاتفه وكلمة مروره.
        }

        return new JsonResponse(['success' => true, 'code' => 'ACCOUNT_ACTIVATED', 'message' => 'تم تفعيل حسابك. سجّل الدخول.', 'errors' => (object) [], 'meta' => ['signed_in' => false]]);
    }

    /** Only a single active, approved, pending customer can receive this recovery path. */
    private function pendingPhoneOwner(string $phone): ?User
    {
        $canonical = Phone::canonical($phone);
        if (! preg_match('/^9677[0-9]{8}$/', $canonical)) {
            return null;
        }
        $matches = User::query()
            ->whereIn('phone', Phone::variants($canonical))
            ->where('type', CUSTOMER_TYPE)
            ->where('is_active', 1)
            ->where('requires_pin_setup', 1)
            ->limit(2)->get();
        if ($matches->count() !== 1) {
            return null;
        }
        $user = $matches->first();
        return DB::table('muwathaq_account_opening_applications')
            ->where('user_id', $user->id)->where('origin', 'muwathaq')
            ->where('status', 'approved')->exists() ? $user : null;
    }

    private function invalid(): JsonResponse
    {
        return $this->fail('ACTIVATION_INVALID', 'الرمز غير صحيح أو انتهت صلاحيته، أو أن الحساب مفعّل مسبقاً. إن كان حسابك مفعّلاً فسجّل الدخول، وإلا اطلب رمزاً جديداً.', 422);
    }

    private function fail(string $code, string $message, int $status, array $errors = []): JsonResponse
    {
        return new JsonResponse(['success' => false, 'code' => $code, 'message' => $message, 'errors' => (object) $errors, 'meta' => []], $status);
    }
}
