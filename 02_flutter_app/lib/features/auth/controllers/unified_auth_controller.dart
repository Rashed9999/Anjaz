import 'dart:async';
import 'package:flutter/foundation.dart';
import 'package:get/get.dart';
import 'package:amial_pay/helper/amial_crash_reporter.dart';
import 'package:amial_pay/features/access/controllers/access_controller.dart';
import 'package:amial_pay/features/amial/controllers/amial_controller.dart';
import 'package:amial_pay/features/amial/screens/terms_acceptance_screen.dart';
import 'package:amial_pay/features/auth/controllers/auth_controller.dart';
import 'package:amial_pay/data/api/api_client.dart';
import 'package:amial_pay/features/auth/screens/role_router.dart';
import 'package:amial_pay/features/auth/screens/account_review_screen.dart';
import 'package:amial_pay/features/shared/widgets/amial_pin_gate.dart';
import 'package:amial_pay/data/api/secure_storage_helper.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:amial_pay/features/auth/controllers/session_guard.dart';

/// AMIAL-UNIFIED-AUTH-001 (v1.5)
class UnifiedAuthRepo {
  final ApiClient apiClient;
  UnifiedAuthRepo({required this.apiClient});

  Future<Response> login(Map<String, dynamic> body) {
    return apiClient.postData('/api/v1/auth/login', body);
  }

  /// تفعيل حسابٍ اعتمده موثّق: بريد + رمز الاعتماد + كلمة مرور + PIN ← حمولة الدخول نفسها.
  Future<Response> activate(Map<String, dynamic> body) {
    return apiClient.postData('/api/v1/auth/activate', body);
  }

  /// إعادة طلب رمز تفعيل الحساب لحسابٍ اعتمده موثّق ولم يُفعّل بعد.
  Future<Response> requestActivationOtp(String email) {
    return apiClient.postData('/api/v1/auth/email-otp/request', {'email': email, 'purpose': 'account_activation', 'channel': 'email'});
  }

  Future<Response> requestPhoneActivationOtp(String phone) {
    return apiClient.postData('/api/v1/auth/activate/phone/request', {'phone': phone});
  }

  Future<Response> verifyOtp(String otpToken, String otpCode) {
    return apiClient.postData('/api/v1/auth/agent/verify-otp', {
      'otp_token': otpToken,
      'otp_code': otpCode,
    });
  }
}

class UnifiedAuthController extends GetxController implements GetxService {
  final UnifiedAuthRepo repo;
  UnifiedAuthController({required this.repo});

  final RxBool isSubmitting = false.obs;
  final RxString lastError = ''.obs;
  final RxString currentRole = ''.obs;
  String? _pendingOtpToken;

  // AMIAL-PROGRESSIVE-KYC-LOGIN-001
  // customer: active_unverified | verified
  // merchant/agent: pending_review | verified | rejected
  final RxString verificationState = 'verified'.obs;
  String _displayName = '';
  String get displayName => _displayName;

  // ===== Customer =====
  Future<bool> loginCustomer({
    required String nationalId,
    required String phone,
    required String password,
  }) async {
    return _execute({
      'role': 'customer',
      'national_id': nationalId,
      'phone': phone,
      'password': password,
    });
  }

  // ===== Merchant =====
  Future<bool> loginMerchant({
    required String merchantNumber,
    required String phone,
    required String password,
    String? employeeCode,
  }) async {
    return _execute({
      'role': 'merchant',
      'merchant_number': merchantNumber,
      'phone': phone,
      'password': password,
      if (employeeCode != null && employeeCode.isNotEmpty) 'employee_code': employeeCode,
    });
  }

  /// POS on an activated device: the server derives the merchant from
  /// X-POS-Device. The employee only supplies their own credentials.
  Future<bool> loginPos({
    required String employeeCode,
    required String password,
  }) async {
    return _execute({
      'role': 'merchant',
      'employee_code': employeeCode,
      'password': password,
    });
  }

  // ===== Admin (بريد + كلمة مرور) =====
  Future<bool> loginAdmin({
    required String email,
    required String password,
  }) async {
    return _execute({
      'role': 'admin',
      'email': email,
      'password': password,
    });
  }

  // ===== Agent Step 1 (returns masked_phone if OTP sent) =====
  Future<String?> loginAgentStep1({
    required String agentNumber,
    required String password,
  }) async {
    try {
      isSubmitting.value = true;
      lastError.value = '';
      final r = await repo.login({
        'role': 'agent',
        'agent_number': agentNumber,
        'password': password,
      });
      if (r.statusCode == 200 && r.body is Map && r.body['code'] == 'OTP_SENT') {
        final meta = r.body['meta'] ?? {};
        _pendingOtpToken = meta['otp_token'];
        return (meta['masked_phone'] ?? '').toString();
      }
      lastError.value = _failureMessage(r, 'فشل تسجيل الدخول');
      return null;
    } catch (e) {
      if (kDebugMode) debugPrint('agent step1: $e');
      lastError.value = 'خطأ في الشبكة';
      return null;
    } finally {
      isSubmitting.value = false;
    }
  }

  // ===== Agent Step 2 =====
  Future<bool> loginAgentStep2(String otpCode) async {
    if (_pendingOtpToken == null) {
      lastError.value = 'انتهت صلاحية الجلسة، أعد الإرسال';
      return false;
    }
    try {
      isSubmitting.value = true;
      lastError.value = '';
      final r = await repo.verifyOtp(_pendingOtpToken!, otpCode);
      if (r.statusCode == 200 && r.body is Map && r.body['success'] == true) {
        final meta = r.body['meta'] ?? {};
        await _saveAuth(meta);
        await _persistLastLogin(meta);
        currentRole.value = (meta['role'] ?? 'agent').toString();
        _pendingOtpToken = null;
        // CRITICAL-001 — حمّل access بعد تسجيل الدخول الناجح
        try { await Get.find<AccessController>().load(); } catch (_) {}
        return true;
      }
      lastError.value = _failureMessage(r, 'رمز غير صحيح');
      return false;
    } catch (e) {
      lastError.value = 'خطأ في الشبكة';
      return false;
    } finally {
      isSubmitting.value = false;
    }
  }

  // ===== Common execute =====
  Future<bool> _execute(Map<String, dynamic> body) async {
    try {
      isSubmitting.value = true;
      lastError.value = '';
      final r = await repo.login(body);
      if (r.statusCode == 200 && r.body is Map && r.body['success'] == true) {
        final meta = r.body['meta'] ?? {};
        await _onLoginSuccess(meta, body);
        return true;
      }
      lastError.value = _failureMessage(r, 'فشل تسجيل الدخول');
      return false;
    } catch (e) {
      if (kDebugMode) debugPrint('login: $e');
      lastError.value = 'خطأ في الشبكة';
      return false;
    } finally {
      isSubmitting.value = false;
    }
  }

  /// ما يلي كلَّ دخولٍ ناجحٍ لأيّ مدخل (دخول عاديّ أو تفعيل حساب): حفظ الجلسة وتذكّر المستخدم وتحميل الصلاحيات.
  Future<void> _onLoginSuccess(Map meta, Map<String, dynamic> body) async {
        await _saveAuth(meta);
        await _persistLastLogin(meta);
        currentRole.value = (meta['role'] ?? '').toString();
        // AMIAL-SESSION-GUARD-001: تصفير الحارس بعد دخول ناجح، وإلا حُسبت
        // مغادرة ما قبل الدخول على الجلسة الجديدة فتُغلق فوراً.
        SessionGuard.instance.reset();
        // AMIAL-VERIFY-GATE: التقط حالة التوثيق واسم المستخدم من الاستجابة
        final user = (meta['user'] is Map) ? meta['user'] as Map : const {};
        verificationState.value =
            (user['verification_state'] ?? 'verified').toString();
        _displayName = (user['name'] ?? '').toString();
        // ══════════════════════════════════════════════════════════════
        // AMIAL-QUICK-RECEIVE-002 — **المخرجُ الواحد يتذكّر، لا كلُّ شاشة.**
        //
        // كانت `rememberLastUser` تُنادى من `_submit` في شاشة الدخول
        // وحدَها. والدخولُ بالبصمة ينجح ويذهب إلى الرئيسيّة **بلا أن
        // يتذكّر** — فبطاقةُ «استلام سريع» في شاشة الدخول تبقى ميّتةً
        // أبداً لمن يدخل ببصمته، وهو المسارُ المتكرّر لا الاستثناء.
        //
        // **وهي القاعدةُ الرابعة بنصّها**: ميزةٌ لها مدخلان تُختبَر من
        // مدخليها. فجُرّب المدخلُ الأوّل ونجح، والمستعمِلُ يسلك الآخر.
        //
        // فنُقل التذكُّرُ إلى **المخرج الواحد** الذي يمرّ به كلُّ دخولٍ
        // ناجحٍ لكلّ دور. ومدخلٌ ثالثٌ يُضاف غداً يرثه بلا أن يتذكّره
        // أحد — وهذا هو المقصود.
        // ══════════════════════════════════════════════════════════════
        final rememberedPhone =
            (body['phone'] ?? user['phone'] ?? '').toString().trim();
        if (rememberedPhone.isNotEmpty) {
          await rememberLastUser(
            name: _displayName,
            phone: rememberedPhone,
            kind: (body['role'] ?? meta['role'] ?? '').toString(),
          );
        }
    // CRITICAL-001 — حمّل access بعد تسجيل الدخول الناجح
    try { await Get.find<AccessController>().load(); } catch (_) {}
  }

  /// تفعيل حساب اعتمده موثّق من داخل التطبيق. true = دخل العميل (جلسة مفتوحة).
  /// false = إمّا فشل (في lastError)، أو نجح التفعيل دون دخولٍ تلقائيّ (activatedOnly=true).
  final RxBool activatedOnly = false.obs;

  Future<bool> activateAccount({
    String? email,
    String? phone,
    required String otp,
    required String password,
    required String pin,
  }) async {
    try {
      isSubmitting.value = true;
      lastError.value = '';
      activatedOnly.value = false;
      final r = await repo.activate({
        if (email != null && email.trim().isNotEmpty) 'email': email.trim(),
        if (phone != null && phone.trim().isNotEmpty) 'phone': phone.trim(),
        'otp': otp,
        'password': password,
        'password_confirmation': password,
        'pin': pin,
        'pin_confirmation': pin,
      });
      if (r.statusCode == 200 && r.body is Map && r.body['success'] == true) {
        if (r.body['code'] == 'LOGIN_OK') {
          final meta = r.body['meta'] ?? {};
          await _onLoginSuccess(meta, const {'role': 'customer'});
          return true;
        }
        activatedOnly.value = true;
        lastError.value = 'تم تفعيل حسابك. سجّل الدخول بهاتفك وكلمة المرور.';
        return false;
      }
      lastError.value = _failureMessage(r, 'تعذّر تفعيل الحساب');
      return false;
    } catch (e) {
      if (kDebugMode) debugPrint('activate: $e');
      lastError.value = 'خطأ في الشبكة';
      return false;
    } finally {
      isSubmitting.value = false;
    }
  }

  /// يطلب إرسال رمز تفعيل جديد لحسابٍ اعتمده موثّق (عند انتهاء صلاحية الرمز الأول).
  Future<({bool ok, int resendAfterSeconds, String message})>
      requestActivationCode(String identifier, {bool byPhone = false}) async {
    try {
      final r = byPhone
          ? await repo.requestPhoneActivationOtp(identifier.trim())
          : await repo.requestActivationOtp(identifier.trim());
      if (r.statusCode == 200 && r.body is Map && r.body['success'] == true) {
        final meta = r.body['meta'] is Map ? r.body['meta'] as Map : const {};
        final resend = int.tryParse('${meta['resend_after_seconds']}') ?? 60;
        final msg = (r.body['message'] ?? 'auth_activate_resend_ok'.tr).toString();
        return (ok: true, resendAfterSeconds: resend, message: msg);
      }
      return (
        ok: false,
        resendAfterSeconds: 0,
        message: _failureMessage(r, 'auth_activate_resend_failed'.tr),
      );
    } catch (_) {
      return (
        ok: false,
        resendAfterSeconds: 0,
        message: 'api_error_network'.tr,
      );
    }
  }

  Future<void> _saveAuth(Map meta) async {
    final token = meta['token']?.toString();
    if (token != null && token.isNotEmpty) {
      try {
        // AMIAL-FIX(POST-LOGIN): حرج — لا يكفي حفظ الرمز في المخزن الآمن؛ يجب
        // ضبطه في ترويسة ApiClient أيضاً، وإلّا خرجت كلّ طلبات الشاشة الرئيسية
        // بلا Authorization → 401 → ApiChecker يحوّل لشاشة PIN القديمة (6cash).
        // saveUserToken يفعل الأمرين معاً (updateHeader + المخزن الآمن).
        await Get.find<AuthController>().authRepo.saveUserToken(token);
      } catch (_) {
        // احتياط: لو تعذّر حلّ AuthController، اضبط الترويسة والمخزن مباشرةً.
        try { repo.apiClient.updateHeader(token); } catch (_) {}
        try { await SecureStorageHelper.instance.setToken(token); } catch (_) {}
      }
    }

    // AMIAL-CRASH-001: هنا تمرّ كل مسارات الدخول — العميل والتاجر والوكيل
    // والمدير — فالربط يقع مرّة واحدة بدل أربع.
    //
    // المعرّف هو المعرّف الداخلي لا رقم الهاتف ولا رقم الحساب: يكفي للبحث
    // في لوحة الإدارة عند التحقيق في عطل، ولا يدلّ على صاحبه لمن يقرأ لوحة
    // الأعطال. ورقم الهاتف يُنقّى من كل نصّ يُرفع (scrub) فلا يصل بطريق آخر.
    final user = (meta['user'] is Map) ? meta['user'] as Map : const {};
    await AmialCrashReporter.identify(
      account: user['id']?.toString(),
      role: (meta['role'] ?? '').toString(),
      zone: user['zone_code']?.toString(),
    );

    // AMIAL-FCM-UNIFIED-001: رفع رمز FCM مبكّراً إن كان الإذن ممنوحاً مسبقاً،
    // ثمّ تطلب RoleRouter الإذن الظاهر فور استقرار الشاشة الرئيسية.
    try {
      if (Get.isRegistered<AuthController>()) {
        unawaited(
          Get.find<AuthController>()
              .authRepo
              .updateToken(requestPermission: false)
              .catchError((_) => const Response()),
        );
      }
    } catch (_) {}
  }

  // AMIAL-SEC-LOGIN-001: حفظ «آخر تسجيل دخول» محلياً — يعود من الخادم في الـ meta
  // (وقت + IP لآخر دخول سابق). نعرضه في شاشة الدخول التالية ليكتشف المستخدم أي
  // دخول غير مصرّح به. مفاتيح prefs ثابتة.
  static const String _kLastLoginAt = 'amial_last_login_at';
  static const String _kLastLoginIp = 'amial_last_login_ip';
  static const String _kLastLoginZone = 'amial_last_login_zone';

  Future<void> _persistLastLogin(Map meta) async {
    try {
      final ll = meta['last_login'];
      if (ll is Map) {
        final storage = SecureStorageHelper.instance;
        await storage.setSecure(_kLastLoginAt, (ll['at'] ?? '').toString());
        await storage.setSecure(_kLastLoginIp, (ll['ip'] ?? '').toString());
        await storage.setSecure(_kLastLoginZone, (ll['zone'] ?? '').toString());
      }
    } catch (_) {/* غير حرج */}
  }

  // AMIAL-LOGIN-UI-003: «المستخدم الأخير» على هذا الجهاز — الاسم ورقم الجوال
  // ونوع الحساب. تعرضها شاشة الدخول لتُحيّي المستخدم باسمه وتُعبّئ رقمه، بدل
  // شاشة لا تعرف من يقف أمامها. لا تُحفظ كلمة المرور هنا إطلاقاً — البصمة
  // وحدها تحفظ بيانات الاعتماد وفي التخزين الآمن.
  static const String _kLastUserName = 'amial_last_user_name';
  static const String _kLastUserPhone = 'amial_last_user_phone';
  static const String _kLastUserKind = 'amial_last_user_kind';

  /// يحفظ هوية آخر مستخدم دخل بنجاح (بلا أي بيانات اعتماد).
  static Future<void> rememberLastUser({
    required String name,
    required String phone,
    required String kind,
  }) async {
    try {
      final prefs = Get.find<SharedPreferences>();
      await prefs.setString(_kLastUserName, name);
      await prefs.setString(_kLastUserPhone, phone);
      await prefs.setString(_kLastUserKind, kind);
    } catch (_) {/* غير حرج */}
  }

  /// يقرأ هوية آخر مستخدم — أو null إن لم يسبق دخول على هذا الجهاز.
  static ({String name, String phone, String kind})? readLastUser() {
    try {
      final prefs = Get.find<SharedPreferences>();
      final phone = prefs.getString(_kLastUserPhone) ?? '';
      final name = prefs.getString(_kLastUserName) ?? '';
      if (phone.isEmpty && name.isEmpty) return null;
      return (
        name: name,
        phone: phone,
        kind: prefs.getString(_kLastUserKind) ?? 'customer',
      );
    } catch (_) {
      return null;
    }
  }

  /// يمسح المستخدم الأخير — يُستدعى من «لست أنت؟» في شاشة الدخول.
  static Future<void> forgetLastUser() async {
    try {
      final prefs = Get.find<SharedPreferences>();
      await prefs.remove(_kLastUserName);
      await prefs.remove(_kLastUserPhone);
      await prefs.remove(_kLastUserKind);
    } catch (_) {/* غير حرج */}
  }

  /// يقرأ آخر تسجيل دخول محفوظ (at, ip, zone) — أو null إن كانت أوّل مرة.
  static Future<({String at, String ip, String zone})?> readLastLogin() async {
    try {
      final prefs = Get.find<SharedPreferences>();
      final at = await SecureStorageHelper.instance.migratePreference(_kLastLoginAt, prefs) ?? '';
      if (at.isEmpty) return null;
      return (
        at: at,
        ip: await SecureStorageHelper.instance.migratePreference(_kLastLoginIp, prefs) ?? '',
        zone: await SecureStorageHelper.instance.migratePreference(_kLastLoginZone, prefs) ?? '',
      );
    } catch (_) {
      return null;
    }
  }

  /// AMIAL-PROGRESSIVE-KYC-LOGIN-002 — قرار توجيه نقي قابل للاختبار.
  ///
  /// العميل الفردي لا يُحبس بسبب KYC؛ مستواه يحدد المال لا حق الدخول.
  /// التاجر/POS يُحجب بالكامل فقط عند الرفض. بقية الأدوار المؤسسية
  /// تحتفظ بسياسة الاعتماد الصريحة الخاصة بها.
  @visibleForTesting
  static bool shouldBlockHome({
    required String role,
    required String verificationState,
  }) {
    if (role == 'admin' || role == 'customer') return false;
    if (role == 'merchant' || role == 'pos') {
      return verificationState == 'rejected';
    }
    return verificationState != 'verified';
  }

  /// توجيه للشاشة الرئيسية حسب الدور الحالي.
  /// AMIAL-PIN-GATE-001: بعد الدخول تظهر بوّابة رمز PIN قبل فتح الرئيسية.
  Future<void> navigateToHomeForRole() async {
    if (currentRole.value.isEmpty) return;

    // ══════════════════════════════════════════════════════════════════
    // AMIAL-PROGRESSIVE-KYC-LOGIN-001
    //
    // العميل Tier 0 حسابٌ صالح للدخول، لكن قدرته المالية = صفر حسب حراس
    // الخادم. لا نحبسه في شاشة «قيد المراجعة» لأنه لم يرسل طلب ترقية أصلاً.
    // رفض وثيقة ترقية يعيده لمركز التوثيق ولا يلغي الحساب.
    //
    // التاجر/POS المرفوض فقط يبقى محجوباً بالكامل؛ التاجر pending يدخل
    // بوضع محدود بينما استلام الأموال يحرسه MerchantRiskService.
    // الوكيل يبقى على سياسة الاعتماد الحالية حتى نفصل مستوياته لاحقاً.
    // ══════════════════════════════════════════════════════════════════
    final fullyBlocked = shouldBlockHome(
      role: currentRole.value,
      verificationState: verificationState.value,
    );
    if (fullyBlocked) {
      Get.offAll(() => AccountReviewScreen(
            state: verificationState.value,
            userName: _displayName,
          ));
      return;
    }

    // AMIAL-LEGAL-LOGIN-001 — إذا كان الإصدار القانوني الحالي جديداً،
    // نغلق الحلقة هنا قبل بوابة PIN. فشل قراءة الحالة لا يحبس الحساب:
    // الخادم نفسه يحرس كل فعل مالي بـ amial.terms وسيعيد الشاشة عبر ApiChecker.
    if (currentRole.value != 'admin') {
      try {
        final legal = Get.find<AmialController>();
        final loaded = await legal.refreshLegalStatus();
        if (loaded && legal.legalStatus.value?.needsAcceptance == true) {
          await Get.to(() => TermsAcceptanceScreen(
                mandatory: true,
                onAccepted: () => Get.back(result: true),
              ));
          if (legal.legalStatus.value?.needsAcceptance == true) return;
        }
      } catch (_) {
        // Fail closed for money happens on the server; login itself remains usable.
      }
    }

    // AMIAL-ADMIN: مدير النظام يدخل بالبريد وكلمة المرور فقط — بوابة PIN
    // الرقمية (4 أرقام) للمعاملات المالية للعملاء/التجار/الوكلاء.
    if (currentRole.value != 'admin') {
      final ok = await askAmialPin(title: 'رمز الدخول للتطبيق');
      if (!ok) return; // بقي على شاشة الدخول
    }
    RoleRouter.navigateToHome(currentRole.value);
  }

  /// AMIAL-FIX(LOGIN): رسالة خطأ دقيقة بدل «فشل تسجيل الدخول» العامّة.
  /// تميّز بين: انقطاع الشبكة، VPN، تجاوز المحاولات، خطأ الخادم، ورسالة الخادم.
  String _failureMessage(Response r, String fallback) {
    // رسالة الخادم إن وُجدت (JSON فيه message) — الأدقّ دائماً
    try {
      if (r.body is Map && r.body['message'] != null) {
        final m = r.body['message'].toString();
        if (m.isNotEmpty) return m;
      }
    } catch (_) {}

    switch (r.statusCode) {
      case -1:
        return 'أوقف VPN ثم حاول مجدداً';
      case 1:
      case 0:
      case null:
        return 'تعذّر الاتصال بالخادم — تحقّق من اتصال الإنترنت';
      case 429:
        return 'محاولات كثيرة — انتظر قليلاً ثم أعد المحاولة';
      case 401:
        return 'بيانات الدخول غير صحيحة';
      case 422:
        return 'تحقّق من صحّة البيانات المُدخلة';
    }
    if (r.statusCode != null && r.statusCode! >= 500) {
      return 'خطأ مؤقّت في الخادم — أعد المحاولة بعد لحظات';
    }
    return fallback;
  }
}
