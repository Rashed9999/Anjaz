@php
    $reviewUser = auth('user')->user();
    $reviewClass = \App\Http\Controllers\Admin\ReviewQueueController::class;
@endphp
@if($reviewUser && $reviewClass::allowed($reviewUser,$reviewArea))
    <a href="{{ route('admin.amial.review.index',$reviewArea) }}" class="btn btn-sm btn-outline-primary my-2">
        ملفات المتابعة · {{ $reviewClass::AREAS[$reviewArea][0] }}
    </a>
@endif
