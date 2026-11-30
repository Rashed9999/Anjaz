<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use App\CentralLogics\helpers;
use App\CentralLogics\SmsModule;
use App\Models\PhoneVerification;
use Illuminate\Support\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Modules\Gateways\Traits\SmsGateway;
use Illuminate\Support\Facades\Validator;

class OTPController extends Controller
{
    public function __construct(private PhoneVerification $phoneVerification) {}

    public function checkOtp(Request $request): JsonResponse
    {
        $phone = (string) $request->user()->phone;
        $policy = app(\App\Services\Otp\OtpPolicy::class);

        // وضع Pilot الحالي: إثبات هاتف العميل يستخدم 123456 بلا مزوّد.
        // عند تعطيله يعود المسار تلقائياً إلى مزوّد SMS/WhatsApp الحقيقي.
        if ($policy->customerPhoneOwnershipNeedsDelivery($phone) && ! $policy->deliveryReady()) {
            return response()->json([
                'success' => false,
                'code' => 'OTP_DELIVERY_UNAVAILABLE',
                'message' => $policy->unavailableMessage(),
            ], 503);
        }

        try {
            $otp = (string) $policy->customerPhoneOwnershipCode($phone);

            try {
                app(\App\Services\Otp\PhoneVerificationCode::class)->issue(
                    (string) $phone,
                    $otp,
                    \App\Services\Otp\PhoneVerificationCode::PURPOSE_PHONE_OWNERSHIP,
                    (int) $request->user()->id,
                    'sms',
                );
            } catch (\RuntimeException $limit) {
                return $this->rateLimited($limit);
            }

            if ($policy->customerPhoneOwnershipNeedsDelivery($phone)) {
                $result = addon_published_status('Gateways')
                    ? SmsGateway::send($phone, $otp)
                    : SmsModule::send($phone, $otp);

                // مزود موجود لكنه فشل ليس نجاحاً. نحذف الرمز الذي لم يصل
                // حتى لا يبقى تحدٍ صالح لا يعرفه صاحبه.
                if (!in_array($result, ['success', true, 1], true)) {
                    DB::table('phone_verifications')
                        ->whereIn('phone', \App\Support\Phone::variants($phone))
                        ->delete();

                    return response()->json([
                        'success' => false,
                        'code' => 'OTP_DELIVERY_FAILED',
                        'message' => 'تعذر إرسال رمز التحقق حالياً. حاول مرة أخرى لاحقاً.',
                    ], 502);
                }
            }

            return response()->json([
                'success' => true,
                'code' => 'OTP_SENT',
                'message' => $policy->pilotCustomerPhoneCode() !== null
                    ? 'وضع تجريبي: استخدم رمز التحقق 123456'
                    : 'تم إرسال رمز التحقق',
                'demo_otp' => $policy->mayDiscloseCustomerPhoneOwnership($phone) ? $otp : null,
                'pilot_mode' => $policy->pilotCustomerPhoneCode() !== null,
                'digits' => 6,
            ], 200);
        } catch (\Throwable $e) {
            // رفضُ الميزانية ليس عطلاً في الإرسال: يُقال سببه ولا يُخفى في 503.
            if ($e instanceof \RuntimeException && preg_match('/^(RESEND_TOO_SOON|OTP_TEMPORARY_BLOCK|OTP_DAILY_LIMIT_EXCEEDED):/', $e->getMessage())) {
                return $this->rateLimited($e);
            }

            return response()->json([
                'success' => false,
                'code' => 'OTP_DELIVERY_FAILED',
                'message' => 'تعذر إرسال رمز التحقق حالياً. حاول مرة أخرى لاحقاً.',
            ], 503);
        }
    }

    /** ردٌّ موحّدٌ لرفض الميزانية بالشكل الذي يفهمه التطبيق. */
    private function rateLimited(\RuntimeException $e): JsonResponse
    {
        $message = $e->getMessage();
        $seconds = (int) substr($message, (int) strpos($message, ':') + 1);
        $code = str_starts_with($message, 'OTP_DAILY_LIMIT_EXCEEDED')
            ? 'OTP_DAILY_LIMIT_EXCEEDED'
            : (str_starts_with($message, 'OTP_TEMPORARY_BLOCK') ? 'OTP_TEMPORARY_BLOCK' : 'otp_block_time');

        return response()->json([
            'success' => false,
            'code' => $code,
            'retry_after' => max(1, $seconds),
            'errors' => [[
                'code' => 'otp_block_time',
                'message' => 'تجاوزت عدد المحاولات. حاول بعد ' . Helpers::timeHumanReadableFormat(max(1, $seconds)),
            ]],
        ], 429);
    }

    /**
     * نجاح OTP = إثبات ملكية الهاتف فقط.
     * لا يرفع حالة العميل إلى «موثق جزئيا» وحده؛ اعتماد السكن التشغيلي
     * هو الذي يكمل الانتقال من «غير موثق» إلى «موثق جزئيا».
     */
    public function verifyOtp(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['otp' => 'required|digits:6']);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::error_processor($validator)], 403);
        }

        $phone = $request->user()->phone;
        $maxHits = (int) (Helpers::get_business_settings('maximum_otp_hit') ?? 5);
        $blockSeconds = (int) (Helpers::get_business_settings('temporary_block_time') ?? 600);
        $lifetime = (int) config('amial.otp.lifetime_seconds', 600);

        $row = $this->phoneVerification
            ->whereIn('phone', \App\Support\Phone::variants($phone))->first();

        if (!$row) {
            return response()->json(['errors' => [[
                'code' => 'otp', 'message' => 'لم يُطلب رمزُ تحقّقٍ لهذا الرقم'
            ]]], 404);
        }

        if ($row->is_temp_blocked && $row->temp_block_time
            && Carbon::parse($row->temp_block_time)->diffInSeconds() < $blockSeconds) {
            $left = $blockSeconds - Carbon::parse($row->temp_block_time)->diffInSeconds();
            return response()->json(['errors' => [[
                'code' => 'otp_block_time',
                'message' => 'تجاوزت عدد المحاولات. حاول بعد ' . Helpers::timeHumanReadableFormat($left)
            ]]], 403);
        }

        if ($row->is_temp_blocked) {
            $row->update(['otp_hit_count' => 0, 'is_temp_blocked' => 0, 'temp_block_time' => null]);
            $row->refresh();
        }

        if ($row->created_at && Carbon::parse($row->created_at)->diffInSeconds() > $lifetime) {
            $row->delete();
            return response()->json(['errors' => [[
                'code' => 'otp_expired', 'message' => 'انتهت صلاحية الرمز — اطلب رمزاً جديداً'
            ]]], 410);
        }

        if (app(\App\Services\Otp\PhoneVerificationCode::class)->matches($row, (string) $request['otp'])) {
            $user = $request->user();

            DB::transaction(function () use ($row, $user) {
                $account = \App\Models\User::query()->lockForUpdate()->findOrFail($user->id);
                $account->is_phone_verified = 1;
                // إثبات ملكية الهاتف خطوة مستقلة؛ لا يمنح الفئة الأولى
                // حتى يعتمد المراجع إثبات السكن التشغيلي.
                $account->save();
                $row->delete();

                // إغلاقُ الصفّ المركزي أيضاً: رمزٌ واحدٌ لا يُستهلك مرّتين
                // ولو وصل الطلب مرّتين متزامنتين.
                app(\App\Services\Otp\PhoneVerificationCode::class)->consume((string) $account->phone);

                app(\App\Services\AuditService::class)->record([
                    'actor_type' => 'customer',
                    'actor_user_id' => (int) $account->id,
                    'subject_type' => 'user',
                    'subject_id' => (string) $account->id,
                    'action' => 'PHONE_OWNERSHIP_VERIFIED',
                    'decision_code' => 'PHONE_OTP_VERIFIED',
                    'severity' => 'info',
                    'context' => [
                        'phone_verified' => true,
                        'verification_state' => 'customer_unverified_until_residence',
                    ],
                ]);
            });

            return response()->json([
                'message' => 'تم التحقّق من ملكية رقم الهاتف',
                'is_phone_verified' => true,
                'kyc_tier' => (int) ($request->user()->fresh()->kyc_tier ?? 0),
                'verification_label' => 'عميل غير موثق',
                'next_step' => 'verify_residence',
            ], 200);
        }

        $hits = (int) $row->otp_hit_count + 1;
        if ($hits >= $maxHits) {
            $row->update([
                'otp_hit_count' => $hits,
                'is_temp_blocked' => 1,
                'temp_block_time' => now(),
            ]);
            return response()->json(['errors' => [[
                'code' => 'otp_block_time',
                'message' => 'تجاوزت عدد المحاولات. حاول بعد ' . Helpers::timeHumanReadableFormat($blockSeconds)
            ]]], 403);
        }

        $row->update(['otp_hit_count' => $hits]);
        return response()->json(['errors' => [[
            'code' => 'otp', 'message' => 'الرمز غير صحيح — بقيت ' . ($maxHits - $hits) . ' محاولة'
        ]]], 404);
    }
}
