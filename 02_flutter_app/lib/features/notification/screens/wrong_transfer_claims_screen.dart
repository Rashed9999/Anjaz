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
      if (mounted) setState(() => error = 'wtc_load_error'.tr);
    } finally { if (mounted) setState(() => busy = false); }
  }
  Future<void> act(Map<String, dynamic> claim, String action, Map<String, dynamic> body) async {
    if (busy) return;
    setState(() => busy = true);
    try {
      final r = await api.postData(base + '/' + Uri.encodeComponent(claim['ulid'].toString()) + '/' + action, body);
      if (!mounted) return;
      final ok = r.statusCode == 200 && r.body is Map && r.body['success'] == true;
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(ok ? 'wtc_recorded'.tr :
        (r.body is Map ? r.body['message']?.toString() ?? 'wtc_failed'.tr : 'wtc_network_error'.tr))));
      await load(target: page);
    } finally { if (mounted) setState(() => busy = false); }
  }
  Future<void> object(Map<String, dynamic> claim) async {
    final ctrl = TextEditingController();
    final reason = await showDialog<String>(context: context, builder: (ctx) => AlertDialog(
      title: Text('wtc_object_title'.tr),
      content: TextField(controller: ctrl, maxLines: 4, maxLength: 1000,
        decoration: InputDecoration(labelText: 'wtc_reason'.tr)),
      actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: Text('wtc_cancel'.tr)),
        TextButton(onPressed: () { if (ctrl.text.trim().length >= 10) Navigator.pop(ctx, ctrl.text.trim()); }, child: Text('wtc_send'.tr))]));
    ctrl.dispose();
    if (reason != null && mounted) await act(claim, 'objection', {'reason': reason});
  }
  Future<void> acknowledge(Map<String, dynamic> claim, Map window) async {
    final accepted = await showDialog<bool>(context: context, builder: (ctx) => AlertDialog(
      title: Text('wtc_ack_title'.tr),
      content: SingleChildScrollView(child: Text((window['body'] ?? '').toString() + '\n\n' + 'wtc_ack_text'.tr)),
      actions: [TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text('wtc_cancel'.tr)),
        TextButton(onPressed: () => Navigator.pop(ctx, true), child: Text('wtc_ack_action'.tr))]));
    if (accepted == true && mounted) await act(claim, 'acknowledge', {'notice_id': window['notice_id'], 'acknowledged': true});
  }
  Future<void> settle(Map<String, dynamic> claim) async {
    final amount = TextEditingController();
    final pin = TextEditingController();
    final data = await showDialog<Map<String, dynamic>>(context: context, builder: (ctx) => AlertDialog(
      title: Text('wtc_settle_title'.tr),
      content: SingleChildScrollView(child: Column(mainAxisSize: MainAxisSize.min, children: [
        Text('wtc_settle_text'.tr),
        Text('wtc_remaining'.tr + ': ' + claim['outstanding'].toString() + 'wtc_currency'.tr),
        TextField(controller: amount, keyboardType: const TextInputType.numberWithOptions(decimal: true),
          decoration: InputDecoration(labelText: 'wtc_amount'.tr)),
        TextField(controller: pin, obscureText: true, keyboardType: TextInputType.number,
          decoration: InputDecoration(labelText: 'wtc_pin'.tr)),
      ])),
      actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: Text('wtc_cancel'.tr)),
        TextButton(onPressed: () {
          final value = amount.text.trim();
          if ((num.tryParse(value) ?? 0) <= 0 || pin.text.length < 4) return;
          Navigator.pop(ctx, {'amount': value, 'expected_due': claim['outstanding'].toString(),
            'pin': pin.text, 'consent': true});
        }, child: Text('wtc_settle_confirm'.tr))]));
    amount.dispose(); pin.dispose();
    if (data != null && mounted) await act(claim, 'settle', data);
  }
  Widget tile(Map<String, dynamic> c) {
    final p = c['protection'] is Map ? c['protection'] as Map : {};
    final recipient = c['party'] == 'recipient';
    final window = c['notice_window'] is Map ? c['notice_window'] as Map : {};
    final live = ['open', 'holding'].contains(c['status']);
    final recovered = c['status'] == 'recovered';
    final due = (num.tryParse(c['outstanding'].toString()) ?? 0) > 0;
    final pending = p['pending'] == true;
    final status = {'open':'wtc_open'.tr,'holding':'wtc_holding'.tr,'recovered':'wtc_recovered'.tr,'rejected':'wtc_rejected'.tr,'expired':'wtc_expired'.tr}[c['status']] ?? 'wtc_unknown'.tr;
    return Card(child: Padding(padding: const EdgeInsets.all(16), child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      Text(status, style: Theme.of(context).textTheme.titleMedium),
      Text('wtc_claim'.tr + c['ulid'].toString()),
      Text('wtc_transaction'.tr + c['transaction_id'].toString()),
      Text(recipient ? 'wtc_recipient'.tr : 'wtc_sender'.tr),
      for (final field in {'amount':'wtc_amount'.tr,'held':'wtc_held'.tr,'recovered':'wtc_returned'.tr,'outstanding':'wtc_remaining'.tr}.entries)
        Text(field.value + ': ' + c[field.key].toString() + 'wtc_currency'.tr),
      if (c['hold_expires_at'] != null) Text('wtc_expires'.tr + c['hold_expires_at'].toString()),
      Text(pending ? 'wtc_pending'.tr : p['state'] == 'authorized' ? 'wtc_authorized'.tr : 'wtc_paused'.tr),
      if (recovered && due) Text('wtc_collection_blocked'.tr),
      if (live && recipient && window['acknowledged_at'] != null) Text('wtc_response_until'.tr + (window['response_until'] ?? '').toString()),
      if (recipient) Wrap(spacing: 8, children: [
        if (live && window['notice_id'] != null && window['acknowledged_at'] == null) OutlinedButton(onPressed: busy ? null : () => acknowledge(c, window), child: Text('wtc_ack_action'.tr)),
        if (recovered && due && !pending) OutlinedButton(onPressed: busy ? null : () => settle(c), child: Text('wtc_settle_title'.tr)),
        if ((live || recovered) && !pending) OutlinedButton(onPressed: busy ? null : () => object(c), child: Text('wtc_object'.tr)),
        if (p['legacy_authorization'] == true) OutlinedButton(onPressed: busy ? null : () => act(c, 'pause', {}), child: Text('wtc_revoke'.tr)),
      ]),
    ])));
  }
  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: Text('wtc_title'.tr), actions: [
      IconButton(onPressed: busy ? null : () => load(target: page), icon: const Icon(Icons.refresh))]),
    body: busy ? const Center(child: CircularProgressIndicator()) : error != null
      ? Center(child: TextButton(onPressed: () => load(target: page), child: Text(error!)))
      : ListView(padding: const EdgeInsets.all(12), children: [
        if (rows.isEmpty) Center(child: Text('wtc_empty'.tr)),
        ...rows.map(tile),
        Row(mainAxisAlignment: MainAxisAlignment.center, children: [
          TextButton(onPressed: page > 1 ? () => load(target: page - 1) : null, child: Text('wtc_previous'.tr)),
          Text('$page / $last'),
          TextButton(onPressed: page < last ? () => load(target: page + 1) : null, child: Text('wtc_next'.tr)),
        ]),
      ]));
}
