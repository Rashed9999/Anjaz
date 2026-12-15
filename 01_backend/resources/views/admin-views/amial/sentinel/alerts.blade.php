@extends('layouts.admin.app')
@section('title', translate('تنبيهات الأمان'))
@section('content')
<div class="content container-fluid" dir="rtl">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h4 class="fw-bold mb-0">🛡️ {{ translate('تنبيهات الأمان — دورة الحادث') }}</h4>
        <a href="{{ route('admin.amial.sentinel.index') }}" class="btn btn-sm btn-outline-secondary">← {{ translate('لوحة المراقبة') }}</a>
    </div>

    <div class="alert alert-info small">
        {{ translate('الاطّلاع لا يعني «آمن»، والإغلاق لا يرفع حظرًا ولا يعيد ثقةً ولا جلسة. كل انتقال يُكتب في التدقيق الحرج.') }}
    </div>

    <form method="GET" class="row g-2 mb-3">
        <div class="col-md-3">
            <select name="status" class="form-select" onchange="this.form.submit()">
                @foreach (['open' => 'المفتوحة', 'new' => 'جديدة', 'acknowledged' => 'مُطّلع عليها', 'resolved' => 'مُغلقة', 'all' => 'الكل'] as $k => $label)
                    <option value="{{ $k }}" @selected($status === $k)>{{ translate($label) }}</option>
                @endforeach
            </select>
        </div>
    </form>

    <div class="card border-0 shadow-sm" style="border-radius:14px">
        <div class="table-responsive">
            <table class="table table-align-middle mb-0">
                <thead>
                    <tr>
                        <th>#</th><th>{{ translate('النوع') }}</th><th>{{ translate('الخطورة') }}</th>
                        <th>{{ translate('التاريخ') }}</th><th>{{ translate('الحالة') }}</th>
                        <th>{{ translate('الملاحظات') }}</th><th>{{ translate('إجراء') }}</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($alerts as $a)
                    @php $details = json_decode((string) ($a->details ?? '{}'), true) ?: []; @endphp
                    <tr>
                        <td>{{ $a->id }}</td>
                        <td><span class="badge bg-soft-info">{{ $a->alert_type }}</span></td>
                        <td>
                            @php($tone = $a->severity === 'critical' ? 'danger' : ($a->severity === 'high' ? 'warning' : 'secondary'))
                            <span class="badge bg-{{ $tone }}">{{ $a->severity }}</span>
                        </td>
                        <td class="small text-muted">{{ $a->alert_date ?? substr((string) $a->created_at, 0, 10) }}</td>
                        <td>
                            @php($badge = ['new'=>'danger','acknowledged'=>'warning','resolved'=>'success','deferred'=>'secondary'][$a->status] ?? 'secondary')
                            <span class="badge bg-{{ $badge }}">{{ $a->status }}</span>
                        </td>
                        <td class="small text-muted" style="max-width:320px">
                            {{ \Illuminate\Support\Str::limit(json_encode($details, JSON_UNESCAPED_UNICODE), 120) }}
                            @if (!empty($details['resolution_note']))
                                <div class="text-success">✔ {{ \Illuminate\Support\Str::limit((string) $details['resolution_note'], 90) }}</div>
                            @endif
                        </td>
                        <td style="min-width:230px">
                            @if ($a->status === 'new')
                                <form method="POST" action="{{ route('admin.amial.sentinel.security-alerts.acknowledge', $a->id) }}" class="d-flex gap-1">
                                    @csrf
                                    <button class="btn btn-sm btn-outline-warning w-100">{{ translate('اطّلعت') }}</button>
                                </form>
                            @endif
                            @if (in_array($a->status, ['new', 'acknowledged'], true))
                                <form method="POST" action="{{ route('admin.amial.sentinel.security-alerts.resolve', $a->id) }}" class="d-flex gap-1 mt-1">
                                    @csrf
                                    <input name="note" class="form-control form-control-sm" required minlength="5" maxlength="500"
                                           placeholder="{{ translate('قرار الإغلاق (5 أحرف على الأقل)') }}">
                                    <button class="btn btn-sm btn-success">{{ translate('إغلاق') }}</button>
                                </form>
                            @endif
                            @if (in_array($a->status, ['resolved', 'acknowledged'], true))
                                <form method="POST" action="{{ route('admin.amial.sentinel.security-alerts.reopen', $a->id) }}" class="d-flex gap-1 mt-1">
                                    @csrf
                                    <input name="note" class="form-control form-control-sm" required minlength="5" maxlength="500"
                                           placeholder="{{ translate('سبب إعادة الفتح') }}">
                                    <button class="btn btn-sm btn-outline-danger">{{ translate('إعادة فتح') }}</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted py-5">{{ translate('لا تنبيهات بهذه الحالة') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if ($alerts instanceof \Illuminate\Contracts\Pagination\Paginator)
            <div class="p-3">{{ $alerts->links() }}</div>
        @endif
    </div>
</div>
@endsection
