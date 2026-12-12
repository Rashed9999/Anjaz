import 'package:amial_pay/data/api/api_client.dart';
import 'package:amial_pay/features/forget_pin/screens/forget_pin_screen.dart';
import 'package:amial_pay/util/app_constants.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';

class _SmsRecoveryFakeApiClient extends GetxService implements ApiClient {
  final List<Map<String, dynamic>> calls = [];

  @override
  Future<Response> postData(
    String uri,
    dynamic body, {
    Map<String, String>? headers,
    String? idempotencyKey,
    String? correlationId,
  }) async {
    calls.add({
      'method': 'POST',
      'uri': uri,
      'body': body is Map ? Map<String, dynamic>.from(body) : <String, dynamic>{},
    });
    if (uri == AppConstants.customerForgetPassOtpUri) {
      return const Response(
        statusCode: 200,
        body: {
          'success': true,
          'code': 'OTP_SENT',
          'message': 'تم إرسال رمز التحقق عبر رسالة SMS إلى رقم هاتفك.',
          'meta': {'resend_after_seconds': 60, 'expires_in_seconds': 300},
        },
      );
    }
    if (uri == AppConstants.customerForgetPassVerification) {
      return const Response(
        statusCode: 200,
        body: {'success': true, 'message': 'OTP found, you can proceed'},
      );
    }
    if (uri == '/api/v1/auth/email-otp/request') {
      return const Response(
        statusCode: 200,
        body: {
          'success': true,
          'code': 'OTP_SENT',
          'meta': {
            'challenge_id': '01J9STOLENPHONESHIELD00001',
            'resend_after_seconds': 60,
            'expires_in_seconds': 300,
          },
        },
      );
    }
    if (uri == '/api/v1/auth/email-otp/verify') {
      return const Response(
        statusCode: 200,
        body: {
          'success': true,
          'code': 'OTP_VERIFIED',
          'meta': {
            'challenge_id': '01J9STOLENPHONESHIELD00001',
            'verification_token': 'vtoken_012345678901234567890123456789012345',
            'verification_expires_in_seconds': 600,
            'password_required': true,
          },
        },
      );
    }
    if (uri == '/api/v1/auth/pin-recovery/email') {
      return const Response(
        statusCode: 200,
        body: {
          'success': true,
          'code': 'PIN_RESET',
          'meta': {
            'security_hold_applied': true,
            'security_hold_hours': 24,
          },
        },
      );
    }
    return const Response(statusCode: 404, body: {'success': false});
  }

  @override
  Future<Response> putData(
    String uri,
    dynamic body, {
    Map<String, dynamic>? query,
    String? contentType,
    Map<String, String>? headers,
    Function(dynamic)? decoder,
    Function(double)? uploadProgress,
  }) async {
    calls.add({
      'method': 'PUT',
      'uri': uri,
      'body': body is Map ? Map<String, dynamic>.from(body) : <String, dynamic>{},
    });
    if (uri == AppConstants.customerForgetPassReset) {
      return const Response(
        statusCode: 200,
        body: {'success': true, 'message': 'Password changed successfully.'},
      );
    }
    return const Response(statusCode: 404, body: {'success': false});
  }

  @override
  dynamic noSuchMethod(Invocation invocation) => null;
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  const secureStorageChannel =
      MethodChannel('plugins.it_nomads.com/flutter_secure_storage');

  setUp(() {
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(secureStorageChannel, (_) async => null);
  });

  tearDown(() {
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
        .setMockMethodCallHandler(secureStorageChannel, null);
    Get.reset();
  });

  testWidgets('استعادة كلمة المرور تبدأ برقم الهاتف (SMS) وتكمل المسار حتى النجاح',
      (tester) async {
    final api = _SmsRecoveryFakeApiClient();
    Get.put<ApiClient>(api);

    await tester.pumpWidget(
      const GetMaterialApp(
        home: ForgetPinScreen(
          phoneNumber: '771234567',
          countryCode: '+967',
        ),
      ),
    );
    await tester.pumpAndSettle();

    // الحقل الافتراضي هو رقم الهاتف ومُعبَّأ مسبقاً من شاشة الدخول.
    expect(find.byKey(const Key('recovery-phone-field')), findsOneWidget);
    expect(find.byKey(const Key('recovery-email-field')), findsNothing);
    expect(find.text('771234567'), findsOneWidget);

    // الخطوة 1: طلب رمز SMS (لا نستعمل pumpAndSettle لأن مؤقت إعادة الإرسال الدوري يعمل 60 ثانية)
    await tester.tap(find.byKey(const Key('recovery-send-btn')));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 300));

    expect(api.calls.length, 1);
    expect(api.calls[0]['method'], 'POST');
    expect(api.calls[0]['uri'], AppConstants.customerForgetPassOtpUri);
    expect(api.calls[0]['body']['phone'], '+967771234567');

    // الخطوة 2: إدخال الرمز والتحقق منه
    expect(find.byKey(const Key('recovery-otp-field')), findsOneWidget);
    await tester.enterText(find.byKey(const Key('recovery-otp-field')), '654321');
    await tester.tap(find.byKey(const Key('recovery-verify-btn')));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 300));

    expect(api.calls.length, 2);
    expect(api.calls[1]['uri'], AppConstants.customerForgetPassVerification);
    expect(api.calls[1]['body'], {'phone': '+967771234567', 'otp': '654321'});

    // الخطوة 3: تعيين كلمة المرور الجديدة
    expect(find.byKey(const Key('recovery-secret-field')), findsOneWidget);
    await tester.enterText(
      find.byKey(const Key('recovery-secret-field')),
      'Amial#2026Pass',
    );
    await tester.enterText(
      find.byKey(const Key('recovery-confirm-field')),
      'Amial#2026Pass',
    );
    await tester.tap(find.byKey(const Key('recovery-finish-btn')));
    for (var i = 0; i < 6; i++) {
      await tester.pump(const Duration(milliseconds: 50));
    }

    expect(api.calls.length, 3);
    expect(api.calls[2]['method'], 'PUT');
    expect(api.calls[2]['uri'], AppConstants.customerForgetPassReset);
    expect(api.calls[2]['body'], {
      'phone': '+967771234567',
      'otp': '654321',
      'password': 'Amial#2026Pass',
      'confirm_password': 'Amial#2026Pass',
    });

    // المرحلة 4: بطاقة النجاح
    expect(find.byIcon(Icons.verified_user_outlined), findsOneWidget);
  });

  testWidgets('يمكن التبديل إلى البريد الإلكتروني عند الحاجة', (tester) async {
    Get.put<ApiClient>(_SmsRecoveryFakeApiClient());

    await tester.pumpWidget(
      const GetMaterialApp(home: ForgetPinScreen()),
    );
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('recovery-phone-field')), findsOneWidget);

    await tester.tap(find.text('recovery_channel_email'));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('recovery-email-field')), findsOneWidget);
    expect(find.byKey(const Key('recovery-phone-field')), findsNothing);
  });

  testWidgets('استعادة رمز PIN الذاتية تطلب كلمة المرور الحالية وتعرض إشعار الحجز المالي الاحترازي',
      (tester) async {
    final api = _SmsRecoveryFakeApiClient();
    Get.put<ApiClient>(api);

    await tester.pumpWidget(
      const GetMaterialApp(home: ForgetPinScreen()),
    );
    await tester.pumpAndSettle();

    await tester.tap(find.text('email_otp_pin'));
    await tester.pumpAndSettle();

    await tester.enterText(
      find.byKey(const Key('recovery-email-field')),
      'customer@amialpay.com',
    );
    await tester.enterText(find.byKey(const Key('recovery-id-field')), '870123458');
    await tester.ensureVisible(find.byKey(const Key('recovery-send-btn')));
    await tester.tap(find.byKey(const Key('recovery-send-btn')));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 300));

    await tester.enterText(find.byKey(const Key('recovery-otp-field')), '123456');
    await tester.tap(find.byKey(const Key('recovery-verify-btn')));
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 300));

    expect(find.byKey(const Key('recovery-current-password-field')), findsOneWidget);
    await tester.enterText(
      find.byKey(const Key('recovery-current-password-field')),
      'Secret#2026',
    );
    await tester.enterText(
      find.byKey(const Key('recovery-secret-field')),
      '739582',
    );
    await tester.enterText(
      find.byKey(const Key('recovery-confirm-field')),
      '739582',
    );
    await tester.tap(find.byKey(const Key('recovery-finish-btn')));
    for (var i = 0; i < 6; i++) {
      await tester.pump(const Duration(milliseconds: 50));
    }

    expect(api.calls.last['uri'], '/api/v1/auth/pin-recovery/email');
    expect(api.calls.last['body']['current_password'], 'Secret#2026');
    expect(api.calls.last['body']['new_pin'], '739582');
    expect(find.byKey(const Key('recovery-security-hold-banner')), findsOneWidget);
  });
}
