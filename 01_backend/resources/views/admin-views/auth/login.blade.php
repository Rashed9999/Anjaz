<!doctype html>
{{-- AMIAL-PLATFORM-LOGIN-PIN-001 · AMIAL-2FA-INLINE-001
     دخول الإدارة: هاتف + كلمة مرور + PIN وظيفي، ومع الحسابات المفعّلة
     يوجد موضع صريح لرمز Google Authenticator المتغيّر. --}}
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#021F5C">
    <title>دخول الإدارة — {{ Helpers::get_business_settings('business_name') ?? 'أميال باي' }}</title>
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.rtl.min.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/css/amial-tokens.css') }}" rel="stylesheet">
    <style>
        * { box-sizing:border-box; }
        body { min-height:100vh; margin:0; background:var(--amial-background); color:var(--amial-text); font-family:var(--amial-font); }
        .admin-auth { min-height:100vh; display:grid; grid-template-columns:minmax(0,1.08fr) minmax(390px,.92fr); }
        .admin-brand { position:relative; overflow:hidden; padding:clamp(2rem,6vw,6rem); display:flex; flex-direction:column; justify-content:space-between; color:#fff; background:linear-gradient(135deg,var(--amial-primary-dark),var(--amial-primary)); }
        .admin-brand::before,.admin-brand::after { content:""; position:absolute; border:1px solid rgba(255,255,255,.14); border-radius:50%; pointer-events:none; }
        .admin-brand::before { width:33rem; height:33rem; top:-16rem; left:-12rem; }
        .admin-brand::after { width:23rem; height:23rem; bottom:-12rem; right:-9rem; background:rgba(255,255,255,.04); }
        .brand-content,.brand-footer { position:relative; z-index:1; max-width:34rem; }
        .brand-logo { display:inline-flex; align-items:center; gap:.8rem; color:#fff; text-decoration:none; width:max-content; }
        .brand-logo img { width:48px; height:48px; object-fit:contain; border-radius:14px; background:#fff; padding:5px; }
        .brand-logo strong { font-size:1.1rem; }.brand-logo small { display:block; opacity:.72; letter-spacing:.08em; font-size:.68rem; }
        .eyebrow { display:inline-flex; align-items:center; width:max-content; margin:clamp(3rem,10vh,9rem) 0 1rem; padding:.4rem .7rem; border:1px solid rgba(255,255,255,.25); border-radius:999px; font-size:.8rem; font-weight:600; background:rgba(255,255,255,.08); }
        .admin-brand h1 { font-size:clamp(2rem,3.8vw,3.6rem); line-height:1.3; margin:0 0 1rem; font-weight:700; }
        .admin-brand p { max-width:30rem; margin:0; color:rgba(255,255,255,.78); line-height:1.9; }
        .brand-points { display:grid; gap:.75rem; margin-top:2rem; font-size:.92rem; color:rgba(255,255,255,.88); }
        .brand-points span { display:flex; align-items:center; gap:.55rem; }.brand-points i { width:1.35rem; height:1.35rem; display:grid; place-items:center; border-radius:50%; background:rgba(254,202,30,.22); color:var(--amial-yellow); font-style:normal; }
        .brand-footer { color:rgba(255,255,255,.58); font-size:.78rem; }
        .admin-form-side { min-width:0; display:grid; place-items:center; padding:clamp(1.25rem,5vw,4rem); }
        .admin-form-wrap { width:min(100%,29rem); }
        .back-link { display:inline-flex; align-items:center; gap:.4rem; margin-bottom:2rem; color:var(--amial-text-secondary); text-decoration:none; font-size:.88rem; }.back-link:hover { color:var(--amial-primary); }
        .admin-form-wrap h2 { margin:0; font-size:1.65rem; font-weight:700; }.admin-form-wrap>p { color:var(--amial-text-secondary); line-height:1.75; margin:.55rem 0 1.75rem; }
        .auth-card { padding:clamp(1.25rem,3vw,2rem); border:1px solid var(--amial-border); border-radius:1.25rem; background:var(--amial-surface); box-shadow:0 18px 45px rgba(5,51,145,.10); }
        .form-label { margin-bottom:.45rem; font-weight:600; font-size:.9rem; }.form-control { min-height:3rem; border-color:var(--amial-border); border-radius:.7rem; }.form-control:focus { border-color:var(--amial-primary-light); box-shadow:0 0 0 .22rem rgba(29,79,184,.15); }
        .pin-control { text-align:center; direction:ltr; letter-spacing:.75rem; padding-left:1.2rem; font-size:1.15rem; font-weight:800; font-variant-numeric:tabular-nums; }
        .totp-control { text-align:center; direction:ltr; letter-spacing:.38rem; font-size:1.08rem; font-weight:800; font-variant-numeric:tabular-nums; }
        .pin-help,.totp-help { margin-top:.4rem; color:var(--amial-text-secondary); font-size:.76rem; line-height:1.6; }
        .totp-box { padding:.8rem; border:1px dashed var(--amial-border); border-radius:.8rem; background:#f8faff; }
        .totp-label-row { display:flex; align-items:center; justify-content:space-between; gap:.7rem; }.optional-badge { padding:.2rem .45rem; border-radius:999px; background:#eaf1ff; color:var(--amial-primary); font-size:.68rem; font-weight:700; }
        .remember-row { display:flex; align-items:center; justify-content:space-between; gap:1rem; color:var(--amial-text-secondary); font-size:.86rem; }.form-check-input:checked { background-color:var(--amial-primary); border-color:var(--amial-primary); }
        .login-submit { min-height:3.15rem; border:0; border-radius:.75rem; font-weight:700; background:var(--amial-primary); box-shadow:0 8px 18px rgba(5,51,145,.22); }.login-submit:hover,.login-submit:focus { background:var(--amial-primary-dark); }.login-submit[aria-busy="true"] { opacity:.8; cursor:wait; }
        .security-note { display:flex; gap:.65rem; margin:1.2rem 0 0; padding:.8rem .9rem; border-radius:.75rem; background:#f4f7ff; color:var(--amial-text-secondary); font-size:.78rem; line-height:1.65; }.security-note b { color:var(--amial-primary); }
        .auth-error { border:0; border-right:3px solid var(--amial-danger); border-radius:.7rem; font-size:.88rem; }
        @media (max-width:900px) { .admin-auth { grid-template-columns:1fr; }.admin-brand { min-height:auto; padding:1.5rem; }.eyebrow,.brand-points,.brand-footer,.admin-brand p { display:none; }.admin-brand h1 { font-size:1.3rem; margin:1rem 0 0; }.admin-form-side { align-items:start; padding:1.5rem 1rem 2.5rem; }.back-link { margin-bottom:1.5rem; } }
    </style>
</head>
<body>
<main class="admin-auth">
    <section class="admin-brand" aria-label="هوية أميال باي">
        <div class="brand-content">
            <a class="brand-logo" href="{{ url('/') }}" aria-label="العودة إلى موقع أميال باي">
                <img src="{{ asset('branding/logo.png') }}" alt="شعار أميال باي">
                <span><strong>{{ Helpers::get_business_settings('business_name') ?? 'أميال باي' }}</strong><small>AMIAL PAY</small></span>
            </a>
            <div class="eyebrow">بوابة داخلية محمية</div>
            <h1>إدارة المنصة تبدأ بدخولٍ آمن.</h1>
            <p>بوابة موظفي أميال باي تعتمد رقم الهاتف وكلمة المرور وPIN الموظف، ويمكن للحساب الذي فعّل المصادقة الثنائية إدخال رمز Google Authenticator المتغيّر من الشاشة نفسها.</p>
            <div class="brand-points" aria-label="خصائص الحماية">
                <span><i>✓</i>هاتف + كلمة مرور + PIN موظف من 4 أرقام</span>
                <span><i>✓</i>Google Authenticator للحسابات التي فعّلته</span>
                <span><i>✓</i>قفل تلقائي لمحاولات PIN و2FA المتكررة</span>
            </div>
        </div>
        <div class="brand-footer">أميال باي · بوابة موظفين داخلية</div>
    </section>

    <section class="admin-form-side" aria-labelledby="admin-login-title">
        <div class="admin-form-wrap">
            <a class="back-link" href="{{ url('/') }}">← العودة إلى الموقع</a>
            <h2 id="admin-login-title">تسجيل دخول الإدارة</h2>
            <p>أدخل بيانات حسابك. إذا فعّلت المصادقة الثنائية فأدخل أيضاً الرمز المتغيّر الظاهر في تطبيق Google Authenticator.</p>
            <div class="auth-card" data-testid="login-card">
                @if(session('success'))
                    <div class="alert alert-success py-2 mb-3" role="status" data-testid="login-success">{{ session('success') }}</div>
                @endif
                @if($errors->any())
                    <div class="alert alert-danger auth-error py-2 mb-3" role="alert" data-testid="login-error">{{ $errors->first() }}</div>
                @endif

                <form method="POST" action="{{ route('admin.auth.login') }}" data-testid="login-form" id="admin-login-form">
                    @csrf

                    <div class="mb-3">
                        <label class="form-label" for="login-phone">رقم الهاتف</label>
                        <input id="login-phone" type="tel" name="phone" class="form-control"
                               data-testid="login-phone" value="{{ old('phone') }}" inputmode="tel"
                               autocomplete="username" placeholder="9677xxxxxxxx" required autofocus>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="login-password">كلمة المرور</label>
                        <input id="login-password" type="password" name="password" class="form-control"
                               data-testid="login-password" autocomplete="current-password" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="login-pin">رمز PIN الوظيفي</label>
                        <input id="login-pin" type="password" name="login_pin"
                               class="form-control pin-control" data-testid="login-pin"
                               inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4"
                               autocomplete="off" placeholder="••••" required>
                        <div class="pin-help">
                            الرمز ثابت من 4 أرقام لحساب الموظف. الموظف الجديد يستلمه على بريده، وإذا نسيه يعيد مدير المنصة إصداره؛ والمالك يستخدم مسار الاستعادة أدناه.
                        </div>
                    </div>

                    <div class="mb-3 totp-box">
                        <div class="totp-label-row mb-2">
                            <label class="form-label mb-0" for="login-two-factor">رمز Google Authenticator</label>
                            <span class="optional-badge">للحسابات المفعّلة فقط</span>
                        </div>
                        <input id="login-two-factor" type="text" name="two_factor_code"
                               class="form-control totp-control" data-testid="login-two-factor"
                               inputmode="text" autocomplete="one-time-code" minlength="6" maxlength="20"
                               placeholder="123456 أو رمز الاسترداد">
                        <div class="totp-help">
                            استخدم رمزاً من 6 أرقام أو رمز استرداد صالحاً من تطبيق المصادقة. هذا الحقل مطلوب لاستعادة PIN المالك.
                        </div>
                    </div>

                    {{-- لا «تذكرني» للإدارة (AMIAL-ADMIN-NO-REMEMBER-001): الجلسة تنتهي بالخمول. --}}
                    <p class="small text-muted mb-4">تنتهي جلسة لوحة الإدارة تلقائياً بعد فترة خمول.</p>

                    <button type="submit" class="btn btn-primary w-100 login-submit"
                            data-testid="login-submit" id="admin-login-submit">
                        <span>دخول آمن</span>
                        <span class="spinner-border spinner-border-sm ms-2 d-none" aria-hidden="true"></span>
                    </button>
                </form>

                <div class="security-note">
                    <span aria-hidden="true">🛡️</span>
                    <span><b>تنبيه أمني:</b> PIN الوظيفي يختلف عن رمز Google Authenticator. الأول ثابت لحساب الموظف، والثاني متغيّر ويُطلب فقط للحساب الذي فعّل المصادقة الثنائية.</span>
                </div>

                <details class="mt-3" data-testid="owner-pin-recovery">
                    <summary class="fw-semibold text-primary" style="cursor:pointer">نسيت PIN المالك؟ استعده بنفسك</summary>
                    <p class="small text-muted mt-2 mb-3">
                        هذا المسار مخصص لحساب المالك المهيّأ فقط. يتطلب كلمة المرور ورمز المصادقة الثنائية.
                        لا يرسل PIN إلى موظف آخر ولا يفتح جلسة دخول؛ سجّل الدخول بعد الاستعادة.
                    </p>
                    <form method="POST" action="{{ route('admin.auth.owner-pin-recovery') }}" data-testid="owner-pin-recovery-form">
                        @csrf
                        <div class="mb-2">
                            <label class="form-label" for="owner-recovery-phone">رقم هاتف المالك</label>
                            <input id="owner-recovery-phone" type="tel" name="recovery_phone" class="form-control"
                                   value="{{ old('recovery_phone') }}" inputmode="tel" autocomplete="username" required>
                        </div>
                        <div class="mb-2">
                            <label class="form-label" for="owner-recovery-password">كلمة مرور المالك</label>
                            <input id="owner-recovery-password" type="password" name="recovery_password" class="form-control"
                                   autocomplete="current-password" required>
                        </div>
                        <div class="mb-2">
                            <label class="form-label" for="owner-recovery-code">رمز Google Authenticator أو رمز استرداد</label>
                            <input id="owner-recovery-code" type="text" name="recovery_code" class="form-control totp-control"
                                   inputmode="text" pattern="([0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})" minlength="6" maxlength="9"
                                   autocomplete="one-time-code" required>
                        </div>
                        <div class="mb-2">
                            <label class="form-label" for="owner-new-pin">PIN الجديد</label>
                            <input id="owner-new-pin" type="password" name="new_login_pin" class="form-control pin-control"
                                   inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4"
                                   autocomplete="new-password" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="owner-new-pin-confirm">تأكيد PIN الجديد</label>
                            <input id="owner-new-pin-confirm" type="password" name="new_login_pin_confirmation" class="form-control pin-control"
                                   inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4"
                                   autocomplete="new-password" required>
                        </div>
                        <button type="submit" class="btn btn-outline-primary w-100">استعادة PIN المالك</button>
                    </form>
                </details>
            </div>
        </div>
    </section>
</main>
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
    (() => {
        const form = document.getElementById('admin-login-form');
        const submit = document.getElementById('admin-login-submit');
        const pin = document.getElementById('login-pin');
        const twoFactor = document.getElementById('login-two-factor');

        pin?.addEventListener('input', () => {
            pin.value = pin.value.replace(/\D/g, '').slice(0, 4);
        });

        twoFactor?.addEventListener('input', () => {
            twoFactor.value = twoFactor.value.trimStart().slice(0, 20);
        });

        form?.addEventListener('submit', () => {
            submit.setAttribute('aria-busy', 'true');
            submit.disabled = true;
            submit.querySelector('.spinner-border')?.classList.remove('d-none');
        });
    })();
</script>
</body>
</html>
