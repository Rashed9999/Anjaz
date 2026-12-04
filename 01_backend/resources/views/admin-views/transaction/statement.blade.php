<!DOCTYPE html>
{{-- AMIAL-TXN-ADMIN-001: كشف المعاملات للطباعة (PDF via DomPDF). --}}
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <style>
        * { box-sizing: border-box; font-family: DejaVu Sans, sans-serif; }
        body { margin: 0; color: #1f2937; font-size: 10px; }
        .head { margin-bottom: 12px; }
        .head h2 { color: #053391; margin: 0 0 3px; font-size: 21px; }
        .head-table { width:100%; border-collapse:collapse; }
        .head-table td { vertical-align:middle; }
        .head-brand { color:#053391; font-size:17px; font-weight:700; }
        .head-title { text-align:left; }
        .meta { font-size: 10px; color: #6b7280; }
        .summary { width: 100%; margin: 12px 0; border-collapse: collapse; }
        .summary td { padding: 8px 9px; border: 1px solid #d8e0ed; background:#f7f9fc; }
        .summary strong { display:block; margin-top:2px; color:#053391; font-size:13px; }
        table.data { width: 100%; border-collapse: collapse; margin-top: 8px; }
        table.data thead { display:table-header-group; }
        table.data tr { page-break-inside:avoid; }
        table.data th { background: #053391; border-bottom:3px solid #feca1e; color: #fff; padding: 7px 5px; font-size: 9px; text-align: right; }
        table.data td { padding: 6px 5px; border-bottom: 1px solid #e5e7eb; font-size: 9px; }
        table.data tbody tr:nth-child(even) td { background:#f8fafc; }
        .num { text-align: left; direction: ltr; }
        .credit { color: #0f7a46; }
        .debit { color: #dc0a0b; }
        .footer { margin-top:14px; padding-top:8px; border-top:1px solid #d8e0ed; color:#667085; text-align:center; font-size:8px; }
    </style>
    @include('receipts.partials.professional-a4-styles')
</head>
<body>
    <div class="top-rule"></div>
    <div class="head">
        <table class="head-table"><tr>
            <td><div class="head-brand">{{ \App\CentralLogics\Helpers::get_business_settings('business_name') ?? 'أميال باي' }}</div><div class="meta">مستند مالي إلكتروني موثّق</div></td>
            <td class="head-title"><h2>كشف المعاملات</h2><div class="meta">تاريخ الإصدار <span dir="ltr">{{ date('Y-m-d H:i') }}</span></div></td>
        </tr></table>
    </div>

    <table class="meta"><tr>
        <td><div class="k">الفترة</div><div class="v">@if($start_date && $end_date) {{ $start_date }} — {{ $end_date }} @else كل الفترات @endif</div></td>
        <td><div class="k">نوع الحركة</div><div class="v">{{ ucwords(str_replace('_', ' ', $transaction_type)) }}</div></td>
        <td><div class="k">عدد المعاملات</div><div class="v num">{{ $transactions->count() }}</div></td>
    </tr></table>

    <table class="summary">
        <tr>
            <td>إجمالي المدين<strong class="num debit">{{ \App\CentralLogics\Helpers::set_symbol($totalDebit) }}</strong></td>
            <td>إجمالي الدائن<strong class="num credit">{{ \App\CentralLogics\Helpers::set_symbol($totalCredit) }}</strong></td>
            <td>صافي الحركة<strong class="num">{{ \App\CentralLogics\Helpers::set_symbol($totalCredit - $totalDebit) }}</strong></td>
        </tr>
    </table>

    <table class="data">
        <thead>
            <tr>
                <th>#</th>
                <th>رقم العملية</th>
                <th>النوع</th>
                <th>من</th>
                <th>إلى</th>
                <th>مدين</th>
                <th>دائن</th>
                <th>الرسوم</th>
                <th>الرصيد</th>
                <th>التاريخ</th>
            </tr>
        </thead>
        <tbody>
            @foreach($transactions as $i => $trx)
                @php
                    $sender   = \App\CentralLogics\Helpers::get_user_info($trx->from_user_id);
                    $receiver = \App\CentralLogics\Helpers::get_user_info($trx->to_user_id);
                @endphp
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $trx->transaction_no ?? $trx->transaction_id }}</td>
                    <td>{{ ucwords(str_replace('_', ' ', $trx->transaction_type)) }}</td>
                    <td>{{ $sender ? trim($sender->f_name . ' ' . $sender->l_name) . ' — ' . $sender->phone : '—' }}</td>
                    <td>{{ $receiver ? trim($receiver->f_name . ' ' . $receiver->l_name) . ' — ' . $receiver->phone : '—' }}</td>
                    <td class="num debit">{{ $trx->debit > 0 ? \App\CentralLogics\Helpers::set_symbol($trx->debit) : '—' }}</td>
                    <td class="num credit">{{ $trx->credit > 0 ? \App\CentralLogics\Helpers::set_symbol($trx->credit) : '—' }}</td>
                    <td class="num">{{ \App\CentralLogics\Helpers::set_symbol($trx->charge) }}</td>
                    <td class="num">{{ \App\CentralLogics\Helpers::set_symbol($trx->balance) }}</td>
                    <td class="num">{{ date('d M Y h:i A', strtotime($trx->created_at)) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <div class="footer">أميال باي · كشف صادر آليًا من السجل المالي · راجع رقم العملية قبل الاعتماد</div>
</body>
</html>
