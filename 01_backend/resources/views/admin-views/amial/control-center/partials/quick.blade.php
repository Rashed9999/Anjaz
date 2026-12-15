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
                    <input hidden disabled name="owner_code" type="password" autocomplete="one-time-code" inputmode="text" pattern="([0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})" maxlength="9" placeholder="رمز المصادقة أو رمز الاسترداد" aria-label="رمز المصادقة أو الاسترداد" class="form-control mb-2">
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

    function render(service, permissions) {
        const card = panel.querySelector('template').content.firstElementChild.cloneNode(true);
        card.querySelector('strong').textContent = service.name;
        const state = card.querySelector('span');
        state.textContent = ({RUNNING:'تعمل', PAUSE_NEW:'استقبال الجديد متوقف', MAINTENANCE:'تحت الصيانة', EMERGENCY_LOCK:'مقفلة للطوارئ'})[service.mode] || 'الحالة غير متاحة';
        state.className = service.mode === 'RUNNING' ? 'small text-success' : 'small text-danger';
        const form = card.querySelector('form');
        const note = card.querySelector('small');
        const req = service.request;
        const owner = permissions.owner;
        const direct = owner && permissions.verifiedDevice;

        if (req) {
            const pending = document.createElement('div');
            pending.className = 'alert alert-warning small p-2 mt-2';
            const link = document.createElement('a');
            link.href = req.details;
            link.textContent = 'تفاصيل طلب التغيير #' + req.id + (req.can_cancel ? ' وإلغاؤه' : '');
            pending.append('طلب معلّق لم يُنفّذ · ' + (modes[req.desired_mode] || modes[Number(req.desired_enabled) ? 'RUNNING' : 'PAUSE_NEW']),
                document.createElement('br'), req.name + ' #' + req.requested_by + ' · ' + req.created_at + ' UTC',
                document.createElement('br'), 'ينتهي ' + req.expires_at + ' UTC', document.createElement('br'), link);
            note.before(pending);
        }
        if (owner && !direct) {
            const setup = document.createElement('a');
            setup.href = @json(route('admin.amial.2fa.page'));
            setup.textContent = 'تفعيل المصادقة الثنائية لقرارات المالك المباشرة';
            note.before(setup);
        }
        if (!permissions.canRequest || !service.mode || (owner && !direct)) {
            form.remove();
            note.textContent = owner && !direct ? 'يلزم ربط تطبيق المصادقة قبل التنفيذ.' : !permissions.canRequest ? 'تحتاج صلاحية تعديل الإعدادات' : 'راجع مركز التحكم';
        } else {
            form.action = service.url;
            const select = form.elements.mode;
            for (const [key, label] of Object.entries(modes)) {
                if (key === service.mode || (req && !direct)) continue;
                select.add(new Option(label, key));
            }
            if (select.options.length === 1) {
                form.remove();
                cards.append(card);
                return;
            }
            const editor = form.querySelector('div');
            const code = form.elements.owner_code;
            const button = form.querySelector('[type=submit]');
            function update() {
                const key = select.value;
                const now = direct;
                const review = service.approval && !now;
                editor.hidden = !key;
                code.disabled = !direct || !key;
                code.required = !code.disabled;
                code.hidden = code.disabled;
                code.value = '';
                note.textContent = !key ? (direct ? 'قرار المالك نافذ فور التحقق دون موافقة أخرى' : service.approval ? 'يتطلب موافقة مسؤول آخر' : 'يسري فور التأكيد')
                    : review ? 'لن تتغيّر الحالة قبل موافقة مسؤول آخر'
                    : key === 'RUNNING' ? 'استئناف استقبال العمليات الجديدة' + (req ? ' بدلاً من الطلب المعلّق.' : '')
                    : 'يتوقف استقبال الجديد فقط وتبقى المستحقات القائمة.' + (req ? ' سيحل القرار محل الطلب المعلّق.' : '');
                button.textContent = review ? 'إرسال للموافقة' : 'تطبيق فوري';
            }
            select.onchange = update;
            form.onreset = () => setTimeout(update, 0);
            update();
            form.onsubmit = async event => {
                event.preventDefault();
                if (busy || !await amialDialog.ask(button.textContent + ' · ' + modes[select.value] + ' — ' + service.name + (req ? ' وإلغاء الطلب المعلّق' : '') + '؟')) return;
                busy = true;
                refresh.disabled = true;
                const body = new FormData(form);
                code.value = '';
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
            if (!keepMessage) status.textContent = 'آخر قراءة من الخادم ' + new Date().toLocaleTimeString('ar-YE');
            const local = result.services.filter(service => priority.includes(service.key));
            if (priority.length && !local.length) throw new Error();
            for (const service of priority.length ? local : result.services) render(service, result);
        } catch {
            cards.replaceChildren();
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
