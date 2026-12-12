@if(auth('user')->user()?->hasPlatformPermission('platform.reports.view') && auth('user')->user()?->hasPlatformPermission('platform.settings.update'))
    <details class="mt-2">
        <summary>{{ $caption ?? 'فتح متابعة في مركز التقارير' }}</summary>
        <form method="POST" action="{{ route('admin.amial.reporting-center.reviews') }}" class="my-2">
            @csrf
            <input type="hidden" name="topic" value="{{ $topic }}">
            <input type="hidden" name="reference" value="{{ $reference }}">
            <input type="hidden" name="revision" value="0">
            <input type="hidden" name="state" value="open">
            <small>المتابعة لا تغيّر الحساب أو الرصيد. تجنّب البيانات الشخصية.</small>
            @if($inventory ?? false)
                <label>فرع الجرد<select class="form-select" name="inventory_branch" required></select></label>
                <p>يصل طلب إثبات الجرد إلى صندوق الوكيل عند فتح المتابعة.</p>
            @endif
            <label>المسؤول (رقم الموظف، افتراضيًا أنت)<input type="number" min="1" class="form-control" name="owner_id"></label>
            <label>المهلة<input type="date" min="{{ today()->toDateString() }}" class="form-control" name="due_on" required></label>
            <textarea name="note" class="form-control" aria-label="سبب المتابعة" required minlength="12" maxlength="500" placeholder="سبب المتابعة (12 حرفًا على الأقل)"></textarea>
            <button class="btn btn-sm btn-primary">فتح المتابعة</button>
            <a href="{{ route('admin.amial.reporting-center.index') }}">متابعة التحقيقات</a>
        </form>
    </details>
@endif
