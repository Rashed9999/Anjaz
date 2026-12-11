import 'package:amial_pay/common/models/config_model.dart';
import 'package:amial_pay/features/splash/widgets/amial_force_update_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  group('AmialAppControl model & semantic version guard', () {
    test('parses defaults safely when amial_app_control is absent', () {
      final cfg = ConfigModel.fromJson(<String, dynamic>{});
      final ctrl = cfg.amialAppControl!;
      expect(ctrl.forceUpdate, isFalse);
      expect(ctrl.customerRegistrationOpen, isTrue);
      expect(ctrl.isCardVisible('bill_pay'), isTrue);
      expect(ctrl.isCardVisible('safe_payment'), isTrue);
      expect(ctrl.isServiceIntakeOpen('send_money'), isTrue);
      expect(ctrl.maintenanceBannerAr, isEmpty);
    });

    test('parses live Admin Panel runtime projection and enforces card/service flags', () {
      final cfg = ConfigModel.fromJson({
        'amial_app_control': {
          'min_version': '2.0.0',
          'latest_version': '2.1.0',
          'force_update': true,
          'update_url': 'https://amialpay.com/download',
          'customer_registration_open': false,
          'public_merchant_freeze': true,
          'maintenance_banner_ar': 'صيانة مجدولة لخدمة الفواتير الساعة ١١ مساءً',
          'support': {
            'phone': '+967777111222',
            'whatsapp': '967777111222',
          },
          'cards': {
            'bill_pay': false,
            'safe_payment': true,
            'donations': true,
            'family_fund': false,
          },
          'services': {
            'send_money': {'intake_open': false, 'mode': 'PAUSE_NEW'},
            'safe_payment': {'intake_open': true, 'mode': 'RUNNING'},
          },
        },
      });

      final ctrl = cfg.amialAppControl!;
      expect(ctrl.customerRegistrationOpen, isFalse);
      expect(ctrl.isCardVisible('bill_pay'), isFalse);
      expect(ctrl.isCardVisible('family_fund'), isFalse);
      expect(ctrl.isCardVisible('safe_payment'), isTrue);
      expect(ctrl.hasAnyHubCardVisible, isTrue);
      expect(ctrl.isServiceIntakeOpen('send_money'), isFalse);
      expect(ctrl.serviceMode('send_money'), 'PAUSE_NEW');
      expect(ctrl.isServiceIntakeOpen('safe_payment'), isTrue);
      expect(ctrl.supportPhone, '+967777111222');
      expect(ctrl.supportWhatsapp, '967777111222');
      expect(ctrl.maintenanceBannerAr, contains('صيانة مجدولة'));

      // Version comparison checks (reverse + forward)
      expect(ctrl.requiresForceUpdateFor('1.97.1+1971'), isTrue);
      expect(ctrl.requiresForceUpdateFor('1.99.9'), isTrue);
      expect(ctrl.requiresForceUpdateFor('2.0.0'), isFalse);
      expect(ctrl.requiresForceUpdateFor('2.1.0'), isFalse);
    });
  });

  testWidgets('AmialForceUpdateScreen displays required version and update CTA',
      (WidgetTester tester) async {
    await tester.pumpWidget(
      const MaterialApp(
        home: Directionality(
          textDirection: TextDirection.rtl,
          child: AmialForceUpdateScreen(
            currentVersion: '1.97.1',
            requiredVersion: '2.0.0',
            updateUrl: 'https://amialpay.com/download',
          ),
        ),
      ),
    );

    expect(find.text('تحديث مطلوب لتطبيق أميال باي'), findsOneWidget);
    expect(find.textContaining('2.0.0'), findsOneWidget);
    expect(find.textContaining('1.97.1'), findsOneWidget);
    expect(find.byKey(const Key('amial-force-update-button')), findsOneWidget);
  });
}
