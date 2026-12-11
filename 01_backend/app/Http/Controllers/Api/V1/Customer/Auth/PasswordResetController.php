<?php

namespace App\Http\Controllers\Api\V1\Customer\Auth;

use App\CentralLogics\Helpers;
use App\CentralLogics\SmsModule;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Otp\OtpPolicy;
use App\Services\Otp\PasswordResetGuard;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Modules\Gateways\Traits\SmsGateway;

class PasswordResetController extends Controller
{
    public function __construct(
        private User $user
    ) {}

    public function resetPasswordRequest(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|string|max:24',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'أدخل رقم هاتف صحيحاً.',
                'errors' => Helpers::error_processor($validator),
            ], 403);
        }

        $rawPhone = (string) $request->phone;
        $customer = $this->user->whereIn('phone', Phone::variants($rawPhone))->first();

        if (isset($customer) && $customer->type != CUSTOMER_TYPE) {
            return response()->json([
                'success' => false,
                'message' => 'Access forbidden!',
                'errors' => [
                    ['code' => 'forbidden', 'message' => 'Access forbidden!'],
                ],
            ], 403);
        }

        if (! isset($customer)) {
            return response()->json([
                'success' => false,
                'message' => 'رقم الهاتف غير مسجّل كحساب عميل.',
                'errors' => [
                    ['code' => 'not-found', 'message' => 'Customer not found!'],
                ],
            ], 404);
        }

        $canonicalPhone = (string) $customer->phone;
        $OTPIntervalTime = (int) (Helpers::get_business_settings('otp_resend_time') ?? 60);
        $phoneKeys = array_values(array_unique([$rawPhone, $canonicalPhone]));

        $passwordVerificationData = DB::table('password_resets')
            ->whereIn('phone', $phoneKeys)
            ->orderByDesc('created_at')
            ->first();

        if (isset($passwordVerificationData) && Carbon::parse($passwordVerificationData->created_at)->diffInSeconds() < $OTPIntervalTime) {
            $time = $OTPIntervalTime - Carbon::parse($passwordVerificationData->created_at)->diffInSeconds();
            $msg = translate('please_try_again_after_') . Helpers::timeHumanReadableFormat($time);

            return response()->json([
                'success' => false,
                'message' => $msg,
                'errors' => [
                    ['code' => 'otp', 'message' => $msg],
                ],
            ], 403);
        }

        // AMIAL-OTP-ENV-001 + AMIAL-PHONE-SMS-RECOVERY-001:
        // الرمز من OtpPolicy دائماً، ولا يُعَدُّ الإرسال ناجحاً إلا بعد تأكيد المزوّد.
        $policy = app(OtpPolicy::class);
        if ($policy->needsDelivery($canonicalPhone) && ! $policy->deliveryReady()) {
            return response()->json([
                'success' => false,
                'code' => 'OTP_DELIVERY_UNAVAILABLE',
                'message' => 'تعذّر إرسال رمز التحقق عبر SMS حالياً. يمكنك الاستعادة بالبريد الإلكتروني أو المحاولة لاحقاً.',
                'errors' => [
                    ['code' => 'otp_delivery_unavailable', 'message' => $policy->unavailableMessage()],
                ],
            ], 503);
        }

        $otp = (string) $policy->codeFor($canonicalPhone);

        DB::table('password_resets')->updateOrInsert(['phone' => $canonicalPhone], [
            'token' => PasswordResetGuard::digest($otp),
            'otp_hit_count' => 0,
            'is_temp_blocked' => 0,
            'temp_block_time' => null,
            'created_at' => now(),
        ]);

        if ($policy->needsDelivery($canonicalPhone)) {
            $delivered = false;
            try {
                $response = addon_published_status('Gateways')
                    ? SmsGateway::send($canonicalPhone, $otp)
                    : SmsModule::send($canonicalPhone, $otp);
                $delivered = in_array($response, ['success', true, 1], true);
            } catch (\Throwable $e) {
                Log::warning('PasswordResetController: SMS delivery exception', [
                    'error' => $e->getMessage(),
                ]);
                $delivered = false;
            }

            if (! $delivered) {
                DB::table('password_resets')->where('phone', $canonicalPhone)->delete();

                return response()->json([
                    'success' => false,
                    'code' => 'OTP_DELIVERY_FAILED',
                    'message' => 'تعذّر إرسال رمز التحقق عبر SMS حالياً. حاول مجدداً أو استخدم الاستعادة بالبريد الإلكتروني.',
                    'errors' => [
                        ['code' => 'otp_delivery_failed', 'message' => 'تعذّر إرسال رمز التحقق عبر SMS حالياً.'],
                    ],
                ], 502);
            }
        }

        return response()->json([
            'success' => true,
            'code' => 'OTP_SENT',
            'message' => 'تم إرسال رمز التحقق عبر رسالة SMS إلى رقم هاتفك.',
            'meta' => [
                'resend_after_seconds' => $OTPIntervalTime,
                'expires_in_seconds' => PasswordResetGuard::TTL_SECONDS,
                'demo_otp' => $policy->mayDisclose($canonicalPhone) ? $otp : null,
            ],
        ], 200);
    }

    public function verifyToken(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|string|max:24',
            'otp' => 'required|digits_between:4,8',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'أدخل رمز التحقق بشكل صحيح.',
                'errors' => Helpers::error_processor($validator),
            ], 403);
        }

        if (app(PasswordResetGuard::class)->verify((string) $request->phone, (string) $request->otp)) {
            return response()->json([
                'success' => true,
                'message' => 'OTP found, you can proceed',
            ], 200);
        }

        return response()->json([
            'success' => false,
            'message' => 'رمز التحقق غير صحيح أو منتهي الصلاحية.',
            'errors' => [
                ['code' => 'invalid', 'message' => 'Invalid OTP.'],
            ],
        ], 400);
    }

    public function resetPasswordSubmit(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|string|max:24',
            'otp' => 'required|digits_between:4,8',
            'password' => 'required',
            'confirm_password' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'أكمل جميع الحقول المطلوبة.',
                'errors' => Helpers::error_processor($validator),
            ], 403);
        }

        // SEC-2026-11: التطابق أولاً (لا يُستهلك الرمز على خطأ كتابة)، ثم باب واحد يعدّ المحاولات
        // وينهي الصلاحية ويستهلك الرمز مرة واحدة. كان التخمين هنا بلا عدّ ولا انتهاء.
        if ($request['password'] != $request['confirm_password']) {
            return response()->json([
                'success' => false,
                'message' => 'كلمتا المرور غير متطابقتين.',
                'errors' => [
                    ['code' => 'mismatch', 'message' => "Password didn't match!"],
                ],
            ], 401);
        }

        $rawPhone = (string) $request->phone;
        $customer = $this->user->whereIn('phone', Phone::variants($rawPhone))->first();
        if ($customer && ! empty($customer->transaction_pin)
            && Hash::check((string) $request['confirm_password'], (string) $customer->transaction_pin)) {
            return response()->json([
                'success' => false,
                'message' => 'كلمة المرور لا يجوز أن تطابق رمز المعاملات (PIN).',
                'errors' => [
                    ['code' => 'secret_separation', 'message' => 'كلمة المرور لا يجوز أن تطابق رمز المعاملات (PIN).'],
                ],
            ], 422);
        }

        $guard = app(PasswordResetGuard::class);
        $otpCode = (string) $request['otp'];
        $consumed = $customer
            && ($guard->consume($rawPhone, $otpCode)
                || ($customer->phone !== $rawPhone && $guard->consume((string) $customer->phone, $otpCode)));

        if ($consumed) {
            $customer->password = bcrypt($request['confirm_password']);
            $customer->pin_recovery_needs_review = true;
            $customer->save();
            // جلسات ما قبل الاستعادة تُبطل كاملةً (access + refresh + user_log_histories).
            $tokenIds = DB::table('oauth_access_tokens')->where('user_id', $customer->id)->pluck('id');
            if ($tokenIds->isNotEmpty()) {
                DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
            }
            $customer->tokens()->delete();
            if (Schema::hasTable('user_log_histories')) {
                DB::table('user_log_histories')->where('user_id', $customer->id)->update(['is_active' => 0]);
            }

            // AMIAL-STOLEN-PHONE-SHIELD-001: تسجيل استعادة كلمة المرور بالرسائل
            // لاكتشاف سلسلة (استعادة كلمة المرور عبر SIM -> استعادة PIN عبر البريد) في الهاتف المسروق.
            app(\App\Services\AuditService::class)->record([
                'actor_type' => 'user',
                'actor_user_id' => $customer->id,
                'subject_type' => 'password',
                'subject_id' => (string) $customer->id,
                'action' => 'PASSWORD_RECOVERED_BY_SMS_OTP',
                'decision_code' => 'PASSWORD_RESET_OK',
                'severity' => 'warning',
            ]);
            if (Schema::hasTable('account_security_events')) {
                \App\Models\AccountSecurityEvent::create([
                    'user_id' => $customer->id,
                    'event_type' => 'PASSWORD_RECOVERED',
                    'severity' => 'warning',
                    'metadata' => json_encode(['channel' => 'sms_otp'], JSON_UNESCAPED_UNICODE),
                    'ip_address' => $request->ip(),
                    'user_agent' => substr((string) $request->userAgent(), 0, 255),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Password changed successfully.',
            ], 200);
        }

        return response()->json([
            'success' => false,
            'message' => 'رمز التحقق غير صحيح أو منتهي الصلاحية.',
            'errors' => [
                ['code' => 'invalid', 'message' => 'Invalid OTP.'],
            ],
        ], 400);
    }
}
