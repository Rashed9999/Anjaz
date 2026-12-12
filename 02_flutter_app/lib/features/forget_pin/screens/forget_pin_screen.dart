import 'dart:async';
import 'package:amial_pay/util/app_constants.dart';
import 'package:amial_pay/util/app_direction.dart';
import 'package:amial_pay/util/secure_screen.dart';
import 'package:amial_pay/features/auth/domain/reposotories/auth_repo.dart';
import 'package:amial_pay/features/auth/screens/amial_biometric_setup_screen.dart';
import 'package:amial_pay/helper/arabic_digits_input_formatter.dart';
import 'package:amial_pay/helper/route_helper.dart';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:get/get.dart';
import 'package:amial_pay/common/widgets/custom_logo_widget.dart';
import 'package:amial_pay/data/api/api_client.dart';
import 'package:amial_pay/theme/amial_colors.dart';

/// AMIAL-PHONE-SMS-RECOVERY-001 + AMIAL-EMAIL-OTP-RECOVERY-001
///
/// شاشة استعادة موحّدة تدعم:
/// - استعادة كلمة المرور عبر **رقم الهاتف (SMS)** كخيار أساسي، مع إمكانية
///   التبديل إلى **البريد الإلكتروني** كخيار بديل في أي وقت.
/// - استعادة رمز PIN للمعاملات عبر البريد الإلكتروني (مع دعم رمز الدعم الثنائي).
class ForgetPinScreen extends StatefulWidget {
  final String? phoneNumber, countryCode;
  const ForgetPinScreen({super.key, this.phoneNumber, this.countryCode});

  @override
  State<ForgetPinScreen> createState() => _ForgetPinScreenState();
}

class _ForgetPinScreenState extends State<ForgetPinScreen> {
  final _phone = TextEditingController();
  final _email = TextEditingController();
  final _identity = TextEditingController();
  final _handoff = TextEditingController();
  final _otp = TextEditingController();
  final _currentPassword = TextEditingController();
  final _secret = TextEditingController();
  final _confirm = TextEditingController();

  String _purpose = 'password_reset';
  String _channel = 'sms';
  String? _challengeId;
  String? _verificationToken;
  String? _verifiedSmsOtp;
  int _stage = 0;
  int _resendSeconds = 0;
  int _codeTtlSeconds = 300;
  int _appliedHoldHours = 0;
  DateTime? _verificationExpiresAt;
  bool _passwordRequiredForPin = true;
  bool _busy = false;
  bool _obscure = true;
  bool _obscureCurrentPassword = true;
  Timer? _timer;

  static const Set<String> _weakPins = {
    '0000', '1111', '2222', '3333', '4444', '5555',
    '6666', '7777', '8888', '9999', '1234', '4321', '0123',
  };

  bool get _pinMode => _purpose == 'pin_recovery';
  bool get _smsMode => !_pinMode && _channel == 'sms';

  @override
  void initState() {
    super.initState();
    SecureScreen.enable();
    final initialPhone = (widget.phoneNumber ?? '').trim();
    if (initialPhone.isNotEmpty) {
      _phone.text = ArabicDigitsNormalizingFormatter.normalize(initialPhone);
    }
  }

  @override
  void dispose() {
    SecureScreen.disable();
    _timer?.cancel();
    _phone.dispose();
    _email.dispose();
    _identity.dispose();
    _handoff.dispose();
    _otp.dispose();
    _currentPassword.dispose();
    _secret.dispose();
    _confirm.dispose();
    super.dispose();
  }

  void _message(String text, {bool error = false}) {
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text(text, textDirection: appTextDirection()),
        backgroundColor: error ? AmialColors.red : AmialColors.primary,
      ),
    );
  }

  String? _validEmail() {
    final email = _email.text.trim().toLowerCase();
    if (email.isEmpty) return null;
    final ok = RegExp(r'^[^@\s]+@[^@\s]+\.[^@\s]+$').hasMatch(email);
    return ok ? email : null;
  }

  String? _validPhone() {
    final normalized =
        ArabicDigitsNormalizingFormatter.normalize(_phone.text.trim())
            .replaceAll(RegExp(r'[\s\-()]'), '');
    if (normalized.isEmpty) return null;

    if (normalized.startsWith('+')) {
      final digits = normalized.substring(1);
      if (RegExp(r'^\d{8,15}$').hasMatch(digits)) {
        return '+$digits';
      }
      return null;
    }

    if (normalized.startsWith('00')) {
      final digits = normalized.substring(2);
      if (RegExp(r'^\d{8,15}$').hasMatch(digits)) {
        return '+$digits';
      }
      return null;
    }

    if (RegExp(r'^9677\d{8}$').hasMatch(normalized)) {
      return '+$normalized';
    }
    if (RegExp(r'^07\d{8}$').hasMatch(normalized)) {
      return '+967${normalized.substring(1)}';
    }
    if (RegExp(r'^7\d{8}$').hasMatch(normalized)) {
      final cc = (widget.countryCode ?? '+967').trim();
      final prefix = cc.startsWith('+') ? cc : '+$cc';
      return '$prefix$normalized';
    }
    return null;
  }

  String _responseMessage(Response r, String fallback) {
    try {
      final body = r.body;
      if (body is Map) {
        final msg = body['message']?.toString().trim();
        if (msg != null && msg.isNotEmpty) {
          return msg;
        }
        final errors = body['errors'];
        if (errors is List && errors.isNotEmpty) {
          final first = errors.first;
          if (first is Map && first['message'] != null) {
            final em = first['message'].toString().trim();
            if (em.isNotEmpty) return em;
          } else if (first != null) {
            return '$first';
          }
        }
        if (errors is Map && errors.isNotEmpty) {
          final first = errors.values.first;
          if (first is List && first.isNotEmpty) return '${first.first}';
          return '$first';
        }
      }
    } catch (_) {}
    return fallback;
  }

  void _startResend(int seconds) {
    _timer?.cancel();
    setState(() => _resendSeconds = seconds);
    _timer = Timer.periodic(const Duration(seconds: 1), (timer) {
      if (!mounted) {
        timer.cancel();
        return;
      }
      if (_resendSeconds <= 1) {
        timer.cancel();
        setState(() => _resendSeconds = 0);
      } else {
        setState(() => _resendSeconds--);
      }
    });
  }

  Future<void> _requestCode() async {
    if (_busy || _resendSeconds > 0) return;
    if (_smsMode) {
      await _requestSmsCode();
    } else {
      await _requestEmailCode();
    }
  }

  Future<void> _requestSmsCode() async {
    final phone = _validPhone();
    if (phone == null) {
      _message('sms_otp_valid_phone'.tr, error: true);
      return;
    }

    setState(() => _busy = true);
    try {
      final r = await Get.find<ApiClient>().postData(
        AppConstants.customerForgetPassOtpUri,
        {'phone': phone},
      );
      if (!mounted) return;
      if (r.statusCode != 200) {
        _message(_responseMessage(r, 'email_otp_send_failed'.tr), error: true);
        return;
      }

      final meta = r.body is Map && r.body['meta'] is Map
          ? Map<String, dynamic>.from(r.body['meta'])
          : <String, dynamic>{};
      final resend = int.tryParse('${meta['resend_after_seconds']}') ?? 60;
      final expires = int.tryParse('${meta['expires_in_seconds']}') ?? 300;

      _verifiedSmsOtp = null;
      _codeTtlSeconds = expires > 0 ? expires : 300;
      _otp.clear();
      setState(() => _stage = 1);
      _startResend(resend > 0 ? resend : 60);
      _message(_responseMessage(r, 'sms_otp_sent_notice'.tr));
    } catch (_) {
      _message('email_otp_connection_failed'.tr, error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _requestEmailCode() async {
    final email = _validEmail();
    if (email == null) {
      _message('email_otp_valid_email'.tr, error: true);
      return;
    }

    if (_pinMode && _identity.text.trim().isEmpty) {
      _message('pin_recovery_registered_id'.tr, error: true);
      return;
    }

    setState(() => _busy = true);
    try {
      final r = await Get.find<ApiClient>().postData(
        '/api/v1/auth/email-otp/request',
        {'email': email, 'purpose': _purpose, if (_pinMode) 'identification_number': _identity.text.trim()},
      );
      if (!mounted) return;
      if (r.statusCode != 200 || r.body is! Map || r.body['success'] != true) {
        _message(_responseMessage(r, 'email_otp_send_failed'.tr), error: true);
        return;
      }

      final meta = r.body is Map && r.body['meta'] is Map
          ? Map<String, dynamic>.from(r.body['meta'])
          : <String, dynamic>{};
      final challenge = meta['challenge_id']?.toString();
      final resend = int.tryParse('${meta['resend_after_seconds']}');
      final expires = int.tryParse('${meta['expires_in_seconds']}');
      if (challenge == null || challenge.length != 26 || resend == null || expires == null || expires <= 0) {
        _message('email_otp_invalid_session'.tr, error: true);
        return;
      }
      _challengeId = challenge;
      _verificationToken = null;
      _verificationExpiresAt = null;
      _codeTtlSeconds = expires;
      _otp.clear();
      setState(() => _stage = 1);
      _startResend(resend);
      _message(_responseMessage(r, 'email_otp_conditional_notice'.tr));
    } catch (_) {
      _message('email_otp_connection_failed'.tr, error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  void _useSupportCode() {
    final email = _validEmail();
    if (email == null) {
      _message('email_otp_email_first'.tr, error: true);
      return;
    }
    _challengeId = null; // الخادم يلتقط أحدث تحدٍ نشط أطلقه الدعم لهذا البريد.
    _verificationToken = null;
    _verificationExpiresAt = null;
    _otp.clear();
    setState(() => _stage = 1);
    _message('email_otp_support_hint'.tr);
  }

  Future<void> _verifyCode() async {
    if (_busy) return;
    if (_smsMode) {
      await _verifySmsCode();
    } else {
      await _verifyEmailCode();
    }
  }

  Future<void> _verifySmsCode() async {
    final phone = _validPhone();
    final code = _otp.text.trim();
    if (phone == null || !RegExp(r'^\d{4,6}$').hasMatch(code)) {
      _message('sms_otp_code_digits'.tr, error: true);
      return;
    }

    setState(() => _busy = true);
    try {
      final r = await Get.find<ApiClient>().postData(
        AppConstants.customerForgetPassVerification,
        {'phone': phone, 'otp': code},
      );
      if (!mounted) return;
      if (r.statusCode != 200) {
        _message(_responseMessage(r, 'email_otp_wrong_code'.tr), error: true);
        return;
      }

      _verifiedSmsOtp = code;
      _secret.clear();
      _confirm.clear();
      setState(() => _stage = 2);
    } catch (_) {
      _message('email_otp_connection_failed'.tr, error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _verifyEmailCode() async {
    final email = _validEmail();
    final code = _otp.text.trim();
    if (email == null || !RegExp(r'^\d{6}$').hasMatch(code)) {
      _message('email_otp_six_digits'.tr, error: true);
      return;
    }

    setState(() => _busy = true);
    try {
      final body = <String, dynamic>{
        'email': email,
        'purpose': _purpose,
        'otp': code,
        if (_challengeId != null) 'challenge_id': _challengeId,
      };
      final r = await Get.find<ApiClient>().postData(
        '/api/v1/auth/email-otp/verify',
        body,
      );
      if (!mounted) return;
      if (r.statusCode != 200 || r.body is! Map || r.body['success'] != true) {
        _message(_responseMessage(r, 'email_otp_wrong_code'.tr), error: true);
        return;
      }

      final meta = r.body is Map && r.body['meta'] is Map
          ? Map<String, dynamic>.from(r.body['meta'])
          : <String, dynamic>{};
      _challengeId = meta['challenge_id']?.toString() ?? _challengeId;
      _verificationToken = meta['verification_token']?.toString();
      final expires = int.tryParse('${meta['verification_expires_in_seconds']}');
      if (_challengeId?.length != 26 || (_verificationToken?.length ?? 0) < 32 || expires == null || expires <= 0) {
        _message('email_otp_invalid_session'.tr, error: true);
        return;
      }
      _verificationExpiresAt = DateTime.now().add(Duration(seconds: expires));
      _passwordRequiredForPin = _pinMode && meta['password_required'] != false;
      _appliedHoldHours = 0;

      _currentPassword.clear();
      _secret.clear();
      _confirm.clear();
      setState(() => _stage = 2);
    } catch (_) {
      _message('email_otp_connection_failed'.tr, error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _finishRecovery() async {
    if (_busy) return;

    final value = _pinMode ? _secret.text.trim() : _secret.text;
    final confirm = _pinMode ? _confirm.text.trim() : _confirm.text;
    if (_pinMode) {
      if (_passwordRequiredForPin && _currentPassword.text.isEmpty) {
        _message('email_identity_password_required'.tr, error: true);
        return;
      }
      if (!RegExp(r'^\d{4,6}$').hasMatch(value)) {
        _message('email_otp_pin_format'.tr, error: true);
        return;
      }
      if (_weakPins.contains(value)) {
        _message('auth_activate_pin_weak'.tr, error: true);
        return;
      }
    } else {
      if (value.length < 8 || value.length > 64) {
        _message('auth_activate_password_min'.tr, error: true);
        return;
      }
      if (RegExp(r'^\d+$').hasMatch(value)) {
        _message('auth_activate_password_non_numeric'.tr, error: true);
        return;
      }
    }
    if (value != confirm) {
      _message('email_otp_mismatch'.tr, error: true);
      return;
    }

    if (_smsMode) {
      await _finishSmsPasswordReset(value, confirm);
    } else {
      await _finishEmailRecovery(value, confirm);
    }
  }

  Future<void> _finishSmsPasswordReset(String value, String confirm) async {
    final phone = _validPhone();
    if (phone == null || _verifiedSmsOtp == null) {
      _message('email_otp_expired_session'.tr, error: true);
      setState(() => _stage = 0);
      return;
    }

    setState(() => _busy = true);
    try {
      final r = await Get.find<ApiClient>().putData(
        AppConstants.customerForgetPassReset,
        {
          'phone': phone,
          'otp': _verifiedSmsOtp,
          'password': value,
          'confirm_password': confirm,
        },
      );
      if (!mounted) return;
      if (r.statusCode != 200) {
        _message(_responseMessage(r, 'email_otp_action_failed'.tr), error: true);
        if (r.statusCode == 400 || r.statusCode == 410) {
          _verifiedSmsOtp = null;
          setState(() => _stage = 0);
        }
        return;
      }

      await AmialBiometricSetupScreen.clearSavedCredentials();
      if (Get.isRegistered<AuthRepo>()) {
        final repo = Get.find<AuthRepo>();
        await repo.removeUserToken();
        await repo.removeUserData();
      }
      if (!mounted) return;
      setState(() => _stage = 3);
    } catch (_) {
      _message('email_otp_connection_failed'.tr, error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _finishEmailRecovery(String value, String confirm) async {
    final email = _validEmail();
    if (email == null || _challengeId == null || _verificationToken == null
        || _verificationExpiresAt == null || !DateTime.now().isBefore(_verificationExpiresAt!)) {
      _message('email_otp_expired_session'.tr, error: true);
      setState(() => _stage = 0);
      return;
    }

    setState(() => _busy = true);
    try {
      final endpoint = _pinMode
          ? '/api/v1/auth/pin-recovery/email'
          : '/api/v1/auth/password-reset/email';
      final body = <String, dynamic>{
        'challenge_id': _challengeId,
        'email': email,
        'verification_token': _verificationToken,
        if (_pinMode) 'identification_number': _identity.text.trim(),
        if (_pinMode) 'in_person_code': _handoff.text.trim().toLowerCase(),
        if (_pinMode) 'new_pin': value else 'password': value,
        if (_pinMode) 'new_pin_confirmation': confirm else 'password_confirmation': confirm,
        if (_pinMode && _passwordRequiredForPin) 'current_password': _currentPassword.text,
      };

      final r = await Get.find<ApiClient>().postData(endpoint, body);
      if (!mounted) return;
      if (r.statusCode != 200 || r.body is! Map || r.body['success'] != true) {
        _message(_responseMessage(r, 'email_otp_action_failed'.tr), error: true);
        if (r.statusCode == 409 || r.statusCode == 410 || r.statusCode == 429) {
          _verificationToken = null;
          _verificationExpiresAt = null;
          setState(() => _stage = 0);
        }
        return;
      }

      final resMeta = r.body['meta'] is Map
          ? Map<String, dynamic>.from(r.body['meta'])
          : <String, dynamic>{};
      _appliedHoldHours = resMeta['security_hold_applied'] == true
          ? (int.tryParse('${resMeta['security_hold_hours'] ?? 0}') ?? 0)
          : 0;

      if (!_pinMode) {
        await AmialBiometricSetupScreen.clearSavedCredentials();
      }
      if (Get.isRegistered<AuthRepo>()) {
        final repo = Get.find<AuthRepo>();
        await repo.removeUserToken();
        await repo.removeUserData();
      }
      if (!mounted) return;
      setState(() => _stage = 3);
    } catch (_) {
      _message('email_otp_connection_failed'.tr, error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: context.amialBg,
      appBar: AppBar(
        title: Text(_pinMode ? 'email_otp_pin_recovery'.tr : 'email_otp_password_recovery'.tr),
        backgroundColor: context.amialSurface,
        foregroundColor: context.amialText,
        elevation: 0,
      ),
      body: SafeArea(
        child: Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 520),
            child: SingleChildScrollView(
              padding: const EdgeInsets.all(20),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  const Center(child: CustomLogoWidget(height: 54)),
                  const SizedBox(height: 22),
                  if (_stage == 0) _startCard(),
                  if (_stage == 1) _otpCard(),
                  if (_stage == 2) _newSecretCard(),
                  if (_stage == 3) _successCard(),
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }

  Widget _startCard() => Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            _smsMode
                ? 'sms_otp_secure_recovery'.tr
                : 'email_otp_secure_recovery'.tr,
            textAlign: TextAlign.center,
            style: TextStyle(
              fontSize: 22,
              fontWeight: FontWeight.w700,
              color: context.amialText,
            ),
          ),
          const SizedBox(height: 8),
          Text(
            'email_otp_support_privacy'.tr,
            textAlign: TextAlign.center,
            style: TextStyle(color: context.amialTextMuted, height: 1.5),
          ),
          const SizedBox(height: 22),
          SegmentedButton<String>(
            segments: [
              ButtonSegment(
                value: 'password_reset',
                label: Text('email_otp_password'.tr),
                icon: const Icon(Icons.lock_outline),
              ),
              ButtonSegment(
                value: 'pin_recovery',
                label: Text('email_otp_pin'.tr),
                icon: const Icon(Icons.pin_outlined),
              ),
            ],
            selected: {_purpose},
            onSelectionChanged: _busy
                ? null
                : (s) => setState(() {
                      _purpose = s.first;
                      if (_purpose == 'pin_recovery') {
                        _channel = 'email';
                      }
                    }),
          ),
          if (!_pinMode) ...[
            const SizedBox(height: 12),
            SegmentedButton<String>(
              segments: [
                ButtonSegment(
                  value: 'sms',
                  label: Text('recovery_channel_sms'.tr),
                  icon: const Icon(Icons.sms_outlined),
                ),
                ButtonSegment(
                  value: 'email',
                  label: Text('recovery_channel_email'.tr),
                  icon: const Icon(Icons.email_outlined),
                ),
              ],
              selected: {_channel},
              onSelectionChanged: _busy
                  ? null
                  : (s) => setState(() => _channel = s.first),
            ),
          ],
          const SizedBox(height: 20),
          if (_smsMode) ...[
            TextField(
              key: const Key('recovery-phone-field'),
              controller: _phone,
              enabled: !_busy,
              keyboardType: TextInputType.phone,
              textDirection: TextDirection.ltr,
              autocorrect: false,
              inputFormatters: [
                const ArabicDigitsNormalizingFormatter(),
                FilteringTextInputFormatter.allow(RegExp(r'[0-9+]')),
              ],
              decoration: InputDecoration(
                labelText: 'sms_otp_account_phone'.tr,
                hintText: 'sms_otp_phone_hint'.tr,
                border: const OutlineInputBorder(),
                prefixIcon: const Icon(Icons.phone_android_outlined),
              ),
            ),
            const SizedBox(height: 8),
            Text(
              'sms_otp_fallback_notice'.tr,
              style: TextStyle(color: context.amialTextMuted, height: 1.5),
            ),
          ] else ...[
            TextField(
              key: const Key('recovery-email-field'),
              controller: _email,
              enabled: !_busy,
              keyboardType: TextInputType.emailAddress,
              textDirection: TextDirection.ltr,
              autocorrect: false,
              decoration: InputDecoration(
                labelText: 'email_otp_account_email'.tr,
                hintText: 'name@example.com',
                border: const OutlineInputBorder(),
                prefixIcon: const Icon(Icons.email_outlined),
              ),
            ),
            const SizedBox(height: 8),
            Text(
              'email_otp_no_verified_email_contact_support'.tr,
              style: TextStyle(color: context.amialTextMuted, height: 1.5),
            ),
          ],
          const SizedBox(height: 16),
          if (_pinMode)
            TextField(key: const Key('recovery-id-field'), controller: _identity, obscureText: true, keyboardType: TextInputType.number,
                decoration: InputDecoration(labelText: 'pin_recovery_registered_id'.tr)),
          FilledButton.icon(
            key: const Key('recovery-send-btn'),
            onPressed: _busy || _resendSeconds > 0 ? null : _requestCode,
            icon: _busy
                ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2))
                : const Icon(Icons.send_outlined),
            label: Text(_resendSeconds > 0
                ? 'email_otp_resend_wait'.trParams({'seconds': '$_resendSeconds'})
                : 'email_otp_send'.tr),
          ),
          if (_pinMode) ...[
            Text('pin_recovery_in_person_hint'.tr),
            const SizedBox(height: 10),
            OutlinedButton.icon(
              onPressed: _busy ? null : _useSupportCode,
              icon: const Icon(Icons.support_agent_outlined),
              label: Text('email_otp_support_code'.tr),
            ),
          ],
        ],
      );

  Widget _otpCard() => Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            'email_otp_enter_code'.tr,
            textAlign: TextAlign.center,
            style: TextStyle(
              fontSize: 22,
              fontWeight: FontWeight.w700,
              color: context.amialText,
            ),
          ),
          const SizedBox(height: 8),
          Text(
            _smsMode
                ? 'sms_otp_inbox_hint'.trParams({
                    'phone': _validPhone() ?? _phone.text.trim(),
                    'seconds': '$_codeTtlSeconds',
                  })
                : 'email_otp_inbox_hint'.trParams({
                    'email': _email.text.trim(),
                    'seconds': '$_codeTtlSeconds',
                  }),
            textAlign: TextAlign.center,
            style: TextStyle(color: context.amialTextMuted, height: 1.5),
          ),
          const SizedBox(height: 22),
          TextField(
            key: const Key('recovery-otp-field'),
            controller: _otp,
            keyboardType: TextInputType.number,
            textAlign: TextAlign.center,
            maxLength: 6,
            inputFormatters: [
              const ArabicDigitsNormalizingFormatter(),
              FilteringTextInputFormatter.digitsOnly,
            ],
            style: TextStyle(
              fontSize: 26,
              letterSpacing: 8,
              fontWeight: FontWeight.w700,
              color: context.amialText,
            ),
            decoration: InputDecoration(
              labelText: 'email_otp_code'.tr,
              counterText: '',
              border: const OutlineInputBorder(),
            ),
          ),
          const SizedBox(height: 16),
          FilledButton(
            key: const Key('recovery-verify-btn'),
            onPressed: _busy ? null : _verifyCode,
            child: _busy
                ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2))
                : Text('email_otp_verify'.tr),
          ),
          const SizedBox(height: 10),
          TextButton(
            onPressed: _busy || _resendSeconds > 0 ? null : _requestCode,
            child: Text(
              _resendSeconds > 0
                  ? 'email_otp_resend_wait'.trParams({'seconds': '$_resendSeconds'})
                  : 'email_otp_resend'.tr,
            ),
          ),
          TextButton(
            onPressed: _busy ? null : () => setState(() => _stage = 0),
            child: Text(_smsMode
                ? 'sms_otp_change_method'.tr
                : 'email_otp_change_recovery'.tr),
          ),
        ],
      );

  Widget _newSecretCard() => Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            _pinMode ? 'email_otp_choose_pin'.tr : 'email_otp_choose_password'.tr,
            textAlign: TextAlign.center,
            style: TextStyle(
              fontSize: 22,
              fontWeight: FontWeight.w700,
              color: context.amialText,
            ),
          ),
          const SizedBox(height: 10),
          Text(
            _pinMode
                ? (_passwordRequiredForPin
                    ? 'email_otp_pin_password_hint'.tr
                    : 'email_otp_pin_privacy'.tr)
                : 'email_otp_session_notice'.tr,
            textAlign: TextAlign.center,
            style: TextStyle(color: context.amialTextMuted, height: 1.5),
          ),
          if (_pinMode && !_passwordRequiredForPin) ...[
            TextField(controller: _handoff, obscureText: true, autocorrect: false, enableSuggestions: false,
                decoration: InputDecoration(labelText: 'pin_recovery_in_person_code'.tr)),
          ],
          const SizedBox(height: 22),
          if (_pinMode && _passwordRequiredForPin) ...[
            TextField(
              key: const Key('recovery-current-password-field'),
              controller: _currentPassword,
              keyboardType: TextInputType.visiblePassword,
              autocorrect: false,
              enableSuggestions: false,
              obscureText: _obscureCurrentPassword,
              maxLength: 128,
              decoration: InputDecoration(
                labelText: 'email_identity_password'.tr,
                counterText: '',
                border: const OutlineInputBorder(),
                suffixIcon: IconButton(
                  onPressed: () => setState(
                    () => _obscureCurrentPassword = !_obscureCurrentPassword,
                  ),
                  icon: Icon(
                    _obscureCurrentPassword
                        ? Icons.visibility_outlined
                        : Icons.visibility_off_outlined,
                  ),
                ),
              ),
            ),
            const SizedBox(height: 12),
          ],
          TextField(
            key: const Key('recovery-secret-field'),
            controller: _secret,
            keyboardType: _pinMode ? TextInputType.number : TextInputType.visiblePassword,
            autocorrect: false,
            enableSuggestions: false,
            obscureText: _obscure,
            maxLength: _pinMode ? 6 : 64,
            inputFormatters: _pinMode
                ? [
                    const ArabicDigitsNormalizingFormatter(),
                    FilteringTextInputFormatter.digitsOnly,
                  ]
                : null,
            decoration: InputDecoration(
              labelText: _pinMode ? 'email_otp_new_pin'.tr : 'email_otp_new_password'.tr,
              counterText: '',
              border: const OutlineInputBorder(),
              suffixIcon: IconButton(
                onPressed: () => setState(() => _obscure = !_obscure),
                icon: Icon(_obscure ? Icons.visibility_outlined : Icons.visibility_off_outlined),
              ),
            ),
          ),
          const SizedBox(height: 12),
          TextField(
            key: const Key('recovery-confirm-field'),
            controller: _confirm,
            keyboardType: _pinMode ? TextInputType.number : TextInputType.visiblePassword,
            autocorrect: false,
            enableSuggestions: false,
            obscureText: _obscure,
            maxLength: _pinMode ? 6 : 64,
            inputFormatters: _pinMode
                ? [
                    const ArabicDigitsNormalizingFormatter(),
                    FilteringTextInputFormatter.digitsOnly,
                  ]
                : null,
            decoration: InputDecoration(
              labelText: _pinMode ? 'email_otp_confirm_pin'.tr : 'email_otp_confirm_password'.tr,
              counterText: '',
              border: const OutlineInputBorder(),
            ),
          ),
          const SizedBox(height: 16),
          FilledButton(
            key: const Key('recovery-finish-btn'),
            onPressed: _busy ? null : _finishRecovery,
            child: _busy
                ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2))
                : Text(_pinMode ? 'email_otp_set_pin'.tr : 'email_otp_change_password'.tr),
          ),
          TextButton(
            onPressed: _busy
                ? null
                : () => setState(() {
                      _stage = 0;
                      _verificationToken = null;
                      _verificationExpiresAt = null;
                      _verifiedSmsOtp = null;
                    }),
            child: Text(_smsMode
                ? 'sms_otp_change_method'.tr
                : 'email_otp_change_recovery'.tr),
          ),
        ],
      );

  Widget _successCard() => Column(
        children: [
          Icon(Icons.verified_user_outlined, size: 72, color: context.amialAccent),
          const SizedBox(height: 18),
          Text(
            _pinMode ? 'email_otp_pin_success'.tr : 'email_otp_password_success'.tr,
            textAlign: TextAlign.center,
            style: TextStyle(
              fontSize: 22,
              fontWeight: FontWeight.w700,
              color: context.amialText,
            ),
          ),
          const SizedBox(height: 10),
          Text(
            'email_otp_sessions_ended'.tr,
            textAlign: TextAlign.center,
            style: TextStyle(color: context.amialTextMuted, height: 1.5),
          ),
          if (_pinMode && _appliedHoldHours > 0) ...[
            const SizedBox(height: 12),
            Container(
              key: const Key('recovery-security-hold-banner'),
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: Colors.amber.withValues(alpha: 0.14),
                borderRadius: BorderRadius.circular(10),
                border: Border.all(color: Colors.amber.shade700),
              ),
              child: Text(
                'email_otp_pin_hold_notice'
                    .trParams({'hours': '$_appliedHoldHours'}),
                textAlign: TextAlign.center,
                style: TextStyle(color: context.amialText, height: 1.5),
              ),
            ),
          ],
          const SizedBox(height: 24),
          SizedBox(
            width: double.infinity,
            child: FilledButton(
              onPressed: () => Get.offAllNamed(RouteHelper.getUnifiedLoginRoute()),
              child: Text('email_otp_back_login'.tr),
            ),
          ),
        ],
      );
}
