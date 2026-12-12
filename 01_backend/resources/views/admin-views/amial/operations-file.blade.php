<section class="card p-3 my-3" id="record">
    <div class="d-flex flex-wrap gap-2 justify-content-between">
        <h2 class="h5">{{ $areas[$area][0] }} · السجل #{{ $record->id }}</h2>
        <a href="{{ request()->fullUrlWithoutQuery(['id']) }}">العودة للقائمة</a>
    </div>
    @if($area==='claims')
        <p>المرجع {{ $record->trx_id }} · المبلغ {{ $record->amount }} · المشتكي #{{ $record->sender_id }} · الطرف الآخر #{{ $record->disputed_user_id }}</p>
    @elseif($area==='safe')
        <p>{{ $record->payment_ulid }} · المشتري #{{ $record->buyer_user_id }} · البائع #{{ $record->seller_user_id }} · المحجوز {{ $record->held_amount }}</p>
    @elseif($area==='treasury')
        <p>القيد {{ $record->entry_ulid }} · سند {{ $record->metadata['reference'] ?? '—' }} · {{ $record->metadata['funding_source_label'] ?? '—' }} · {{ $record->total_amount }} {{ $record->currency }}</p>
    @elseif($area==='partners')
        <p>{{ $partner?->name_ar }} · {{ $record->amount }} {{ $record->currency }} · {{ $record->status }} · {{ $record->external_reference }} · {{ $record->external_bank_ref }}</p>
    @elseif($area==='aml')
        <p>القضية {{ $record->case_number }} · الموظف #{{ $record->assigned_officer_id }} · آخر 50 حركة للحساب #{{ $record->subject_user_id }}</p>
    @elseif($area==='agents')
        <p>حد العملية الأساسي {{ $profile?->single_transaction_limit ?? 'افتراضي' }} · إيداع يومي {{ $profile?->daily_cash_in_limit ?? 'افتراضي' }} · سحب يومي {{ $profile?->daily_cash_out_limit ?? 'افتراضي' }}</p>
    @elseif($area==='deliveries')
        <p>{{ $record->settlement_ulid }} · الوكيل #{{ $record->agent_user_id }} · {{ $record->payment_reference }}</p>
        @foreach($handover as $h)
            <div>التسليم {{ $h->handover_ulid }} · {{ $h->reference }} · {{ $h->status }} · {{ $h->dispute_reason }}
                @if($canAct && $h->evidence_path)
                    <a href="{{ route('admin.amial.operations.handover',[$area,$h->id]) }}">تنزيل إثبات التسليم</a>
                @endif
            </div>
        @endforeach
    @elseif($area==='funds')
        <p>المالك #{{ $record->owner_user_id }} · {{ $record->name }} · {{ $record->status }}</p>
        <div class="d-flex gap-2 flex-wrap">
            <a href="{{ route('admin.amial.surface.funds.detail',[$record->id,'export'=>'csv']) }}">كشف الصندوق CSV</a>
            @if($actor->hasPlatformPermission('platform.recovery.view'))
                <a href="{{ route('admin.amial.recovery.index',['user_id'=>$record->owner_user_id,'status'=>'all']) }}">متابعة استعادة وصول المالك</a>
            @endif
        </div>
        @foreach($members as $member)
            <div>عضو #{{ $member->user_id }} · {{ $member->role }} · {{ $member->status }}
                @if($member->status==='active')
                    · {{ $record->canContribute($member->user_id)?'إيداع':'دون إيداع' }}
                    · {{ $record->canDisburse($member->user_id)?'اقتراح صرف':'دون صرف' }}
                    · {{ $record->canApproveDisbursement($member->user_id)?'اعتماد':'دون اعتماد' }}
                @endif
            </div>
        @endforeach
        {{ $members->links() }}
    @elseif($area==='recovery')
        <p>المخاطر {{ $record->risk_score ?? 'غير محسوبة' }} · المراجع #{{ $record->reviewed_by }} · الحماية حتى {{ $account?->security_hold_until ?? 'لا فترة مسجلة' }}</p>
        <p>{{ $applied ? 'سُجّل تطبيق التغيير' : 'لم يُثبت تطبيق التغيير' }} · {{ $applied && $account && $account->phone === $record->new_phone ? 'الرقم الحالي مطابق للطلب' : 'لا توجد مطابقة مؤكدة للرقم الحالي' }}</p>
        <details><summary>الأجهزة المرصودة في آخر 40 حدثًا أمنيًا</summary>
            @foreach($security as $event)
                <div>{{ $event->created_at }} · {{ $event->event_type }} · {{ $event->device_id ? 'جهاز '.substr(hash('sha256',$event->device_id),0,10) : 'لا معرّف جهاز' }}</div>
            @endforeach
        </details>
    @endif
    @if(isset($movements))
        <details open><summary>مسار الأموال</summary>
            @forelse($movements as $move)
                <div class="border-bottom py-2">{{ $move->created_at }} · {{ $move->transaction_id }} · #{{ $move->from_user_id }} ← #{{ $move->to_user_id }} · مدين {{ $move->debit }} · دائن {{ $move->credit }} · رسوم {{ $move->charge }}</div>
            @empty
                <p>لا توجد حركة مطابقة. لا تعتمد استردادًا قبل المطابقة.</p>
            @endforelse
        </details>
    @endif
    @if($canAct)
        <form class="border-top pt-3 mt-3" method="POST" enctype="multipart/form-data" action="{{ route('admin.amial.operations.note',[$area,$record->id]) }}">
            @csrf
            <input type="hidden" name="revision" value="{{ $file?->revision ?? 0 }}">
            <div class="row g-2">
                <label class="col-md-4">قرار المتابعة
                    <select class="form-select" name="action" required>
                        <option value="investigate">فتح تحقيق أو تحديثه</option>
                        <option value="escalate">تصعيد للمسؤول المحدد</option>
                        @if(in_array($area,['claims','safe','agents','deliveries','counter','withdraw'],true))
                            <option value="request_first">طلب إثبات من {{ ['claims'=>'المشتكي','safe'=>'المشتري','agents'=>'الوكيل','deliveries'=>'الوكيل'][$area] ?? 'صاحب الطلب' }}</option>
                        @endif
                        @if(in_array($area,['claims','safe'],true))
                            <option value="request_second">{{ $area==='safe'?'طلب إثبات تسليم من البائع':'طلب سند من الطرف الآخر' }}</option>
                        @endif
                        @if(in_array($area,['partners','withdraw','counter'],true))
                            <option value="failed">تعثر التحويل {{ $area==='partners'?'للمتابعة البنكية':'وتعليق الصرف' }}</option>
                        @endif
                        <option value="reconcile">توثيق نتيجة المطابقة</option>
                        @if($file && $file->state !== 'closed' && (int)$file->owner_id===(int)$actor->id)
                            <option value="close">إغلاق ملف المتابعة فقط</option>
                        @endif
                    </select>
                </label>
                <label class="col-md-4">رقم الموظف المسؤول<input name="owner_id" type="number" min="1" value="{{ $file?->owner_id ?? $actor->id }}" required class="form-control"></label>
                <label class="col-md-4">آخر مهلة {{ $area === 'deliveries' ? 'للاستلام' : 'للمعالجة' }}
                    <input type="date" class="form-control" name="due_on" min="{{ today()->toDateString() }}" value="{{ $file?->due_on ?? now()->addDay()->toDateString() }}" required>
                </label>
                <label class="col-md-6">ملاحظة داخلية وسبب القرار<textarea name="note" class="form-control" minlength="8" maxlength="500" required></textarea></label>
                <label class="col-md-6">سند أو إثبات محفوظ بصلاحيات مقيدة · 5 ميجابايت<input type="file" class="form-control" name="proof" accept="image/png,image/jpeg,application/pdf"></label>
            </div>
            <p class="small my-2">المتابعة لا تعيد الصرف ولا ترفع التعليق. طلب الإثبات يرسل إشعارًا مستقلًا دون الملاحظة الداخلية.</p>
            <button class="btn btn-primary">تنفيذ قرار المتابعة</button>
        </form>
        @foreach($events as $event)
            <div class="border-top py-2 mt-2">{{ $event->created_at }} · #{{ $event->actor_id }} · {{ $event->action }} · {{ $event->note }}
                @if($event->path)
                    <a href="{{ route('admin.amial.operations.evidence',[$area,$event->id]) }}">تحميل الإثبات والتحقق من البصمة</a>
                @endif
            </div>
        @endforeach
    @endif
</section>
