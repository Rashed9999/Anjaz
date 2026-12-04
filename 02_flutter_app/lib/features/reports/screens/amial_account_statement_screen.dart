import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'package:amial_pay/data/api/api_client.dart';
import 'package:amial_pay/common/widgets/amial_form.dart';
import 'package:amial_pay/helper/amial_money.dart';
import 'package:amial_pay/helper/pdf_downloader_helper.dart';
import 'package:amial_pay/theme/amial_colors.dart';
import 'package:http/http.dart' as http;
import 'package:amial_pay/data/api/secure_storage_helper.dart';
import 'package:amial_pay/util/app_constants.dart';

/// AMIAL-STATEMENT-001 — كشف حساب المحفظة.
///
/// الفرق عن «الإيصالات»: الإيصال مستند عن عملية واحدة، والكشف **بيان محاسبي**
/// لفترة — كل الحركات بعمودَي مدين ودائن ورصيد جارٍ، مع رصيد افتتاحي وختامي.
/// وهو المستند الذي يُطلب عند إثبات دخل أو تسوية خلاف.
///
/// الجدول يُمرَّر أفقياً: سبعة أعمدة لا تتّسع لعرض هاتف بخطّ مقروء، وضغطها
/// يجعلها غير قابلة للقراءة. التمرير الأفقي أصدق من التصغير.
class AmialAccountStatementScreen extends StatefulWidget {
  const AmialAccountStatementScreen({super.key});

  @override
  State<AmialAccountStatementScreen> createState() =>
      _AmialAccountStatementScreenState();
}

class _AmialAccountStatementScreenState
    extends State<AmialAccountStatementScreen> {
  final _api = Get.find<ApiClient>();

  bool _loading = true;
  String _error = '';
  List<Map<String, dynamic>> _rows = const [];

  String _openingBalance = '0';
  String _closingBalance = '0';
  String _totalDebit = '0';
  String _totalCredit = '0';
  bool _truncated = false;

  late DateTime _from;
  late DateTime _to;

  @override
  void initState() {
    super.initState();
    _to = DateTime.now();
    _from = _to.subtract(const Duration(days: 30));
    _load();
  }

  String _d(DateTime d) =>
      '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';

  Future<void> _load() async {
    if (mounted) {
      setState(() {
        _loading = true;
        _error = '';
      });
    }
    try {
      final r = await _api.getData(
          '/api/v1/amial/statement?from=${_d(_from)}&to=${_d(_to)}');
      if (r.statusCode == 200 && r.body is Map) {
        final meta = (r.body as Map)['meta'];
        if (meta is Map && meta['items'] is List) {
          _rows = ((meta['items'] ?? []) as List)
              .whereType<Map>()
              .map((e) => Map<String, dynamic>.from(e))
              .toList();
          _openingBalance = '${meta['opening_balance'] ?? '0'}';
          _closingBalance = '${meta['closing_balance'] ?? '0'}';
          _totalDebit = '${meta['total_debit'] ?? '0'}';
          _totalCredit = '${meta['total_credit'] ?? '0'}';
          _truncated = meta['truncated'] == true;
        } else {
          _error = 'تعذّر قراءة بيانات الكشف';
        }
      } else {
        _error = 'تعذّر جلب الكشف — حاول مجدداً';
      }
    } catch (_) {
      _error = 'تعذّر الاتصال بالخادم';
    }
    if (mounted) setState(() => _loading = false);
  }

  Future<void> _pickRange() async {
    // AMIAL-STATEMENT-PICKER-001: تواريخ بلا وقت (تجنّب assert حدود الفترة)،
    // وثيمة المنتقي ترث السمة الحاليّة بدل فرض `ColorScheme.light` فوق الوضع المظلم.
    final today = DateUtils.dateOnly(DateTime.now());
    final picked = await showDateRangePicker(
      context: context,
      firstDate: today.subtract(const Duration(days: 366)),
      lastDate: today,
      initialDateRange: DateTimeRange(
        start: DateUtils.dateOnly(_from),
        end: DateUtils.dateOnly(_to),
      ),
      builder: (ctx, child) {
        final theme = Theme.of(ctx);
        return Theme(
          data: theme.copyWith(
            colorScheme: theme.colorScheme.copyWith(
              primary: ctx.amialAccent,
            ),
          ),
          child: child ?? const SizedBox.shrink(),
        );
      },
    );
    if (picked == null || !mounted) return;
    setState(() {
      _from = picked.start;
      _to = picked.end;
    });
    _load();
  }

  /// تصدير الكشف PDF.
  ///
  /// نجلب البايتات بأنفسنا لا عبر مساعد يأخذ رابطاً: الملف يُولَّد لحظياً على
  /// الخادم وقد يُقطع الاتصال على شبكة جوّال بطيئة، فنحتاج مهلة أطول وإعادة
  /// محاولة — نفس النمط المستعمل في تحميل الإيصال.
  Future<void> _export() async {
    if (!mounted) return;
    final messenger = ScaffoldMessenger.of(context);
    messenger.showSnackBar(
      const SnackBar(content: Text('جارٍ تحضير الكشف...')),
    );

    String? token;
    try {
      token = await SecureStorageHelper.instance.getToken();
    } catch (_) {}

    final url = '${AppConstants.baseUrl}'
        '/api/v1/amial/statement/pdf?from=${_d(_from)}&to=${_d(_to)}';
    final headers = {
      if (token != null && token.isNotEmpty) 'Authorization': 'Bearer $token',
      'Accept': 'application/pdf',
    };

    for (var attempt = 1; attempt <= 3; attempt++) {
      try {
        final resp = await http
            .get(Uri.parse(url), headers: headers)
            .timeout(const Duration(seconds: 60));

        final ct = resp.headers['content-type'] ?? '';
        if (resp.statusCode != 200 || ct.contains('json')) {
          if (!mounted) return;
          messenger.showSnackBar(
            SnackBar(content: Text('تعذّر تحميل الكشف (${resp.statusCode})')),
          );
          return;
        }
        if (resp.bodyBytes.isEmpty) throw Exception('ملفّ فارغ');

        await PdfDownloaderHelper.downloadAndOpenPdf(
          pdfData: resp.bodyBytes,
          baseFileName: 'statement-${_d(_from)}-${_d(_to)}',
        );
        return;
      } catch (_) {
        if (attempt == 3) {
          if (!mounted) return;
          messenger.showSnackBar(
            const SnackBar(content: Text('تعذّر تحميل الكشف — حاول مجدداً')),
          );
          return;
        }
        await Future.delayed(Duration(seconds: attempt * 2));
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: context.amialBg,
      body: SafeArea(
        child: Column(children: [
          AmialScreenHeader(
            title: 'كشف حساب',
            actions: [
              AmialHeaderAction(
                  icon: Icons.file_download_outlined, onTap: _export),
              AmialHeaderAction(
                  icon: Icons.date_range_rounded, onTap: _pickRange),
            ],
          ),
          _rangeBar(),
          Expanded(child: _body()),
          if (!_loading && _error.isEmpty) _totalsBar(),
        ]),
      ),
    );
  }

  Widget _rangeBar() {
    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 0, 16, 10),
      child: InkWell(
        onTap: _pickRange,
        borderRadius: BorderRadius.circular(20),
        child: Container(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
          decoration: BoxDecoration(
            color: context.amialSurface,
            borderRadius: BorderRadius.circular(20),
            border: Border.all(color: context.amialBorderColor),
          ),
          child: Row(mainAxisAlignment: MainAxisAlignment.center, children: [
            Icon(Icons.calendar_today_rounded,
                size: 14, color: context.amialAccent),
            const SizedBox(width: 8),
            Text('${_d(_from)}  —  ${_d(_to)}',
                textDirection: TextDirection.ltr,
                style: TextStyle(
                    fontSize: 12.5,
                    fontWeight: FontWeight.w600,
                    color: context.amialText)),
          ]),
        ),
      ),
    );
  }

  Widget _body() {
    if (_loading) {
      return const Center(
          child: CircularProgressIndicator(color: AmialColors.primary));
    }
    if (_error.isNotEmpty) {
      return Center(
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          Icon(Icons.cloud_off_rounded,
              size: 40, color: context.amialTextMuted),
          const SizedBox(height: 10),
          Text(_error,
              style: TextStyle(color: context.amialTextSecondary)),
          const SizedBox(height: 10),
          TextButton(onPressed: _load, child: const Text('إعادة المحاولة')),
        ]),
      );
    }
    if (_rows.isEmpty) {
      return Center(
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          Icon(Icons.receipt_long_outlined,
              size: 44, color: context.amialAccent),
          const SizedBox(height: 10),
          Text('لا توجد حركات في هذه الفترة',
              style: TextStyle(
                  fontSize: 15,
                  fontWeight: FontWeight.bold,
                  color: context.amialText)),
          const SizedBox(height: 4),
          TextButton.icon(
            onPressed: _pickRange,
            icon: const Icon(Icons.date_range_rounded),
            label: const Text('تغيير الفترة'),
            style: TextButton.styleFrom(foregroundColor: context.amialAccent),
          ),
        ]),
      );
    }

    return Column(children: [
      if (_truncated)
        Container(
          width: double.infinity,
          margin: const EdgeInsets.fromLTRB(16, 0, 16, 8),
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
          decoration: BoxDecoration(
            color: AmialColors.yellow.withValues(alpha: 0.18),
            borderRadius: BorderRadius.circular(10),
          ),
          child: Text(
            'الفترة تحوي حركات أكثر مما يُعرض — صدّر الكشف PDF للقائمة الكاملة',
            style: TextStyle(fontSize: 11.5, color: context.amialText),
          ),
        ),
      Expanded(
        child: SingleChildScrollView(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 12),
          child: SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: _table(),
          ),
        ),
      ),
    ]);
  }

  // عرض ثابت لكل عمود — الجدول يُمرَّر أفقياً بدل ضغط النصّ حتى يُقرأ.
  static const double _wDate = 82;
  static const double _wType = 96;
  static const double _wStatement = 230;
  static const double _wAmount = 92;
  static const double _wBalance = 100;

  Widget _table() {
    return Container(
      decoration: BoxDecoration(
        color: context.amialSurface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: context.amialBorderColor),
      ),
      child: Column(children: [
        _headerRow(),
        ...List.generate(_rows.length, (i) => _dataRow(_rows[i], i)),
      ]),
    );
  }

  Widget _headerRow() {
    Widget cell(String t, double w) => Container(
          width: w,
          padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 10),
          alignment: Alignment.center,
          child: Text(t,
              textAlign: TextAlign.center,
              style: const TextStyle(
                  fontSize: 11,
                  fontWeight: FontWeight.bold,
                  color: Colors.white)),
        );

    return Container(
      decoration: const BoxDecoration(
        color: AmialColors.primary,
        borderRadius: BorderRadius.vertical(top: Radius.circular(13)),
      ),
      child: Row(children: [
        cell('التاريخ', _wDate),
        cell('نوع العملية', _wType),
        cell('البيان', _wStatement),
        cell('مدين (عليكم)', _wAmount),
        cell('دائن (لكم)', _wAmount),
        cell('الرصيد', _wBalance),
      ]),
    );
  }

  Widget _dataRow(Map<String, dynamic> r, int index) {
    final debit = double.tryParse('${r['debit'] ?? 0}') ?? 0;
    final credit = double.tryParse('${r['credit'] ?? 0}') ?? 0;
    final date = DateTime.tryParse('${r['date'] ?? ''}');

    Widget cell(Widget child, double w, {Alignment align = Alignment.center}) =>
        Container(
          width: w,
          padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 9),
          alignment: align,
          child: child,
        );

    Widget txt(String t,
            {Color? color, FontWeight w = FontWeight.w500, double size = 11}) =>
        Text(t,
            textAlign: TextAlign.center,
            style: TextStyle(
                fontSize: size, fontWeight: w, color: color ?? context.amialText));

    return Container(
      decoration: BoxDecoration(
        color: index.isEven ? context.amialSurface : context.amialSurfaceAlt,
        border: Border(
            top: BorderSide(color: context.amialBorderColor, width: 1)),
      ),
      // ══════════════════════════════════════════════════════════════
      // AMIAL-STATEMENT-UI-001 — **الكشفُ لا يُرسَم، والملفُّ يُنزَّل.**
      //
      // `CrossAxisAlignment.stretch` في `Row` يعني: امْدُد الأبناءَ
      // **رأسيّاً** إلى ارتفاع الأب. وأبو هذا الصفّ سلسلةٌ تنتهي إلى
      // `SingleChildScrollView` — **وارتفاعُها غيرُ محدود**. فيصل إلى
      // كلّ خليّةٍ `h = Infinity` فينهار التخطيط:
      //
      //   BoxConstraints forces an infinite height
      //
      // والنتيجةُ أنّ جدولَ الحركات **لا يُرسَم إطلاقاً** متى كان فيه
      // صفٌّ واحد. وهي شكوى صاحب المشروع الثالثة حرفيّاً: «لا يظهر
      // الكشف في التطبيق، فقط عند التحميل» — لأنّ ملفَّ الـPDF يُبنى
      // على الخادم ولا يمرّ بهذا التخطيط أصلاً.
      //
      // **ولا يراه شيءٌ ممّا كان قائماً**: `flutter analyze` راضٍ
      // (‏تخطيطٌ صحيحٌ نحويّاً)، والخادمُ أخضرُ بسبعة اختبارات، ولا
      // اختبارَ دارت يبني هذه الشاشة. وهو نفسُ صنف العطل الذي وُلدت
      // منه الطبقةُ العاشرة في البوّابة.
      //
      // **و`IntrinsicHeight` تُبقي النيّة**: الخلايا تتساوى ارتفاعاً
      // فتمتدّ الفواصلُ بينها — لكن على ارتفاعٍ **محسوبٍ من المحتوى**
      // لا لا نهائيّ.
      // ══════════════════════════════════════════════════════════════
      child: IntrinsicHeight(
        child: Row(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        cell(
          txt(date == null ? '—' : _d(date), size: 10.5),
          _wDate,
        ),
        cell(txt('${r['type_label'] ?? ''}', w: FontWeight.w600), _wType),
        cell(
          Text('${r['statement'] ?? ''}',
              style: TextStyle(
                  fontSize: 10.5, height: 1.5, color: context.amialTextSecondary)),
          _wStatement,
          align: Alignment.centerRight,
        ),
        cell(
          debit > 0
              ? txt(AmialMoney.yer('$debit'),
                  color: AmialColors.red, w: FontWeight.bold)
              : txt('—', color: context.amialTextMuted),
          _wAmount,
        ),
        cell(
          credit > 0
              ? txt(AmialMoney.yer('$credit'),
                  color: const Color(0xFF16A34A), w: FontWeight.bold)
              : txt('—', color: context.amialTextMuted),
          _wAmount,
        ),
        cell(
          txt(AmialMoney.yer('${r['balance'] ?? 0}'),
              w: FontWeight.bold, color: context.amialAccent),
          _wBalance,
        ),
        ]),
      ),
    );
  }

  /// شريط الإجماليات — يبقى مثبّتاً أسفل الشاشة فيُقرأ بلا تمرير.
  Widget _totalsBar() {
    Widget item(String label, String value, Color color) => Expanded(
          child: Column(children: [
            Text(label,
                style: TextStyle(
                    fontSize: 10, color: context.amialTextSecondary)),
            const SizedBox(height: 2),
            Text(AmialMoney.yer(value),
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: TextStyle(
                    fontSize: 12, fontWeight: FontWeight.bold, color: color)),
          ]),
        );

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
      decoration: BoxDecoration(
        color: context.amialSurface,
        border: Border(top: BorderSide(color: context.amialBorderColor)),
      ),
      child: Row(children: [
        item('افتتاحي', _openingBalance, context.amialTextSecondary),
        item('مدين', _totalDebit, AmialColors.red),
        item('دائن', _totalCredit, const Color(0xFF16A34A)),
        item('ختامي', _closingBalance, context.amialAccent),
      ]),
    );
  }
}
