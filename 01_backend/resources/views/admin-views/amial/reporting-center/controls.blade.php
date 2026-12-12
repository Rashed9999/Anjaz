<details hidden data-scope="liquidity reconciliation" class="border rounded p-2 my-2" @if(session('watch_saved')) open @endif>
    <summary>حدود الإنذار لكل عملة</summary>
    <p class="small">تُفحص تغطية محافظ العملاء والتجار والوكلاء كل 15 دقيقة. تُسجّل التنبيهات عند تغير المستوى، وتبقى قرارات تعليق الخدمات بيد المسؤولين.</p>
    @foreach(\App\Support\Money\Currencies::codes() as $currency)
        @php
            $watch = $watches->get($currency);
            $levels = ['normal'=>'ضمن الحدود', 'critical'=>'حرج', 'warning'=>'تحذير', 'no_obligations'=>'لا توجد التزامات', 'missing'=>'لا توجد بيانات'];
        @endphp
        <details class="border-top py-2" @if(session('watch_saved') === $currency) open @endif>
            <summary>
                {{ $currency }} · {{ $watch?->enabled ? ($levels[$watch->level] ?? 'بانتظار الفحص') : 'متوقف' }}
                @if($watch?->coverage !== null) <bdi>{{ $watch->coverage }}%</bdi> @endif
            </summary>
            @if($watch?->checked_at)
                <p class="small">آخر فحص بتوقيت الخادم {{ $watch->checked_at }}
                    @if($watch->external && $watch->attempted_at)
                        · {{ $watch->delivered ? 'قبلت القناة التنبيه' : 'لم يتأكد التسليم' }}
                    @endif
                </p>
            @endif
            @if($actor->hasPlatformPermission('platform.settings.update'))
                <form action="{{ route($prefix.'watch') }}" method="post" class="row g-2 my-1 watch-config" data-coverage="{{ $watch?->coverage }}">
                    @csrf
                    <input type="hidden" name="currency" value="{{ $currency }}">
                    <input type="hidden" name="revision" value="{{ $watch?->revision ?? 0 }}">
                    <label class="col-sm-3">تحذير تحت %
                        <input class="form-control" type="number" name="warning_pct" min="101" max="1000" required value="{{ $watch?->warning_pct ?? 110 }}">
                    </label>
                    <label class="col-sm-3">حرج تحت %
                        <input class="form-control" type="number" name="critical_pct" min="100" max="999" required value="{{ $watch?->critical_pct ?? 100 }}">
                    </label>
                    <label class="col-sm-3">المراقبة
                        <select name="enabled" class="form-select"><option value="0">متوقفة</option><option value="1" @selected($watch?->enabled)>مفعّلة</option></select>
                    </label>
                    <label class="col-sm-3">التنبيه
                        <select name="external" class="form-select"><option value="0">داخل المنصة</option><option value="1" @selected($watch?->external)>داخلي والقنوات المضبوطة</option></select>
                    </label>
                    <output class="col-12 small" role="status"></output>
                    <div class="col-sm-9"><input required minlength="12" maxlength="500" name="reason" class="form-control" placeholder="سبب تغيير المراقبة، 12 حرفًا على الأقل"></div>
                    <div class="col-sm-3"><button class="btn btn-primary btn-sm">حفظ {{ $currency }}</button></div>
                </form>
            @endif
        </details>
    @endforeach
</details>
@if($activeTiers->isNotEmpty())
    <details hidden data-scope="liquidity transaction-exceptions kyc-pipeline" class="my-2">
        <summary>تعديل حدود مستويات العملاء</summary>
        <p class="small">يسري القرار على جميع عملاء المستوى. تظل الاستثناءات الفردية الأقل سارية. الصفر يمنع العملية، وفي الحد السنوي يعني عدم وجود قيد سنوي إضافي.</p>
        @foreach($activeTiers as $tier)
            @php
                $caps = app(\App\Services\KycTierService::class)->getPolicyCeiling((int)$tier->tier);
                $fields = ['max_balance'=>'الرصيد', 'max_single_transaction'=>'العملية', 'max_daily_total'=>'اليومي', 'max_monthly_total'=>'الشهري', 'max_annual_total'=>'السنوي'];
            @endphp
            <details class="border-top py-2">
                <summary>المستوى {{ $tier->tier }} · {{ $tier->name_ar }}</summary>
                <form class="row g-2 tier-adjustment" data-tier="{{ $tier->tier }}" method="post"
                      action="{{ route('admin.amial.hub.limits.tiers.update', $tier->tier) }}">
                    @csrf
                    @foreach($fields as $field => $label)
                        <label class="col-sm-4">{{ $label }} · السقف {{ $caps[$field] }}
                            <input class="form-control" type="number" dir="ltr" required min="0" step="0.0001" max="{{ $caps[$field] }}"
                                   name="{{ $field }}" data-label="{{ $label }}" value="{{ $tier->$field ?? 0 }}">
                        </label>
                    @endforeach
                    <div class="col-12"><input class="form-control" name="reason" required minlength="12" maxlength="500" placeholder="سبب تعديل سياسة المستوى"></div>
                    <div><button class="btn btn-primary btn-sm">مراجعة التغيير واعتماده</button></div>
                </form>
            </details>
        @endforeach
    </details>
@endif
@if($actor->hasPlatformPermission('platform.fees.update'))
    <details hidden data-scope="fees-commissions liquidity transaction-exceptions" class="my-2">
        <summary>محاكاة رسم تحويل محفظة قبل اعتماد التسعير</summary>
        <form class="d-flex gap-2 flex-wrap align-items-end my-2" id="simulate-transfer" action="{{ route('admin.amial.fees.simulate') }}" method="post">
            @csrf
            <input type="hidden" name="code" value="SEND_MONEY">
            <input type="hidden" name="fee_type" value="percent">
            <label>المبلغ<input class="form-control" name="amount" required type="number" min="0.01" step="0.01"></label>
            <label>نسبة الرسم %<input class="form-control" name="percent_rate" required type="number" min="0" max="100" step="0.0001"></label>
            <button class="btn btn-sm btn-primary">احسب الأثر</button>
            <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.amial.fees.create') }}">إنشاء تسعيرة</a>
        </form>
        <output class="d-block" id="fee-output"></output>
    </details>
@endif
@if($actor->hasPlatformPermission('platform.ops.retry'))
    @foreach($failedBackups as $backup)
        <details hidden data-scope="system-health-history queue-operations" class="my-2">
            <summary>تعثر النسخ الاحتياطي #{{ $backup->id }} · {{ $backup->updated_at }}</summary>
            <form action="{{ route('admin.amial.system.errors.retry-backup', $backup->id) }}" method="post">
                @csrf
                <button class="btn btn-outline-primary btn-sm">إعادة النسخ وفحص الأرشيف مع الاحتفاظ بالنسخ السابقة</button>
            </form>
        </details>
    @endforeach
@endif
@foreach($receiptJobs as $job)
    <details hidden data-scope="queue-operations system-health-history" class="my-2">
        <summary>إيصال PDF متعثر · {{ $job['last_at'] }}</summary>
        <form method="post" action="{{ route('admin.amial.ops.retry') }}">
            @csrf
            <input type="hidden" name="uuid" value="{{ $job['sample_uuid'] }}">
            <input type="hidden" name="scope" value="one">
            <button class="btn btn-sm btn-outline-primary">إعادة مهمة إنشاء الإيصال هذه إلى الطابور</button>
        </form>
    </details>
@endforeach
@if($actor->hasPlatformPermission('platform.customers.kyc.view'))
    <details hidden id="report-kyc" data-scope="kyc-pipeline" class="my-2"
             data-source="{{ route('admin.amial.kyc.center.queue') }}" data-page="{{ route('admin.amial.kyc.page') }}">
        <summary>فتح ملفات التحقق حسب مرحلة المراجعة</summary>
        <div class="d-flex gap-2 flex-wrap mt-2"></div>
    </details>
@endif
@if($tickets->isNotEmpty())
    <details hidden data-scope="support-operations" class="my-2">
        <summary>آخر عشر تذاكر مفتوحة</summary>
        @foreach($tickets as $ticket)
            <div class="border-top py-2 d-flex flex-wrap gap-2 align-items-center">
                <strong>{{ $ticket->ticket_number }}</strong> {{ $ticket->priority }}
                <button type="button" class="btn btn-sm btn-outline-primary" data-claim="{{ route('admin.support-center.tickets.update', $ticket->id) }}">تولّي التذكرة وبدء التحقيق</button>
            </div>
        @endforeach
    </details>
@endif
