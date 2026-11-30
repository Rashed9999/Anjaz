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

            <p class="text-muted mb-0">آخر تحديث: {{ $snapshot['generated_at'] ?? '—' }}</p>
        </div>
    </div>
</div>
@endsection
