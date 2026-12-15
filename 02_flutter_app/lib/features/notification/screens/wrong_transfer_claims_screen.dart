import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'package:amial_pay/data/api/api_client.dart';

class WrongTransferClaimsScreen extends StatefulWidget {
  const WrongTransferClaimsScreen({super.key});
  @override
  State<WrongTransferClaimsScreen> createState() => _WrongTransferClaimsScreenState();
}

class _WrongTransferClaimsScreenState extends State<WrongTransferClaimsScreen> {
  final api = Get.find<ApiClient>();
  static const base = '/api/v1/amial/wrong-transfer-claims';
  List<Map<String, dynamic>> rows = [];
  bool busy = true;
  String? error;
  int page = 1, last = 1;
  @override
  void initState() { super.initState(); load(); }
  Future<void> load({int target = 1}) async {
    if (!mounted) return;
    setState(() { busy = true; error = null; rows = []; });
    try {
      final r = await api.getData(base, query: {'page': '$target'});
      if (!mounted) return;
      final body = r.body;
      if (r.statusCode != 200 || body is! Map || body['data'] is! Map) throw StateError('load');
      final data = body['data'] as Map;
      setState(() {
        rows = (data['data'] as List).map((e) => Map<String, dynamic>.from(e as Map)).toList();
        page = data['current_page'] as int; last = data['last_page'] as int;
      });
    } catch (_) {
      if (mounted) setState(() => error = 'تعذر تحميل المطالبات. أعد المحاولة.');
    } finally { if (mounted) setState(() => busy = false); }
  }
  Future<void> act(Map<String, dynamic> claim, String action, Map<String, dynamic> body) async {
    if (busy) return;
    setState(() => busy = true);
    try {
      final r = await api.postData(base + '/' + Uri.encodeComponent(claim['ulid'].toString()) + '/' + action, body);
      if (!mounted) return;
      final ok = r.statusCode == 200 && r.body is Map && r.body['success'] == true;
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(ok ? 'تم تسجيل الإجراء' :
        (r.body is Map ? r.body['message']?.toString() ?? 'تعذر التنفيذ' : 'تعذر الاتصال. تحقق من الحالة قبل المحاولة.'))));
      await load(target: page);
    } finally { if (mounted) setState(() => busy = false); }
  }
  Future<void> object(Map<String, dynamic> claim) async {
    final ctrl = TextEditingController();
    final reason = await showDialog<String>(context: context, builder: (ctx) => AlertDialog(
      title: const Text('تقديم اعتراض'),
      content: TextField(controller: ctrl, maxLines: 4, maxLength: 1000,
        decoration: const InputDecoration(labelText: 'سبب الاعتراض (10 أحرف على الأقل)')),
      actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('إلغاء')),
        TextButton(onPressed: () { if (ctrl.text.trim().length >= 10) Navigator.pop(ctx, ctrl.text.trim()); }, child: const Text('إرسال'))]));
    ctrl.dispose();
    if (reason != null && mounted) await act(claim, 'objection', {'reason': reason});
  }
  Future<void> authorize(Map<String, dynamic> claim) async {
    final cap = TextEditingController(), floor = TextEditingController(), pin = TextEditingController();
    final data = await showDialog<Map<String, dynamic>>(context: context, builder: (ctx) => AlertDialog(
      title: const Text('تفويض تحصيل قابل للإلغاء'),
      content: SingleChildScrollView(child: Column(mainAxisSize: MainAxisSize.min, children: [
        Text('الذمة: ' + claim['outstanding'].toString() + ' ريال. يسمح التفويض بالاقتطاع التلقائي ضمن السقف اليومي مع إبقاء الرصيد المحمي. يمكنك إيقافه في أي وقت.'),
        TextField(controller: cap, keyboardType: TextInputType.number, decoration: const InputDecoration(labelText: 'السقف اليومي بالريال')),
        TextField(controller: floor, keyboardType: TextInputType.number, decoration: const InputDecoration(labelText: 'الرصيد المحمي بالريال')),
        TextField(controller: pin, obscureText: true, keyboardType: TextInputType.number, decoration: const InputDecoration(labelText: 'رمز المعاملات')),
      ])),
      actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('إلغاء')),
        TextButton(onPressed: () {
          if ((num.tryParse(cap.text) ?? 0) <= 0 || (num.tryParse(floor.text) ?? 0) <= 0 || pin.text.length < 4) return;
          Navigator.pop(ctx, {'daily_cap': cap.text.trim(), 'protected_floor': floor.text.trim(), 'pin': pin.text,
            'expected_due': claim['outstanding'].toString(), 'consent': true});
        }, child: const Text('أوافق وأفوض'))]));
    cap.dispose(); floor.dispose(); pin.dispose();
    if (data != null && mounted) await act(claim, 'authorize', data);
  }
  Widget tile(Map<String, dynamic> c) {
    final p = c['protection'] is Map ? c['protection'] as Map : {};
    final recipient = c['party'] == 'recipient';
    final live = ['open', 'holding'].contains(c['status']);
    final recovered = c['status'] == 'recovered';
    final due = (num.tryParse(c['outstanding'].toString()) ?? 0) > 0;
    final pending = p['pending'] == true;
    final status = {'open':'قيد التحقيق','holding':'حجز احترازي','recovered':'صدر قرار الاسترداد','rejected':'مرفوضة','expired':'انتهت المهلة'}[c['status']] ?? 'غير معروف';
    return Card(child: Padding(padding: const EdgeInsets.all(16), child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      Text(status, style: Theme.of(context).textTheme.titleMedium),
      Text('المطالبة: ' + c['ulid'].toString()),
      Text('المعاملة: ' + c['transaction_id'].toString()),
      Text(recipient ? 'المستلم' : 'المرسل'),
      for (final field in {'amount':'المبلغ','held':'المحجوز','recovered':'المسترد','outstanding':'المتبقي'}.entries)
        Text(field.value + ': ' + c[field.key].toString() + ' ريال'),
      if (c['hold_expires_at'] != null) Text('انتهاء الحجز: ' + c['hold_expires_at'].toString()),
      Text(pending ? 'اعتراض قيد المراجعة' : p['state'] == 'authorized' ? 'التحصيل مفوض' : 'التحصيل متوقف'),
      if (p['state'] == 'authorized') Text('السقف اليومي: ' + p['daily_cap'].toString() + ' — الرصيد المحمي: ' + p['protected_floor'].toString()),
      if (recipient) Wrap(spacing: 8, children: [
        if ((live || recovered) && !pending) OutlinedButton(onPressed: busy ? null : () => object(c), child: const Text('اعتراض')),
        if (recovered && due && !pending) OutlinedButton(onPressed: busy ? null : () => authorize(c), child: const Text('تفويض التحصيل')),
        if (p['state'] == 'authorized') OutlinedButton(onPressed: busy ? null : () => act(c, 'pause', {}), child: const Text('إلغاء التفويض')),
      ]),
    ])));
  }
  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('مطالبات التحويل الخاطئ'), actions: [
      IconButton(onPressed: busy ? null : () => load(target: page), icon: const Icon(Icons.refresh))]),
    body: busy ? const Center(child: CircularProgressIndicator()) : error != null
      ? Center(child: TextButton(onPressed: () => load(target: page), child: Text(error!)))
      : ListView(padding: const EdgeInsets.all(12), children: [
        if (rows.isEmpty) const Center(child: Text('لا توجد مطالبات')),
        ...rows.map(tile),
        Row(mainAxisAlignment: MainAxisAlignment.center, children: [
          TextButton(onPressed: page > 1 ? () => load(target: page - 1) : null, child: const Text('السابق')),
          Text('$page / $last'),
          TextButton(onPressed: page < last ? () => load(target: page + 1) : null, child: const Text('التالي')),
        ]),
      ]));
}
