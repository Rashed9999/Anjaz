@extends('layouts.admin.app')
@section('title',$title)
@section('content')
@php
    $states = [
        'investigating'=>'قيد المراجعة',
        'awaiting_evidence'=>'بانتظار الاستكمال',
        'deferred'=>'مؤجل',
        'escalated'=>'مصعّد',
        'approved'=>'مقبول',
        'rejected'=>'مرفوض',
        'cancelled'=>'ملغي',
        'closed'=>'مغلق',
    ];
    $actions = [
        'open'=>'فتح ملف',
        'follow'=>'تحديث المتابعة',
        'request_info'=>'طلب استكمال',
        'defer'=>'تأجيل',
        'approve'=>'موافقة على نتيجة المراجعة',
        'reject'=>'رفض نتيجة المراجعة',
        'cancel'=>'إلغاء طلب المراجعة',
        'escalate'=>'تصعيد',
        'close'=>'إغلاق ملف المتابعة',
        'reopen'=>'إعادة فتح',
    ];
    $activeStates = ['investigating','awaiting_evidence','deferred','escalated'];
@endphp
<div class="container-fluid text-break pb-5" dir="rtl">
    <h1 class="h3">{{ $title }}</h1>
    <p>تُدار هنا نتيجة المراجعة وملف المتابعة فقط. الموافقة أو الرفض لا يصرفان أموالًا ولا يفعّلان خدمة ولا يغيّران حساب عميل؛ التنفيذ الفعلي يبقى في المسار المتخصص.</p>
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    @foreach([
        'open'=>'المفتوحة',
        'late'=>'المتأخرة',
        'mine'=>'المسندة إليّ',
        'escalated'=>'المصعّدة',
        'awaiting_evidence'=>'بانتظار الاستكمال',
        'deferred'=>'المؤجلة',
        'approved'=>'المقبولة',
        'rejected'=>'المرفوضة',
        'cancelled'=>'الملغاة',
        'closed'=>'المغلقة',
        'all'=>'الكل',
    ] as $key=>$label)
        <a href="{{ route('admin.amial.review.index',[$area,'filter'=>$key]) }}" class="btn btn-sm mb-2 {{ $filter===$key?'btn-primary':'btn-outline-primary' }}">{{ $label }}</a>
    @endforeach
    <div class="row">
        <section class="col-lg-6">
            <h2 class="h5">النتائج · {{ $files->total() }}</h2>
            @forelse($files as $row)
                <a class="card p-3 mb-2" href="{{ request()->fullUrlWithQuery(['file'=>$row->id]) }}#review-editor">
                    <strong>#{{ $row->id }} · <bdi>{{ $row->reference }}</bdi> · {{ $states[$row->state] ?? $row->state }}</strong>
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
                <h2 class="h5">ملف #{{ $selected->id }} · {{ $selected->reference }} · {{ $states[$selected->state] ?? $selected->state }}</h2>
                <a href="{{ route('admin.amial.review.index',$area) }}">فتح ملف آخر</a>
                @if(in_array($selected->state,['approved','rejected','cancelled'],true))
                    <div class="alert alert-info mt-2">هذا قرار نهائي لملف المراجعة. لا يمكن تغييره من هذه الشاشة؛ ولا يعني تنفيذ حركة مالية أو تغيير بيانات الحساب.</div>
                @endif
            @endif
            @if($canWrite && (!$selected || $canReopen || $canClose || $canDecide || $canCancel || in_array($selected?->state,$activeStates,true)))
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
                    <label>المهلة / تاريخ المتابعة
                        <input name="due_on" type="date" class="form-control" required min="{{ today()->toDateString() }}" value="{{ $selected && $selected->due_on >= today()->toDateString() ? $selected->due_on : today()->addDay()->toDateString() }}">
                    </label>
                    <label>الإجراء
                        <select name="action" class="form-control" required>
                            @if(!$selected)
                                <option value="open">فتح ملف مراجعة</option>
                            @elseif($canReopen)
                                <option value="reopen">إعادة فتح ملف المتابعة</option>
                            @elseif(in_array($selected->state,$activeStates,true))
                                <option value="follow">تحديث المتابعة</option>
                                <option value="request_info">طلب استكمال من المسؤول</option>
                                <option value="defer">تأجيل إلى الموعد المحدد</option>
                                <option value="escalate">تصعيد</option>
                                @if($canClose)
                                    <option value="close">إغلاق ملف المتابعة فقط</option>
                                @endif
                                @if($canCancel)
                                    <option value="cancel">إلغاء طلب المراجعة</option>
                                @endif
                            @endif
                        </select>
                    </label>
                    <label>السبب أو ملاحظات القرار
                        <textarea class="form-control" required minlength="10" maxlength="500" name="note" placeholder="لا تكتب رموز دخول أو بيانات هوية">{{ old('note') }}</textarea>
                    </label>
                    @if($canOwnerLifecycle)
                        <label>رمز المالك (للإلغاء أو الإغلاق بصفته مالكًا فقط)
                            <input class="form-control" type="password" name="owner_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code">
                        </label>
                        <small class="text-muted">اتركه فارغًا عند المتابعة العادية. الإلغاء والإغلاق لا ينفذان حركة مالية.</small>
                    @endif
                    <button class="btn btn-primary">تنفيذ الإجراء وتسجيله</button>
                </form>
            @endif
            @if($canDecide)
                <form class="card p-3 my-2 border-primary" method="post"
                      action="{{ route('admin.amial.review.decide',[$area,$selected->id]) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $selected->revision }}">
                    <h3 class="h6 mb-2">{{ $canOwnerDecide ? 'قرار المالك الموثّق' : 'قرار المراجع المستقل' }}</h3>
                    <p class="small text-muted">القرار يحسم ملف المراجعة فقط ولا ينفّذ دفعًا أو تغييرًا في النظام الأصلي. {{ $canOwnerDecide ? 'يتطلب مصادقة المالك الإضافية.' : 'يتطلب مراجعًا مختلفًا عن منشئ الملف.' }}</p>
                    @if($canOwnerDecide)
                        <label>رمز المصادقة الثنائية للمالك
                            <input class="form-control" type="password" name="owner_code" required inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code">
                        </label>
                    @endif
                    <label>سبب الموافقة أو الرفض
                        <textarea class="form-control" required minlength="10" maxlength="500" name="note"
                                  placeholder="اكتب سببًا واضحًا يمكن مراجعته لاحقًا">{{ old('note') }}</textarea>
                    </label>
                    <div class="d-flex flex-wrap gap-2 mt-3">
                        <button class="btn btn-success" name="decision" value="approve">موافقة</button>
                        <button class="btn btn-danger" name="decision" value="reject">رفض</button>
                    </div>
                </form>
            @endif
            @foreach($history as $event)
                <div class="border-bottom py-2">
                    <strong>{{ $actions[$event->action] ?? $event->action }} · #{{ $event->actor_id }}</strong>
                    · {{ $event->created_at }}
                    <p class="mb-1">{{ $event->note }}</p>
                </div>
            @endforeach
        </section>
    </div>
</div>
@endsection
