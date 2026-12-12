import 'dart:convert';

import 'package:amial_pay/common/enums/dispute_time_type_enum.dart';

ConfigModel configModelFromJson(String str) => ConfigModel.fromJson(json.decode(str));

class ConfigModel {
  ConfigModel({
    this.companyName,
    this.companyLogo,
    this.companyAddress,
    this.companyPhone,
    this.companyEmail,
    this.baseUrls,
    this.currencySymbol,
    this.isCurrencyPositionOnLeft,
    this.cashOutChargePercent,
    this.sendMoneyChargeFlat,
    this.withdrawChargePercent,
    this.twoFactor,
    this.selfDelete,
    this.phoneVerification,
    this.country,
    this.languageCode,
    this.termsAndConditions,
    this.privacyPolicy,
    this.aboutUs,
    this.themeIndex,
    this.activePaymentMethodList,
    this.otpResendTime,
    this.customerAddMoneyLimit,
    this.customerCashOutLimit,
    this.customerSendMoneyLimit,
    this.customerWithdrawLimit,
    this.customerRequestMoneyLimit,
    this.systemFeature,
    this.isFavoriteNumberActive,
    this.favCashOutChargeDiscount,
    this.favSendMoneyChargeDiscount,
    this.isReportDisputesActive,
    this.reportDisputeTimeType,
    this.reportDisputeTime,
    this.maxImageUploadSize,
    this.amialAppControl,
  });

  String? companyName;
  String? companyLogo;
  String? companyAddress;
  String? companyPhone;
  String? companyEmail;
  BaseUrls? baseUrls;
  String? currencySymbol;
  bool? isCurrencyPositionOnLeft;
  double? cashOutChargePercent;
  double? sendMoneyChargeFlat;
  double? withdrawChargePercent;
  bool? twoFactor;
  bool? selfDelete;
  bool? phoneVerification;
  String? country;
  String? languageCode;
  String? termsAndConditions;
  String? privacyPolicy;
  String? aboutUs;
  int? themeIndex;
  List<DigitalPaymentMethod>? activePaymentMethodList;
  int? otpResendTime;
  CustomerLimit? customerSendMoneyLimit;
  CustomerLimit? customerAddMoneyLimit;
  CustomerLimit? customerRequestMoneyLimit;
  CustomerLimit? customerWithdrawLimit;
  CustomerLimit? customerCashOutLimit;
  SystemFeature? systemFeature;
  bool? isFavoriteNumberActive;
  double? favCashOutChargeDiscount;
  double? favSendMoneyChargeDiscount;
  bool? isReportDisputesActive;
  DisputeTimeType? reportDisputeTimeType;
  int? reportDisputeTime;
  int? maxImageUploadSize;
  AmialAppControl? amialAppControl;

  factory ConfigModel.fromJson(Map<String, dynamic> json) => ConfigModel(
    companyName: json["company_name"],
    companyLogo: json["company_logo"],
    companyAddress: json["company_address"],
    companyPhone: json["company_phone"]?.toString(),
    companyEmail: json["company_email"],
    baseUrls: BaseUrls.fromJson(json["base_urls"] ?? {}),
    currencySymbol: json["currency_symbol"],
    isCurrencyPositionOnLeft: json["currency_position"] == 'left',
    cashOutChargePercent: double.tryParse('${json["cashout_charge_percent"]}') ?? 0,
    sendMoneyChargeFlat: double.tryParse('${json["sendmoney_charge_flat"]}') ?? 0,
    withdrawChargePercent: double.tryParse('${json["withdraw_charge_percent"]}') ?? 0,
    twoFactor: '${json["two_factor"]}'.contains('1'),
    selfDelete : '${json["customer_self_delete"]}'.contains('1'),
    phoneVerification: '${json["phone_verification"]}'.contains('1'),
    country: json["country"] ?? 'BD',
    languageCode: json["language_code"] ?? 'en',
    termsAndConditions: json["terms_and_conditions"],
    privacyPolicy: json["privacy_policy"],
    aboutUs: json["about_us"],
    themeIndex: int.tryParse('${json["user_app_theme"]}'),
    activePaymentMethodList: json["active_payment_method_list"] == null ? [] : List<DigitalPaymentMethod>.from(json["active_payment_method_list"].map((x) => DigitalPaymentMethod.fromJson(x))),
    otpResendTime: int.tryParse('${json['otp_resend_time']}'),
    customerSendMoneyLimit: CustomerLimit.fromJson(json['customer_send_money_limit'] ?? <String, dynamic>{}),
    customerAddMoneyLimit: CustomerLimit.fromJson(json['customer_add_money_limit'] ?? <String, dynamic>{}),
    customerRequestMoneyLimit: CustomerLimit.fromJson(json['customer_send_money_request_limit'] ?? <String, dynamic>{}),
    customerWithdrawLimit: CustomerLimit.fromJson(json['customer_withdraw_request_limit'] ?? <String, dynamic>{}),
    customerCashOutLimit: CustomerLimit.fromJson(json['customer_cash_out_limit'] ?? <String, dynamic>{}),
    systemFeature: SystemFeature.fromJson(json['system_feature'] ?? <String, dynamic>{}),
    isFavoriteNumberActive: '${json['favorite_number_status']}'.contains('1'),
    favCashOutChargeDiscount: double.tryParse('${json['favorite_number_cash_out_charge_discount']}') ?? 0,
    favSendMoneyChargeDiscount: double.tryParse('${json['favorite_number_send_money_charge_discount']}') ?? 0,
    isReportDisputesActive: '${json['report_disputes_status']}'.contains('1'),
    reportDisputeTimeType: json["report_dispute_time_type"] != null
        ? DisputeTimeType.fromJson(json['report_dispute_time_type']) : null,
    reportDisputeTime: int.tryParse('${json['report_dispute_time']}') ?? 0,
    maxImageUploadSize: int.tryParse(json['max_image_upload_size'].toString()),
    amialAppControl: AmialAppControl.fromJson(
      json['amial_app_control'] is Map
          ? Map<String, dynamic>.from(json['amial_app_control'] as Map)
          : <String, dynamic>{},
    ),

  );
}

class BaseUrls {
  BaseUrls({
    this.customerImageUrl,
    this.agentImageUrl,
    this.linkedWebsiteImageUrl,
    this.purposeImageUrl,
    this.notificationImageUrl,
    this.companyImageUrl,
    this.bannerImageUrl,
    this.gatewayImageUrl
  });

  String? customerImageUrl;
  String? agentImageUrl;
  String? linkedWebsiteImageUrl;
  String? purposeImageUrl;
  String? notificationImageUrl;
  String? companyImageUrl;
  String? bannerImageUrl;
  String? gatewayImageUrl;

  factory BaseUrls.fromJson(Map<String, dynamic> json) => BaseUrls(
    customerImageUrl: json["customer_image_url"],
    agentImageUrl: json["agent_image_url"],
    linkedWebsiteImageUrl: json["linked_website_image_url"],
    purposeImageUrl: json["purpose_image_url"],
    notificationImageUrl: json["notification_image_url"],
    companyImageUrl: json["company_image_url"],
    bannerImageUrl: json["banner_image_url"],
    gatewayImageUrl: json["gateway_image_url"],
  );
}



class CustomerLimit {
  bool status;
  int transactionLimitPerDay;
  double maxAmountPerTransaction;
  double totalTransactionAmountPerDay;
  int transactionLimitPerMonth;
  double totalTransactionAmountPerMonth;

  CustomerLimit({
    required this.status,
    required this.transactionLimitPerDay,
    required this.maxAmountPerTransaction,
    required this.totalTransactionAmountPerDay,
    required this.transactionLimitPerMonth,
    required this.totalTransactionAmountPerMonth,
  });

  factory CustomerLimit.fromJson(Map<String, dynamic> json) => CustomerLimit(
    status: '${json["status"]}'.contains('1'),
    transactionLimitPerDay: int.tryParse('${json["transaction_limit_per_day"]}') ?? 0,
    maxAmountPerTransaction: double.tryParse('${json["max_amount_per_transaction"]}') ?? 0,
    totalTransactionAmountPerDay: double.tryParse('${json["total_transaction_amount_per_day"]}') ?? 0,
    transactionLimitPerMonth: int.tryParse('${json["transaction_limit_per_month"]}') ?? 0,
    totalTransactionAmountPerMonth: double.tryParse('${json["total_transaction_amount_per_month"]}') ?? 0,
  );

  Map<String, dynamic> toJson() => {
    "status": status,
    "transaction_limit_per_day": transactionLimitPerDay,
    "max_amount_per_transaction": maxAmountPerTransaction,
    "total_transaction_amount_per_day": totalTransactionAmountPerDay,
    "transaction_limit_per_month": transactionLimitPerMonth,
    "total_transaction_amount_per_month": totalTransactionAmountPerMonth,
  };
}


class SystemFeature {
  bool? addMoneyStatus;
  bool? sendMoneyStatus;
  bool? cashOutStatus;
  bool? sendMoneyRequestStatus;
  bool? withdrawRequestStatus;
  bool? linkedWebSiteStatus;
  bool? bannerStatus;
  bool? faqStatus;

  SystemFeature({
    required this.addMoneyStatus,
    required this.sendMoneyStatus,
    required this.cashOutStatus,
    required this.sendMoneyRequestStatus,
    required this.withdrawRequestStatus,
    required this.linkedWebSiteStatus,
    required this.bannerStatus,
    this.faqStatus,
  });

  factory SystemFeature.fromJson(Map<String, dynamic> json) => SystemFeature(
    addMoneyStatus: '${json["add_money_status"]}'.contains('1'),
    sendMoneyStatus: '${json["send_money_status"]}'.contains('1'),
    cashOutStatus: '${json["cash_out_status"]}'.contains('1'),
    sendMoneyRequestStatus: '${json["send_money_request_status"]}'.contains('1'),
    withdrawRequestStatus: '${json["withdraw_request_status"]}'.contains('1'),
    bannerStatus: '${json["banner_status"]}'.contains('1'),
    linkedWebSiteStatus: '${json["linked_website_status"]}'.contains('1'),
    faqStatus: '${json["faq_section_status"]}'.contains('1'),
  );

}

class DigitalPaymentMethod {
  String? gateway;
  String? gatewayImage;
  String? label;


  DigitalPaymentMethod({this.gateway, this.gatewayImage, this.label});

  DigitalPaymentMethod.fromJson(Map<String, dynamic> json) {
    gateway = json['gateway'];
    gatewayImage = json['gateway_image'];
    label = json['label'];
  }

  Map<String, dynamic> toJson() {
    final Map<String, dynamic> data = <String, dynamic>{};
    data['gateway'] = gateway;
    data['gateway_image'] = gatewayImage;
    data['label'] = label;
    return data;
  }
}

class AmialServiceControlState {
  final bool intakeOpen;
  final String mode;

  const AmialServiceControlState({
    required this.intakeOpen,
    required this.mode,
  });

  factory AmialServiceControlState.fromJson(Map<String, dynamic> json) {
    final rawOpen = json['intake_open'];
    final open = rawOpen == null
        ? true
        : (rawOpen == true || rawOpen == 1 || rawOpen == '1' || rawOpen == 'true');
    return AmialServiceControlState(
      intakeOpen: open,
      mode: (json['mode'] ?? (open ? 'RUNNING' : 'PAUSE_NEW')).toString(),
    );
  }
}

/// AMIAL-OPERATIONAL-CONFIG-001 — إسقاط لوحة التحكم التشغيلية على تطبيق العميل.
class AmialAppControl {
  final String minVersion;
  final String latestVersion;
  final bool forceUpdate;
  final String updateUrl;
  final bool customerRegistrationOpen;
  final bool publicMerchantFreeze;
  final String maintenanceBannerAr;
  final String supportPhone;
  final String supportWhatsapp;
  final int transferCooldownSeconds;
  final Map<String, bool> cards;
  final Map<String, AmialServiceControlState> services;

  const AmialAppControl({
    required this.minVersion,
    required this.latestVersion,
    required this.forceUpdate,
    required this.updateUrl,
    required this.customerRegistrationOpen,
    required this.publicMerchantFreeze,
    required this.maintenanceBannerAr,
    required this.supportPhone,
    required this.supportWhatsapp,
    required this.transferCooldownSeconds,
    required this.cards,
    required this.services,
  });

  static bool _parseBool(dynamic value, {required bool fallback}) {
    if (value == null) return fallback;
    if (value is bool) return value;
    final s = value.toString().trim().toLowerCase();
    if (s == '1' || s == 'true' || s == 'yes') return true;
    if (s == '0' || s == 'false' || s == 'no') return false;
    return fallback;
  }

  factory AmialAppControl.fromJson(Map<String, dynamic> json) {
    final rawSupport = json['support'];
    final supportMap = rawSupport is Map
        ? Map<String, dynamic>.from(rawSupport)
        : <String, dynamic>{};

    final rawCards = json['cards'];
    final cardsMap = <String, bool>{
      'safe_payment': true,
      'family_fund': true,
      'donations': true,
      'bill_pay': true,
    };
    if (rawCards is Map) {
      rawCards.forEach((k, v) {
        cardsMap[k.toString()] = _parseBool(v, fallback: true);
      });
    }

    final rawServices = json['services'];
    final servicesMap = <String, AmialServiceControlState>{};
    if (rawServices is Map) {
      rawServices.forEach((k, v) {
        if (v is Map) {
          servicesMap[k.toString()] = AmialServiceControlState.fromJson(
            Map<String, dynamic>.from(v),
          );
        }
      });
    }

    return AmialAppControl(
      minVersion: (json['min_version'] ?? '1.0.0').toString().trim(),
      latestVersion: (json['latest_version'] ?? '1.0.0').toString().trim(),
      forceUpdate: _parseBool(json['force_update'], fallback: false),
      updateUrl: (json['update_url'] ?? 'https://amialpay.com/download')
          .toString()
          .trim(),
      customerRegistrationOpen:
          _parseBool(json['customer_registration_open'], fallback: true),
      publicMerchantFreeze:
          _parseBool(json['public_merchant_freeze'], fallback: true),
      maintenanceBannerAr:
          (json['maintenance_banner_ar'] ?? '').toString().trim(),
      supportPhone: (supportMap['phone'] ?? '').toString().trim(),
      supportWhatsapp: (supportMap['whatsapp'] ?? '').toString().trim(),
      transferCooldownSeconds:
          int.tryParse('${json['transfer_cooldown_seconds'] ?? 0}') ?? 0,
      cards: cardsMap,
      services: servicesMap,
    );
  }

  bool isCardVisible(String key) => cards[key] ?? true;

  bool get hasAnyHubCardVisible =>
      isCardVisible('bill_pay') ||
      isCardVisible('safe_payment') ||
      isCardVisible('donations') ||
      isCardVisible('family_fund');

  bool isServiceIntakeOpen(String key) =>
      services[key]?.intakeOpen ?? true;

  String serviceMode(String key) =>
      services[key]?.mode ?? 'RUNNING';

  bool requiresForceUpdateFor(String installedVersion) {
    if (!forceUpdate) return false;
    return isVersionLowerThan(installedVersion, minVersion);
  }

  /// مقارنة إصدارات دلالية (Semantic Version) آمنة (مثال: 1.3.9 < 1.4.0).
  static bool isVersionLowerThan(String current, String minimum) {
    List<int> parseParts(String v) {
      final core = v.trim().split('+').first.split('-').first;
      return core
          .split('.')
          .map((p) => int.tryParse(p.replaceAll(RegExp(r'[^0-9]'), '')) ?? 0)
          .toList();
    }

    final c = parseParts(current);
    final m = parseParts(minimum);
    final len = c.length > m.length ? c.length : m.length;
    for (var i = 0; i < len; i++) {
      final cv = i < c.length ? c[i] : 0;
      final mv = i < m.length ? m[i] : 0;
      if (cv < mv) return true;
      if (cv > mv) return false;
    }
    return false;
  }
}
