@if(auth('user')->user()?->hasPlatformPermission($kind === 'withdraw' ? 'platform.money.move' : 'platform.recovery.approve'))
    @php
        $last = $evidenceRequests[$reference] ?? null;
        $info = json_decode($last?->context ?? '{}', true);
    @endphp
    <details class="text-wrap text-start mt-2">
        <summary>طلب استكمال {{ $info['document'] ?? '' }} {{ $info['due'] ?? '' }}</summary>
        @if($last)
            <small>المسؤول #{{ $last->actor_user_id }} · داخلي · {{ $last->reason }}</small>
        @endif
        <form action="{{ $kind === 'withdraw' ? route('admin.amial.evidence.withdraw', ['withdraw', $reference]) : route('admin.amial.evidence.recovery', ['recovery', $reference]) }}" method="POST">
            @csrf
            <input type="hidden" name="revision" value="{{ $last?->id ?? 0 }}">
            <label>المطلوب من العميل
                <select class="form-select" name="missing" required>
                    <option value="">اختر النقص</option>
                    <option value="identity">إثبات الهوية</option>
                    <option value="ownership">إثبات الملكية</option>
                    <option value="legibility">نسخة واضحة من المستند</option>
                    @if($kind === 'withdraw')<option value="receipt">سند العملية</option>@endif
                </select>
            </label>
            <label>آخر مهلة<input type="date" class="form-control" name="due" min="{{ today()->toDateString() }}" required></label>
            <textarea class="form-control" placeholder="ملاحظة داخلية لا تظهر للعميل" name="internal" minlength="5" maxlength="240" required></textarea>
            <small>يصل للعميل طلب المستند والمهلة عبر صندوق الإشعارات.</small>
            <button class="btn btn-outline-primary btn-sm">إرسال طلب الاستكمال</button>
        </form>
    </details>
@endif
