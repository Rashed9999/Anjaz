import 'package:amial_pay/data/api/api_client.dart';
import 'package:amial_pay/features/auth/widgets/governorate_picker.dart';
import 'package:amial_pay/features/kyc_verification/controllers/verification_center_controller.dart';
import 'package:amial_pay/features/kyc_verification/widgets/yemen_residence_picker.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';

class _FailingRegionsApiClient extends GetxService implements ApiClient {
  @override
  Future<Response> getData(
    String uri, {
    Map<String, dynamic>? query,
    Map<String, String>? headers,
  }) async {
    return const Response(statusCode: 500, body: {'success': false});
  }

  @override
  dynamic noSuchMethod(Invocation invocation) => null;
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  tearDown(() {
    GovernoratePicker.cache = null;
    Get.reset();
  });

  test('خيارات دليل السكن الافتراضية تشمل فاتورة الكهرباء والمياه والهاتف', () {
    final codes = VerificationCenterController.defaultResidenceOptions
        .map((e) => e['code'])
        .toList();
    expect(codes, contains('electricity_bill'));
    expect(codes, contains('water_bill'));
    expect(codes, contains('phone_bill'));
  });

  testWidgets('اختيار المحافظة يُظهر المديريات حتى عند تعذّر الخادم عبر البيانات المضمّنة',
      (tester) async {
    Get.put<ApiClient>(_FailingRegionsApiClient());
    YemenResidenceSelection? picked;

    await tester.pumpWidget(
      MaterialApp(
        home: Directionality(
          textDirection: TextDirection.rtl,
          child: Scaffold(
            body: Padding(
              padding: const EdgeInsets.all(16),
              child: YemenResidencePicker(
                onChanged: (selection) => picked = selection,
              ),
            ),
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();

    // افتح قائمة المحافظات واختر عدن
    await tester.tap(find.byType(DropdownButtonFormField<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('عدن').last);
    await tester.pumpAndSettle();

    expect(picked?.governorateCode, 'YE-AD');

    // افتح قائمة المديريات واختر مديرية دار سعد من البيانات المضمّنة
    await tester.tap(find.byType(DropdownButtonFormField<int>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('دار سعد').last);
    await tester.pumpAndSettle();

    expect(picked?.hasRequired, isTrue);
    expect(picked?.districtName, 'دار سعد');
    expect(picked?.districtId, isNotNull);
  });
}
