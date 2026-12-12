<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <style>
        body { color:#123050; font-size:11pt; }
        h1 { font-size:19pt; }
        table { border-collapse:collapse; width:100%; }
        th { background:#123050; color:white; }
        th,td { text-align:right; padding:10px; border-bottom:1px solid #cbd9e8; }
    </style>
</head>
<body>
<h1>أميال باي | الملخص المالي</h1>
<p>من {{ $summary['from'] }} إلى {{ $summary['to'] }}</p>
<table>
    <thead><tr><th>المؤشر</th><th>العملة</th><th>القيمة</th></tr></thead>
    <tbody>
    @foreach($summary['rows'] as [$label, $currency, $value])
        <tr><td>{{ $label }}</td><td>{{ $currency }}</td><td dir="ltr">{{ $value }}</td></tr>
    @endforeach
    </tbody>
</table>
<p>تُعرض كل عملة على حدة. تُقاس العمليات المعلقة المتأخرة وقت إعداد الملخص.</p>
</body>
</html>
