@extends('layouts.admin.app')
@section('title', 'مركز الرسائل')

@section('content')
<div class="content container-fluid">
    <div class="card">
        <div class="card-header"><h4 class="mb-0">حالة الرسائل</h4></div>
        <div class="card-body">
            <table class="table table-sm" id="messaging-health-table">
                <thead><tr><th>القناة</th><th>الحالة</th><th>المزوّدون</th></tr></thead>
                <tbody>
                @foreach (($snapshot['providers'] ?? []) as $channel => $state)
                    <tr>
                        <td>{{ $channel }}</td>
                        <td>{{ $state['enabled'] ? 'مفعّلة' : 'معطّلة' }}</td>
                        <td>{{ implode(', ', $state['providers'] ?? []) ?: '—' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>

            <h5 class="mt-4">الـOutbox</h5>
            <ul class="list-inline">
                @foreach (($snapshot['outbox'] ?? []) as $status => $count)
                    @if (is_int($count))
                        <li class="list-inline-item badge badge-soft">{{ $status }}: {{ $count }}</li>
                    @endif
                @endforeach
            </ul>

            <h5 class="mt-4">بوابة SMS الخاصة</h5>
            <p class="small text-muted">المراقبة المجدولة: {{ ($snapshot['private_sms_monitor_enabled'] ?? false) ? 'مفعّلة' : 'غير مفعّلة' }}</p>
            @if (!empty($snapshot['private_sms_monitor']))
                <dl class="row">
                    @foreach (['state' => 'الحالة المرصودة', 'devices' => 'الأجهزة', 'active' => 'النشطة حسب البوابة', 'fresh_active' => 'نبض حديث', 'checked_at' => 'وقت الفحص'] as $key => $label)
                        <dt class="col-sm-5">{{ $label }}</dt>
                        <dd class="col-sm-7">{{ $snapshot['private_sms_monitor'][$key] ?? 'غير معروف' }}</dd>
                    @endforeach
                </dl>
            @else
                <p class="text-muted">لا توجد لقطة مراقبة حديثة.</p>
            @endif
            <p class="small text-muted">رصيد الشريحة والبطارية غير متحقق منهما. النبض لا يثبت وصول الرسائل.</p>
            <h5 class="mt-4">أرشيف محاولات SMS — 24 ساعة</h5>
            <p class="small text-muted">تسجيل المحاولات: {{ ($snapshot['private_sms_journal_enabled'] ?? false) ? 'مفعّل' : 'غير مفعّل' }}</p>
            @if (isset($snapshot['private_sms_events_24h']))
                <ul class="list-inline">
                    @foreach ($snapshot['private_sms_events_24h'] as $event => $count)
                        <li class="list-inline-item badge badge-soft">{{ $event }}: {{ $count }}</li>
                    @endforeach
                </ul>
                <p class="small text-muted">أحداث الإرسال وليست أعداد عملاء أو إيصالات تسليم. قد يبدأ الطلب في فترة وينتهي في أخرى.</p>
            @endif
            <p class="text-muted mb-0">آخر تحديث: {{ $snapshot['generated_at'] ?? '—' }}</p>
        </div>
    </div>
</div>
@endsection
