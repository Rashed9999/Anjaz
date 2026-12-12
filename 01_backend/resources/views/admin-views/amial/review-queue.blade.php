@extends('layouts.admin.app')
@section('title',$title)
@section('content')
@php
    $states = ['investigating'=>'قيد المتابعة','escalated'=>'مصعّد','closed'=>'مغلق'];
    $actions = ['open'=>'فتح ملف','follow'=>'تحديث المتابعة','escalate'=>'تصعيد','close'=>'إغلاق','reopen'=>'إعادة فتح'];
@endphp
<div class="container-fluid text-break pb-5" dir="rtl">
    <h1 class="h3">{{ $title }}</h1>
    <p>قرار المتابعة يغيّر الملف ويُسجّل في التدقيق. أي صرف أو تفعيل يحتاج تنفيذه من شاشته المخصصة.</p>
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    @foreach(['open'=>'المفتوحة','late'=>'المتأخرة','mine'=>'المسندة إليّ','escalated'=>'المصعّدة','all'=>'الكل'] as $key=>$label)
        <a href="{{ route('admin.amial.review.index',[$area,'filter'=>$key]) }}" class="btn btn-sm mb-2 {{ $filter===$key?'btn-primary':'btn-outline-primary' }}">{{ $label }}</a>
    @endforeach
    <div class="row">
        <section class="col-lg-6">
            <h2 class="h5">النتائج · {{ $files->total() }}</h2>
            @forelse($files as $row)
                <a class="card p-3 mb-2" href="{{ request()->fullUrlWithQuery(['file'=>$row->id]) }}#review-editor">
                    <strong>#{{ $row->id }} · <bdi>{{ $row->reference }}</bdi> · {{ $states[$row->state] }}</strong>
                    <span>المسؤول #{{ $row->owner_id }} · المهلة {{ $row->due_on }}</span>
                    @if($row->state !== 'closed' && $row->due_on < today()->toDateString())<strong class="text-danger">متأخر</strong>@endif
                </a>
            @empty
                <p>لا ملفات ضمن هذا الاختيار.</p>
            @endforelse
            {{ $files->links() }}
        </section>
        <section class="col-lg-6" id="review-editor">
            @if($selected)
                <h2 class="h5">ملف #{{ $selected->id }} · {{ $selected->reference }} · {{ $states[$selected->state] }}</h2>
                <a href="{{ route('admin.amial.review.index',$area) }}">فتح ملف آخر</a>
            @endif
            @if($canWrite)
                <form class="card p-3 my-2" method="post" action="{{ route('admin.amial.review.save',$area) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $selected?->revision ?? 0 }}">
                    <label>مرجع داخلي دون بيانات شخصية
                        <input required name="reference" dir="ltr" class="form-control" maxlength="80" value="{{ $selected?->reference ?? old('reference') }}" @readonly($selected)>
                    </label>
                    <label>المسؤول
                        <select name="owner_id" required class="form-control">
                            @foreach($staff as $person)
                                <option value="{{ $person->id }}" @selected($person->id == ($selected?->owner_id ?? $actor->id))>{{ $person->f_name }} {{ $person->l_name }} #{{ $person->id }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>المهلة <input name="due_on" type="date" class="form-control" required value="{{ $selected?->due_on ?? today()->addDay()->toDateString() }}"></label>
                    <label>القرار
                        <select name="action" class="form-control">
                            @foreach(!$selected ? ['open'] : ($selected->state === 'closed' ? ['reopen'] : ['follow','escalate','close']) as $choice)
                                @if($choice !== 'close' || $selected->owner_id == $actor->id)
                                    <option value="{{ $choice }}">{{ $actions[$choice] }}</option>
                                @endif
                            @endforeach
                        </select>
                    </label>
                    <label>سبب القرار أو نتيجة المراجعة
                        <textarea class="form-control" required minlength="10" maxlength="500" name="note" placeholder="لا تكتب رموز دخول أو بيانات هوية">{{ old('note') }}</textarea>
                    </label>
                    <button class="btn btn-primary">حفظ قرار المتابعة</button>
                </form>
            @endif
            @foreach($history as $event)
                <div class="border-bottom py-2"><strong>{{ $actions[$event->action] }} · #{{ $event->actor_id }}</strong> · {{ $event->created_at }}<p>{{ $event->note }}</p></div>
            @endforeach
        </section>
    </div>
</div>
@endsection
