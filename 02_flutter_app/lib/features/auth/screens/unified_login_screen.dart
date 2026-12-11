import 'package:amial_pay/common/widgets/amial_brand_logo.dart';
import 'package:flutter/material.dart';
import 'package:amial_pay/data/api/pos_device_identity.dart';
import 'package:flutter/services.dart';
import 'package:get/get.dart';
import 'package:local_auth/local_auth.dart';
import 'package:amial_pay/common/widgets/amial_build_stamp.dart';
import 'package:amial_pay/features/auth/controllers/unified_auth_controller.dart';
import 'package:amial_pay/features/auth/screens/amial_biometric_setup_screen.dart';
import 'package:amial_pay/features/auth/screens/activate_account_screen.dart';
import 'package:amial_pay/features/auth/screens/amial_registration_wizard_screen.dart';
import 'package:amial_pay/features/auth/domain/quick_receive_preferences.dart';
import 'package:amial_pay/features/auth/screens/quick_receive_screen.dart';
import 'package:amial_pay/features/forget_pin/screens/forget_pin_screen.dart';
import 'package:amial_pay/features/language/widgets/amial_language_switch.dart';
import 'package:amial_pay/features/merchant/screens/pos_device_activation_screen.dart';
import 'package:amial_pay/features/splash/controllers/splash_controller.dart';
import 'package:amial_pay/helper/arabic_digits_input_formatter.dart';
import 'package:amial_pay/theme/amial_colors.dart';
import 'package:amial_pay/theme/amial_spacing.dart';
import 'package:amial_pay/util/secure_screen.dart';
import 'package:amial_pay/util/app_direction.dart';

/// AMIAL-LOGIN-DOORS-001 — **ثلاثةُ أبوابٍ لا خمسة، والتعليلُ يُقال.**
///
/// ══════════════════════════════════════════════════════════════════════
/// **استُعيد هذا الشرحُ بعد أن ضاع في إعادة بناء الشاشة.** وهو ليس زينةً:
/// بلا العلّة يُعاد البابان بعد شهرٍ بحسن نيّة.
///
/// كانت القائمة تعرض خمسة أنواع. وقِيس فوجد **صفرُ شاشةٍ للوكيل وصفرُ
/// شاشةٍ للأدمن في التطبيق كلّه**: من دخل بأيّهما وصل إلى
/// `WebPortalNoticeScreen` — لافتةٌ تقول «استعمل بوّابة الويب».
///
/// **فبابان يُفتحان على لافتة.** ولا يقف الضررُ عند الحيرة: يُدخل الوكيلُ
/// رقمَه وكلمتَه في شاشةٍ لا تخدمه، ويرى الأدمنُ حقلَ بريدٍ يوحي بأنّ
/// لوحة الإدارة في جيبه. والتطبيق للعميل والتاجر ونقطة البيع.
///
/// **ولم يُحذف شيءٌ من الخادم:** `loginAgentStep1` و`loginAdmin` تبقيان —
/// بوّابتا الويب (`/agent/login` و`/admin/auth/login`) تستعملانهما.
/// **وإخفاءُ الواجهة ليس حمايةً**، والحمايةُ حيث كانت: في الوسائط.
///
/// **ويبقى `RoleRouter` يوجّه دورَي agent/admin إلى لافتة الويب** — فجلسةٌ
/// محفوظةٌ من نسخةٍ أقدم قد تحمل أحدَهما، ومن يُرقّي التطبيق لا يُترك
/// أمام شاشةٍ بيضاء.
enum AccountKind { customer, merchant, pos }

extension _KindMeta on AccountKind {
  String get label => switch (this) {
        AccountKind.customer => 'العميل',
        AccountKind.merchant => 'التاجر',
        AccountKind.pos => 'حساب الموظف',
      };

  IconData get icon => switch (this) {
        AccountKind.customer => Icons.account_balance_wallet_outlined,
        AccountKind.merchant => Icons.storefront_outlined,
        AccountKind.pos => Icons.point_of_sale_outlined,
      };

  String get title => switch (this) {
        AccountKind.customer => 'مرحباً بك في أميال باي',
        AccountKind.merchant => 'إدارة أعمالك بنمو وثقة',
        AccountKind.pos => 'دخول موظف على جهاز نقطة بيع مُفعّل',
      };

  String get subtitle => switch (this) {
        AccountKind.customer =>
          'محفظتك الرقمية الآمنة للتحويل واستلام الأموال بسهولة.',
        AccountKind.merchant =>
          'دخول آمن إلى حساب متجرك، العمليات والتقارير.',
        AccountKind.pos =>
          'حساب موظف بصلاحياته؛ الجهاز يُفعّله المالك بشكل مستقل.',
      };

  String get formTitle => switch (this) {
        AccountKind.customer => 'تسجيل الدخول',
        AccountKind.merchant => 'دخول التاجر',
        AccountKind.pos => 'دخول الموظف',
      };

  String get submitLabel => switch (this) {
        AccountKind.customer => 'تسجيل الدخول',
        AccountKind.merchant => 'دخول التاجر',
        AccountKind.pos => 'دخول الموظف',
      };
}

/// AMIAL-LOGIN-UI-004 — شاشة واحدة تقنياً وثلاث تجارب متخصصة.
class UnifiedLoginScreen extends StatefulWidget {
  const UnifiedLoginScreen({super.key});

  @override
  State<UnifiedLoginScreen> createState() => _UnifiedLoginScreenState();
}

class _UnifiedLoginScreenState extends State<UnifiedLoginScreen> {
  final _formKey = GlobalKey<FormState>();
  final _phoneCtrl = TextEditingController();
  final _passwordCtrl = TextEditingController();
  final _merchantNumCtrl = TextEditingController();
  final _posNumCtrl = TextEditingController();

  AccountKind _kind = AccountKind.customer;
  bool _obscure = true;
  ({String name, String phone, String kind})? _lastUser;
  ({String at, String ip, String zone})? _lastLogin;

  @override
  void initState() {
    super.initState();
    _readDeviceActivation();
    SecureScreen.enable();
    UnifiedAuthController.readLastLogin().then((login) {
      if (mounted) setState(() => _lastLogin = login);
    });
    final last = UnifiedAuthController.readLastUser();
    if (last != null) {
      _lastUser = last;
      _phoneCtrl.text = last.phone;
      // AMIAL-CUSTOMER-ONLY-LOGIN-001 — لم يعد نوع الحساب يُستعاد من آخر دخول:
      // هذا التطبيق للعميل فقط، ودوماً AccountKind.customer (انظر الملاحظة أعلى _kindSelector).
    }
  }

  Future<void> _switchToAnotherUser() async {
    await UnifiedAuthController.forgetLastUser();
    if (!mounted) return;
    setState(() {
      _lastUser = null;
      _phoneCtrl.clear();
      _passwordCtrl.clear();
    });
  }

  @override
  void dispose() {
    SecureScreen.disable();
    _phoneCtrl.dispose();
    _passwordCtrl.dispose();
    _merchantNumCtrl.dispose();
    _posNumCtrl.dispose();
    super.dispose();
  }

  void _switchKind(AccountKind kind) {
    if (_kind == kind) return;
    setState(() {
      _kind = kind;
      _passwordCtrl.clear();
      if (kind == AccountKind.customer) {
        _merchantNumCtrl.clear();
        _posNumCtrl.clear();
      }
    });
  }

  // ══════════════════════════════════════════════════════════════════
  // AMIAL-POS-LOGIN-SIMPLE-001 — **حقلان له، لا أربعةٌ نصفُها لمديره.**
  //
  // كان الكاشيرُ يكتب رقمَ التاجر **وجوّالَ التاجر** ليدخل — أي أنّه
  // يحفظ رقمَ هاتف مديره ليبدأ يومَه. والجهازُ المفعَّل يحملهما عند
  // الخادم منذ لحظة التفعيل، فيُشتقّان ولا يُكتبان.
  //
  // **والإخفاءُ ليس بلا مخرج**: «الجهاز غير مفعّل؟» ظاهرٌ دائماً،
  // فمن مسح بياناتِ تطبيقه يُظهر الحقلين ويدخل. (‏وصفحةٌ لا مخرجَ منها
  // أسوأُ من حقلٍ زائد.)
  // ══════════════════════════════════════════════════════════════════
  bool _deviceActivated = false;

  /// بيانات المنشأة تخص المالك. موظف POS يكتب رمزه وكلمة مروره فقط؛
  /// الخادم يشتق المنشأة من الجهاز المفعّل.
  bool get _needsShopFields => _kind != AccountKind.pos;

  Future<void> _readDeviceActivation() async {
    final on = await PosDeviceIdentity.isActivated();
    if (mounted) setState(() => _deviceActivated = on);
  }

  void _startPosRegistration() {
    Get.to(() => const PosDeviceActivationScreen())
        ?.then((_) => _readDeviceActivation());
  }

  Future<void> _submit() async {
    if (_kind == AccountKind.pos && !_deviceActivated) {
      _snack(
        'فعّل جهاز نقطة البيع أولاً باستخدام الرمز الذي ينشئه مالك المنشأة.',
        danger: true,
      );
      return;
    }
    if (!(_formKey.currentState?.validate() ?? false)) return;
    final controller = Get.find<UnifiedAuthController>();
    var ok = false;
    final password = _passwordCtrl.text;
    _passwordCtrl.clear();

    switch (_kind) {
      case AccountKind.customer:
        ok = await controller.loginCustomer(
          nationalId: '',
          phone: _phoneCtrl.text.trim(),
          password: password,
        );
        break;
      case AccountKind.merchant:
        ok = await controller.loginMerchant(
          merchantNumber: _merchantNumCtrl.text.trim(),
          phone: _phoneCtrl.text.trim(),
          password: password,
        );
        break;
      case AccountKind.pos:
        ok = await controller.loginPos(
          employeeCode: _posNumCtrl.text.trim(),
          password: password,
        );
        break;
    }

    if (!mounted) return;
    if (!ok) {
      _snack(
        controller.lastError.value.isNotEmpty
            ? controller.lastError.value
            : 'تعذّر تسجيل الدخول',
        danger: true,
      );
      return;
    }

    // **ولا يُكتب هنا ثانيةً** — التذكُّرُ صار في `_execute`، المخرجِ
    // الواحدِ لكلّ دخولٍ ناجح. وكاتبان لحقيقةٍ واحدةٍ يفترقان أوّلَ ما
    // يتغيّر أحدُهما.
    controller.navigateToHomeForRole();
  }

  Future<void> _bioLogin() async {
    if (_kind != AccountKind.customer) return;
    try {
      if (!await AmialBiometricSetupScreen.isEnabled()) {
        final phone = _phoneCtrl.text.trim();
        final password = _passwordCtrl.text;
        if (phone.isEmpty || password.length < 4) {
          _snack(
            'أدخل رقم الهاتف وكلمة المرور أولاً لتفعيل الدخول بالبصمة',
            danger: true,
          );
          return;
        }
        if (!mounted) return;
        await Get.to(() => AmialBiometricSetupScreen(
              phone: phone,
              password: password,
            ));
        if (!await AmialBiometricSetupScreen.isEnabled()) return;
      }

      final accepted = await LocalAuthentication().authenticate(
        localizedReason: 'الدخول إلى أميال باي',
        biometricOnly: true,
        persistAcrossBackgrounding: true,
      );
      if (!accepted || !mounted) return;

      final credentials = await AmialBiometricSetupScreen.savedCredentials();
      if (credentials == null) return;
      final controller = Get.find<UnifiedAuthController>();
      final ok = await controller.loginCustomer(
        nationalId: '',
        phone: credentials.$1,
        password: credentials.$2,
      );
      if (!mounted) return;
      if (ok) {
        controller.navigateToHomeForRole();
      } else {
        _snack(controller.lastError.value, danger: true);
      }
    } catch (_) {
      _snack('تعذّر التحقق الحيوي على هذا الجهاز', danger: true);
    }
  }

  void _openRecovery() {
    if (_kind == AccountKind.customer) {
      Get.to(() => ForgetPinScreen(
            phoneNumber: _phoneCtrl.text.trim(),
            countryCode: '+967',
          ));
      return;
    }
    _snack(
      _kind == AccountKind.merchant
          ? 'استرداد حساب التاجر يتم عبر قناة الاسترداد أو الدعم المعتمد.'
          : 'بيانات نقطة البيع يعيدها مالك الحساب أو مدير المتجر.',
    );
  }

  void _openQuickReceive() {
    final last = _lastUser;
    if (last == null || last.kind != 'customer' || last.phone.trim().isEmpty) {
      _snack('سجّل دخول العميل مرة واحدة على هذا الجهاز لتفعيل الاستلام السريع.');
      return;
    }
    // **والسببُ يُسمّى بعينه.** «سجّل دخولاً» جوابٌ خاطئٌ لمن سجّل ولم
    // يُفعّل — يُرسله يعيد الدخولَ مراراً ولا شيءَ يتغيّر.
    if (!_quickReceiveReady) {
      _snack('الاستلام السريع غير مُفعَّل على هذا الجهاز. '
          'افتحه من «حسابي» ← رمز الاستلام ← فعّل الاستلام السريع.');
      return;
    }
    Get.to(() => QuickReceiveScreen(
          displayName: last.name,
          paymentAddress: last.phone,
        ));
  }

  void _snack(String message, {bool danger = false}) {
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text(message),
        backgroundColor: danger ? AmialColors.danger : AmialColors.info,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final dark = _kind != AccountKind.customer;
    return Scaffold(
      backgroundColor: AmialColors.background,
      body: SafeArea(
        child: Directionality(
          textDirection: appTextDirection(),
          child: ListView(
            padding: EdgeInsets.zero,
            children: [
              _hero(context, dark: dark),
              Transform.translate(
                offset: const Offset(0, -AmialSpacing.lg),
                child: Padding(
                  padding: const EdgeInsets.symmetric(
                    horizontal: AmialSpacing.screen,
                  ),
                  child: _loginCard(context),
                ),
              ),
              Padding(
                padding: const EdgeInsets.fromLTRB(
                  AmialSpacing.screen,
                  0,
                  AmialSpacing.screen,
                  AmialSpacing.xl,
                ),
                child: Column(
                  children: [
                    _securityStrip(context),
                    const SizedBox(height: AmialSpacing.sm),
                    const AmialBuildStamp(),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _hero(BuildContext context, {required bool dark}) {
    final bg = dark ? AmialColors.primaryDark : AmialColors.cardSurface;
    final fg = dark ? AmialColors.cardSurface : AmialColors.primary;
    final secondary = dark
        ? AmialColors.cardSurface.withValues(alpha: 0.82)
        : AmialColors.textSecondary;

    return Container(
      padding: const EdgeInsets.fromLTRB(
        AmialSpacing.screen,
        AmialSpacing.sm,
        AmialSpacing.screen,
        AmialSpacing.xxl + AmialSpacing.xl,
      ),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: const BorderRadius.vertical(
          bottom: Radius.circular(AmialSpacing.radiusXl),
        ),
      ),
      child: Column(
        children: [
          Row(
            children: [
              AmialLanguageChip(onDark: dark),
              const Spacer(),
            ],
          ),
          const SizedBox(height: AmialSpacing.xl),
          Container(
            width: AmialSpacing.xxl * 2.4 * AmialBrandLogo.lockupAspect,
            height: AmialSpacing.xxl * 2.4,
            padding: const EdgeInsets.all(AmialSpacing.xs),
            decoration: BoxDecoration(
              color: AmialColors.yellow,
              borderRadius: BorderRadius.circular(AmialSpacing.radiusLg),
              boxShadow: AmialSpacing.cardShadow,
            ),
            child: const AmialBrandLogo(fit: BoxFit.contain),
          ),
          const SizedBox(height: AmialSpacing.lg),
          if (_kind != AccountKind.customer) ...[
            _roleBadge(context),
            const SizedBox(height: AmialSpacing.sm),
          ],
          Text(
            _kind.title,
            textAlign: TextAlign.center,
            style: Theme.of(context).textTheme.headlineMedium?.copyWith(
                  color: fg,
                  fontWeight: FontWeight.w900,
                  height: 1.25,
                ),
          ),
          const SizedBox(height: AmialSpacing.xs),
          Text(
            _kind.subtitle,
            textAlign: TextAlign.center,
            style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                  color: secondary,
                  height: 1.65,
                  fontWeight: FontWeight.w500,
                ),
          ),
          if (_kind == AccountKind.pos) ...[
            const SizedBox(height: AmialSpacing.lg),
            Row(
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                _heroBadge(context, Icons.verified_user_outlined, 'آمن'),
                const SizedBox(width: AmialSpacing.xs),
                _heroBadge(context, Icons.bolt_outlined, 'سريع'),
                const SizedBox(width: AmialSpacing.xs),
                _heroBadge(context, Icons.point_of_sale_outlined, 'تشغيلي'),
              ],
            ),
          ],
        ],
      ),
    );
  }

  // AMIAL-CUSTOMER-ONLY-LOGIN-001 — هذا التطبيق لعملاء أميال باي حصراً.
  // التاجر يدخل عبر بوابة الويب (amialpay.com/merchant)، ونقطة البيع تطبيقٌ
  // مستقلٌّ لم يُجهَّز بعد — فصار منتقي نوع الحساب هنا غيرَ مُستدعًى عمداً،
  // ولم يُحذف (ولا الأكواد التي يفرّعها `_kind`) لأنها الأساس الذي يُبنى
  // عليه ذلك التطبيق المستقل يوماً، لا بقيّةً مهجورة.
  // ignore: unused_element
  Widget _kindSelector(BuildContext context, {required bool dark}) {
    return PopupMenuButton<AccountKind>(
      tooltip: 'نوع الحساب',
      onSelected: _switchKind,
      itemBuilder: (_) => AccountKind.values
          .map((kind) => PopupMenuItem<AccountKind>(
                value: kind,
                child: Row(
                  children: [
                    Icon(kind.icon, color: AmialColors.primary),
                    const SizedBox(width: AmialSpacing.sm),
                    Text(kind.label),
                  ],
                ),
              ))
          .toList(),
      child: Container(
        padding: const EdgeInsets.symmetric(
          horizontal: AmialSpacing.sm,
          vertical: AmialSpacing.xs,
        ),
        decoration: BoxDecoration(
          color: dark
              ? AmialColors.cardSurface.withValues(alpha: 0.12)
              : AmialColors.background,
          borderRadius: BorderRadius.circular(AmialSpacing.radiusXl),
          border: Border.all(
            color: dark
                ? AmialColors.cardSurface.withValues(alpha: 0.22)
                : AmialColors.border,
          ),
        ),
        child: Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(
              _kind.icon,
              size: AmialSpacing.lg,
              color: dark ? AmialColors.cardSurface : AmialColors.primary,
            ),
            const SizedBox(width: AmialSpacing.xs),
            Text(
              _kind.label,
              style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                    color:
                        dark ? AmialColors.cardSurface : AmialColors.textPrimary,
                    fontWeight: FontWeight.w800,
                  ),
            ),
            const SizedBox(width: AmialSpacing.xxs),
            Icon(
              Icons.expand_more,
              size: AmialSpacing.lg,
              color: dark ? AmialColors.cardSurface : AmialColors.textMuted,
            ),
          ],
        ),
      ),
    );
  }

  Widget _roleBadge(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(
        horizontal: AmialSpacing.md,
        vertical: AmialSpacing.xs,
      ),
      decoration: BoxDecoration(
        color: AmialColors.yellow.withValues(alpha: 0.16),
        borderRadius: BorderRadius.circular(AmialSpacing.radiusXl),
        border: Border.all(color: AmialColors.yellow),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(_kind.icon, color: AmialColors.yellow, size: AmialSpacing.lg),
          const SizedBox(width: AmialSpacing.xs),
          Text(
            _kind == AccountKind.merchant ? 'بوابة التاجر' : 'أميال باي POS',
            style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                  color: AmialColors.yellow,
                  fontWeight: FontWeight.w800,
                ),
          ),
        ],
      ),
    );
  }

  Widget _heroBadge(BuildContext context, IconData icon, String label) {
    return Container(
      padding: const EdgeInsets.symmetric(
        horizontal: AmialSpacing.sm,
        vertical: AmialSpacing.xs,
      ),
      decoration: BoxDecoration(
        color: AmialColors.cardSurface.withValues(alpha: 0.10),
        borderRadius: BorderRadius.circular(AmialSpacing.radiusXl),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(icon, color: AmialColors.yellow, size: AmialSpacing.md),
          const SizedBox(width: AmialSpacing.xxs),
          Text(
            label,
            style: Theme.of(context).textTheme.bodySmall?.copyWith(
                  color: AmialColors.cardSurface,
                  fontWeight: FontWeight.w700,
                ),
          ),
        ],
      ),
    );
  }

  Widget _loginCard(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(AmialSpacing.lg),
      decoration: BoxDecoration(
        color: AmialColors.cardSurface,
        borderRadius: BorderRadius.circular(AmialSpacing.radiusXl),
        border: Border.all(color: AmialColors.border),
        boxShadow: AmialSpacing.cardShadow,
      ),
      child: Form(
        key: _formKey,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              _kind.formTitle,
              style: Theme.of(context).textTheme.headlineSmall?.copyWith(
                    color: AmialColors.textPrimary,
                    fontWeight: FontWeight.w900,
                  ),
            ),
            const SizedBox(height: AmialSpacing.xxs),
            Text(
              _formSubtitle,
              style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                    color: AmialColors.textSecondary,
                    height: 1.55,
                  ),
            ),
            if (_kind == AccountKind.customer && _lastUser != null) ...[
              const SizedBox(height: AmialSpacing.sm),
              Container(
                padding: const EdgeInsets.symmetric(
                  horizontal: AmialSpacing.sm,
                  vertical: AmialSpacing.xs,
                ),
                decoration: BoxDecoration(
                  color: AmialColors.background,
                  borderRadius: BorderRadius.circular(AmialSpacing.radiusMd),
                  border: Border.all(color: AmialColors.border),
                ),
                child: Row(
                  children: [
                    const Icon(
                      Icons.person_outline_rounded,
                      color: AmialColors.primary,
                      size: 20,
                    ),
                    const SizedBox(width: AmialSpacing.xs),
                    Expanded(
                      child: Text(
                        _lastUser!.name.trim().isNotEmpty
                            ? 'auth_login_welcome_back'
                                .trParams({'name': _lastUser!.name})
                            : 'auth_login_saved_phone'.tr,
                        style: Theme.of(context).textTheme.bodySmall?.copyWith(
                              color: AmialColors.textPrimary,
                              fontWeight: FontWeight.w700,
                            ),
                        overflow: TextOverflow.ellipsis,
                      ),
                    ),
                    TextButton(
                      onPressed: _switchToAnotherUser,
                      style: TextButton.styleFrom(
                        visualDensity: VisualDensity.compact,
                        padding: const EdgeInsets.symmetric(horizontal: 8),
                      ),
                      child: Text('auth_login_switch_account'.tr),
                    ),
                  ],
                ),
              ),
            ],
            const SizedBox(height: AmialSpacing.lg),
            if (_kind != AccountKind.customer && _needsShopFields) ...[
              _field(
                controller: _merchantNumCtrl,
                label: 'رقم التاجر',
                hint: 'AM-XXXX-000',
                icon: Icons.storefront_outlined,
                validator: _required('أدخل رقم التاجر'),
              ),
              const SizedBox(height: AmialSpacing.sm),
            ],
            if (_kind == AccountKind.pos) ...[
              _field(
                controller: _posNumCtrl,
                label: 'رمز الموظف',
                hint: 'EMP-000123',
                icon: Icons.badge_outlined,
                validator: _required('أدخل رمز الموظف'),
              ),
              const SizedBox(height: AmialSpacing.sm),
            ],
            if (_needsShopFields) ...[
            _field(
              controller: _phoneCtrl,
              label: 'رقم الهاتف',
              hint: '7XXXXXXXX',
              icon: Icons.phone_outlined,
              keyboardType: TextInputType.phone,
              inputFormatters: [
                const ArabicDigitsNormalizingFormatter(),
                FilteringTextInputFormatter.allow(RegExp(r'[0-9+]')),
              ],
              validator: (value) {
                final digits = (value ?? '').replaceAll(RegExp(r'[^0-9]'), '');
                return digits.length < 7 ? 'أدخل رقم هاتف صحيح' : null;
              },
            ),
            const SizedBox(height: AmialSpacing.sm),
            ],
            _field(
              controller: _passwordCtrl,
              label: 'كلمة المرور',
              hint: 'أدخل كلمة المرور',
              icon: Icons.lock_outline,
              obscureText: _obscure,
              validator: (value) =>
                  (value ?? '').length < 4 ? 'أدخل كلمة المرور' : null,
              onSubmitted: (_) => _submit(),
              suffix: IconButton(
                tooltip: _obscure ? 'إظهار كلمة المرور' : 'إخفاء كلمة المرور',
                onPressed: () => setState(() => _obscure = !_obscure),
                icon: Icon(
                  _obscure
                      ? Icons.visibility_outlined
                      : Icons.visibility_off_outlined,
                  color: AmialColors.textMuted,
                ),
              ),
            ),
            Align(
              alignment: Alignment.centerLeft,
              child: Wrap(
                spacing: AmialSpacing.sm,
                children: [
                  TextButton(
                    onPressed: _openRecovery,
                    child: const Text('نسيت كلمة المرور؟'),
                  ),
                  if (_kind == AccountKind.customer)
                    TextButton(
                      onPressed: () =>
                          Get.to(() => const ActivateAccountScreen()),
                      child: const Text('لديّ رمز تفعيل'),
                    ),
                ],
              ),
            ),
            const SizedBox(height: AmialSpacing.xs),
            Obx(() {
              final loading =
                  Get.find<UnifiedAuthController>().isSubmitting.value;
              return FilledButton.icon(
                onPressed: loading ||
                        (_kind == AccountKind.pos && !_deviceActivated)
                    ? null
                    : _submit,
                icon: loading
                    ? const SizedBox(
                        width: AmialSpacing.lg,
                        height: AmialSpacing.lg,
                        child: CircularProgressIndicator(
                          strokeWidth: 2,
                          color: AmialColors.cardSurface,
                        ),
                      )
                    : Icon(_kind.icon),
                label: Text(loading ? 'جارٍ التحقق…' : _kind.submitLabel),
                style: FilledButton.styleFrom(
                  backgroundColor: _kind == AccountKind.merchant
                      ? AmialColors.primaryDark
                      : AmialColors.primary,
                  foregroundColor: AmialColors.cardSurface,
                  minimumSize:
                      const Size.fromHeight(AmialSpacing.buttonHeight),
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(AmialSpacing.radiusMd),
                  ),
                ),
              );
            }),
            if (_kind == AccountKind.pos) ...[
              const SizedBox(height: AmialSpacing.sm),
              Container(
                padding: const EdgeInsets.all(AmialSpacing.sm),
                decoration: BoxDecoration(
                  color: _deviceActivated
                      ? AmialColors.successSurface
                      : AmialColors.warningSurface,
                  borderRadius: BorderRadius.circular(AmialSpacing.radiusMd),
                  border: Border.all(
                    color: _deviceActivated
                        ? AmialColors.success
                        : AmialColors.yellowDark,
                  ),
                ),
                child: Row(
                  children: [
                    Icon(
                      _deviceActivated
                          ? Icons.verified_outlined
                          : Icons.phonelink_lock_outlined,
                      color: _deviceActivated
                          ? AmialColors.success
                          : AmialColors.yellowDark,
                    ),
                    const SizedBox(width: AmialSpacing.sm),
                    Expanded(
                      child: Text(
                        _deviceActivated
                            ? 'هذا الجهاز مفعّل. أدخل رمز الموظف وكلمة مروره.'
                            : 'هذا الجهاز غير مفعّل للمنشأة. اطلب من المالك رمز تفعيل ثم أدخله هنا.',
                        style: const TextStyle(fontWeight: FontWeight.w700),
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: AmialSpacing.sm),
              OutlinedButton.icon(
                onPressed: _startPosRegistration,
                icon: const Icon(Icons.add_to_home_screen_outlined),
                label: Text(_deviceActivated
                    ? 'إدخال رمز تفعيل جديد للجهاز'
                    : 'تفعيل جهاز نقطة البيع'),
                style: OutlinedButton.styleFrom(
                  foregroundColor: AmialColors.primary,
                  side: const BorderSide(color: AmialColors.border),
                  minimumSize:
                      const Size.fromHeight(AmialSpacing.buttonHeight),
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(AmialSpacing.radiusMd),
                  ),
                ),
              ),
            ],
            if (_kind == AccountKind.customer) ...[
              const SizedBox(height: AmialSpacing.md),
              _divider(context),
              const SizedBox(height: AmialSpacing.md),
              OutlinedButton.icon(
                onPressed: _bioLogin,
                icon: const Icon(Icons.fingerprint_rounded),
                label: const Text('الدخول بالبصمة'),
                style: OutlinedButton.styleFrom(
                  foregroundColor: AmialColors.primary,
                  side: const BorderSide(color: AmialColors.border),
                  minimumSize:
                      const Size.fromHeight(AmialSpacing.buttonHeight),
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(AmialSpacing.radiusMd),
                  ),
                ),
              ),
              const SizedBox(height: AmialSpacing.sm),
              _quickReceiveCard(context),
              const SizedBox(height: AmialSpacing.md),
              Row(
                mainAxisAlignment: MainAxisAlignment.center,
                children: [
                  Text(
                    'ليس لديك حساب؟',
                    style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                          color: AmialColors.textSecondary,
                        ),
                  ),
                  TextButton(
                    onPressed: () {
                      bool regOpen = true;
                      try {
                        regOpen = Get.find<SplashController>()
                                .configModel
                                ?.amialAppControl
                                ?.customerRegistrationOpen ??
                            true;
                      } catch (_) {}
                      if (!regOpen) {
                        _snack(
                          'التسجيل الذاتي للعملاء الجدد متوقف مؤقتاً بقرار تشغيلي — يرجى المحاولة لاحقاً.',
                          danger: true,
                        );
                        return;
                      }
                      Get.to(() => const AmialRegistrationWizardScreen());
                    },
                    child: const Text('إنشاء حساب جديد'),
                  ),
                ],
              ),
            ] else ...[
              const SizedBox(height: AmialSpacing.md),
              _businessNote(context),
            ],
          ],
        ),
      ),
    );
  }

  String get _formSubtitle => switch (_kind) {
        AccountKind.customer => 'أدخل بياناتك للوصول إلى محفظتك بأمان.',
        AccountKind.merchant =>
          'استخدم بيانات حساب المالك أو الحساب الإداري للتاجر.',
        AccountKind.pos =>
          'أدخل رمز الموظف وكلمة مروره. يجب تفعيل هذا الجهاز للمنشأة أولاً.',
      };

  String? Function(String?) _required(String message) =>
      (value) => value == null || value.trim().isEmpty ? message : null;

  Widget _field({
    required TextEditingController controller,
    required String label,
    required String hint,
    required IconData icon,
    required String? Function(String?) validator,
    TextInputType? keyboardType,
    bool obscureText = false,
    Widget? suffix,
    List<TextInputFormatter>? inputFormatters,
    ValueChanged<String>? onSubmitted,
  }) {
    return TextFormField(
      controller: controller,
      keyboardType: keyboardType,
      autocorrect: controller != _passwordCtrl,
      enableSuggestions: controller != _passwordCtrl,
      obscureText: obscureText,
      inputFormatters: inputFormatters,
      onFieldSubmitted: onSubmitted,
      validator: validator,
      decoration: InputDecoration(
        labelText: label,
        hintText: hint,
        prefixIcon: Icon(icon, color: AmialColors.primary),
        suffixIcon: suffix,
        filled: true,
        fillColor: AmialColors.cardSurface,
        border: OutlineInputBorder(
          borderRadius: BorderRadius.circular(AmialSpacing.radiusMd),
          borderSide: const BorderSide(color: AmialColors.border),
        ),
        enabledBorder: OutlineInputBorder(
          borderRadius: BorderRadius.circular(AmialSpacing.radiusMd),
          borderSide: const BorderSide(color: AmialColors.border),
        ),
        focusedBorder: OutlineInputBorder(
          borderRadius: BorderRadius.circular(AmialSpacing.radiusMd),
          borderSide: const BorderSide(color: AmialColors.primary),
        ),
      ),
    );
  }

  Widget _divider(BuildContext context) => Row(
        children: [
          const Expanded(child: Divider(color: AmialColors.border)),
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: AmialSpacing.sm),
            child: Text(
              'أو',
              style: Theme.of(context).textTheme.bodySmall?.copyWith(
                    color: AmialColors.textMuted,
                  ),
            ),
          ),
          const Expanded(child: Divider(color: AmialColors.border)),
        ],
      );

  /// AMIAL-QUICK-RECEIVE-004 — **البطاقةُ تسأل ما تسأله الشاشة.**
  ///
  /// كانت تُضيء بمجرّد وجود «آخر مستخدمٍ عميل» — **بلا أن تسأل هل
  /// فُعّلت الميزةُ أصلاً**. فتقول «اعرض رمز الاستلام دون تسجيل الدخول»
  /// ثمّ تفتح شاشةً تقول «مُعطَّل». وعدٌ ونكرانٌ في ضغطةٍ واحدة.
  bool get _quickReceiveReady =>
      _lastUser?.kind == 'customer' &&
      (_lastUser?.phone.trim().isNotEmpty ?? false) &&
      QuickReceivePreferences.isSameOwner(
        storedOwner: QuickReceivePreferences.read()?.ownerPhone ?? '',
        currentPhone: _lastUser?.phone ?? '',
      );

  Widget _quickReceiveCard(BuildContext context) {
    final available = _quickReceiveReady;
    return InkWell(
      onTap: _openQuickReceive,
      borderRadius: BorderRadius.circular(AmialSpacing.radiusLg),
      child: Container(
        padding: const EdgeInsets.all(AmialSpacing.md),
        decoration: BoxDecoration(
          color: available ? AmialColors.warningSurface : AmialColors.background,
          borderRadius: BorderRadius.circular(AmialSpacing.radiusLg),
          border: Border.all(
            color: available ? AmialColors.yellowDark : AmialColors.border,
          ),
        ),
        child: Row(
          children: [
            Container(
              width: AmialSpacing.xxl + AmialSpacing.md,
              height: AmialSpacing.xxl + AmialSpacing.md,
              decoration: BoxDecoration(
                color: AmialColors.yellowLight,
                borderRadius: BorderRadius.circular(AmialSpacing.radiusMd),
              ),
              child: const Icon(
                Icons.qr_code_2_rounded,
                color: AmialColors.primary,
              ),
            ),
            const SizedBox(width: AmialSpacing.sm),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    'استلام سريع',
                    style: Theme.of(context).textTheme.titleMedium?.copyWith(
                          color: AmialColors.textPrimary,
                          fontWeight: FontWeight.w800,
                        ),
                  ),
                  const SizedBox(height: AmialSpacing.xxs),
                  Text(
                    available
                        ? 'اعرض رمز الاستلام دون تسجيل الدخول.'
                        : 'يُفعّل بعد أول دخول ناجح على هذا الجهاز.',
                    style: Theme.of(context).textTheme.bodySmall?.copyWith(
                          color: AmialColors.textSecondary,
                        ),
                  ),
                ],
              ),
            ),
            Icon(
              available ? Icons.arrow_back_ios_new_rounded : Icons.lock_outline,
              size: AmialSpacing.md,
              color: available ? AmialColors.primary : AmialColors.textMuted,
            ),
          ],
        ),
      ),
    );
  }

  Widget _businessNote(BuildContext context) {
    final pos = _kind == AccountKind.pos;
    return Container(
      padding: const EdgeInsets.all(AmialSpacing.md),
      decoration: BoxDecoration(
        color: pos ? AmialColors.warningSurface : AmialColors.background,
        borderRadius: BorderRadius.circular(AmialSpacing.radiusLg),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(
            pos ? Icons.verified_user_outlined : Icons.shield_outlined,
            color: pos ? AmialColors.warning : AmialColors.primary,
          ),
          const SizedBox(width: AmialSpacing.sm),
          Expanded(
            child: Text(
              pos
                  ? 'إن ظهرت رسالة «الجهاز غير مسجّل»، اضغط «تسجيل هذا الجهاز أولاً». يدخل مالك المتجر مرة واحدة ليسجّل هذا الجهاز ضمن مقاعد الباقة، ثم يعود الموظف لدخول نقطة البيع.'
                  : 'بعد الدخول يوجهك أميال إلى قطاع تجارتك الصحيح ويطبق الباقة والصلاحيات.',
              style: Theme.of(context).textTheme.bodySmall?.copyWith(
                    color: AmialColors.textSecondary,
                    height: 1.6,
                  ),
            ),
          ),
        ],
      ),
    );
  }

  Widget _securityStrip(BuildContext context) {
    final lastLogin = _lastLogin;
    final hasLastLogin = lastLogin != null && lastLogin.at.trim().isNotEmpty;
    final zonePart = (hasLastLogin && lastLogin.zone.trim().isNotEmpty)
        ? ' · ${lastLogin.zone.trim()}'
        : '';

    return Container(
      padding: const EdgeInsets.all(AmialSpacing.md),
      decoration: BoxDecoration(
        color: AmialColors.cardSurface,
        borderRadius: BorderRadius.circular(AmialSpacing.radiusLg),
        border: Border.all(color: AmialColors.border),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              const Icon(Icons.security_outlined, color: AmialColors.primary),
              const SizedBox(width: AmialSpacing.sm),
              Expanded(
                child: Text(
                  'بيانات الدخول محمية ولا تُحفظ كلمة المرور في شاشة الدخول.',
                  style: Theme.of(context).textTheme.bodySmall?.copyWith(
                        color: AmialColors.textSecondary,
                      ),
                ),
              ),
            ],
          ),
          if (hasLastLogin) ...[
            const SizedBox(height: AmialSpacing.xs),
            Padding(
              padding: const EdgeInsets.only(right: 32),
              child: Text(
                'auth_login_last_recorded'
                    .trParams({'info': '${lastLogin.at}$zonePart'}),
                style: Theme.of(context).textTheme.bodySmall?.copyWith(
                      color: AmialColors.textMuted,
                      fontSize: 11.5,
                    ),
              ),
            ),
          ],
        ],
      ),
    );
  }
}
