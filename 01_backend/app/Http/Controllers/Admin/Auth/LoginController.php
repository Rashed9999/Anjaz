<?php

namespace App\Http\Controllers\Admin\Auth;

use App\CentralLogics\Helpers;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PlatformLoginPinService;
use App\Services\TwoFactorAuthService;
use Illuminate\Support\Facades\DB;
use App\Support\Phone;
use Gregwar\Captcha\CaptchaBuilder;
use Gregwar\Captcha\PhraseBuilder;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Session;

class LoginController extends Controller
{
    public function __construct(
        private readonly PlatformLoginPinService $loginPins,
        private readonly TwoFactorAuthService $twoFactor,
    ) {
        $this->middleware('guest:user', ['except' => ['logout']]);
    }

    /**
     * مسار CAPTCHA القديم يبقى مؤقتاً حتى لا نكسر روابط قديمة، لكنه لم يعد
     * جزءاً من عقد دخول الإدارة. الدخول الجديد: هاتف + كلمة مرور + PIN،
     * ومع حسابات 2FA يمكن إدخال رمز Google Authenticator في الشاشة نفسها.
     */
    public function captcha($tmp)
    {
        $phrase = new PhraseBuilder;
        $code = $phrase->build(4);
        $builder = new CaptchaBuilder($code, $phrase);
        $builder->setBackgroundColor(220, 210, 230);
        $builder->setMaxAngle(25);
        $builder->setMaxBehindLines(0);
        $builder->setMaxFrontLines(0);
        $builder->build($width = 100, $height = 40);

        $phrase = $builder->getPhrase();

        if (Session::has('default_captcha_code')) {
            Session::forget('default_captcha_code');
        }
        Session::put('default_captcha_code', $phrase);

        $headers = [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => 'Sat, 26 Jul 1997 05:00:00 GMT',
        ];

        ob_start();
        $builder->output();
        $imageData = ob_get_clean();

        return Response::make($imageData, 200, $headers);
    }

    public function login(): View
    {
        return view('admin-views.auth.login');
    }

    public function submit(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'phone' => 'required|string|min:5|max:20',
            'password' => 'required|string|min:8',
            'login_pin' => ['required', 'regex:/^\d{4}$/'],
            // اختياري في النموذج لأن بعض الموظفين لم يفعّلوا 2FA؛ يصبح
            // إلزامياً منطقياً بعد معرفة الحساب وأنه مفعّل ومؤكّد.
            'two_factor_code' => 'nullable|string|min:6|max:20',
        ], [
            'login_pin.required' => 'أدخل رمز PIN الخاص بحسابك الوظيفي.',
            'login_pin.regex' => 'رمز PIN يجب أن يتكون من 4 أرقام.',
            'two_factor_code.min' => 'رمز المصادقة الثنائية غير مكتمل.',
            'two_factor_code.max' => 'رمز المصادقة الثنائية غير صالح.',
        ]);

        $phone = Helpers::filter_phone($data['phone']);
        $rateKey = 'admin-login:' . hash('sha256', $request->ip() . '|' . $phone);

        // CAPTCHA أزيل من عقد الدخول، لذلك حماية التخمين يجب ألا تختفي معه.
        // الحد على الهاتف + IP، ويضاف إليه قفل PIN على الحساب نفسه في الخدمة.
        if (RateLimiter::tooManyAttempts($rateKey, PlatformLoginPinService::MAX_ATTEMPTS)) {
            $seconds = max(1, RateLimiter::availableIn($rateKey));
            return back()->withInput($request->only('phone', 'remember'))
                ->withErrors(['تم إيقاف محاولات الدخول مؤقتاً. أعد المحاولة بعد ' . $seconds . ' ثانية.']);
        }

        $admin = User::query()
            ->where('type', ADMIN_TYPE)
            ->whereIn('phone', Phone::variants($phone))
            ->first();

        if (! $admin || ! Hash::check($data['password'], (string) $admin->password)) {
            RateLimiter::hit($rateKey, PlatformLoginPinService::LOCK_MINUTES * 60);
            return back()->withInput($request->only('phone', 'remember'))
                ->withErrors(['بيانات الدخول غير صحيحة.']);
        }

        if (! (bool) $admin->is_active) {
            return back()->withInput($request->only('phone', 'remember'))
                ->withErrors(['تم تعطيل حساب الموظف. راجع مدير المنصّة.']);
        }

        $pinResult = $this->loginPins->verify($admin, $data['login_pin']);
        if (! $pinResult['ok']) {
            if ($pinResult['reason'] === 'not_configured') {
                return back()->withInput($request->only('phone', 'remember'))
                    ->withErrors(['لم يُصدر PIN لهذا الحساب بعد. اطلب من مدير المنصّة إعادة تعيين رمز الدخول وإرساله إلى بريدك.']);
            }

            RateLimiter::hit($rateKey, PlatformLoginPinService::LOCK_MINUTES * 60);

            if ($pinResult['reason'] === 'locked') {
                $seconds = max(1, (int) ($pinResult['retry_after'] ?? PlatformLoginPinService::LOCK_MINUTES * 60));
                return back()->withInput($request->only('phone', 'remember'))
                    ->withErrors(['تم قفل رمز PIN مؤقتاً بعد محاولات غير صحيحة. أعد المحاولة بعد ' . $seconds . ' ثانية.']);
            }

            return back()->withInput($request->only('phone', 'remember'))
                ->withErrors(['رمز PIN غير صحيح.']);
        }

        RateLimiter::clear($rateKey);

        // AMIAL-2FA-INLINE-001 — لا نكتفي بكون Google Authenticator مربوطاً؛
        // يجب أن يوجد موضعٌ فعلي لإدخال الرمز المتغيّر عند الدخول.
        // إذا أدخله المستخدم هنا نتحقق منه فوراً. وإذا تركه فارغاً لحساب
        // مفعّل، نبقي شاشة التحدي القديمة كمسار احتياطي ومتوافق مع الروابط.
        if ($admin->two_factor_enabled && $admin->two_factor_confirmed_at) {
            $code = trim((string) ($data['two_factor_code'] ?? ''));

            if ($code !== '') {
                try {
                    if (! $this->twoFactor->verify($admin, $code)) {
                        return back()->withInput($request->only('phone', 'remember'))
                            ->withErrors(['two_factor_code' => 'رمز Google Authenticator أو رمز الاسترداد غير صحيح.']);
                    }
                } catch (\RuntimeException $e) {
                    return back()->withInput($request->only('phone', 'remember'))
                        ->withErrors(['two_factor_code' => $e->getMessage()]);
                }
            } else {
                $request->session()->put('amial.2fa.pending_user', $admin->id);
                $request->session()->put('amial.2fa.remember', (bool) $request->boolean('remember'));

                return redirect()->route('admin.auth.two-factor');
            }
        }

        // AMIAL-ADMIN-NO-REMEMBER-001 — لا «تذكّرني» للإدارة: كوكي التذكّر تُبقي اللوحة (أموال وهويّات) مفتوحةً لسنوات على هاتفٍ
        // قد يضيع أو يُستعار. الجلسةُ العاديةُ فقط، وتنتهي بالخمول (AdminMiddleware).
        auth('user')->login($admin, false);
        $request->session()->regenerate();

        return redirect()->route('admin.dashboard');
    }

    /**
     * Recover the configured platform owner's admin PIN before login.
     * Requires the owner's existing password and a fresh 2FA code; it never
     * sends the PIN to another employee and never creates an authenticated session.
     */
    public function recoverOwnerPin(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'recovery_phone' => 'required|string|min:5|max:20',
            'recovery_password' => 'required|string|min:8|max:255',
            'recovery_code' => ['required', 'regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
            'new_login_pin' => ['required', 'regex:/^\\d{4}$/', 'confirmed'],
        ], [
            'recovery_code.regex' => 'أدخل رمز Google Authenticator من 6 أرقام أو رمز استرداد صالحاً.',
            'new_login_pin.regex' => 'PIN الجديد يجب أن يتكون من 4 أرقام.',
            'new_login_pin.confirmed' => 'تأكيد PIN الجديد غير مطابق.',
        ]);

        $phone = Helpers::filter_phone($data['recovery_phone']);
        $rateKey = 'owner-pin-recovery:' . hash('sha256', $request->ip() . '|' . $phone);
        if (RateLimiter::tooManyAttempts($rateKey, PlatformLoginPinService::MAX_ATTEMPTS)) {
            $seconds = max(1, RateLimiter::availableIn($rateKey));
            return back()->withErrors([
                'owner_recovery' => 'تم إيقاف محاولات الاستعادة مؤقتاً. أعد المحاولة بعد ' . $seconds . ' ثانية.',
            ]);
        }

        $owner = User::query()
            ->where('type', ADMIN_TYPE)
            ->whereIn('phone', Phone::variants($phone))
            ->first();

        // Use one response for unknown, inactive, non-owner and wrong-password
        // accounts so this public endpoint cannot enumerate the owner identity.
        if (! $owner || ! $owner->isPlatformOwner()
            || ! Hash::check($data['recovery_password'], (string) $owner->password)) {
            RateLimiter::hit($rateKey, PlatformLoginPinService::LOCK_MINUTES * 60);
            return back()->withErrors(['owner_recovery' => 'تعذّر التحقق من بيانات استعادة المالك.']);
        }

        // Do not compare against the current PIN until after 2FA has passed;
        // otherwise the public endpoint could become a PIN-guessing oracle.
        $reason = 'استعادة رمز PIN للمالك بعد نسيانه والتحقق من كلمة المرور والمصادقة الثنائية';
        try {
            DB::transaction(function () use ($owner, $data, $reason): void {
                $locked = User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
                if (! $locked->isPlatformOwner()
                    || ! Hash::check($data['recovery_password'], (string) $locked->password)) {
                    throw new \DomainException('OWNER_FORBIDDEN');
                }

                // Verify inside the same transaction so a one-time recovery
                // code is not consumed if the PIN update or audit insert rolls back.
                $fingerprint = app(\App\Services\OwnerDirectiveService::class)->verify(
                    $locked, 'platform.staff.manage', $data['recovery_code'], $reason
                );
                app(\App\Services\OwnerDirectiveService::class)->assertCurrent(
                    $locked, 'platform.staff.manage', $fingerprint
                );

                $pinRow = DB::table('platform_login_pins')
                    ->where('user_id', $locked->id)
                    ->lockForUpdate()
                    ->first();
                $existingHash = $pinRow?->pin_hash;
                if ($existingHash && Hash::check($data['new_login_pin'], (string) $existingHash)) {
                    throw new \DomainException('PIN_UNCHANGED');
                }

                $this->loginPins->issue(
                    $locked,
                    $data['new_login_pin'],
                    (int) $locked->id,
                    'owner_self_recovery',
                    mustChange: false,
                    deliveryStatus: 'not_required',
                );

                // A lost PIN may coincide with a lost device. Revoke any
                // existing database-backed admin sessions for this owner.
                $sessionsRevoked = false;
                if (config('session.driver') === 'database'
                    && DB::getSchemaBuilder()->hasTable('sessions')) {
                    DB::table('sessions')->where('user_id', $locked->id)->delete();
                    $sessionsRevoked = true;
                }

                app(\App\Services\AuditService::class)->recordCritical([
                    'actor_type' => 'admin',
                    'actor_user_id' => $locked->id,
                    'subject_type' => 'operator',
                    'subject_id' => (string) $locked->id,
                    'action' => 'PLATFORM_OWNER_LOGIN_PIN_RECOVERED',
                    'decision_code' => 'PIN_RECOVERED',
                    'reason' => $reason,
                    'severity' => 'critical',
                    'context' => [
                        'self_service' => true,
                        'password_reauthenticated' => true,
                        'two_factor_verified' => true,
                        'pin_disclosed' => false,
                        'session_created' => false,
                        'existing_sessions_revoked' => $sessionsRevoked,
                    ],
                ]);
            }, 3);
        } catch (\DomainException $e) {
            if ($e->getMessage() === 'PIN_UNCHANGED') {
                return back()->withErrors(['new_login_pin' => 'اختر PIN مختلفاً عن الرمز الحالي.']);
            }
            RateLimiter::hit($rateKey, PlatformLoginPinService::LOCK_MINUTES * 60);
            return back()->withErrors(['owner_recovery' => 'تعذّر التحقق من بيانات استعادة المالك أو انتهت صلاحية رمز المصادقة.']);
        }

        RateLimiter::clear($rateKey);
        RateLimiter::clear('admin-login:' . hash('sha256', $request->ip() . '|' . $phone));

        return redirect()->route('admin.auth.login')
            ->with('success', 'تم استعادة PIN المالك. سجّل الدخول باستخدام الرمز الجديد.');
    }

    public function logout(Request $request): RedirectResponse
    {
        auth()->guard('user')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.auth.login');
    }
}
