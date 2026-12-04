import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'package:amial_pay/common/models/config_model.dart';
import 'package:amial_pay/common/widgets/no_data_widget.dart';
import 'package:amial_pay/data/api/api_client.dart';
import 'package:amial_pay/features/kyc_verification/controllers/verification_center_controller.dart';
import 'package:amial_pay/features/kyc_verification/domain/reposotories/verification_center_repo.dart';
import 'package:amial_pay/features/kyc_verification/screens/customer_verification_center_screen.dart';
import 'package:amial_pay/features/setting/domain/models/profile_model.dart';
import 'package:amial_pay/features/setting/widgets/usage_limits_bar.dart';
import 'package:amial_pay/helper/amial_money.dart';
import 'package:amial_pay/theme/amial_colors.dart';
import 'package:amial_pay/theme/amial_spacing.dart';

// AMIAL-LIMITS-V2-001 — «حدود المعاملات» كانت تقرأ جداول النظام القديم
// (`customer_*_limit` من إعدادات 6cash: «عملية ١٠٠ مرّة» و«حدّ لكل نوع عملية»)
// بينما حدود أميال الفعليّة تحدّدها **حالة التوثيق** في الخادم
// (`/me/verification-status` → `tier.limits` و`tier.usage`) وهي نفسها التي
// يعرضها شريط «حدود استخدامك» في «حسابي» ويفرضها الحارس عند التحويل.
// فصارت الشاشة تعرض نفس الأرقام الحاكمة، يوميّاً وشهريّاً، بالمستهلَك والمتبقّي.
// (`TransactionTableModel` أدناه باقٍ لأنّ `profile_screen` ما زال يبنيه.)

class TransactionLimitScreen extends StatefulWidget {
  /// غير مستخدم — محفوظ لتوافق المستدعين القدامى.
  final List<TransactionTableModel> transactionTableModelList;
  const TransactionLimitScreen({super.key, this.transactionTableModelList = const []});

  @override
  State<TransactionLimitScreen> createState() => _TransactionLimitScreenState();
}

class _TransactionLimitScreenState extends State<TransactionLimitScreen>
    with SingleTickerProviderStateMixin {
  late final TabController _tabs = TabController(length: 2, vsync: this);

  @override
  void initState() {
    super.initState();
    if (!Get.isRegistered<VerificationCenterController>()) {
      Get.put(VerificationCenterController(
          repo: VerificationCenterRepo(apiClient: Get.find<ApiClient>())));
    }
    Future.microtask(() => Get.find<VerificationCenterController>().load(silent: true));
  }

  @override
  void dispose() {
    _tabs.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: context.amialBg,
      appBar: AppBar(
        backgroundColor: context.amialSurface,
        foregroundColor: context.amialText,
        elevation: 0,
        title: Text('transaction_limit'.tr,
            style: const TextStyle(fontWeight: FontWeight.w800)),
        bottom: TabBar(
          controller: _tabs,
          indicatorSize: TabBarIndicatorSize.tab,
          dividerColor: Colors.transparent,
          labelColor: context.amialAccent,
          unselectedLabelColor: context.amialTextMuted,
          indicatorColor: context.amialAccent,
          labelStyle: const TextStyle(fontWeight: FontWeight.w800, fontSize: 13),
          tabs: const [Tab(text: 'الحد اليومي'), Tab(text: 'الحد الشهري')],
        ),
      ),
      body: GetBuilder<VerificationCenterController>(builder: (c) {
        final tier = c.data?['tier'];
        if (tier is! Map) {
          return c.isLoading
              ? const Center(child: CircularProgressIndicator())
              : Center(
                  child: TextButton(
                    onPressed: () => c.load(),
                    child: const Text('تعذّر جلب الحدود — إعادة المحاولة'),
                  ),
                );
        }
        final t = Map<String, dynamic>.from(tier);
        final current = int.tryParse('${t['current']}') ?? 0;
        final rows = UsageLimitsBar.rowsFrom(t);
        if (current <= 0 || rows.isEmpty) {
          return const NoDataFoundWidget(
            icon: Icons.speed_rounded,
            title: 'لم تُحدَّد حدودك بعد',
            subtitle: 'أكمل توثيق هاتفك وسكنك لتفعيل محفظتك وتُحدَّد حدودك.',
          );
        }
        return TabBarView(controller: _tabs, children: [
          _page(t, rows, daily: true, current: current),
          _page(t, rows, daily: false, current: current),
        ]);
      }),
    );
  }

  Widget _page(Map<String, dynamic> tier, List<UsageLimitRow> rows,
      {required bool daily, required int current}) {
    final wanted = daily ? 'الحركة اليوم' : 'الحركة هذا الشهر';
    final movement = rows.where((r) => r.label == wanted).toList();
    final balance = rows.where((r) => r.kind == 'balance').toList();
    final limits = tier['limits'] is Map ? Map<String, dynamic>.from(tier['limits']) : <String, dynamic>{};
    final single = double.tryParse('${limits['max_single_transaction'] ?? 0}') ?? 0;
    final name = '${tier['name'] ?? ''}';

    return ListView(
      padding: const EdgeInsets.all(AmialSpacing.screen),
      children: [
        if (name.isNotEmpty)
          Padding(
            padding: const EdgeInsets.only(bottom: AmialSpacing.sm),
            child: Text('حالة حسابك: $name',
                style: TextStyle(
                    fontWeight: FontWeight.w700, fontSize: 13, color: context.amialTextSecondary)),
          ),
        for (final r in movement) _limitCard(r, title: daily ? 'إجمالي حركة اليوم' : 'إجمالي حركة الشهر'),
        if (daily && single > 0)
          _infoCard('الحد الأقصى للمبلغ لكل معاملة', AmialMoney.yer(single)),
        for (final r in balance) _limitCard(r, title: 'سقف رصيد المحفظة'),
        Padding(
          padding: const EdgeInsets.only(top: AmialSpacing.xs),
          child: Text('تُحسب الحدود على أصل المبلغ دون الرسوم.',
              style: TextStyle(fontSize: 11.5, color: context.amialTextMuted)),
        ),
        if (current < 3)
          Align(
            alignment: AlignmentDirectional.centerStart,
            child: TextButton(
              onPressed: () => Get.to(() => const CustomerVerificationCenterScreen()),
              child: const Text('ارفع حدودك بتوثيق أعلى'),
            ),
          ),
      ],
    );
  }

  BoxDecoration get _cardDecoration => BoxDecoration(
        color: context.amialSurface,
        borderRadius: BorderRadius.circular(AmialSpacing.radiusLg),
        border: Border.all(color: context.amialBorderColor),
      );

  Widget _limitCard(UsageLimitRow r, {required String title}) {
    final status = r.exhausted
        ? (r.kind == 'balance' ? 'بلغ السقف' : 'استنفدتَ الحدّ')
        : 'المتبقي ${AmialMoney.yer(r.remaining)}';
    final color = r.exhausted
        ? AmialColors.red
        : r.nearLimit
            ? AmialColors.warning
            : context.amialAccent;
    return Container(
      margin: const EdgeInsets.only(bottom: AmialSpacing.sm),
      padding: const EdgeInsets.all(AmialSpacing.md),
      decoration: _cardDecoration,
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Row(children: [
          Container(
            width: 34,
            height: 34,
            decoration: BoxDecoration(
              color: color.withValues(alpha: 0.12),
              borderRadius: BorderRadius.circular(AmialSpacing.radiusSm),
            ),
            child: Icon(Icons.speed_rounded, size: 18, color: color),
          ),
          const SizedBox(width: AmialSpacing.xs),
          Expanded(
            child: Text(title,
                style: TextStyle(
                    fontWeight: FontWeight.w800, fontSize: 14, color: context.amialText)),
          ),
        ]),
        const SizedBox(height: AmialSpacing.sm),
        Row(mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
          Text(AmialMoney.yer(r.used),
              style: TextStyle(
                  fontWeight: FontWeight.w800, fontSize: 16, color: context.amialText)),
          Text('من ${AmialMoney.yer(r.limit)}',
              style: TextStyle(fontSize: 12.5, color: context.amialTextSecondary)),
        ]),
        const SizedBox(height: 8),
        ClipRRect(
          borderRadius: BorderRadius.circular(6),
          child: LinearProgressIndicator(
            value: r.fraction,
            minHeight: 8,
            backgroundColor: context.amialBorderColor,
            valueColor: AlwaysStoppedAnimation<Color>(color),
          ),
        ),
        const SizedBox(height: 6),
        Text(status,
            style: TextStyle(
                fontSize: 12,
                color: r.exhausted || r.nearLimit ? color : context.amialTextMuted)),
      ]),
    );
  }

  Widget _infoCard(String label, String value) => Container(
        margin: const EdgeInsets.only(bottom: AmialSpacing.sm),
        padding: const EdgeInsets.all(AmialSpacing.md),
        decoration: _cardDecoration,
        child: Row(mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
          Flexible(
            child: Text(label,
                style: TextStyle(fontSize: 13, color: context.amialTextSecondary)),
          ),
          const SizedBox(width: AmialSpacing.xs),
          Text(value,
              style: TextStyle(
                  fontWeight: FontWeight.w800, fontSize: 14, color: context.amialText)),
        ]),
      );
}

class TransactionTableModel {
  final String title;
  final String image;
  final CustomerLimit customerLimit;
  final Transaction transaction;

  TransactionTableModel(this.title, this.image, this.customerLimit, this.transaction);
}
