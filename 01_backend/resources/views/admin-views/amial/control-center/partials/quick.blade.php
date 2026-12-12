@php
    $priorityKeys = match (true) {
        request()->routeIs('admin.amial.surface.funds*') => ['family_fund'],
        request()->routeIs('admin.amial.surface.payment-requests') => ['payment_requests'],
        request()->routeIs('admin.amial.charity.*') || request()->is('admin/amial/charity*') => ['donations'],
        request()->is('admin/amial/safe-payments*') => ['safe_payment'],
        request()->is('admin/amial/agents*') => ['cash_in', 'cash_out'],
        request()->is('admin/amial/whatsapp*') => ['whatsapp_bot'],
        request()->is('admin/amial/ledger*') => ['send_money', 'payment_requests'],
        default => [],
    };
@endphp
<details id="service-switches" class="card p-3 mb-3" dir="rtl"
         @if($priorityKeys || request()->is('admin/amial/reporting-center', 'admin', 'admin/amial/executive*', 'admin/amial/ops')) open @endif>
    <summary class="fw-bold text-primary" style="cursor:pointer">تشغيل الخدمات وإيقاف العمليات الجديدة</summary>
    <div class="d-flex flex-wrap gap-3 my-2 small">
        <a href="{{ route('admin.amial.control-center.emergency') }}">الموافقات وسجل القرارات</a>
        <a href="{{ route('admin.amial.runtime-settings.index') }}">إعدادات التطبيق والتنبيهات</a>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-refresh>تحديث الحالة</button>
    </div>
    <div role="status" class="small mb-2"></div>
    <div data-cards style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr));gap:10px"></div>
    <template>
        <article class="border rounded p-2">
            <div class="d-flex justify-content-between gap-2"><strong></strong><span class="small"></span></div>
            <small class="d-block my-1"></small>
            <form method="post">
                @csrf
                <select name="mode" aria-label="الحالة المطلوبة" required class="form-select form-select-sm">
                    <option value="">اختر إجراءً</option>
                </select>
                <div hidden>
                    <textarea name="reason" required minlength="20" maxlength="1000" class="form-control my-2"
                              aria-label="سبب القرار" placeholder="سبب القرار، 20 حرفًا على الأقل"></textarea>
                    <button class="btn btn-primary btn-sm" type="submit"></button>
                    <button class="btn btn-light btn-sm" type="reset">إلغاء</button>
                </div>
            </form>
        </article>
    </template>
</details>
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
(() => {
    const panel = document.getElementById('service-switches');
    const cards = panel.querySelector('[data-cards]');
    const status = panel.querySelector('[role=status]');
    const refresh = panel.querySelector('[data-refresh]');
    const priority = @json($priorityKeys);
    const modes = {
        RUNNING: 'تشغيل',
        PAUSE_NEW: 'إيقاف العمليات الجديدة',
        MAINTENANCE: 'صيانة',
        EMERGENCY_LOCK: 'قفل طارئ للعمليات الجديدة'
    };
    const headers = {Accept: 'application/json'};
    let busy = false;

    function render(service, canRequest) {
        const card = panel.querySelector('template').content.firstElementChild.cloneNode(true);
        card.querySelector('strong').textContent = service.name;
        const state = card.querySelector('span');
        state.textContent = service.mode === 'RUNNING' ? 'تعمل' : modes[service.mode] || 'السياسة غير متاحة';
        state.className = service.mode === 'RUNNING' ? 'small text-success' : 'small text-danger';
        const form = card.querySelector('form');
        const note = card.querySelector('small');
        if (service.pending || !canRequest || !service.mode) {
            form.remove();
            note.textContent = service.pending ? 'بانتظار الموافقة على الطلب رقم ' + service.pending
                : !canRequest ? 'تحتاج صلاحية تعديل الإعدادات' : 'راجع مركز التحكم';
        } else {
            note.textContent = service.approval ? 'يتطلب موافقة مسؤول آخر' : 'يسري فور التأكيد';
            form.action = service.url;
            const select = form.elements.mode;
            for (const [key, label] of Object.entries(modes)) {
                if (key !== service.mode) select.add(new Option(label, key));
            }
            const editor = form.querySelector('div');
            select.onchange = () => { editor.hidden = !select.value; };
            form.onreset = () => { editor.hidden = true; };
            form.querySelector('[type=submit]').textContent = service.approval ? 'إرسال للموافقة' : 'تطبيق القرار';
            form.onsubmit = async event => {
                event.preventDefault();
                if (busy || !await amialDialog.ask(modes[select.value] + ' — ' + service.name + '؟')) return;
                busy = true;
                refresh.disabled = true;
                const body = new FormData(form);
                body.set('expected_revision', service.revision);
                form.querySelector('[type=submit]').disabled = true;
                try {
                    const response = await fetch(form.action, {method: 'POST', headers, body});
                    const result = await response.json();
                    status.textContent = result.message || 'تعذر تأكيد القرار';
                    if ((response.ok && result.success) || result.code === 'STALE_CONTROL') {
                        busy = false;
                        await load(true);
                    }
                } catch {
                    status.textContent = 'تعذر تأكيد النتيجة. حدّث الحالة قبل إعادة المحاولة.';
                } finally {
                    busy = false;
                    refresh.disabled = false;
                    form.querySelector('[type=submit]').disabled = false;
                }
            };
        }
        cards.append(card);
    }

    async function load(keepMessage = false) {
        if (busy) return;
        busy = true;
        refresh.disabled = true;
        cards.replaceChildren();
        if (!keepMessage) status.textContent = 'جارٍ تحميل حالة الخدمات…';
        try {
            const response = await fetch(@json(route('admin.amial.control-center.quick')), {headers, cache: 'no-store'});
            const result = await response.json();
            if (!response.ok || !result.services.length) throw new Error();
            if (!keepMessage) status.textContent = '';
            const local = result.services.filter(service => priority.includes(service.key));
            if (priority.length && !local.length) throw new Error();
            for (const service of priority.length ? local : result.services) render(service, result.canRequest);
        } catch {
            status.textContent += ' تعذرت قراءة الحالة. استخدم تحديث الحالة.';
        } finally {
            busy = false;
            refresh.disabled = false;
        }
    }
    refresh.onclick = () => load();
    panel.ontoggle = () => { if (panel.open && !cards.childElementCount) load(); };
    if (panel.open) load();
})();
</script>
