import 'dart:convert';

import 'package:amial_pay/data/api/api_client.dart';
import 'package:amial_pay/features/auth/widgets/governorate_picker.dart';
import 'package:amial_pay/theme/amial_colors.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:get/get.dart';

class YemenResidenceSelection {
  final String? governorateCode;
  final int? districtId;
  final String? districtName;

  const YemenResidenceSelection({
    this.governorateCode,
    this.districtId,
    this.districtName,
  });

  bool get hasRequired =>
      governorateCode != null &&
      governorateCode!.isNotEmpty &&
      districtId != null;
}

/// AMIAL-YEMEN-REGIONS-002
///
/// عنوان العميل المنظم يقتصر على:
/// محافظة -> مديرية.
/// اسم الحي/المنطقة والعنوان التفصيلي يكتبهما العميل نصياً في الشاشة.
///
/// يجلب المديريات من الخادم أولاً، ويسقط تلقائياً على الملف المضمّن
/// (`assets/data/yemen_regions_compact.json`) عند تعذّر الاتصال حتى تظهر
/// قائمة المديريات فور اختيار أي محافظة بلا توقّف.
class YemenResidencePicker extends StatefulWidget {
  final ValueChanged<YemenResidenceSelection> onChanged;
  final bool enabled;

  const YemenResidencePicker({
    super.key,
    required this.onChanged,
    this.enabled = true,
  });

  @override
  State<YemenResidencePicker> createState() => _YemenResidencePickerState();
}

class _YemenResidencePickerState extends State<YemenResidencePicker> {
  static Map<String, dynamic>? _bundledRegionsCache;

  String? _governorate;
  int? _districtId;
  List<Map<String, dynamic>> _districts = const [];
  bool _loadingDistricts = false;
  String? _loadError;

  Future<List<Map<String, dynamic>>> _loadBundledDistricts(
      String governorate) async {
    try {
      if (_bundledRegionsCache == null) {
        final rawJson =
            await rootBundle.loadString('assets/data/yemen_regions_compact.json');
        final decoded = jsonDecode(rawJson);
        if (decoded is Map<String, dynamic>) {
          _bundledRegionsCache = decoded;
        }
      }
      final govs = _bundledRegionsCache?['governorates'];
      if (govs is! Map) return const [];
      final gov = govs[governorate];
      if (gov is! Map) return const [];
      final raw = gov['districts'];
      if (raw is! List) return const [];

      return raw
          .whereType<Map>()
          .map((d) => <String, dynamic>{
                'id': _asInt(d['id']),
                'name_ar': d['ar']?.toString() ?? d['name_ar']?.toString() ?? '—',
                'name_en': d['en']?.toString() ?? d['name_en']?.toString() ?? '',
              })
          .where((d) => _asInt(d['id']) > 0)
          .toList();
    } catch (_) {
      return const [];
    }
  }

  Future<List<Map<String, dynamic>>> _loadDistricts(String governorate) async {
    try {
      if (Get.isRegistered<ApiClient>()) {
        final response = await Get.find<ApiClient>().getData(
          '/api/v1/amial/geo/yemen/districts?governorate=$governorate',
        );
        if (response.statusCode == 200 && response.body is Map) {
          final raw = response.body['data'];
          if (raw is List && raw.isNotEmpty) {
            return raw
                .whereType<Map>()
                .map((e) => Map<String, dynamic>.from(e))
                .toList();
          }
        }
      }
    } catch (_) {
      // نسقط على الملف المضمّن أدناه.
    }

    return _loadBundledDistricts(governorate);
  }

  void _emit() {
    Map<String, dynamic>? district;
    for (final item in _districts) {
      if (_asInt(item['id']) == _districtId) {
        district = item;
        break;
      }
    }

    widget.onChanged(
      YemenResidenceSelection(
        governorateCode: _governorate,
        districtId: _districtId,
        districtName: district?['name_ar']?.toString(),
      ),
    );
  }

  Future<void> _selectGovernorate(String? value) async {
    setState(() {
      _governorate = value;
      _districtId = null;
      _districts = const [];
      _loadError = null;
      _loadingDistricts = value != null;
    });
    _emit();

    if (value == null) return;

    try {
      final rows = await _loadDistricts(value);
      if (!mounted || _governorate != value) return;
      setState(() {
        _districts = rows;
        _loadError =
            rows.isEmpty ? 'residence_district_load_failed'.tr : null;
      });
    } catch (_) {
      if (!mounted || _governorate != value) return;
      setState(() {
        _districts = const [];
        _loadError = 'residence_district_load_failed'.tr;
      });
    } finally {
      if (mounted && _governorate == value) {
        setState(() => _loadingDistricts = false);
      }
    }
  }

  void _selectDistrict(int? value) {
    setState(() => _districtId = value);
    _emit();
  }

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        GovernoratePicker(
          label: 'محافظة السكن الحالية',
          value: _governorate,
          helper:
              'اختر مكان إقامتك الفعلي. المحافظة غير المدعومة لا تمنع التسجيل أو التوثيق.',
          onChanged:
              widget.enabled ? (value) => _selectGovernorate(value) : null,
        ),
        const SizedBox(height: 4),
        _districtDropdown(context),
      ],
    );
  }

  Widget _districtDropdown(BuildContext context) {
    if (_loadingDistricts) {
      return const InputDecorator(
        decoration: InputDecoration(
          labelText: 'المديرية *',
          border: OutlineInputBorder(),
        ),
        child: Row(
          children: [
            SizedBox(
              width: 18,
              height: 18,
              child: CircularProgressIndicator(strokeWidth: 2),
            ),
            SizedBox(width: 10),
            Text('جاري تحميل المديريات...'),
          ],
        ),
      );
    }

    if (_loadError != null && _governorate != null) {
      return InputDecorator(
        decoration: const InputDecoration(
          labelText: 'المديرية *',
          border: OutlineInputBorder(),
        ),
        child: Row(
          children: [
            Expanded(
              child: Text(
                _loadError!,
                style: TextStyle(color: context.amialTextSecondary, fontSize: 13),
              ),
            ),
            TextButton(
              onPressed: () => _selectGovernorate(_governorate),
              child: Text('residence_district_retry'.tr),
            ),
          ],
        ),
      );
    }

    return DropdownButtonFormField<int>(
      key: ValueKey('residence-district-${_governorate ?? 'none'}'),
      value: _districtId,
      isExpanded: true,
      style: TextStyle(fontSize: 14, color: context.amialText),
      decoration: InputDecoration(
        labelText: 'المديرية *',
        helperText: _governorate == null
            ? 'residence_district_select_gov_first_helper'.tr
            : 'residence_district_select_helper'.tr,
        border: const OutlineInputBorder(),
      ),
      hint: Text(_governorate == null
          ? 'residence_district_select_gov_first'.tr
          : 'اختر المديرية'),
      items: _districts
          .map(
            (item) => DropdownMenuItem<int>(
              value: _asInt(item['id']),
              child: Text(item['name_ar']?.toString() ?? '—'),
            ),
          )
          .toList(),
      onChanged: widget.enabled && _governorate != null && _districts.isNotEmpty
          ? _selectDistrict
          : null,
    );
  }

  static int _asInt(dynamic value) => int.tryParse('$value') ?? 0;
}
