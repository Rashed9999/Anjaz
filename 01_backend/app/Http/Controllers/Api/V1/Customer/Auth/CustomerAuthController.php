<?php

namespace App\Http\Controllers\Api\V1\Customer\Auth;

use App\Models\Transaction;
use App\Traits\UploadSizeHelperTrait;
use Exception;
use App\Models\User;
use App\Models\Purpose;
use Carbon\CarbonInterval;
use App\Models\RequestMoney;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use App\Models\LinkedWebsite;
use App\CentralLogics\Helpers;
use Illuminate\Support\Carbon;
use App\Models\BusinessSetting;
use App\Models\WithdrawRequest;
use App\Models\KycDocument;
use App\Services\AccountNumberService;
use App\Services\KycDocumentService;
use App\Support\YemenGovernorates;
use App\Models\TransactionLimit;
use App\CentralLogics\SmsModule;
use App\Models\PhoneVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Modules\Gateways\Traits\SmsGateway;
use Illuminate\Support\Facades\Validator;
use App\Http\Resources\RequestMoneyResource;

class CustomerAuthController extends Controller
{
    use UploadSizeHelperTrait;

    public function __construct(
        private User $user,
        private BusinessSetting $businessSetting,
        private PhoneVerification $phoneVerification,
        private LinkedWebsite $linkedWebsite,
        private RequestMoney $requestMoney,
        private Purpose $purpose,
        public WithdrawRequest $withdrawRequest
    ){}

    public function checkPhone(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|min:5|max:20'
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::error_processor($validator)], 403);
        }

        $customer = $this->user->whereIn('phone', \App\Support\Phone::variants((string) $request['phone']))->first();

        if (isset($customer)) {
            // AMIAL-BANK-GRADE-DLP-003: منع تسريب الاسم الكامل ونوع الحساب (عميل/وكيل) عبر مسار عام غير مصادَق
            return response()->json([
                'message' => 'This phone is already registered',
            ], 403);
        }

        // AMIAL-DEMO-OTP: كان ->first()->value بلا حارس. سجلّ phone_verification
        // غير موجود في قاعدة نظيفة (ولا بذرة تُنشئه)، فيُقرأ من null ويُرمى
        // "Attempt to read property value on null" → 500 → يرى المستخدم
        // «خطأ» عند خطوة الرمز بلا سبب مفهوم.
        if ((int) (Helpers::get_business_settings('phone_verification') ?? 0) === 1) {
            $OTPIntervalTime= Helpers::get_business_settings('otp_resend_time') ?? 60;// seconds
            $OTPVerificationData= DB::table('phone_verifications')->where('phone', $request['phone'])->first();

            if(isset($OTPVerificationData) &&  Carbon::parse($OTPVerificationData->created_at)->DiffInSeconds() < $OTPIntervalTime){
                $time= $OTPIntervalTime - Carbon::parse($OTPVerificationData->created_at)->DiffInSeconds();

                return response()->json([
                    'code' => 'otp',
                    'message' => translate('please_try_again_after_') . Helpers::timeHumanReadableFormat($time)
                ], 200);
            }

            // AMIAL-OTP-SPLIT-001: الرقمُ يحدّد الرمز، لا مفتاحٌ عامّ.
            $policy = app(\App\Services\Otp\OtpPolicy::class);

            // ══════════════════════════════════════════════════════════
            // AMIAL-OTP-DELIVERY-001 — **البابُ الأوّل كان يقول «أُرسل»
            // ولا يُرسل.**
            //
            // أرقامُ العرض قائمةٌ محدَّدة (`isDemo` يطابق آخرَ تسعة أرقام)،
            // فكلُّ رقمٍ حقيقيٍّ خارجَها **يحتاج إرسالاً فعليّاً**. وكان
            // المسارُ يولّد الرمزَ ويخزّنه ثمّ يردّ `otp: active` بـ٢٠٠
            // **بلا أن يسأل: أثمّة قناةٌ تُوصله؟**
            //
            // فمستخدمُ التجربة يُدخل رقمَه، ويرى «أُرسل الرمز»، وينتظر
            // رسالةً لا تصل أبداً. **ولا خطأَ في أيّ سجلّ** — لأنّ لا
            // خطأَ وقع: لم يُطلَب الإرسالُ من أحد.
            //
            // و`deliveryReady()` و`unavailableMessage()` مبنيّتان في
            // `OtpPolicy` **لهذه الحالة بعينها**، وقِيس أنّ لا مُنادِيَ
            // لهما في المشروع كلِّه. أي أنّ الجوابَ كان مكتوباً ولا
            // يُقال. (وهو نمطُ «مبنيٌّ ولا يُوصَل إليه» على البابِ الذي
            // يمرّ به كلُّ عميل.)
            //
            // **وأرقامُ العرض لا تُمَسّ**: قرارُ صاحب المشروع أنّ
            // `AMIAL_DEMO_OTP` يبقى طوال التجربة، وهي لا تحتاج قناةً
            // أصلاً. فالحاجزُ على الحقيقيّ وحدَه.
            // ══════════════════════════════════════════════════════════
            if ($policy->customerPhoneOwnershipNeedsDelivery((string) $request['phone'])
                && ! $policy->deliveryReady()) {
                app(\App\Services\OpsAlertService::class)->note(
                    'otp.delivery.unavailable',
                    'لا قناةَ إيصالٍ لرمز التحقّق — والتسجيلُ مقفلٌ على الأرقام الحقيقيّة',
                    'رقمٌ حقيقيٌّ طلب رمزاً ولا واتساب ولا رسائل قصيرة مفعّلة. '
                        . 'أرقامُ العرض وحدَها تعمل الآن.',
                );

                return response()->json([
                    'code' => 'otp',
                    'message' => $policy->unavailableMessage(),
                ], 503);
            }

            $otp = $policy->customerPhoneOwnershipCode((string) $request['phone']);

            try {
                app(\App\Services\Otp\PhoneVerificationCode::class)->issue(
                    (string) $request['phone'],
                    $otp,
                    \App\Services\Otp\PhoneVerificationCode::PURPOSE_PHONE_OWNERSHIP,
                    null,
                    'sms',
                );
            } catch (\RuntimeException $limit) {
                return $this->otpRateLimited($limit);
            }

            if ($policy->customerPhoneOwnershipNeedsDelivery((string) $request['phone'])) {
                if(addon_published_status('Gateways')){
                    $response = SmsGateway::send($request['phone'],$otp);
                }else{
                    $response = SmsModule::send($request['phone'], $otp);
                }
            } else {
                $response = 'success';
            }

            // Do not claim the OTP was sent when the modem/provider failed.
            // Removing this stale challenge prevents a false resend cooldown.
            if (!in_array($response, ['success', true, 1], true)) {
                DB::table('phone_verifications')
                    ->whereIn('phone', \App\Support\Phone::variants((string) $request['phone']))
                    ->delete();
                return response()->json([
                    'code' => 'OTP_DELIVERY_FAILED',
                    'message' => 'تعذّر إرسال رمز التحقق. حاول لاحقاً.',
                    'otp' => 'inactive',
                ], 502);
            }

            // AMIAL-OTP-SPLIT-001: **الإفصاح لأرقام العرض وحدها.**
            //
            // كان يُفصح عن الرمز لأيّ رقم — فيُلغى التحقّق من أصله: يصير
            // «أثبت أنّك تملك الرقم» «انسخ ما أعطيناك». ولرقمٍ حقيقيّ
            // يبقى `null` مهما كان `AMIAL_DEMO_OTP` مضبوطاً.
            $demoHint = $policy->mayDiscloseCustomerPhoneOwnership((string) $request['phone'])
                ? (string) $otp
                : null;

            return response()->json([
                'message' => 'Number is ready to register',
                'otp' => 'active',
                'demo_otp' => $demoHint,
                'pilot_mode' => $policy->pilotCustomerPhoneCode() !== null,
            ], 200);
        }
        else{
            return response()->json([
                'message' => 'OTP sent failed',
                'otp' => 'inactive'
            ], 200);
        }
    }

    public function resendOTP(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|min:5|max:20|unique:users'
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::error_processor($validator)], 403);
        }

        $phone = $request['phone'];
        try {
            // AMIAL-OTP-SPLIT-001: الرقمُ يحدّد الرمز، لا مفتاحٌ عامّ.
            $policy = app(\App\Services\Otp\OtpPolicy::class);
            if ($policy->customerPhoneOwnershipNeedsDelivery((string) $phone) && ! $policy->deliveryReady()) {
                return response()->json([
                    'code' => 'OTP_DELIVERY_UNAVAILABLE',
                    'message' => $policy->unavailableMessage(),
                ], 503);
            }
            $otp = $policy->customerPhoneOwnershipCode((string) $phone);

            try {
                app(\App\Services\Otp\PhoneVerificationCode::class)->issue(
                    (string) $phone,
                    $otp,
                    \App\Services\Otp\PhoneVerificationCode::PURPOSE_PHONE_OWNERSHIP,
                    null,
                    'sms',
                );
            } catch (\RuntimeException $limit) {
                return $this->otpRateLimited($limit);
            }

            if ($policy->customerPhoneOwnershipNeedsDelivery((string) $phone)) {
                if(addon_published_status('Gateways')){
                    $response = SmsGateway::send($phone,$otp);
                }else{
                    $response = SmsModule::send($phone, $otp);
                }
            } else {
                $response = 'success';
            }

            if (!in_array($response, ['success', true, 1], true)) {
                DB::table('phone_verifications')
                    ->whereIn('phone', \App\Support\Phone::variants((string) $phone))
                    ->delete();
                return response()->json(['message' => 'تعذّر إيصال رمز التحقق', 'otp' => 'inactive'], 502);
            }
            return response()->json([
                'message' => 'OTP sent successfully',
                'otp' => 'active',
                'demo_otp' => $policy->mayDiscloseCustomerPhoneOwnership((string) $phone) ? (string) $otp : null,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'OTP sent failed',
                'otp' => 'inactive'
            ], 503);
        }
    }

    public function verifyPhone(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required',
            'otp' => 'required'
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::error_processor($validator)], 403);
        }

        $maxOTPHit = Helpers::get_business_settings('maximum_otp_hit') ?? 5;
        $maxOTPHitTime = Helpers::get_business_settings('otp_resend_time') ?? 60;// seconds
        $tempBlockTime = Helpers::get_business_settings('temporary_block_time') ?? 600; // seconds

        $verify = app(\App\Services\Otp\PhoneVerificationCode::class)->find((string) $request['phone'], (string) $request['otp']);

        if (isset($verify)) {

            if(isset($verify->temp_block_time ) && Carbon::parse($verify->temp_block_time)->DiffInSeconds() <= $tempBlockTime){
                $time = $tempBlockTime - Carbon::parse($verify->temp_block_time)->DiffInSeconds();

                return response()->json(['errors' => [
                    ['code' => 'otp', 'message' => translate('please_try_again_after_') . Helpers::timeHumanReadableFormat($time)]
                ]], 404);
            }

            // **رمزٌ واحدٌ يُستهلك مرّةً واحدة.** كان الصفّ يبقى بعد النجاح،
            // فيُقبل الرمز نفسه مرّتين — وهذا إعادةُ استخدامٍ صريحة.
            DB::table('phone_verifications')->where('id', $verify->id)->delete();
            app(\App\Services\Otp\PhoneVerificationCode::class)->consume((string) $request['phone']);

            return response()->json([
                'message' => 'OTP verified!',
            ], 200);
        }
        else{
            $verificationData= $this->phoneVerification->where('phone', $request['phone'])->first();

            if(isset($verificationData)){

                if(isset($verificationData->temp_block_time ) && Carbon::parse($verificationData->temp_block_time)->DiffInSeconds() <= $tempBlockTime){
                    $time = $tempBlockTime - Carbon::parse($verificationData->temp_block_time)->DiffInSeconds();

                    return response()->json(['errors' => [
                        ['code' => 'otp', 'message' => translate('please_try_again_after_') . Helpers::timeHumanReadableFormat($time)]
                    ]], 404);
                }

                if($verificationData->is_temp_blocked == 1 && Carbon::parse($verificationData->updated_at)->DiffInSeconds() >= $tempBlockTime){
                    DB::table('phone_verifications')->updateOrInsert(['phone' => $request['phone']],
                        [
                            'otp_hit_count' => 0,
                            'is_temp_blocked' => 0,
                            'temp_block_time' => null,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                }

                if($verificationData->otp_hit_count >= $maxOTPHit &&  Carbon::parse($verificationData->updated_at)->DiffInSeconds() < $maxOTPHitTime &&  $verificationData->is_temp_blocked == 0){

                    DB::table('phone_verifications')->updateOrInsert(['phone' => $request['phone']],
                        [
                            'is_temp_blocked' => 1,
                            'temp_block_time' => now(),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                    $time = $tempBlockTime - Carbon::parse($verificationData->temp_block_time)->DiffInSeconds();

                    return response()->json(['errors' => [
                        ['code' => 'otp', 'message' => translate('Too_many_attempts. please_try_again_after_'). Helpers::timeHumanReadableFormat($time)]
                    ]], 404);
                }
            }
            DB::table('phone_verifications')->updateOrInsert(['phone' => $request['phone']],
                [
                    'otp_hit_count' => DB::raw('otp_hit_count + 1'),
                    'updated_at' => now(),
                    'temp_block_time' => null,
                ]);
        }

        return response()->json(['errors' => [
            ['code' => 'otp', 'message' => 'OTP is not matched!']
        ]], 404);
    }

    public function logout(Request $request): JsonResponse
    {
        if (Auth::check()) {
            Auth::user()->AauthAcessToken()->delete();
            return response()->json(['message' => 'Logout successful'], 200);
        } else {
            return response()->json(['message' => 'Logout failed'], 403);
        }
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $check = $this->validateUploadedFile($request, ['image']);
        if ($check !== true) {
            return $check;
        }

        $validator = Validator::make($request->all(), [
            'f_name' => 'required',
            'l_name' => 'required',
            'gender' => 'required',
            'occupation' => '',
            'image' => 'nullable|image|max:'. $this->maxImageSizeKB .'|mimes:' . implode(',', array_column(IMAGE_EXTENSIONS, 'key')),
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::error_processor($validator)], 403);
        }

        $user = $this->user->find($request->user()->id);
        $user->f_name = $request->f_name;
        $user->l_name = $request->l_name;
        $user->email = $request->email;
        $user->image = $request->has('image') ? Helpers::update('customer/', $user->image, APPLICATION_IMAGE_FORMAT, $request->image) : $user->image;
        $user->gender = $request->gender;
        $user->occupation = $request->occupation;
        $user->save();

        return response()->json(['message' => 'Profile successfully updated'], 200);
    }

    public function verifyPin(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'pin' => 'required|min:4|max:4'
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::error_processor($validator)], 403);
        }
        $user = $request->user();
        $pinService = app(\App\Services\TransactionPinService::class);
        if ($pinService->verify($user, (string) $request->pin)) {
            return response()->json(['message' => 'PIN is correct'], 200);
        }
        $user->refresh();
        if ($user->pin_locked_until !== null && $user->pin_locked_until->isFuture()) {
            $minutes = max(1, (int) ceil(now()->diffInMinutes($user->pin_locked_until, false)));
            return response()->json(['message' => "رمز المعاملات مقفول. حاول بعد {$minutes} دقيقة"], 429);
        }
        return response()->json(['message' => 'PIN is incorrect'], 403);
    }

    public function changePin(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            // AMIAL-PIN-SEPARATION-001: القديم كان محدوداً بأربعة محارف تماماً.
            //
            // الحساب الذي لم يُعيَّن له رمز معاملات قطّ يتحقّق بكلمة مروره
            // (توافق 6cash في pin_check)، وكلمة المرور أطول من أربعة محارف —
            // فكان التحقّق يُرفض قبل أن يبلغ المنطق، ولا سبيل لصاحبه أن
            // يُنشئ رمزاً أصلاً. أي أن الطريق إلى البنية الصحيحة كان مقفلاً
            // على من هو أحوج الناس إليه.
            //
            // القديم اعتمادٌ يُتحقَّق منه لا صيغةٌ تُخزَّن، فلا يُقيَّد بطولها.
            'old_pin' => 'required|string|min:4|max:64',
            'new_pin' => 'required|digits_between:4,6',
            'confirm_pin' => 'required|digits_between:4,6',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::error_processor($validator)], 403);
        }

        if ($request->new_pin != $request->confirm_pin) {
            return response()->json(['message' => 'PIN Mismatch'], 404);
        }

        // ══════════════════════════════════════════════════════════════════
        // AMIAL-PIN-BRUTEFORCE-001 — **بابُ تغيير الرمز كان بلا عدّادٍ ولا
        // قفل.**
        //
        // كان السطر: `Helpers::pin_check($id, $old_pin)` — وهي `Hash::check`
        // مجرَّدة: **لا تعدّ إخفاقاً ولا تقفل**. والمسارُ **بلا
        // `throttle`** أيضاً، بينما جاراه في الملفّ نفسِه عليهما حدّ
        // (`check-otp` ٥/د و`verify-otp` ١٠/د).
        //
        // ورمزُ العمليّات أربعةُ أرقام ⇒ فضاؤه ١٠٠٠٠. فمن ملك جلسةً —
        // هاتفاً غيرَ مقفَل أو رمزاً مسروقاً — يستنفده كلَّه. **ولا سطرَ
        // في أيّ سجلٍّ يقول إنّ أحداً حاول**: `pin_check` لا تكتب شيئاً.
        //
        // والخدمةُ تحمل الحمايةَ منذ كُتبت: `verify()` تعدّ وتقفل وتُدوّن
        // في التدقيق **وفي شاشة «أمان الحساب»**. `changePin()` تناديها
        // وتمنع إعادةَ الرمز نفسِه. **وقِيس أنّ لا مُنادِيَ لها في
        // المشروع كلِّه** — مبنيّةٌ ولا يُوصَل إليها، وأخرجها جردُ ساهر.
        //
        // **والرفضُ يفرّق**: «مقفول لدقائق» غيرُ «الرمز خطأ». ورفضٌ لا
        // يقول متى ينتهي يُنتج محاولةً كلَّ ثانيةٍ ثمّ مكالمةَ دعم.
        // ══════════════════════════════════════════════════════════════════
        // **ورفضُ الصيغة يبقى ٤٠٣ لا ٥٠٠.** `setPin` ترمي
        // `InvalidArgumentException` على رمزٍ سهل التخمين، وكان المسارُ
        // القديم يلتقطها. ونزعُها في الإصلاح أخرج **٥٠٠ في وجه من اختار
        // ١٢٣٤** — رفضٌ سليمٌ يصل المستعملَ عطلاً. (وأمسكه
        // `ChangePinEndpointTest` القائم، لا حارسٌ جديد.)
        try {
            $user = $this->user->find($request->user()->id);
            $pinService = app(\App\Services\TransactionPinService::class);

            // ══════════════════════════════════════════════════════════
            // **ومن لا رمزَ له بعدُ يُعيّن، ولا يُقفَل عليه الطريق.**
            //
            // `verify()` تسقط على حسابٍ بلا `transaction_pin` لأنّ
            // `FALLBACK_DEADLINE` (٢٠٢٦-٠٦-١٥) **انقضى منذ شهرين** —
            // فردُّ هذا الباب كلِّه إليها يمنع صاحبَ الحساب القديم من
            // إنشاء رمزٍ أصلاً. **وهو بعينه العطلُ المكتوبُ في هذا
            // الملفّ قبل أشهر**: «الطريق إلى البنية الصحيحة كان مقفلاً
            // على من هو أحوج الناس إليه».
            //
            // والقفلُ لا يخسر شيئاً بهذا: هدفُه فضاءُ الأربعة أرقام
            // (١٠٠٠٠)، ومن لا رمزَ له يُصادَق بكلمة مروره — وفضاؤها
            // أكبرُ بمراتب. والحدُّ على الباب (٦/د) قائمٌ على الحالتين.
            //
            // **وقاعدةُ التطوير فارغةٌ فلا يُقال «لا حساباتِ قديمة»** —
            // «غير معروف» ليس صفراً.
            // ══════════════════════════════════════════════════════════
            if (empty($user->transaction_pin)) {
                // نافذة fallback إلى password انتهت؛ لا نمر عبر pin_check.
                // أول تعيين PIN يثبت كلمة مرور الدخول مباشرة ثم يخزن PIN
                // منفصلاً. بعد ذلك كل تغيير يعود إلى TransactionPinService.
                if (! \Illuminate\Support\Facades\Hash::check(
                    (string) $request->old_pin,
                    (string) $user->password,
                )) {
                    return response()->json(['message' => 'كلمة المرور الحالية غير صحيحة'], 401);
                }

                $pinService->setPin($user, (string) $request->confirm_pin);

                return response()->json(['message' => 'PIN updated successfully'], 200);
            }

            if (! $pinService->changePin($user, (string) $request->old_pin, (string) $request->confirm_pin)) {
                $user->refresh();

                if ($user->pin_locked_until !== null && $user->pin_locked_until->isFuture()) {
                    $mins = max(1, (int) ceil(now()->diffInMinutes($user->pin_locked_until, false)));

                    return response()->json([
                        'message' => "تم قفل الرمز مؤقّتاً بعد محاولات خاطئة. أعد المحاولة بعد {$mins} دقيقة.",
                    ], 429);
                }

                if ((string) $request->old_pin === (string) $request->confirm_pin) {
                    return response()->json(['message' => 'الرمز الجديد مطابق للقديم'], 422);
                }

                return response()->json(['message' => 'Old PIN is incorrect'], 401);
            }

            return response()->json(['message' => 'PIN updated successfully'], 200);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }
    }


    public function updateFcmToken(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'token' => 'required'
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::error_processor($validator)], 403);
        }

        $user = $this->user->find($request->user()->id);
        if(isset($user)) {
            $cleanToken = trim((string) $request->token);
            if ($cleanToken === '' || $cleanToken === '@') {
                $user->fcm_token = null;
            } else {
                $this->user->where('fcm_token', $cleanToken)
                    ->where('id', '!=', $user->id)
                    ->update(['fcm_token' => null]);
                $user->fcm_token = $cleanToken;
            }
            $user->save();
            return response()->json(['message' => 'FCM token successfully updated'], 200);

        } else {
            return response()->json(['message' => 'User not found'], 404);
        }
    }

    public function getCustomer(Request $request): JsonResponse
    {
        try {
            $customer = $this->user->with('emoney')->customer()->find($request->user()->id);
            // الحسابات القديمة سُجّلت قبل اعتماد رقم الحساب العام. لا نعرض
            // QR قابلاً للتحويل إلى رقم هاتف ولا نترك الاستلام السريع معطلاً؛
            // نمنحها عنوان الاستلام الرسمي نفسه الذي يستخدمه التحويل.
            if (empty($customer->account_number)) {
                app(AccountNumberService::class)->assign($customer);
            }
            $pendingWithdraw = $this->withdrawRequest->where(['user_id' => $customer->id, 'request_status' => 'pending'])->count();

            $data = [];
            $data['name'] = $customer['f_name'] . ' ' . $customer['l_name'];
            $data['phone'] = $customer['phone'];
            $data['type'] = $customer['type'];
            $data['image'] = $customer['image'];
            $qr = Helpers::get_qrcode($data);

            $transactionLimitData = TransactionLimit::where(['user_id' => $request->user()->id])->get();

            $types = [
                'add_money',
                'send_money',
                'cash_out',
                'send_money_request',
                'withdraw_request'
            ];

            $limits = [];

            foreach ($types as $type) {
                $typeData = $transactionLimitData->where('type', $type)->first();

                $currentDay = now()->day;
                $currentMonth = now()->month;
                $currentYear = now()->year;

                if ($typeData) {
                    if ($currentDay !== $typeData['updated_at']->day || $currentMonth !== $typeData['updated_at']->month) {
                        $typeData['todays_count'] = 0;
                        $typeData['todays_amount'] = 0;
                    }

                    if ($currentMonth !== $typeData['updated_at']->month || $currentYear !== $typeData['updated_at']->year) {
                        $typeData['this_months_count'] = 0;
                        $typeData['this_months_amount'] = 0;
                    }

                    $limits["daily_{$type}_count"] = $typeData['todays_count'];
                    $limits["monthly_{$type}_count"] = $typeData['this_months_count'];
                    $limits["daily_{$type}_amount"] = $typeData['todays_amount'];
                    $limits["monthly_{$type}_amount"] = $typeData['this_months_amount'];

                    $typeData->save();

                } else {
                    $limits["daily_{$type}_count"] = 0;
                    $limits["monthly_{$type}_count"] = 0;
                    $limits["daily_{$type}_amount"] = 0;
                    $limits["monthly_{$type}_amount"] = 0;
                }
            }

            $totalWithdrawMoney = Transaction::where('user_id', $customer->id)
                ->where('transaction_type', WITHDRAW)
                ->sum('debit');

            $totalSendMoney = Transaction::where('user_id', $customer->id)
                ->where('transaction_type', SEND_MONEY)
                ->sum('debit');

            $totalCashOut = Transaction::where('user_id', $customer->id)
                ->where('transaction_type', CASH_OUT)
                ->sum('debit');

            return response()->json(
                [
                    'f_name' => $customer->f_name,
                    'l_name' => $customer->l_name,
                    'phone' => $customer->phone,
                    'email' => $customer->email,
                    'image' => $customer->image,
                    'type' => $customer->type,
                    'gender' => $customer->gender,
                    'occupation' => $customer->occupation,
                    'two_factor' => (integer)$customer->two_factor,
                    'fcm_token' => $customer->fcm_token,
                    'balance' => (float)$customer->emoney->current_balance,
                    'pending_balance' => (float)$customer->emoney->pending_balance,
                    'pending_withdraw_count' => $pendingWithdraw,
                    'account_number' => $customer->account_number,
                    'receive_address' => $customer->account_number,
                    'unique_id' => $customer->unique_id,
                    'qr_code' => strval($qr),
                    'is_kyc_verified' => (int)$customer->is_kyc_verified,
                    'transaction_limits' => $limits,
                    'total_withdraw_money_amount'  => $totalWithdrawMoney,
                    'total_send_money_amount'  => $totalSendMoney,
                    'total_cash_out_amount'  => $totalCashOut,
                ]
                , 200);
        } catch (Exception $e) {
            return response()->json([], 200);
        }
    }

    public function getRequestedMoney(Request $request): array
    {
        $limit = $request->has('limit') ? $request->limit : 10;
        $offset = $request->has('offset') ? $request->offset : 1;

        $requestMoney = $this->requestMoney->where('to_user_id', $request->user()->id);

        $requestMoney->when(request('type') == 'pending', function ($q) {
            return $q->where('type', 'pending');
        });
        $requestMoney->when(request('type') == 'approved', function ($q) {
            return $q->where('type', 'approved');
        });
        $requestMoney->when(request('type') == 'denied', function ($q) {
            return $q->where('type', 'denied');
        });

        $requestMoney = RequestMoneyResource::collection($requestMoney->latest()->paginate($limit, ['*'], 'page', $offset));
        return [
            'total_size' => $requestMoney->total(),
            'limit' => $limit,
            'offset' => $offset,
            'requested_money' => $requestMoney->items()
        ];
    }

    public function getOwnRequestedMoney(Request $request): array
    {
        $limit = $request->has('limit') ? $request->limit : 10;
        $offset = $request->has('offset') ? $request->offset : 1;

        $requestMoney = $this->requestMoney->where('from_user_id', $request->user()->id);

        $requestMoney->when(request('type') == 'pending', function ($q) {
            return $q->where('type', 'pending');
        });
        $requestMoney->when(request('type') == 'approved', function ($q) {
            return $q->where('type', 'approved');
        });
        $requestMoney->when(request('type') == 'denied', function ($q) {
            return $q->where('type', 'denied');
        });

        $requestMoney = RequestMoneyResource::collection($requestMoney->latest()->paginate($limit, ['*'], 'page', $offset));
        return [
            'total_size' => $requestMoney->total(),
            'limit' => $limit,
            'offset' => $offset,
            'requested_money' => $requestMoney->items()
        ];
    }

    public function updateTwoFactor(Request $request): JsonResponse
    {
        try {
            $user = $this->user->find($request->user()->id);
            $user->two_factor = !$request->user()->two_factor;
            $user->save();
            return response()->json(['message' => 'Two factor updated'], 200);

        } catch (\Exception $e) {
            return response()->json(['errors' => 'failed'], 403);
        }
    }

    public function getPurpose(Request $request): Collection
    {
        $purposes = $this->purpose->select('title', 'logo', 'color')->get();
        return $purposes;
    }

    public function linkedWebsite(Request $request): Collection
    {
        $linkedWebsites = $this->linkedWebsite->select('name', 'image', 'url')->active()->orderBy("id", "desc")->take(20)->get();
        return $linkedWebsites;
    }

    public function removeAccount(Request $request): JsonResponse
    {
        $customer = $this->user->find($request->user()->id);
        if(isset($customer)) {
            Helpers::file_remover('customer/', $customer->image);
            $customer->delete();
        } else {
            return response()->json(['status_code' => 404, 'message' => translate('Not found')], 200);
        }
        return response()->json(['status_code' => 200, 'message' => translate('Successfully deleted')], 200);
    }

    public function updateKycInformation(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'identification_number' => 'required',
            'identification_type' => 'required|in:passport,driving_licence,nid,trade_license',
            'identification_image' => 'required|array|size:3',
            'identification_image.*' => 'required|file|max:8192|mimetypes:image/jpeg,image/png,image/heic,image/heif,application/pdf',
            // AMIAL-KYC: العنوان + التوقيع الإلكتروني + الإقرار (اختيارية توافقاً
            // مع أي عميل قديم؛ التطبيق الجديد يرسلها ويشترطها في الواجهة).
            'address' => 'sometimes|nullable|string|max:500',
            'residence_governorate' => ['sometimes', 'nullable', 'string',
                \Illuminate\Validation\Rule::in(YemenGovernorates::codes())],
            'signature' => 'sometimes|nullable|string|max:255',
            'declaration_accepted' => 'sometimes',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::error_processor($validator)], 403);
        }

        $user = $this->user->find($request->user()->id);
        if($user->is_kyc_verified == 1) {
            return response()->json(Helpers::response_formatter(DEFAULT_FAIL_200), 200);
        }
        // هذا الطرف هو نموذج التطبيق القديم. لا نسمح له بعد اليوم أن يخزّن
        // صور هوية في المسار القديم غير المشفّر أو أن يترك «رفع KYC» خارج
        // طابور المراجعة الحديث. الصور الثلاث بالترتيب: وجه البطاقة، ظهرها،
        // وصورة حيّة؛ وتظهر كلها في مركز KYC للمراجع.
        try {
            $documents = app(KycDocumentService::class);
            foreach ([
                KycDocument::TYPE_ID_FRONT,
                KycDocument::TYPE_ID_BACK,
                KycDocument::TYPE_SELFIE,
            ] as $index => $type) {
                $documents->uploadAndRead($user, $type, $request->file('identification_image')[$index]);
            }
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $user->identification_number = $request->identification_number;
        $user->identification_type = $request->identification_type;
        // لا نكرر بيانات الهوية في التخزين القديم؛ KycDocumentService يحفظها
        // مشفّرة ويخفي مسارها ولا يفتحها إلا للمراجع المخوّل.
        $user->identification_image = json_encode([], JSON_UNESCAPED_UNICODE);

        // AMIAL-KYC: حفظ العنوان + التوقيع + الإقرار (فقط إن أُرسلت وإن وُجدت الأعمدة)
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'address') && $request->filled('address')) {
            $user->address = $request->address;
        }
        // عنوان النص لا يكفي لإسناد منطقة تشغيلية بصورة حتمية. رمز المحافظة
        // يختاره العميل من قائمة موحّدة، فيستطيع المراجع إكمال التفعيل من
        // دون تخمين أو إعادة اتصال لمجرد معرفة المحافظة.
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'residence_governorate')
            && $request->filled('residence_governorate')) {
            $user->residence_governorate = $request->residence_governorate;
        }
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'kyc_signature') && $request->filled('signature')) {
            $user->kyc_signature = $request->signature;
        }
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'kyc_declaration_accepted')
            && in_array((string) $request->declaration_accepted, ['1', 'true'], true)) {
            $user->kyc_declaration_accepted = true;
            $user->kyc_declared_at = now();
        }

        $user->is_kyc_verified = 0;
        $user->save();

        return response()->json(Helpers::response_formatter(DEFAULT_UPDATE_200), 200);
    }

    /** رفضُ الميزانية المشتركة: يُقال سببه ولا يُحوَّل إلى «تعذّر الإرسال». */
    private function otpRateLimited(\RuntimeException $e): \Illuminate\Http\JsonResponse
    {
        $message = $e->getMessage();
        $seconds = max(1, (int) substr($message, (int) strpos($message, ':') + 1));

        return response()->json([
            'success' => false,
            'code' => 'otp',
            'retry_after' => $seconds,
            'errors' => [[
                'code' => 'otp_block_time',
                'message' => translate('please_try_again_after_') . Helpers::timeHumanReadableFormat($seconds),
            ]],
        ], 429);
    }
}
