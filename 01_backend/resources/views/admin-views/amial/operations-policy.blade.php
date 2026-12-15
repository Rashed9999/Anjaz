@foreach($scopes as $scope => $label)
    @php
        [$kind,$target] = explode(':',$scope,2);
        $control = $policies->get($scope);
        $current = json_decode($control?->settings ?? '{}', true);
        $proposal = json_decode($control?->proposal ?? 'null', true);
        $paused = ($current['paused'] ?? false) && ($current['until'] ?? '9999-12-31') >= today()->toDateString();
        $single = in_array($kind,['fund_tx','transfer','escrow','payout'],true);
        $props = ['cap'=>'سقف العملية','daily'=>'سقف اليوم','opens'=>'من','closes'=>'إلى','frequency'=>'التكرار','at'=>'الساعة','weekday'=>'رقم اليوم من الاثنين','until'=>'حتى نهاية'];
    @endphp
    <details class="card p-3 mb-2">
        <summary class="fw-bold">{{ $label }} ·
            <span class="{{ $paused ? 'text-danger' : 'text-success' }}">{{ $paused ? 'معلّق' : 'لا تعليق إضافي' }}</span>
            @if($proposal !== null)<span class="badge bg-warning text-dark">{{ $ownerDirect ? 'بانتظار قرار المالك' : 'بانتظار اعتماد مستقل' }}</span>@endif
        </summary>
        @foreach(['نافذ'=>$current,'مقترح'=>$proposal] as $title=>$settings)
            @if($settings !== null)
                <div class="my-2">
                    <strong>{{ $title }}</strong>
                    {{ ($settings['paused'] ?? false) ? 'تعليق' : 'سماح ضمن ضوابط الخدمة' }}
                    @foreach($props as $key=>$name)
                        @if(isset($settings[$key])) · {{ $name }} {{ ['daily'=>'يومي','weekly'=>'أسبوعي'][$settings[$key]] ?? $settings[$key] }} @endif
                    @endforeach
                </div>
            @endif
        @endforeach
        @if($control)<p class="small text-muted">إصدار {{ $control->revision }} · {{ $control->reason }}</p>@endif
        @if($canAct)
            <form method="POST" action="{{ route('admin.amial.operations.policy',$area) }}">
                @csrf
                <input type="hidden" name="scope" value="{{ $scope }}">
                <input type="hidden" name="revision" value="{{ $control?->revision ?? 0 }}">
                <input type="hidden" name="idempotency_key" value="{{ (string)\Illuminate\Support\Str::ulid() }}">
                @if(!in_array($kind,['issuance','source','withdraw','method'],true))
                    <input type="hidden" name="id" value="{{ $record?->id }}">
                @endif
                @if(!$single && !$proposal)
                    <div class="row g-2">
                        @foreach(['cap'=>'أعلى مبلغ للعملية','daily'=>'السقف اليومي بالريال'] as $key=>$title)
                            @if($key === 'cap' || in_array($kind,['issuance','deposit','cashout'],true))
                                <label class="col-sm-6">{{ $title }}<input class="form-control" name="{{ $key }}" type="number" min="0" step="0.0001" value="{{ $current[$key] ?? '' }}"></label>
                            @endif
                        @endforeach
                        @foreach(['opens'=>'بدء العمل','closes'=>'نهاية العمل'] as $key=>$title)
                            <label class="col-sm-6">{{ $title }}<input type="time" name="{{ $key }}" class="form-control" value="{{ $current[$key] ?? '' }}"></label>
                        @endforeach
                        @if(in_array($kind,['agent','partner'],true))
                            <label class="col-sm-4">جدولة مراجعة التسوية
                                <select class="form-select" name="frequency">
                                    @foreach([''=>'بدون جدولة','daily'=>'يومي','weekly'=>'أسبوعي'] as $value=>$text)
                                        <option value="{{ $value }}" @selected(($current['frequency'] ?? '') === $value)>{{ $text }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="col-sm-4">يوم الأسبوع<select class="form-select" name="weekday">
                                @foreach(['الاثنين','الثلاثاء','الأربعاء','الخميس','الجمعة','السبت','الأحد'] as $num=>$day)
                                    <option value="{{ $num+1 }}" @selected(($current['weekday'] ?? 1) == $num+1)>{{ $day }}</option>
                                @endforeach
                            </select></label>
                            <label class="col-sm-4">موعد التنبيه<input type="time" name="at" class="form-control" value="{{ $current['at'] ?? '' }}"></label>
                            <small>تُنشأ مهمة متابعة في الموعد. يتطلب تحريك المال قرارًا منفصلًا.</small>
                        @endif
                    </div>
                    <small>ترك الحدود والساعات فارغة يزيل القيود الإضافية بعد الاعتماد. التوقيت {{ config('app.timezone') }}.</small>
                @endif
                @if($kind === 'escrow')
                    <label>منع الحسم حتى نهاية يوم<input type="date" class="form-control" name="until" min="{{ today()->toDateString() }}"></label>
                @endif
                <label class="d-block my-2">سبب القرار<input class="form-control" name="reason" minlength="8" maxlength="240" required></label>
                <div class="d-flex flex-wrap gap-2">
                    @if($proposal === null)
                        <button name="action" value="propose" class="btn btn-outline-primary">{{ $paused ? 'اقتراح رفع التعليق' : 'اقتراح الإعدادات للاعتماد' }}</button>
                    @elseif($ownerDirect && $ownerStepUpReady)
                        <label class="d-block">رمز المصادقة الثنائية أو رمز الاسترداد لاعتماد أو رفض المقترح
                            <input type="password" name="owner_code" inputmode="text"
                                   pattern="([0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})" minlength="6" maxlength="9"
                                   autocomplete="one-time-code" class="form-control" required>
                        </label>
                        <button name="action" value="approve" class="btn btn-success">اعتماد المقترح بقرار المالك</button>
                        <button name="action" value="reject" class="btn btn-outline-dark">رفض المقترح بقرار المالك</button>
                    @elseif($ownerDirect)
                        <div class="alert alert-warning py-2">فعّل المصادقة الثنائية لحساب المالك قبل اعتماد أو رفض المقترح مباشرة.</div>
                    @elseif((int)$control->maker !== (int)$actor->id && $actor->hasPlatformPermission('platform.approvals.decide'))
                        <button name="action" value="approve" class="btn btn-success">اعتماد مقترح الموظف #{{ $control->maker }}</button>
                        <button name="action" value="reject" class="btn btn-outline-dark">رفض المقترح</button>
                    @endif
                    <button name="action" value="pause" class="btn btn-outline-danger">{{ $kind === 'escrow' ? 'تثبيت مهلة الحجز' : 'تعليق فوري وإلغاء أي مقترح' }}</button>
                </div>
            </form>
        @endif
    </details>
@endforeach
