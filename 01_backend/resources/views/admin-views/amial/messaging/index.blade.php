@extends('layouts.admin.app')
@section('title', 'مركز الرسائل')

@section('content')
<div class="content container-fluid">
    <div class="card">
        <div class="card-header"><h4 class="mb-0">حالة الرسائل</h4></div>
        <div class="card-body">
            <table class="table table-sm" id="messaging-health-table">
                <thead><tr><th>القناة</th><th>حالة الإعداد</th><th>المزوّدون</th></tr></thead>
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

            <p class="small text-muted">تفعيل المزوّد في الإعدادات لا يثبت اتصال الجهاز أو وصول الرسائل.</p>

            <h5 class="mt-4">رموز التحقق — آخر 24 ساعة</h5>
            @if ($snapshot['otp_available'] ?? false)
                <div class="table-responsive">
                    <table class="table table-sm table-hover" id="otp-channel-health-table">
                        <thead><tr><th>القناة</th><th>الطلبات</th><th>مرسلة</th><th>تسليم مسجّل</th><th>غير مؤكدة / انتظار</th><th>فشل</th><th>منتهية / مقفلة</th><th>مستبدلة / أخرى</th><th>تم التحقق</th></tr></thead>
                        <tbody>
                        @foreach ($snapshot['otp_by_channel_24h'] ?? [] as $channel => $bucket)
                            <tr>
                                <td>{{ $channel }}</td>
                                <td>{{ $bucket['total'] }}</td>
                                <td>{{ $bucket['states']['sent'] }}</td>
                                <td>{{ $bucket['states']['delivered'] }}</td>
                                <td>{{ $bucket['states']['pending'] + $bucket['states']['unknown'] + $bucket['states']['unconfirmed'] }}</td>
                                <td>{{ $bucket['states']['failed'] }}</td>
                                <td>{{ $bucket['states']['expired'] + $bucket['states']['locked'] }}</td>
                                <td>{{ $bucket['states']['superseded'] + $bucket['other'] }}</td>
                                <td>{{ $bucket['verified'] }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="small text-muted">الأعداد تمثل الحالة الحالية للتحديات المنشأة خلال الفترة، وليست تقارير تسليم من شركة الاتصالات. التحقق من الرمز مؤشر مستقل؛ قد يتداخل مع الحالات الأخرى.</p>
            @else
                <p class="text-muted">بيانات رموز التحقق غير متاحة.</p>
            @endif

            <h5 class="mt-4">الـOutbox</h5>
            <ul class="list-inline">
                @foreach (($snapshot['outbox'] ?? []) as $status => $count)
                    @if (is_int($count))
                        <li class="list-inline-item badge badge-soft">{{ $status }}: {{ $count }}</li>
                    @endif
                @endforeach
            </ul>

            <p class="text-muted mb-0">آخر تحديث: {{ $snapshot['generated_at'] ?? '—' }}</p>
        </div>
    </div>
</div>
@endsection
