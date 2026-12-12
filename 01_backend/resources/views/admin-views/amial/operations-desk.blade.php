@extends('layouts.admin.app')
@section('title', $areas[$area][0])
@section('content')
<div dir="rtl" class="container-fluid text-break pb-5" data-testid="operations-desk">
    <header class="mb-3">
        <h1 class="h3">إدارة التشغيل · {{ $areas[$area][0] }}</h1>
        <nav class="d-flex gap-2 flex-wrap">
            @foreach($areas as $key=>$definition)
                <a href="{{ route('admin.amial.operations.index',$key) }}" class="btn btn-sm {{ $area === $key ? 'btn-primary':'btn-outline-primary' }}">{{ $definition[0] }}</a>
            @endforeach
        </nav>
    </header>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($alerts->isNotEmpty())
        <details class="alert alert-warning"><summary>آخر التنبيهات والمهام ({{ $alerts->count() }})</summary>
            @foreach($alerts as $alert)<div>{{ $alert->created_at }} · {{ $alert->message }}</div>@endforeach
        </details>
    @endif
    @if($area === 'withdraw' && $actor->hasPlatformPermission('platform.fees.view'))
        <a class="btn btn-outline-dark mb-2" href="{{ route('admin.amial.fees.index') }}">إدارة رسوم السحب من محرك الرسوم</a>
    @endif
    @if($area === 'treasury')
        <section class="card p-3 mb-3">
            @if($actor->hasPlatformPermission('platform.approvals.decide'))
                <a class="btn btn-outline-primary mb-3" href="{{ route('admin.support-center.approvals.index') }}">مراجعة طلبات الإصدار المعلّقة في مركز الاعتماد</a>
            @endif
            <h2 class="h5">التغطية الدفترية حسب العملة</h2>
            <p>مقارنة احتياطي الخزينة والبنك المسجل بالتزامات حسابات المستخدمين. يلزم مطابقتها مع الجرد الفعلي وكشوف البنك.</p>
            @foreach($coverage as $line)
                <div>{{ $line->currency }} · احتياطي {{ $line->reserve }} · التزامات {{ $line->liabilities }} ·
                    {{ bccomp((string)$line->liabilities,'0',4)>0 ? bcdiv(bcmul((string)$line->reserve,'100',4),(string)$line->liabilities,2).'%' : 'لا نسبة قابلة للحساب' }}
                </div>
            @endforeach
        </section>
    @endif
    @include('admin-views.amial.operations-policy')
    @if($record)
        @include('admin-views.amial.operations-file')
    @endif
    @if(isset($branches))
        <section class="card p-3 mb-3">
            <h2 class="h5">خريطة السيولة · الفروع ذات الإحداثيات المسجلة</h2>
            @php
                $located = $branches->getCollection()->filter(fn ($b)=>is_numeric($b->lat) && is_numeric($b->lng));
                $west = (float)$located->min('lng');
                $north = (float)$located->max('lat');
                $span = max(.001, (float)$located->max('lng')-$west, $north-(float)$located->min('lat'));
            @endphp
            @if($located->count())
                <svg viewBox="0 0 500 500" width="100%" height="300" role="img" aria-label="توزيع الفروع حسب خطوط الطول والعرض">
                    <rect width="500" height="500" fill="#edf5fa"/>
                    @for($i=1;$i<10;$i++)
                        <path d="M{{ $i*50 }} 0v500 M0 {{ $i*50 }}h500" stroke="#d5e4ed"/>
                    @endfor
                    @foreach($located as $b)
                        <a href="{{ route('admin.amial.operations.index',['area'=>'agents','id'=>$b->agent_user_id]) }}">
                            <g transform="translate({{ 25+445*((float)$b->lng-$west)/$span }} {{ 25+445*($north-(float)$b->lat)/$span }})">
                                <title>{{ $b->name }} · {{ $b->till?->cash_on_hand ?? 'غير معلوم' }}</title>
                                <circle r="9" fill="{{ !$b->till ? '#697986' : ($b->till->isLow() ? '#c33525' : '#147454') }}"/>
                                <text y="-11" text-anchor="middle" font-size="15">#{{ $b->id }}</text>
                            </g>
                        </a>
                    @endforeach
                </svg>
            @endif
            @foreach($branches as $b)
                <div class="py-2 border-bottom">
                    <a href="{{ route('admin.amial.operations.index',['area'=>'agents','id'=>$b->agent_user_id]) }}">#{{ $b->id }} · {{ $b->name }}</a>
                    · {{ $b->city }} · {{ $b->till?->cash_on_hand ?? 'غير مسجّل' }}
                    @if($b->till?->isLow()) <strong class="text-danger">سيولة منخفضة</strong> @endif
                    @if($b->till?->isOverloaded()) <strong class="text-warning">تجاوز حد الخزنة</strong> @endif
                    @if(is_numeric($b->lat) && is_numeric($b->lng))
                        <a rel="noreferrer" target="_blank" href="https://www.openstreetmap.org/?mlat={{ $b->lat }}&amp;mlon={{ $b->lng }}">الموقع</a>
                    @endif
                </div>
            @endforeach
            {{ $branches->links() }}
        </section>
    @endif
    @if(isset($pinEvents))
        <details class="card p-3 mb-3"><summary>أحداث رمز PIN الأخيرة · منفصلة عن تغيير الرقم وفقدان الهاتف</summary>
            @foreach($pinEvents as $event)
                <div>حساب #{{ $event->user_id }} · {{ $event->event_type }} · {{ $event->created_at }}</div>
            @endforeach
        </details>
    @endif
    <section class="card p-3 mb-3">
        <h2 class="h5">سجل العمليات</h2>
        <form method="GET" class="row g-2 align-items-end">
            <label class="col-sm-3">من<input class="form-control" type="date" name="from" value="{{ request('from') }}"></label>
            <label class="col-sm-3">حتى<input class="form-control" type="date" name="to" value="{{ request('to') }}"></label>
            @if(in_array($area,['partners','deliveries'],true))
                <label class="col-sm-3">{{ $area === 'partners' ? 'رقم الشريك':'رقم الوكيل' }}
                    <input class="form-control" name="party" type="number" min="1" value="{{ request('party') }}">
                </label>
            @endif
            @if($area === 'treasury')
                <label class="col-sm-3">المصدر<select class="form-select" name="source">
                    <option value="">كل المصادر</option>
                    @foreach(\App\Services\PlatformTreasuryService::FUNDING_SOURCES as $key=>$src)
                        <option value="{{ $key }}" @selected(request('source') === $key)>{{ $src['label'] }}</option>
                    @endforeach
                </select></label>
            @endif
            <label class="col-sm-3">الحالة<select class="form-select" name="filter">
                <option value="">الكل</option>
                @unless(in_array($area,['treasury','agents'],true))
                    <option value="open" @selected(request('filter')==='open')>{{ $area==='funds'?'مجمّدة':'تحتاج متابعة' }}</option>
                    <option value="late" @selected(request('filter')==='late')>مرّ يوم أو انقضت المهلة</option>
                @endunless
                <option value="flagged" @selected(request('filter')==='flagged')>حالات مصعّدة</option>
            </select></label>
            <div class="col-sm-auto"><button class="btn btn-primary">تطبيق</button></div>
            @if($area==='deliveries')
                <div class="col-sm-auto"><button name="csv" value="1" class="btn btn-outline-primary">تصدير كشف الوكيل المحدد</button></div>
            @endif
        </form>
        @foreach($summary as $sum)
            <div class="mt-2 fw-bold">
                @if($area==='partners')شريك #{{ $sum->destination_partner_id }} · {{ $sum->status === 'processing'?'قيد التنفيذ':'مستحق معتمد' }} · @endif
                {{ $sum->volume }} عملية · {{ in_array($area,['counter','withdraw'],true)?'المحجوز المعلّق':'الإجمالي' }}
                {{ $sum->total ?? 0 }} {{ $sum->currency ?? 'YER' }}
            </div>
        @endforeach
        <div class="row g-2 mt-2">
        @forelse($items as $item)
            @php
                $case = $files->get($item->id);
                $ref = match ($area) {
                    'claims'=>$item->trx_id, 'treasury'=>$item->metadata['reference'] ?? $item->entry_ulid,
                    'agents'=>trim($item->f_name.' '.$item->l_name), 'safe'=>$item->payment_ulid,
                    'funds'=>$item->name, 'partners'=>$item->reference_number, 'aml'=>$item->case_number,
                    'recovery'=> $item->request_type === 'phone_change_lost_phone' ? 'هاتف مفقود' : 'تغيير الرقم',
                    'deliveries'=>$item->settlement_ulid, 'counter'=>'طلب وكيل · حساب #'.$item->customer_user_id,
                    default=>'حساب #'.$item->user_id,
                };
            @endphp
            <div class="col-lg-4 col-md-6"><article class="border rounded p-3 h-100">
                <strong>#{{ $item->id }} · {{ $ref }}</strong>
                <div>{{ $item->status ?? $item->request_status ?? '' }} · {{ $item->created_at ? \Illuminate\Support\Carbon::parse($item->created_at)->diffForHumans() : '—' }}</div>
                @if($area==='counter')
                    <div>صرف {{ $item->amount }} · رسم {{ $item->fee }} · محجوز {{ $item->total_debit }}</div>
                    <div>ينتهي {{ $item->expires_at }} · {{ $item->transaction_id }}</div>
                @elseif($area==='treasury')
                    <div>{{ $item->total_amount }} {{ $item->currency }} · {{ $item->entry_ulid }}</div>
                @elseif(in_array($area,['claims','partners','safe','withdraw','deliveries'],true))
                    <div>{{ $item->amount }} {{ $item->currency ?? 'YER' }}</div>
                @endif
                @if($case)<div class="{{ $case->due_on < today()->toDateString() && $case->state !== 'closed'?'text-danger':'' }}">ملف #{{ $case->id }} · {{ $case->state }} · مهلة {{ $case->due_on }}</div>@endif
                <a class="btn btn-sm btn-outline-primary mt-2" href="{{ request()->fullUrlWithQuery(['id'=>$item->id]) }}#record">التفاصيل والتحكم</a>
            </article></div>
        @empty
            <p>لا توجد نتائج لهذا النطاق.</p>
        @endforelse
        </div>
        {{ $items->links() }}
    </section>
</div>
@endsection
