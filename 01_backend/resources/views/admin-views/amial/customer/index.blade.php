@extends('layouts.admin.app')

{{--
    AMIAL-CUSTOMER-CENTER-001 — مركز العملاء (الفصل ٠٢).

    **الشرط الذي تفرضه الوثيقة حرفياً:** «يجب أن يستطيع موظف خدمة العملاء
    إدارة العميل **بالكامل من شاشة واحدة** دون الحاجة للانتقال بين أكثر من
    لوحة».

    وكان العميل موزّعاً على ثلاث شاشات — قائمةٌ في «مركز العملاء»، وملفٌّ في
    «مركز الدعم»، وكشفٌ في «كشف المعاملات». وموظّفٌ على الهاتف مع عميلٍ يقفز
    بينها ويفقد سياقه في كلّ قفزة، ويعيد على العميل السؤال نفسه.

    **والتبويبات تُحمَّل عند الضغط لا عند الفتح:** الوثيقة تشترط فتح الملفّ
    في ≤ ثانية، وتحميلُ العشرة معاً يجعل الزمن مجموعَ أبطئها. فيتحقّق الشرط
    بعدم تنفيذ الاستعلام أصلاً حتى يُطلب.
--}}

@section('title', 'مركز العملاء')

@section('content')
<style>
    #cc .cc-customer-tabs {
        display: flex;
        flex-wrap: nowrap;
        overflow-x: auto;
        overflow-y: hidden;
        -webkit-overflow-scrolling: touch;
        scrollbar-width: thin;
        gap: .25rem;
    }
    #cc .cc-customer-tabs .nav-item { flex: 0 0 auto; }
    #cc .cc-customer-tabs .nav-link { white-space: nowrap; }
</style>
<div class="content container-fluid" id="cc" data-testid="customer-center">

    <div class="d-flex align-items-center gap-3 mb-3">
        <i class="tio-user-outlined text-primary" style="font-size:24px"></i>
        <h2 class="page-header-title mb-0">مركز العملاء</h2>
        <span class="badge badge-soft-success ms-auto">المصدر الموحد للعميل</span>
    </div>

    @if(auth('user')->user()?->hasPlatformPermission('platform.audit.view'))
        <section class="card p-3 mb-3" id="cc-owner-dashboard" data-testid="cc-owner-dashboard">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                <div>
                    <h5 class="mb-1">ملخص قاعدة العملاء</h5>
                    <div class="small text-muted">مؤشرات مجمّعة مباشرة من الخادم — دون كشف بيانات العملاء الشخصية.</div>
                </div>
                <button type="button" class="btn btn-outline-primary btn-sm" id="cc-owner-refresh">
                    <i class="tio-refresh"></i> تحديث المؤشرات
                </button>
            </div>
            <div id="cc-owner-dashboard-content" aria-live="polite">
                <div class="text-muted small">جارٍ تحميل مؤشرات العملاء…</div>
            </div>
        </section>
    @endif

    {{-- AMIAL-CUSTOMER-CENTER-NAV-003
         الوظائف التي كانت موزعة على الشريط الجانبي أصبحت أدوات تشغيل داخل
         المركز نفسه. تبقى المسارات المتخصصة موجودة بصلاحياتها، لكن الموظف
         لا يبحث عنها في خمس مجموعات مختلفة. --}}
    <div class="card p-3 mb-3" data-testid="cc-operations-bar">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
            <div>
                <h5 class="mb-1">أدوات العميل</h5>
                <div class="small text-muted">
                    البحث والملف والتوثيق والتحديثات وتكامل مصادر البيانات من نقطة واحدة.
                </div>
            </div>
            @if(auth('user')->user()?->hasPlatformPermission('platform.customers.view'))
                <a class="btn btn-primary btn-sm"
                   href="{{ route('admin.amial.hub.customers', ['create' => 1]) }}"
                   data-testid="cc-create-customer"><i class="tio-add-circle me-1" aria-hidden="true"></i>إضافة عميل</a>
            @endif
        </div>
        <div class="d-flex flex-wrap gap-2" role="tablist" aria-label="أقسام مركز العملاء">
            <button type="button" class="btn btn-primary btn-sm js-cc-op active"
                    data-op="customers" data-testid="cc-op-customers"><i class="tio-user me-1" aria-hidden="true"></i>ملف العميل</button>
            @if(auth('user')->user()?->hasPlatformPermission('platform.customers.view'))
                <a class="btn btn-outline-dark btn-sm"
                   href="{{ route('admin.support-center.index', ['tab' => 'playbooks']) }}"
                   data-testid="cc-support-diagnostics"><i class="tio-support me-1" aria-hidden="true"></i>تشخيص وحل المشكلة</a>
            @endif
            {{-- AMIAL-KYC-ONE-CENTER-001 — مركز موحد بدل ثلاثة أزرار متفرقة. --}}
            @if(auth('user')->user()?->hasPlatformPermission('platform.customers.kyc.view'))
                <a class="btn btn-primary btn-sm" href="{{ route('admin.amial.hub.muwathaq-openings.index') }}"
                   data-testid="cc-kyc-unified-center"><i class="tio-verified me-1" aria-hidden="true"></i>مركز التحقق والهوية</a>
                <button type="button" class="btn btn-outline-primary btn-sm js-cc-op"
                        data-op="changes" data-testid="cc-profile-changes"><i class="tio-edit me-1" aria-hidden="true"></i>طلبات تحديث البيانات</button>
            @endif
            @if(auth('user')->user()?->hasPlatformPermission('platform.audit.view'))
                <button type="button" class="btn btn-outline-secondary btn-sm js-cc-op"
                        data-op="systems" data-testid="cc-systems-health"><i class="tio-settings-outlined me-1" aria-hidden="true"></i>صحة أنظمة العميل</button>
            @endif
            @if(auth('user')->user()?->hasPlatformPermission('platform.registrations.view'))
                <a class="btn btn-outline-secondary btn-sm"
                   href="{{ route('admin.amial.registration-dossiers.page') }}"
                   data-testid="cc-registration-archive"><i class="tio-folder me-1" aria-hidden="true"></i>الأرشيف</a>
            @endif
            @if(auth('user')->user()?->hasPlatformPermission('platform.recovery.view'))
                <a class="btn btn-outline-danger btn-sm"
                   href="{{ route('admin.amial.recovery.index') }}"
                   data-testid="cc-recovery"><i class="tio-lock me-1" aria-hidden="true"></i>متابعة الاستعادة</a>
            @endif
        </div>
    </div>

    <div id="cc-op-panel-customers" class="js-cc-op-panel">
        {{-- مفاتيح البحث الفعلية فقط؛ كلّ بحث يسجّل بلا حفظ النص الحساس خاماً. --}}
        <div class="card p-3 mb-3">
            <div class="input-group">
                <input type="text" id="cc-q" class="form-control form-control-lg"
                       placeholder="هاتف / اسم / بريد / رقم حساب / معرّف محفظة / رقم عملية…" data-testid="cc-search">
                <button class="btn btn-primary" id="cc-btn-search">بحث</button>
            </div>
            <div id="cc-results" class="mt-2"></div>
        </div>
        <div id="cc-profile" data-testid="cc-profile"></div>
    </div>

    <div id="cc-op-panel-kyc" class="js-cc-op-panel d-none">
        <div id="cc-ops-kyc-content" class="card p-3 mb-3">
            <div class="text-muted">اضغط «طابور التوثيق» لتحميل الطلبات.</div>
        </div>
    </div>

    <div id="cc-op-panel-changes" class="js-cc-op-panel d-none">
        <div id="cc-ops-changes-content" class="card p-3 mb-3">
            <div class="text-muted">اضغط «طلبات تحديث البيانات» لتحميل الطابور.</div>
        </div>
    </div>

    <div id="cc-op-panel-systems" class="js-cc-op-panel d-none">
        <div id="cc-ops-systems-content" class="card p-3 mb-3">
            <div class="text-muted">اضغط «صحة أنظمة العميل» لتحميل الحالة.</div>
        </div>
    </div>
</div>

<script nonce="{{ request()->attributes->get('csp_nonce') }}">
(function () {
    const BASE = '{{ url('admin/amial/customer') }}';
    const KYC_REVIEW_BASE = '{{ url('admin/amial/kyc/documents') }}';
    const CSRF = '{{ csrf_token() }}';
    const CAN_KYC_DECIDE = @json((bool) auth('user')->user()?->hasPlatformPermission('platform.customers.freeze'));
    const CAN_RESTRICTED_DECIDE = @json((bool) auth('user')->user()?->hasPlatformPermission('platform.customers.kyc.restricted.decide'));
    const CAN_MANAGE_DEVICE_SESSIONS = @json((bool) auth('user')->user()?->hasPlatformPermission('platform.customers.sessions'));
    const IS_DEVICE_OWNER_OPERATOR = @json((bool) auth('user')->user()?->isPlatformOwner() && app(\App\Services\OwnerGovernanceService::class)->allowsDirect());
    const DEVICE_BLOCK_URL = @json(route('admin.support-center.devices.block', ['deviceRowId' => '__DEVICE__']));
    const DEVICE_UNBLOCK_URL = @json(route('admin.support-center.devices.unblock', ['deviceRowId' => '__DEVICE__']));
    const CAN_MANAGE_TICKETS = @json((bool) auth('user')->user()?->hasPlatformPermission('platform.tickets.manage'));
    const TICKET_UPDATE_URL = @json(route('admin.support-center.tickets.update', ['id' => '__TICKET__']));
    const CAN_AML_DECIDE = @json((bool) auth('user')->user()?->hasPlatformPermission('platform.aml.decide'));
    const AML_FLAG_APPROVE_URL = @json(route('admin.amial.aml.flagged.approve', ['ulid' => '__FLAG__']));
    const AML_FLAG_REJECT_URL = @json(route('admin.amial.aml.flagged.reject', ['ulid' => '__FLAG__']));
    const ALLOWED_TABS = @json($tabs);
    const ALLOWED_ACTIONS = @json($actions);
    const esc = s => String(s ?? '—').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    // لا نحول الريال إلى Number: JavaScript يفقد الدقة بعد 2^53، والمال لا
    // يُقرّب في المتصفح. التنسيق نصّي، والحساب يبقى في محرك المال/الخادم.
    const money = value => {
        if (value === null || value === undefined || value === '') return 'غير متاح';
        let raw = String(value).trim();
        const sign = raw.startsWith('-') ? '-' : '';
        raw = raw.replace(/^[+-]/, '');
        if (!/^\d+(?:\.\d+)?$/.test(raw)) return esc(value);
        let [whole, fraction = ''] = raw.split('.');
        whole = whole.replace(/^0+(?=\d)/, '') || '0';
        whole = whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        fraction = fraction.replace(/0+$/, '');
        return sign + whole + (fraction ? '.' + fraction : '');
    };
    const dt = s => esc(String(s || '').slice(0, 16).replace('T', ' '));

    let current = null;
    let currentOverview = null;
    const loaded = {};
    let searchSequence = 0;
    let customerSequence = 0;
    let tabSequence = 0;
    // يصل زر «تعديل» من القائمة القديمة بهذا المعرف. نفتح الملف مباشرة
    // بدلاً من ترك الموظف يبحث ثانية أو إرساله إلى قالب محذوف.
    const requestedCustomer = Number(new URLSearchParams(window.location.search).get('open'));

    async function get(p) {
        const response = await fetch(BASE + p, {headers: {'Accept': 'application/json'}});
        const body = await response.json().catch(() => ({}));
        if (!response.ok && body.success === undefined) throw new Error('تعذّر الاتصال بالخادم');
        return body;
    }
    // تحفظ مفاتيح الطلبات غير المحسومة داخل الصفحة نفسها: إذا انقطع الاتصال
    // وأعاد الموظف المحاولة بالجسم نفسه، يصل المفتاح نفسه إلى وسيط الخادم.
    const pendingIdempotencyKeys = new Map();

    function createIdempotencyKey() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        if (window.crypto && typeof window.crypto.getRandomValues === 'function') {
            const bytes = new Uint8Array(16);
            window.crypto.getRandomValues(bytes);
            return Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
        }
        return 'cc-' + Date.now() + '-' + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2);
    }

    function idempotencyFor(url, requestBody) {
        const fingerprint = url + ':' + JSON.stringify(requestBody);
        let idempotencyKey = pendingIdempotencyKeys.get(fingerprint);
        if (!idempotencyKey) {
            idempotencyKey = createIdempotencyKey();
            pendingIdempotencyKeys.set(fingerprint, idempotencyKey);
        }
        return {fingerprint, idempotencyKey};
    }

    function settleIdempotency(fingerprint, response, payload) {
        if (response.ok && payload.success !== false) {
            pendingIdempotencyKeys.delete(fingerprint);
        } else if (response.status >= 400 && response.status < 500
            && payload.code !== 'IDEMPOTENCY_IN_PROGRESS') {
            // الأخطاء النهائية تحتاج مفتاحاً جديداً بعد تصحيح السبب أو الحالة.
            pendingIdempotencyKeys.delete(fingerprint);
        }
    }

    async function post(p, b) {
        const requestBody = b || {};
        const requestUrl = BASE + p;
        const {fingerprint, idempotencyKey} = idempotencyFor(requestUrl, requestBody);
        const response = await fetch(requestUrl, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': CSRF,
                'Idempotency-Key': idempotencyKey,
            },
            body: JSON.stringify(requestBody),
        });
        const payload = await response.json().catch(() => ({}));
        settleIdempotency(fingerprint, response, payload);

        if (!response.ok && payload.success === undefined) throw new Error('تعذّر الاتصال بالخادم');
        return payload;
    }

    async function postUrl(url, body) {
        const requestBody = body || {};
        const {fingerprint, idempotencyKey} = idempotencyFor(url, requestBody);
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': CSRF,
                'Idempotency-Key': idempotencyKey,
            },
            body: JSON.stringify(requestBody),
        });
        const payload = await response.json().catch(() => ({}));
        settleIdempotency(fingerprint, response, payload);
        if (!response.ok) throw new Error(payload.message || ('خطأ ' + response.status));
        return payload;
    }

    // ---------- البحث ----------
    document.getElementById('cc-btn-search').onclick = doSearch;
    document.getElementById('cc-q').addEventListener('keydown', e => { if (e.key === 'Enter') doSearch(); });

    async function doSearch() {
        const q = document.getElementById('cc-q').value.trim();
        const box = document.getElementById('cc-results');
        const sequence = ++searchSequence;
        if (q.length < 2) { box.innerHTML = ''; return; }
        box.innerHTML = '<div class="text-muted small">جارٍ البحث…</div>';
        let j;
        try { j = await get('/search?q=' + encodeURIComponent(q)); }
        catch (error) { if (sequence === searchSequence) box.innerHTML = '<div class="alert alert-warning mt-2 mb-0">تعذّر البحث، حاول مجدداً.</div>'; return; }
        if (sequence !== searchSequence) return;
        if (!j.success) { box.innerHTML = `<div class="alert alert-warning mt-2 mb-0">${esc(j.message || 'تعذّر البحث')}</div>`; return; }

        const items = j.meta.items || [];
        box.innerHTML = items.length ? '<div class="list-group mt-2">' + items.map(u => `
            <button class="list-group-item list-group-item-action d-flex justify-content-between js-cc-open"
                    data-id="${u.id}" data-testid="cc-result-${u.id}">
                <span>${esc(u.name)}
                    ${u.is_frozen ? '<span class="badge bg-danger">مجمَّد</span>' : ''}
                    ${u.is_kyc_verified === null ? '<span class="badge bg-secondary">حالة الهوية محجوبة</span>' : (u.is_kyc_verified ? '<span class="badge bg-success">هوية ✓</span>' : '<span class="badge bg-warning text-dark">هوية ✗</span>')}
                </span>
                <span class="text-muted font-monospace">#${u.id} • ${esc(u.phone)}</span>
            </button>`).join('') + '</div>'
            : '<div class="alert alert-secondary mt-2 mb-0">لا نتائج</div>';
    }

    document.addEventListener('click', e => {
        const b = e.target.closest('.js-cc-open');
        if (b) openCustomer(parseInt(b.dataset.id, 10));
    });

    // ---------- الملفّ ----------
    const ALL_TABS = [
        ['overview', 'نظرة عامة', 'tio-dashboard'],
        ['wallets', 'المحافظ', 'tio-money'],
        ['transactions', 'العمليات', 'tio-chart-bar-4'],
        ['devices', 'الأجهزة', 'tio-devices'],
        ['authentication', 'المصادقة', 'tio-lock'],
        ['kyc', 'الهوية', 'tio-verified'],
        ['risk', 'المخاطر', 'tio-shield-outlined'],
        ['support', 'الدعم', 'tio-support'],
        ['notifications', 'الإشعارات', 'tio-notifications'],
        ['audit', 'التدقيق', 'tio-history'],
    ];
    const TABS = ALL_TABS.filter(([code]) => ALLOWED_TABS.includes(code));

    async function openCustomer(id, targetTab = null) {
        current = id;
        const sequence = ++customerSequence;
        for (const k in loaded) delete loaded[k];

        const selected = TABS.some(t => t[0] === targetTab)
            ? targetTab
            : (TABS[0]?.[0] || null);

        document.getElementById('cc-profile').innerHTML = `
            <div id="cc-head" class="card p-3 mb-3"><div class="text-muted">جارٍ التحميل…</div></div>
            <ul class="nav nav-tabs mb-3 cc-customer-tabs" role="tablist" aria-label="تبويبات ملف العميل">${TABS.map(t => `
                <li class="nav-item"><button type="button" role="tab"
                    class="nav-link ${t[0] === selected ? 'active' : ''} js-cc-tab"
                    aria-selected="${t[0] === selected ? 'true' : 'false'}"
                    aria-controls="cc-tab-body"
                    data-tab="${t[0]}" data-testid="cc-tab-${t[0]}">
                    <i class="${esc(t[2])} me-1" aria-hidden="true"></i><span>${t[1]}</span>
                </button></li>`).join('')}</ul>
            <div id="cc-tab-body" role="tabpanel"></div>`;

        if (selected) loadTab(selected, sequence);
    }

    document.addEventListener('click', e => {
        const b = e.target.closest('.js-cc-tab');
        if (!b) return;
        document.querySelectorAll('.js-cc-tab').forEach(x => {
            x.classList.remove('active');
            x.setAttribute('aria-selected', 'false');
        });
        b.classList.add('active');
        b.setAttribute('aria-selected', 'true');
        loadTab(b.dataset.tab, customerSequence);
    });

    async function loadTab(tab, sequence = customerSequence) {
        const body = document.getElementById('cc-tab-body');
        const requestSequence = ++tabSequence;
        body.innerHTML = '<div class="text-muted p-3">جارٍ التحميل…</div>';
        const customerId = current;
        let j;
        try { j = await get(`/${customerId}/tab/${tab}`); }
        catch (error) { if (sequence === customerSequence && customerId === current && requestSequence === tabSequence) body.innerHTML = '<div class="alert alert-warning">تعذّر تحميل البيانات. حدّث التبويب وحاول مجدداً.</div>'; return; }
        if (sequence !== customerSequence || customerId !== current || requestSequence !== tabSequence) return;
        if (!j.success) { body.innerHTML = `<div class="alert alert-warning">${esc(j.message)}</div>`; return; }
        loaded[tab] = j.meta;
        RENDER[tab](j.meta, body);
    }

    // إجراءات الأجهزة تستخدم نقاط النهاية المعتمدة نفسها في مركز الدعم،
    // وتلتزم بسبب موثّق وموافقة ثانية عند رفع الحظر.
    document.addEventListener('click', async e => {
        const button = e.target.closest('.js-cc-device-act');
        if (!button || button.dataset.busy === '1') return;

        const dialog = window.amialDialog;
        if (!dialog || !CAN_MANAGE_DEVICE_SESSIONS) return;

        const action = button.dataset.action;
        const deviceId = button.dataset.deviceId;
        if (!['block', 'unblock'].includes(action) || !/^\d+$/.test(deviceId || '')) return;

        const originalText = button.textContent;
        const customerId = current;
        const sequence = customerSequence;
        button.dataset.busy = '1';
        button.disabled = true;

        try {
            const reason = await dialog.request(
                'سبب ' + (action === 'block' ? 'حظر الجهاز' : 'رفع الحظر') + ' (٥ أحرف على الأقل — يُسجَّل في التدقيق):',
                {title: 'تأكيد إجراء أمني', okLabel: 'متابعة', danger: action === 'block'},
            );
            if (reason === null) return;
            if (reason.trim().length < 5) {
                await dialog.show('السبب إلزامي ويجب أن يتكوّن من ٥ أحرف على الأقل.', 'بيانات ناقصة');
                return;
            }

            const confirmed = await dialog.ask(
                action === 'block'
                    ? 'سيُمنع هذا الجهاز من الوصول إلى حساب العميل. هل تريد المتابعة؟'
                    : (IS_DEVICE_OWNER_OPERATOR ? 'سيُرفع الحظر بقرار المالك الموثّق دون منح الثقة أو تفعيل جلسة. هل تريد المتابعة؟' : 'سيُرفع الحظر عن الجهاز. يجب أن يكون المنفّذ موظفاً آخر غير من حظره. هل تريد المتابعة؟'),
                {title: 'تأكيد نهائي', okLabel: 'تنفيذ الإجراء', danger: action === 'block'},
            );
            if (!confirmed) return;

            button.textContent = 'جارٍ التنفيذ…';
            const endpoint = (action === 'block' ? DEVICE_BLOCK_URL : DEVICE_UNBLOCK_URL)
                .replace('__DEVICE__', encodeURIComponent(deviceId));
            const owner = IS_DEVICE_OWNER_OPERATOR && action === 'unblock';
            if (owner && reason.trim().length < 10) { await dialog.show('سبب قرار المالك 10 أحرف على الأقل.'); return; }
            const code = owner ? await dialog.request('رمز المصادقة الجديد (6 أرقام)', {title:'تأكيد قرار المالك',inputType:'password'}) : null;
            if (owner && !/^[0-9]{6}$/.test(code || '')) return;
            const result = owner
                ? await postUrl(endpoint, {reason: reason.trim(), owner_code:code})
                : await postUrl(endpoint, {reason: reason.trim()});
            if (!result.success) throw new Error(result.message || 'رفض الخادم الإجراء');

            await dialog.show(result.message || 'تم تنفيذ الإجراء بنجاح.', 'تم');
            if (customerId === current && sequence === customerSequence
                && document.querySelector('.js-cc-tab.active')?.dataset.tab === 'devices') {
                await loadTab('devices', sequence);
            }
        } catch (error) {
            await dialog.show(error.message || 'تعذّر تنفيذ الإجراء. لم نعتبره ناجحاً.', 'تعذّر الإجراء');
        } finally {
            button.disabled = false;
            button.dataset.busy = '0';
            button.textContent = originalText;
        }
    });

    document.addEventListener('click', async e => {
        const button = e.target.closest('.js-cc-ticket-status');
        if (!button || button.dataset.busy === '1') return;

        const dialog = window.amialDialog;
        if (!dialog || !CAN_MANAGE_TICKETS) return;

        const ticketId = button.dataset.ticketId;
        const nextStatus = button.dataset.nextStatus;
        const label = button.dataset.label || 'تحديث التذكرة';
        if (!/^\d+$/.test(ticketId || '')
            || !['investigating', 'waiting_customer', 'resolved', 'closed'].includes(nextStatus)) return;

        const originalText = button.textContent;
        const customerId = current;
        const sequence = customerSequence;
        button.dataset.busy = '1';
        button.disabled = true;

        try {
            const reason = await dialog.request(
                'اكتب ملاحظة توثّق «' + label + '» (١٠ أحرف على الأقل):',
                {title: 'تحديث تذكرة الدعم', okLabel: 'متابعة'},
            );
            if (reason === null) return;
            if (reason.trim().length < 10) {
                await dialog.show('الملاحظة إلزامية ويجب أن تتكوّن من ١٠ أحرف على الأقل.', 'بيانات ناقصة');
                return;
            }

            const confirmed = await dialog.ask(
                'سيتم تغيير حالة التذكرة إلى «' + label + '». هل تريد المتابعة؟',
                {title: 'تأكيد تحديث التذكرة', okLabel: 'تحديث'},
            );
            if (!confirmed) return;

            button.textContent = 'جارٍ الحفظ…';
            const endpoint = TICKET_UPDATE_URL.replace('__TICKET__', encodeURIComponent(ticketId));
            const result = await postUrl(endpoint, {
                status: nextStatus,
                resolution_note: reason.trim(),
            });
            if (!result.success) throw new Error(result.message || 'رفض الخادم تحديث التذكرة');

            await dialog.show(result.message || 'تم تحديث التذكرة.', 'تم');
            if (customerId === current && sequence === customerSequence
                && document.querySelector('.js-cc-tab.active')?.dataset.tab === 'support') {
                await loadTab('support', sequence);
            }
        } catch (error) {
            await dialog.show(error.message || 'تعذّر تحديث التذكرة.', 'تعذّر الإجراء');
        } finally {
            button.disabled = false;
            button.dataset.busy = '0';
            button.textContent = originalText;
        }
    });

    document.addEventListener('click', async e => {
        const button = e.target.closest('.js-cc-flag-review');
        if (!button || button.dataset.busy === '1') return;

        const dialog = window.amialDialog;
        if (!dialog || !CAN_AML_DECIDE) return;

        const flagUlid = button.dataset.flagUlid;
        const decision = button.dataset.decision;
        if (!/^[A-Z0-9]{26}$/.test(flagUlid || '')
            || !['approve', 'reject'].includes(decision)) return;

        const originalText = button.textContent;
        const customerId = current;
        const sequence = customerSequence;
        button.dataset.busy = '1';
        button.disabled = true;

        try {
            const note = await dialog.request(
                'اكتب سبب قرار المراجعة (١٠ أحرف على الأقل):',
                {title: decision === 'approve' ? 'تسجيل قبول المراجعة' : 'تسجيل رفض المراجعة', okLabel: 'متابعة'},
            );
            if (note === null) return;
            if (note.trim().length < 10) {
                await dialog.show('سبب القرار إلزامي ويجب أن يتكوّن من ١٠ أحرف على الأقل.', 'بيانات ناقصة');
                return;
            }

            const confirmed = await dialog.ask(
                'سيُسجَّل قرار ' + (decision === 'approve' ? 'قبول' : 'رفض') + ' المراجعة فقط. لن يُعاد تنفيذ التحويل المرفوض. هل تريد المتابعة؟',
                {title: 'تأكيد قرار المخاطر', okLabel: 'تسجيل القرار', danger: decision === 'reject'},
            );
            if (!confirmed) return;

            button.textContent = 'جارٍ التسجيل…';
            const template = decision === 'approve' ? AML_FLAG_APPROVE_URL : AML_FLAG_REJECT_URL;
            const endpoint = template.replace('__FLAG__', encodeURIComponent(flagUlid));
            const result = await postUrl(endpoint, {note: note.trim()});
            if (!result.success) throw new Error(result.message || 'رفض الخادم قرار المراجعة');

            await dialog.show(result.message || 'تم تسجيل قرار المراجعة.', 'تم');
            if (customerId === current && sequence === customerSequence
                && document.querySelector('.js-cc-tab.active')?.dataset.tab === 'risk') {
                await loadTab('risk', sequence);
            }
        } catch (error) {
            // قد يُنفَّذ القرار في الخادم ثم ينقطع الرد؛ نعيد قراءة الحالة
            // قبل أن نسمح بإعادة المحاولة حتى لا نكرر قراراً مالياً/رقابياً.
            if (customerId === current && sequence === customerSequence
                && document.querySelector('.js-cc-tab.active')?.dataset.tab === 'risk') {
                await loadTab('risk', sequence);
            }
            await dialog.show(
                (error.message || 'تعذّر تأكيد النتيجة.')
                    + ' راجع الحالة المحدّثة وسجل التدقيق قبل إعادة المحاولة.',
                'تعذّر تأكيد الإجراء',
            );
        } finally {
            button.disabled = false;
            button.dataset.busy = '0';
            button.textContent = originalText;
        }
    });

    document.addEventListener('click', async e => {
        const button = e.target.closest('.js-cc-tx-more');
        if (!button) return;

        const customerId = current;
        const sequence = customerSequence;
        const requestSequence = tabSequence;
        const cursor = button.dataset.cursor;
        const previous = loaded.transactions || {};
        button.disabled = true;
        button.textContent = 'جارٍ التحميل…';

        try {
            const j = await get('/' + customerId + '/tab/transactions?cursor='
                + encodeURIComponent(cursor) + '&limit=100');
            if (sequence !== customerSequence || customerId !== current || requestSequence !== tabSequence
                || document.querySelector('.js-cc-tab.active')?.dataset.tab !== 'transactions') return;
            if (!j.success) throw new Error(j.message || 'تعذّر تحميل العمليات');

            const combined = Object.assign({}, j.meta, {
                items: (previous.items || []).concat(j.meta.items || []),
            });
            loaded.transactions = combined;
            RENDER.transactions(combined, document.getElementById('cc-tab-body'));
        } catch (error) {
            if (sequence === customerSequence && customerId === current) {
                button.disabled = false;
                button.textContent = 'تعذّر التحميل — أعد المحاولة';
            }
        }
    });

    // ---------- المصيّرات ----------
    const card = (t, v, s, cls) => `
        <div class="col-lg-3 col-md-4 col-6"><div class="card p-3 h-100 ${cls || ''}">
            <div class="small text-muted">${t}</div><div class="fs-5 fw-bold">${v}</div>
            ${s ? `<div class="small text-muted">${s}</div>` : ''}</div></div>`;

    const table = (head, rows, empty, tid) => `
        <div class="table-responsive"><table class="table table-sm" ${tid ? `data-testid="${tid}"` : ''}>
            <thead class="thead-light"><tr>${head.map(h => `<th>${h}</th>`).join('')}</tr></thead>
            <tbody>${rows || `<tr><td colspan="${head.length}" class="text-muted text-center py-3">${empty}</td></tr>`}</tbody>
        </table></div>`;

    async function loadOwnerDashboard() {
        const target = document.getElementById('cc-owner-dashboard-content');
        if (!target) return;

        const button = document.getElementById('cc-owner-refresh');
        if (button) button.disabled = true;
        target.innerHTML = '<div class="text-muted small">جارٍ تحديث المؤشرات…</div>';

        try {
            const response = await get('/dashboard');
            if (!response.success) throw new Error(response.message || 'تعذّر تحميل المؤشرات');
            const data = response.meta || {};
            const count = value => value === null || value === undefined
                ? 'غير متاح'
                : Number(value).toLocaleString('en-US');
            const total = Number(data.total_customers || 0);
            const verified = data.kyc_verified_customers;
            const verifiedRate = verified === null || verified === undefined || total === 0
                ? 'غير متاح'
                : ((Number(verified) / total) * 100).toFixed(1) + '%';
            const trend = data.registration_trend || [];
            const peak = Math.max(1, ...trend.map(row => Number(row.registrations || 0)));
            const bars = trend.map(row => {
                const value = Number(row.registrations || 0);
                const height = Math.max(3, Math.round((value / peak) * 100));
                return `<div class="flex-fill d-flex flex-column align-items-center justify-content-end" style="min-width:28px;height:132px">
                    <span class="small text-muted mb-1">${count(value)}</span>
                    <div class="bg-primary rounded-top w-100" style="height:${height}%;min-height:3px" title="${esc(row.date)}: ${count(value)}"></div>
                    <span class="small text-muted mt-1">${esc(row.label)}</span>
                </div>`;
            }).join('');
            const zones = (data.zones || []).map(zone => `
                <div class="d-flex justify-content-between border-bottom py-2">
                    <span>${esc(zone.zone_code)}</span><strong>${count(zone.total)}</strong>
                </div>`).join('');

            target.innerHTML = `
                <div class="row g-3 mb-3">
                    ${card('إجمالي العملاء', count(data.total_customers), 'الحسابات المسجلة')}
                    ${card('عملاء جدد', count(data.new_customers_30_days), 'آخر 30 يوماً')}
                    ${card('حسابات مجمّدة', count(data.frozen_customers), 'تجميد الحساب')}
                    ${card('هويات موثقة', count(data.kyc_verified_customers), 'نسبة التوثيق: ' + verifiedRate)}
                </div>
                <div class="row g-3">
                    <div class="col-lg-8">
                        <div class="border rounded p-3 h-100">
                            <h6 class="mb-3">التسجيلات الجديدة — آخر 7 أيام</h6>
                            <div class="d-flex align-items-end gap-2">${bars || '<div class="text-muted small">لا توجد بيانات كافية.</div>'}</div>
                        </div>
                    </div>
                    <div class="col-lg-4">
                        <div class="border rounded p-3 h-100">
                            <h6 class="mb-2">توزيع العملاء حسب المنطقة</h6>
                            ${zones || '<div class="text-muted small">لا تتوفر بيانات مناطق.</div>'}
                            <div class="small text-muted mt-2">التوزيع حسب رمز المنطقة المسجل، وليس إحداثيات جغرافية.</div>
                        </div>
                    </div>
                </div>
                <div class="small text-muted mt-2">آخر تحديث: ${dt(data.as_of)}</div>`;
        } catch (error) {
            target.innerHTML = `<div class="alert alert-warning mb-0">${esc(error.message || 'تعذّر تحميل المؤشرات')}</div>`;
        } finally {
            if (button) button.disabled = false;
        }
    }

    document.getElementById('cc-owner-refresh')?.addEventListener('click', loadOwnerDashboard);
    loadOwnerDashboard();

    // ---------- الطوابير التشغيلية داخل نفس الشاشة ----------
    const opsLoaded = {};

    function showOperationPanel(name) {
        document.querySelectorAll('.js-cc-op-panel').forEach(panel =>
            panel.classList.toggle('d-none', panel.id !== 'cc-op-panel-' + name));
        document.querySelectorAll('.js-cc-op').forEach(button =>
            button.classList.toggle('active', button.dataset.op === name));

        if (name !== 'customers' && !opsLoaded[name]) {
            loadOperationPanel(name);
        }
    }

    document.querySelectorAll('.js-cc-op').forEach(button => {
        button.addEventListener('click', () => showOperationPanel(button.dataset.op));
    });

    async function loadOperationPanel(name, force = false) {
        if (!force && opsLoaded[name]) return;
        const target = document.getElementById('cc-ops-' + name + '-content');
        if (!target) return;

        target.innerHTML = '<div class="text-muted">جارٍ التحميل…</div>';
        try {
            const j = await get('/ops/' + name);
            if (!j.success) throw new Error(j.message || 'تعذر التحميل');
            opsLoaded[name] = j.meta;
            if (name === 'kyc') renderOpsKyc(j.meta, target);
            if (name === 'changes') renderOpsChanges(j.meta, target);
            if (name === 'systems') renderOpsSystems(j.meta, target);
        } catch (error) {
            target.innerHTML = `<div class="alert alert-warning mb-0">${esc(error.message || 'تعذّر التحميل')}</div>`;
        }
    }

    function renderOpsKyc(m, target) {
        const normal = (m.pending || []).map(x => ({...x, restricted:false}));
        const restricted = (m.restricted_pending || []).map(x => ({...x, restricted:true}));
        const pending = normal.concat(restricted);
        const activation = (m.activation || [])
            .map(x => ({...x, restricted:false}))
            .concat((m.restricted_activation || []).map(x => ({...x, restricted:true})));

        const pendingRows = pending.map(row => {
            const canDecide = CAN_KYC_DECIDE
                && (!row.restricted || CAN_RESTRICTED_DECIDE);
            return `<tr>
                <td><strong>${esc(row.customer_name)}</strong><div class="small text-muted">#${esc(row.user_id)} • ${esc(row.customer_phone)}</div></td>
                <td>${esc(row.doc_label)} ${row.restricted ? '<span class="badge bg-danger">مقيد</span>' : ''}</td>
                <td class="small">${esc(row.waiting_hours)} ساعة</td>
                <td class="text-nowrap">
                    <button class="btn btn-sm btn-outline-primary js-ops-open-customer" data-id="${row.user_id}" data-tab="kyc">فتح الملف</button>
                    ${canDecide ? `
                        <button class="btn btn-sm btn-success js-ops-doc-decision" data-id="${row.id}" data-action="approve">اعتماد</button>
                        <button class="btn btn-sm btn-outline-danger js-ops-doc-decision" data-id="${row.id}" data-action="reject">رفض</button>
                    ` : ''}
                </td>
            </tr>`;
        }).join('');

        const activationRows = activation.map(row => {
            const blockers = row.ownership?.blockers || [];
            return `<tr>
                <td><strong>${esc(row.customer_name)}</strong><div class="small text-muted">#${esc(row.user_id)} • ${esc(row.customer_phone)}</div></td>
                <td>${row.restricted ? '<span class="badge bg-danger">مقيد</span>' : '<span class="badge bg-secondary">عادي</span>'}</td>
                <td>${row.ownership?.ready
                    ? '<span class="badge bg-success">ملكية الهوية جاهزة</span>'
                    : '<span class="badge bg-warning text-dark">تحتاج استكمال</span>'}
                    ${blockers.length ? `<div class="small text-muted mt-1">${blockers.map(esc).join(' • ')}</div>` : ''}
                </td>
                <td><button class="btn btn-sm btn-primary js-ops-open-customer" data-id="${row.user_id}" data-tab="kyc">فتح KYC للعميل</button></td>
            </tr>`;
        }).join('');

        target.innerHTML = `
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <div><h5 class="mb-1">طابور التوثيق</h5><div class="small text-muted">المستندات والملفات الجاهزة للقرار من المصدر نفسه.</div></div>
                <button class="btn btn-sm btn-outline-secondary js-ops-refresh" data-op="kyc">↻ تحديث</button>
            </div>
            <div class="row g-2 mb-3">
                ${card('مستندات تنتظر', pending.length)}
                ${card('حسابات جاهزة للقرار', activation.length)}
                ${card('مراجعة مقيدة', restricted.length + (m.restricted_activation || []).length,
                    m.restricted_visible ? 'مرئية لصلاحيتك' : 'غير مرئية لصلاحيتك')}
            </div>
            <h6>المستندات بانتظار المراجعة</h6>
            ${table(['العميل','المستند','الانتظار','الإجراء'], pendingRows, 'لا مستندات معلقة', 'cc-ops-kyc-pending')}
            <h6 class="mt-3">حسابات جاهزة للقرار النهائي</h6>
            ${table(['العميل','النوع','إثبات الملكية','الإجراء'], activationRows, 'لا حسابات جاهزة للقرار', 'cc-ops-kyc-activation')}`;
    }

    function renderOpsChanges(m, target) {
        const rows = (m.items || []).map(row => `<tr>
            <td><strong>${esc(row.customer_name)}</strong><div class="small text-muted">#${esc(row.user_id)} • ${esc(row.customer_phone)}</div></td>
            <td class="font-monospace small">${esc(row.field)}</td>
            <td class="small">${esc(row.reason || '—')}</td>
            <td>${row.supporting_document_id ? '#' + esc(row.supporting_document_id) : '—'}</td>
            <td class="small">${dt(row.created_at)}</td>
            <td><button class="btn btn-sm btn-primary js-ops-open-customer" data-id="${row.user_id}" data-tab="kyc">فتح العميل</button></td>
        </tr>`).join('');

        target.innerHTML = `
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <div><h5 class="mb-1">طلبات تحديث بيانات العملاء</h5><div class="small text-muted">الطلبات التي ملأها أصحاب الحسابات وتنتظر مراجعاً.</div></div>
                <div class="d-flex gap-2">
                    <button class="btn btn-sm btn-outline-secondary js-ops-refresh" data-op="changes">↻ تحديث</button>
                    <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.amial.kyc.changes.page') }}">أداة القرار المتخصصة</a>
                </div>
            </div>
            ${table(['العميل','الحقل','السبب','المستند','فُتح','الملف'], rows, 'لا طلبات بانتظار المراجعة', 'cc-ops-changes')}`;
    }

    function renderOpsSystems(m, target) {
        const summary = m.summary || {};
        const sections = [
            ['systems', 'حالة الأنظمة'],
            ['policy', 'الحركات المرفوضة'],
            ['receipts', 'الإيصالات'],
            ['bill', 'السداد والمزود'],
            ['requests', 'طلبات الأموال'],
            ['notifications', 'الإشعارات والتسليم'],
        ];

        target.innerHTML = `
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <div>
                    <h5 class="mb-1">صحة أنظمة العميل</h5>
                    <div class="small text-muted">
                        المصدر التشغيلي نفسه الذي كان في «مركز أنظمة العميل»،
                        لكن داخل مركز العملاء وبدون صفحة ثانية.
                    </div>
                </div>
                <button class="btn btn-sm btn-outline-secondary js-ops-refresh" data-op="systems">↻ تحديث</button>
            </div>

            <div class="row g-2 mb-3">
                ${card('العملاء', summary.customers ?? '—')}
                ${card('KYC معلّق', summary.kyc_pending ?? '—')}
                ${card('حجب سياسة / 24س', summary.policy_blocks_24h ?? '—')}
                ${card('استثناءات حدود', summary.limit_overrides ?? '—')}
                ${card('طلبات أموال معلقة', summary.pending_payment_requests ?? '—')}
                ${card('سداد معلّق', summary.pending_bill_orders ?? '—')}
                ${card('فشل PDF', summary.receipt_pdf_failures ?? '—')}
            </div>

            <div class="d-flex flex-wrap gap-2 mb-3" data-testid="cc-systems-subtabs">
                ${sections.map((section, index) => `
                    <button type="button"
                            class="btn btn-sm ${index === 0 ? 'btn-primary' : 'btn-outline-secondary'} js-systems-subtab"
                            data-section="${section[0]}">${section[1]}</button>
                `).join('')}
            </div>
            <div id="cc-systems-detail"></div>`;

        renderSystemsDetail('systems', m);
    }

    function renderSystemsDetail(section, m) {
        const target = document.getElementById('cc-systems-detail');
        if (!target) return;

        const openCustomerButton = id => id
            ? `<button class="btn btn-sm btn-link p-0 js-ops-open-customer" data-id="${esc(id)}">#${esc(id)}</button>`
            : '—';

        if (section === 'systems') {
            const systems = m.systems || [];
            target.innerHTML = `<div class="alert alert-info py-2 small">هذه مؤشرات لتوافر الجداول والمسارات ومصادر البيانات؛ ليست فحص صحة مباشرًا للـAPI أو قاعدة البيانات أو Redis أو العمال أو التخزين أو زمن الاستجابة.</div><div class="row g-3">
                ${systems.map(system => `
                    <div class="col-xl-6"><div class="card h-100 p-3">
                        <div class="d-flex justify-content-between gap-2">
                            <strong>${esc(system.title)}</strong>
                            <span class="badge bg-${system.state === 'complete' ? 'success' : (system.state === 'partial' ? 'warning text-dark' : 'secondary')}">${esc(system.state_label)}</span>
                        </div>
                        <div class="small text-muted mt-2">${esc(system.description)}</div>
                        <div class="row g-2 mt-2">
                            <div class="col-md-4"><div class="border rounded p-2 h-100">
                                <div class="small text-muted">الرؤية</div><div class="small fw-semibold">${esc(system.visibility || '—')}</div>
                            </div></div>
                            <div class="col-md-4"><div class="border rounded p-2 h-100">
                                <div class="small text-muted">الأوامر</div><div class="small fw-semibold">${esc(system.controls || '—')}</div>
                            </div></div>
                            <div class="col-md-4"><div class="border rounded p-2 h-100">
                                <div class="small text-muted">الأثر</div><div class="small fw-semibold">${esc(system.audit || '—')}</div>
                            </div></div>
                        </div>
                        <div class="mt-2">${(system.metrics || []).map(metric =>
                            `<span class="badge badge-soft-secondary me-1 mb-1">${esc(metric.label)}: ${metric.money ? money(metric.value) + ' ر.ي' : esc(metric.value)}</span>`).join('')}</div>
                        ${system.gap ? `<div class="alert alert-warning py-2 small mt-2 mb-0"><strong>فجوة معلنة:</strong> ${esc(system.gap)}</div>` : ''}
                        ${(system.actions || []).length ? `<div class="d-flex flex-wrap gap-2 mt-2">
                            ${system.actions.map(action => `<a class="btn btn-sm btn-outline-primary" href="${esc(action.url)}">${esc(action.label)}</a>`).join('')}
                        </div>` : ''}
                    </div></div>
                `).join('')}
            </div>`;
            return;
        }

        if (section === 'policy') {
            const rows = (m.policy_blocks || []).map(row => `<tr>
                <td class="small text-nowrap">${dt(row.at)}</td>
                <td>${openCustomerButton(row.customer_id)}</td>
                <td><code>${esc(row.feature)}</code></td>
                <td>${esc(row.tier ?? '—')}</td>
                <td>${row.amount == null ? '—' : money(row.amount) + ' ر.ي'}</td>
                <td class="small">${esc(row.reason || row.code || '—')}</td>
                <td class="font-monospace small">${esc(row.transaction_id || row.decision_id || '—')}</td>
            </tr>`).join('');
            target.innerHTML = `
                <div class="alert alert-info py-2 small">قراءة فقط — لا يوجد زر لتعطيل حارس السياسة من مركز العملاء.</div>
                ${table(['الوقت','العميل','الميزة','المستوى','المبلغ','السبب','المرجع'], rows, 'لا توجد حالات منع مسجلة', 'cc-systems-policy')}`;
            return;
        }

        if (section === 'credits') {
            const rows = (m.credits || []).map(row => `<tr>
                <td>#${esc(row.id)}</td>
                <td>${esc(row.customer_name)} ${row.customer_user_id ? openCustomerButton(row.customer_user_id) : ''}</td>
                <td>#${esc(row.merchant_user_id)}</td>
                <td class="fw-bold">${money(row.balance)} ر.ي</td>
                <td>${String(row.limit || '0') === '0' ? 'بلا حد' : money(row.limit) + ' ر.ي'}</td>
                <td>${esc(row.classification)}</td>
                <td class="small">${dt(row.last_payment_at)}</td>
            </tr>`).join('');
            target.innerHTML = table(
                ['الحساب','العميل','التاجر','الرصيد','الحد','التصنيف','آخر سداد'],
                rows, 'لا توجد أرصدة أجل مستحقة', 'cc-systems-credits');
            return;
        }

        if (section === 'receipts') {
            const rows = (m.receipts || []).map(row => `<tr>
                <td class="font-monospace small">${esc(row.receipt_number)}</td>
                <td>${openCustomerButton(row.user_id)}</td>
                <td>${esc(row.receipt_type)}</td>
                <td>${money(row.amount)} ر.ي</td>
                <td>${money(row.fee)} ر.ي</td>
                <td><span class="badge bg-${row.status === 'pdf_generated' ? 'success' : (row.status === 'pdf_failed' ? 'danger' : 'warning text-dark')}">${esc(row.status)}</span></td>
                <td class="font-monospace small">${esc(row.reference_transaction_id)}</td>
                <td class="small">${dt(row.issued_at)}</td>
            </tr>`).join('');
            target.innerHTML = table(
                ['السند','العميل','النوع','المبلغ','الرسوم','PDF','مرجع العملية','الإصدار'],
                rows, 'لا توجد إيصالات', 'cc-systems-receipts');
            return;
        }

        if (section === 'bill') {
            const orders = (m.bill_pay || []).map(row => `<tr>
                <td class="font-monospace small">${esc(row.order_ulid)}</td>
                <td>${openCustomerButton(row.user_id)}</td>
                <td>${money(row.amount)} ر.ي</td>
                <td>${money(row.fee)} ر.ي</td>
                <td><span class="badge bg-${row.status === 'failed' ? 'danger' : 'warning text-dark'}">${esc(row.status)}</span></td>
                <td class="font-monospace small">${esc(row.provider_reference || '—')}</td>
                <td class="small">${esc(row.provider_message || '—')}</td>
                <td class="small">${dt(row.updated_at)}</td>
            </tr>`).join('');
            const provider = (m.bill_provider_requests || []).map(row => `<tr>
                <td class="font-monospace small">${esc(row.order_ulid || '—')}</td>
                <td>${esc(row.request_type)}</td>
                <td>${esc(row.http_status ?? '—')}</td>
                <td>${row.latency_ms == null ? '—' : esc(row.latency_ms) + ' ms'}</td>
                <td><span class="badge bg-${row.was_successful ? 'success' : 'danger'}">${row.was_successful ? 'نجح' : 'فشل'}</span></td>
                <td class="small">${esc(row.error_message || '—')}</td>
                <td class="small">${dt(row.created_at)}</td>
            </tr>`).join('');
            target.innerHTML = `
                <h6>عمليات السداد التي تحتاج متابعة</h6>
                ${table(['مرجع أميال','العميل','المبلغ','الرسوم','الحالة','مرجع المزود','الرسالة','تحديث'], orders, 'لا توجد عمليات معلقة', 'cc-systems-bill')}
                <h6 class="mt-3">اتصال مزودي السداد</h6>
                ${table(['مرجع أميال','الطلب','HTTP','الزمن','النتيجة','الخطأ','الوقت'], provider, 'لا توجد اتصالات مزود مسجلة', 'cc-systems-provider')}`;
            return;
        }

        if (section === 'requests') {
            const rows = (m.payment_requests || []).map(row => `<tr>
                <td class="font-monospace small">${esc(row.request_ulid)}</td>
                <td>${openCustomerButton(row.requester_user_id)}</td>
                <td>${row.recipient_user_id ? openCustomerButton(row.recipient_user_id) : 'عام/رقم هاتف'}</td>
                <td>${money(row.amount)} ر.ي</td>
                <td>${esc(row.status)}</td>
                <td class="font-monospace small">${esc(row.paid_transaction_id || '—')}</td>
                <td class="small">${dt(row.created_at)}</td>
            </tr>`).join('');
            target.innerHTML = table(
                ['المرجع','الطالب','المستلم','المبلغ','الحالة','عملية الدفع','الإنشاء'],
                rows, 'لا توجد طلبات أموال', 'cc-systems-requests');
            return;
        }

        if (section === 'notifications') {
            const notices = (m.notifications || []).map(row => `<tr>
                <td>${openCustomerButton(row.user_id)}</td>
                <td><code>${esc(row.type)}</code></td>
                <td>${esc(row.title)}</td>
                <td>${row.read_at ? '<span class="badge bg-success">مقروء</span>' : '<span class="badge bg-secondary">غير مقروء</span>'}</td>
                <td class="small">${dt(row.created_at)}</td>
            </tr>`).join('');
            const deliveries = (m.notification_deliveries || []).map(row => `<tr>
                <td class="small">${dt(row.created_at)}</td>
                <td>${openCustomerButton(row.user_id)}</td>
                <td><code>${esc(row.channel || 'fcm')}</code></td>
                <td><code>${esc(row.notification_type || '—')}</code></td>
                <td>${esc(row.status || '—')}</td>
                <td>${esc(row.attempt ?? '—')}</td>
                <td>${esc(row.http_status ?? '—')}</td>
                <td class="font-monospace small">${esc(row.provider_message_id || '—')}</td>
                <td class="small">${esc(row.error_message || row.error_code || '—')}</td>
            </tr>`).join('');
            target.innerHTML = `
                <h6>آخر إشعارات العملاء</h6>
                ${table(['العميل','النوع','العنوان','القراءة','الإنشاء'], notices, 'لا توجد إشعارات', 'cc-systems-notifications')}
                <h6 class="mt-3">تسليم Push والبريد</h6>
                <div class="small text-muted mb-2">قبول المزود لا يعني أن العميل قرأ الرسالة؛ نعرض حالة التسليم كما سجلها المزود فقط.</div>
                ${table(['الوقت','العميل','القناة','النوع','الحالة','المحاولة','HTTP','مرجع المزود','الخطأ'], deliveries, 'لا توجد سجلات تسليم', 'cc-systems-deliveries')}`;
        }
    }

    document.addEventListener('click', async event => {
        const systemsTab = event.target.closest('.js-systems-subtab');
        if (systemsTab) {
            document.querySelectorAll('.js-systems-subtab').forEach(button => {
                button.classList.toggle('btn-primary', button === systemsTab);
                button.classList.toggle('btn-outline-secondary', button !== systemsTab);
            });
            renderSystemsDetail(systemsTab.dataset.section, opsLoaded.systems || {});
            return;
        }

        const open = event.target.closest('.js-ops-open-customer');
        if (open) {
            showOperationPanel('customers');
            await openCustomer(Number(open.dataset.id), open.dataset.tab || null);
            document.getElementById('cc-profile')?.scrollIntoView({behavior:'smooth', block:'start'});
            return;
        }

        const refresh = event.target.closest('.js-ops-refresh');
        if (refresh) {
            opsLoaded[refresh.dataset.op] = null;
            await loadOperationPanel(refresh.dataset.op, true);
            return;
        }

        const decision = event.target.closest('.js-ops-doc-decision');
        if (!decision) return;

        const action = decision.dataset.action;
        const dialog = window.amialDialog;
        if (!dialog || decision.disabled) return;

        const originalText = decision.textContent;
        decision.disabled = true;
        let payload = {};

        try {
            if (action === 'approve') {
                const expires = await dialog.request(
                    'تاريخ انتهاء الوثيقة YYYY-MM-DD — اتركه فارغاً إن لم تكن تنتهي:',
                    {title: 'اعتماد مستند الهوية', okLabel: 'التالي'},
                );
                if (expires === null) return;
                if (expires.trim()) payload.expires_at = expires.trim();

                const confirmed = await dialog.ask(
                    'اعتماد هذا المستند؟ اعتماد المستند لا يعني اعتماد الحساب النهائي.',
                    {title: 'تأكيد اعتماد المستند', okLabel: 'اعتماد'},
                );
                if (!confirmed) return;
            } else {
                const reason = await dialog.request(
                    'سبب الرفض — سيظهر للعميل:',
                    {title: 'رفض مستند الهوية', okLabel: 'رفض', danger: true},
                );
                if (reason === null) return;
                if (reason.trim().length < 3) {
                    await dialog.show('سبب الرفض مطلوب (3 أحرف على الأقل).', 'بيانات ناقصة');
                    return;
                }
                payload.reason = reason.trim();
            }

            decision.textContent = 'جارٍ الحفظ…';
            const result = await postUrl(
                KYC_REVIEW_BASE + '/' + encodeURIComponent(decision.dataset.id) + '/' + action,
                payload,
            );
            await dialog.show(result.message || 'تم', 'تم القرار');
            opsLoaded.kyc = null;
            await loadOperationPanel('kyc', true);
        } catch (error) {
            await dialog.show(error.message || 'تعذر تنفيذ القرار', 'تعذر القرار');
        } finally {
            decision.disabled = false;
            decision.textContent = originalText;
        }
    });

    const RENDER = {
        overview(m, body) {
            currentOverview = m;
            const p = m.profile, s = m.status, w = m.wallet || {}, l = m.limits || {}, f = m.financial_truth || {};
            const walletVisible = w.status !== 'restricted';
            const riskVisible = m.risk?.state !== 'restricted';
            const kycVisible = m.kyc?.status !== 'restricted';

            // كلّ الأسباب لا الحالة الظاهرة وحدها: من يرى «مجمَّد» ولا يعرف
            // أنّ هويّته مرفوضة أيضاً سيرفع التجميد ثمّ يتفاجأ.
            document.getElementById('cc-head').innerHTML = `
                <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                    <div>
                        <h4 class="mb-1">${esc(p.name)}
                            <span class="badge bg-${s.severity}">${esc(s.label)}</span></h4>
                        <div class="text-muted font-monospace">#${p.id} • ${esc(p.phone)} • ${esc(p.email)}</div>
                        <div class="small text-muted">${esc(p.type)} • ${esc(p.zone_code)} • مسجَّل ${dt(p.registered_at)}</div>
                        <div class="small mt-1">
                            <strong>حالة الاسم:</strong> ${esc(p.legal_name_status_label || '—')}
                            ${p.legal_name_status === 'restricted'
                                ? '<span class="badge bg-secondary ms-1">حالة الاسم محجوبة</span>'
                                : (p.verified_legal_name
                                    ? '<span class="badge bg-success ms-1">اسم قانوني موثق</span>'
                                    : '<span class="badge bg-warning text-dark ms-1">غير موثق بالهوية</span>')}
                        </div>
                        ${p.declared_legal_name && p.verified_legal_name && p.declared_legal_name !== p.verified_legal_name
                            ? `<div class="small text-warning mt-1"><strong>المصرّح به:</strong> ${esc(p.declared_legal_name)}</div>`
                            : ''}
                    </div>
                    <button class="btn btn-outline-primary btn-sm" id="cc-actions-btn">⚡ الإجراءات</button>
                </div>
                ${s.reasons.length ? `<div class="alert alert-${s.severity} py-2 small mt-2 mb-0">
                    ${s.reasons.map(r => '• ' + esc(r)).join('<br>')}</div>` : ''}`;

            document.getElementById('cc-actions-btn').onclick = showActions;

            body.innerHTML = `
                <div class="row g-3 mb-3">
                    ${walletVisible ? card('الرصيد التشغيلي', w.current_balance === null ? 'غير متاح' : money(w.current_balance),
                        f.state === 'reconciled' ? 'مطابق للدفتر' : (f.reason || 'يتطلب تحققاً'),
                        f.state === 'reconciled' ? 'border-success' : 'border-danger')
                        : card('الأرصدة', 'محجوبة', 'تتطلب صلاحية عرض المحافظ')}
                    ${walletVisible ? card('المتاح فعلاً', w.available_balance === null ? 'غير متاح' : money(w.available_balance), 'محجوز ' + (w.held_balance === null ? 'غير متاح' : money(w.held_balance)),
                           String(w.held_balance || '0') !== '0' ? 'border-warning' : '') : ''}
                    ${riskVisible ? card('درجة الخطر',
                           m.risk.state === 'measured' ? esc(m.risk.score) : '—',
                           m.risk.state === 'measured' ? esc(m.risk.level) : 'لم يُحتسب بعد',
                           m.risk.state === 'unassessed' ? 'border-warning'
                               : (['high','very_high','critical'].includes(m.risk.level) ? 'border-danger' : ''))
                           : card('درجة الخطر', 'محجوبة', 'تتطلب صلاحية المخاطر')}
                    ${kycVisible ? card('حالة الهوية', esc(m.kyc.reconciliation.label), esc(m.kyc.reconciliation.description),
                           m.kyc.reconciliation.severity === 'success' ? 'border-success'
                               : (m.kyc.reconciliation.severity === 'danger' ? 'border-danger' : 'border-warning'))
                           : card('حالة الهوية', 'محجوبة', 'تتطلب صلاحية الامتثال')}
                    ${card('تذاكر مفتوحة', m.counters.open_tickets ?? '—')}
                    ${card('تحقيقات مفتوحة', m.counters.open_investigations ?? '—', '',
                           m.counters.open_investigations > 0 ? 'border-danger' : '')}
                    ${card('مستندات تنتظر', m.counters.pending_kyc_docs ?? '—')}
                    ${card('أجهزة محظورة', m.counters.blocked_devices ?? '—')}
                </div>

                <div class="row g-3">
                    <div class="col-lg-6"><div class="card p-3">
                        <h6>الحدود <span class="badge bg-${l.has_override ? 'warning text-dark' : 'secondary'}">${esc(l.source)}</span></h6>
                        ${['configured', 'default_policy'].includes(l.state) ? table(['الحدّ', 'القيمة'], [
                            ['أقصى رصيد', 'max_balance', l.max_balance], ['أقصى عملية', 'max_single_transaction', l.max_single_transaction],
                            ['يوميّ', 'max_daily_total', l.max_daily_total], ['شهريّ', 'max_monthly_total', l.max_monthly_total],
                            ['سنويّ', 'max_annual_total', l.max_annual_total],
                        ].map(r => {
                            const state = l.limit_states?.[r[1]] || 'configured';
                            const value = state === 'disabled' ? 'موقوف' : (state === 'unlimited' ? 'لا سقف سنوي إضافي' : money(r[2]));
                            return `<tr><td>${r[0]}</td><td class="text-end">${value}</td></tr>`;
                        }).join(''), '')
                        : (l.state === 'restricted' ? '<div class="alert alert-secondary mb-0 small">تفاصيل الحدود المالية محجوبة عن هذه الصلاحية.</div>' : '<div class="alert alert-warning mb-0 small">لا توجد سياسة حدود نافذة لهذا العميل؛ لا يُفسَّر ذلك كحدّ صفري.</div>')}
                        {{--
                            AMIAL-LIMIT-SCOPE-001 — **حدٌّ يُعرَض بلا نطاقه.**

                            سأل صاحبُ المشروع عن «١٠٠ ألف في اليوم و٥٠٠ ألف
                            في الشهر» في حساب تاجر وقود: **من وضعها؟**

                            وقِيس: هي حدُّ فئة التوثيق من `kyc_tier_limits`
                            (الفئة القياسيّة)، **واحدةٌ لكلّ الأنواع** — لا
                            وُضعت للوقود ولا لقطاعٍ بعينه.

                            نطاقُ الاستدعاءات الحالي خمسة ملفات، منها
                            ProgressiveCustomerMoneyController لتحويلات العميل
                            والسحب وتسديد طلب المال، وMerchantPaymentController
                            للدفع للتاجر من محفظة العميل، إضافةً للصندوق
                            العائلي والتبرعات والدفع الآمن. لا يعني هذا
                            تحديد سقف المبيعات داخل نقطة البيع نفسها.

                            ورقمٌ يُعرَض «حدّاً» ولا يحدّ ما يظنّه قارئُه
                            أسوأ من غيابه: يقرؤه المراجعُ سقفاً للبيع فلا
                            يبحث عن سقفٍ حقيقيّ. فيُقال نطاقُه صراحةً.
                        --}}
                        <div class="small text-muted mt-2">
                            <strong>نطاقُ هذه الحدود:</strong> تحويلات العميل والسحب النقدي
                            وتسديد طلب المال، والدفع للتاجر من محفظة العميل، والمساهمات
                            في الصندوق العائلي، والتبرّعات والدفع الآمن.
                            <strong>ولا تشمل</strong> سقف مبيعات التاجر ولا مبيعات الوقود
                            ولا عمليات الكاشير نفسها؛ لتلك ضوابطها المستقلة.
                            والقيمُ من فئة التوثيق (${esc(l.source)})،
                            وتُستثنى لهذا الحساب من إجراءات الحساب.
                        </div>
                    </div></div>

                    <div class="col-lg-6"><div class="card p-3">
                        <h6>الملاحظات</h6>
                        <div style="max-height:260px;overflow:auto">${m.notes_status === 'restricted' ? '<div class="text-muted small">ملاحظات الدعم محجوبة عن هذه الصلاحية.</div>' : (m.notes.length ? m.notes.map(n => `
                            <div class="border-bottom py-2">
                                ${n.is_pinned ? '<span class="badge bg-warning text-dark">مثبّتة</span> ' : ''}
                                <span class="small">${esc(n.body)}</span>
                                <div class="small text-muted">${esc(n.author)} — ${dt(n.created_at)}</div>
                            </div>`).join('') : '<div class="text-muted small">لا ملاحظات</div>')}</div>
                    </div></div>
                </div>`;
        },

        wallets(m, body) {
            body.innerHTML = '<div class="alert alert-info py-2 small">رصيد الصندوق العائلي رصيد مشترك، وليس ملكية مالية فردية للعميل.</div>' + table(['المحفظة / الصندوق', 'صفة العميل', 'الرصيد', 'محجوز', 'معلَّق', 'العملة', 'الحالة', 'مساهمات / مطابقة'],
                m.wallets.map(w => `<tr><td>${esc(w.name)}<div class="small text-muted">${esc(w.ownership_label || '')}</div></td><td>${esc(w.member_role || 'مالك المحفظة')}</td><td class="text-end fw-bold">${w.balance === null ? '—' : money(w.balance)}</td>
                    <td class="text-end">${w.reserved === null ? '—' : money(w.reserved)}</td><td class="text-end">${w.pending === null ? '—' : money(w.pending)}</td>
                    <td>${esc(w.currency)}</td><td>${esc(w.status)}</td><td class="small">${w.kind === 'shared' ? 'مساهمات ' + money(w.total_contributed) + ' • منصرف ' + money(w.total_disbursed) : (w.reconciliation_state === 'reconciled' ? 'مطابق للدفتر • دفتر ' + (w.ledger_balance === null ? '—' : money(w.ledger_balance)) : esc(w.reconciliation_reason || 'يتطلب مطابقة') + (w.ledger_balance === null ? '' : ' • دفتر ' + money(w.ledger_balance)))}</td></tr>`).join(''),
                'لا محافظ أو عضويات نشطة', 'cc-wallets');
        },

        transactions(m, body) {
            if (m.status === 'unavailable') { body.innerHTML = '<div class="alert alert-warning">مصدر العمليات غير متاح؛ لا يمكن استنتاج عدم وجود عمليات.</div>'; return; }
            const coverage = m.coverage_state === 'partial'
                ? `<div class="alert alert-warning py-2 small">${esc(m.coverage_note || 'هذا العرض لا يثبت اكتمال جميع الحركات المالية؛ راجع الدفتر والتقارير قبل اعتماد المطابقة.')}</div>`
                : '';
            body.innerHTML = coverage + table(['المرجع', 'النوع', 'مدين', 'دائن', 'الرصيد', 'التاريخ'],
                m.items.map(t => `<tr><td class="font-monospace small">${esc(t.transaction_id)}</td>
                    <td>${esc(t.type)}</td><td class="text-end">${money(t.debit)}</td>
                    <td class="text-end">${money(t.credit)}</td><td class="text-end">${money(t.balance)}</td>
                    <td class="small">${dt(t.created_at)}</td></tr>`).join(''),
                'لا عمليات في هذه الصفحة', 'cc-transactions') + (m.has_more ? '<div class="text-end mt-2"><button type="button" class="btn btn-sm btn-outline-primary js-cc-tx-more" data-cursor="' + esc(m.next_cursor) + '">تحميل المزيد</button></div>' : '');
        },

        devices(m, body) {
            if (m.status === 'unavailable') { body.innerHTML = '<div class="alert alert-warning">سجل الأجهزة غير متاح؛ لا يمكن استنتاج عدم وجود أجهزة.</div>'; return; }
            const headers = ['الجهاز', 'النظام', 'IP', 'آخر ظهور', 'الحالة'];
            if (CAN_MANAGE_DEVICE_SESSIONS) headers.push('الإجراء');
            body.innerHTML = table(headers,
                m.devices.map(d => {
                    const id = Number(d.id);
                    const validId = Number.isSafeInteger(id) && id > 0;
                    let action = '';
                    if (CAN_MANAGE_DEVICE_SESSIONS && validId) {
                        if (d.is_blocked) {
                            action = d.blocked_by_current_actor && !IS_DEVICE_OWNER_OPERATOR
                                ? '<button type="button" class="btn btn-sm btn-outline-secondary" disabled title="مبدأ الشخصين: يجب أن يرفع الحظر موظف آخر">يتطلب موظفاً آخر</button>'
                                : `<button type="button" class="btn btn-sm btn-outline-success js-cc-device-act" data-action="unblock" data-device-id="${id}">رفع الحظر</button>`;
                        } else {
                            action = `<button type="button" class="btn btn-sm btn-outline-danger js-cc-device-act" data-action="block" data-device-id="${id}">حظر الجهاز</button>`;
                        }
                    }
                    return `<tr class="${d.is_blocked ? 'table-danger' : ''}">
                        <td>${esc(d.device_model)}<div class="small text-muted font-monospace">${esc(String(d.device_id).slice(0, 14))}…</div></td>
                        <td class="small">${esc(d.os)}${d.app_version ? ' • v' + esc(d.app_version) : ''}</td>
                        <td class="small font-monospace">${esc(d.ip_address)}</td>
                        <td class="small">${dt(d.last_seen_at)}</td>
                        <td>${d.is_blocked ? '<span class="badge bg-danger">محظور</span>'
                            : (d.is_active ? '<span class="badge bg-success">نشط</span>' : '<span class="badge bg-secondary">غير نشط</span>')}
                            ${d.is_trusted ? '<span class="badge bg-info">موثوق</span>' : ''}
                            ${d.block_reason ? `<div class="small text-muted">${esc(d.block_reason)}</div>` : ''}</td>
                        ${CAN_MANAGE_DEVICE_SESSIONS ? `<td class="text-nowrap">${action || '—'}</td>` : ''}
                    </tr>`;
                }).join(''), 'لا أجهزة', 'cc-devices');
            if (CAN_MANAGE_DEVICE_SESSIONS) {
                body.insertAdjacentHTML('afterbegin',
                    '<div class="alert alert-info py-2 small">إجراءات حظر الجهاز وفكّه تُسجَّل في سجل التدقيق. لا يستطيع الموظف الذي حظر الجهاز رفع الحظر بنفسه.</div>');
            }
        },

        authentication(m, body) {
            const sourceAlert = m.status === 'unavailable' ? '<div class="alert alert-warning py-2 small">مصدر أحداث الأمان غير متاح؛ لا يمكن اعتبار ذلك دليلاً على عدم وجود أحداث.</div>' : '';
            const list = (title, rows, cls) => `
                <div class="col-lg-6 mb-3"><div class="card p-3">
                    <h6 class="${cls || ''}">${title} <span class="badge bg-secondary">${rows.length}</span></h6>
                    <div style="max-height:220px;overflow:auto">${rows.length ? rows.map(e => `
                        <div class="border-bottom py-1 small">
                            <span class="badge bg-light text-dark">${esc(e.type)}</span>
                            ${esc(e.note)}
                            <div class="text-muted">${esc(e.ip)} — ${dt(e.at)}</div>
                        </div>`).join('') : '<div class="text-muted small">لا شيء</div>'}</div>
                </div></div>`;

            body.innerHTML = sourceAlert + `
                <div class="row g-0">
                    ${list('تغييرات الهاتف', m.phone_changes, 'text-danger')}
                    ${list('تغييرات الرمز السرّي', m.pin_changes)}
                    ${list('محاولات فاشلة', m.failed_attempts, 'text-warning')}
                    ${list('أحداث أخرى', m.other)}
                </div>
                <div class="alert alert-secondary py-2 small">
                    الرمز ${m.pin.requires_setup ? 'يتطلب الإعداد' : (m.pin.is_set ? 'معيَّن' : 'غير معيَّن')} •
                    ${m.pin.failed_attempts} محاولة فاشلة
                    ${m.pin.locked_until ? '• <strong>مقفول</strong>' : ''}
                </div>`;
        },

        kyc(m, body) {
            const c = m.completeness || {};
            const r = m.reconciliation || {};
            const contact = m.contact_verification || {};
            const regulatory = m.regulatory_profile || {fields: [], missing: []};
            const residence = m.residence || {};
            const expiry = m.identity_expiry || {};
            const ownership = m.ownership || {};
            const privacy = m.privacy || {};
            const reuse = m.reuse_findings || {blockers: [], warnings: [], matches: []};
            const changes = m.profile_change_requests || [];
            const policies = m.tier_policies || [];
            const contactHtml = contact.hidden
                ? '<div class="alert alert-warning small mb-0">حالة إثبات الهاتف والبريد محجوبة ضمن المراجعة المقيدة.</div>'
                : '<div class="d-flex justify-content-between border-bottom py-2"><span>رقم الهاتف</span>' + yesNo(contact.phone_verified) + '</div>'
                    + '<div class="d-flex justify-content-between py-2"><span>البريد الإلكتروني</span>' + yesNo(contact.email_verified) + '</div>'
                    + (contact.email_verified_at ? '<div class="small text-muted">آخر إثبات بريد: ' + dt(contact.email_verified_at) + '</div>' : '');
            const residenceHtml = residence.hidden
                ? '<div class="alert alert-warning small mb-0">تفاصيل إثبات الإقامة محجوبة ضمن المراجعة المقيدة.</div>'
                : '<div class="mb-2">الحالة: ' + stateBadge(residence.status, ['verified']) + '</div>'
                    + '<div class="small">الميلاد: <strong>' + esc(residence.birth_governorate_name || '—') + '</strong></div>'
                    + '<div class="small">السكن المعلن: <strong>' + esc(residence.declared_governorate_name || '—') + '</strong></div>'
                    + '<div class="small">السكن المعتمد: <strong>' + esc(residence.verified_governorate_name || '—') + '</strong></div>'
                    + '<div class="small">المديرية: ' + esc(residence.residence_district || '—') + ' • الحي: ' + esc(residence.residence_area || '—') + '</div>'
                    + '<div class="mt-2">' + (residence.operational ? '<span class="badge bg-success">داخل نطاق التشغيل</span>' : '<span class="badge bg-secondary">خارج نطاق التشغيل/غير محسوم</span>') + '</div>';
            const expiryHtml = expiry.hidden
                ? '<div class="alert alert-warning small mb-0">تفاصيل صلاحية الهوية محجوبة ضمن المراجعة المقيدة.</div>'
                : '<div class="mb-2">الحالة: ' + stateBadge(expiry.state, ['valid']) + '</div>'
                    + '<div class="small">تاريخ الانتهاء: <strong>' + esc(expiry.expires_at || 'غير مسجل') + '</strong></div>'
                    + '<div class="small">الأيام: <strong>' + (expiry.days === null || expiry.days === undefined ? '—' : esc(expiry.days)) + '</strong></div>'
                    + '<div class="small text-muted">المصدر: ' + esc(expiry.source || '—') + '</div>'
                    + (m.update_required ? '<div class="alert alert-danger py-2 mt-2 mb-0 small">إعادة التوثيق مطلوبة لهذا الحساب.</div>' : '');
            const regulatoryHtml = regulatory.hidden
                ? '<div class="alert alert-warning small mb-0">الملف الرقابي وحقوله الشخصية محجوبة ضمن المراجعة المقيدة.</div>'
                : '<div class="d-flex align-items-center flex-wrap gap-2 mb-2"><h6 class="mb-0">📋 ملف «اعرف عميلك» الرقابي</h6>'
                    + '<span class="badge bg-' + ((regulatory.missing || []).length ? 'warning text-dark' : 'success') + '">'
                    + ((regulatory.missing || []).length ? regulatory.missing.length + ' حقول ناقصة' : 'مكتمل رقابياً') + '</span></div>'
                    + ((regulatory.missing || []).length ? '<div class="alert alert-warning py-2 small"><strong>ما ينقص:</strong> ' + regulatory.missing.map(esc).join(' • ') + '</div>' : '')
                    + '<div class="row g-2">' + (regulatory.fields || []).map(field => '<div class="col-md-4"><div class="border rounded p-2 h-100">'
                        + '<div class="small text-muted">' + esc(field.label) + '</div><div class="fw-bold">' + esc(field.value || 'غير مدخل') + '</div></div></div>').join('') + '</div>'
                    + (regulatory.updated_at ? '<div class="small text-muted mt-2">آخر تحديث لحقول KYC: ' + dt(regulatory.updated_at) + '</div>' : '');
            const changesHtml = m.profile_change_requests_hidden
                ? '<div class="alert alert-warning small mb-0">طلبات تحديث البيانات محجوبة ضمن المراجعة المقيدة.</div>'
                : table(['الحقل', 'الحالة', 'السبب', 'وثيقة داعمة', 'فُتح', 'حُسم'],
                    changes.map(x => '<tr><td class="font-monospace small">' + esc(x.field) + '</td>'
                        + '<td>' + stateBadge(x.status, ['APPROVED']) + '</td><td class="small">' + esc(x.reason || '—') + '</td>'
                        + '<td>' + (x.supporting_document_id ? '#' + esc(x.supporting_document_id) : '—') + '</td>'
                        + '<td class="small">' + dt(x.created_at) + '</td><td class="small">' + dt(x.decided_at) + '</td></tr>').join(''),
                    'لا طلبات تحديث لهذا العميل', 'cc-profile-changes');
            const dossiersHtml = m.registration_dossiers_hidden
                ? '<div class="alert alert-warning small mb-0">ملفات التسجيل المؤرشفة محجوبة ضمن المراجعة المقيدة.</div>'
                : card('ملفات التسجيل المؤرشفة',
                    table(['المرجع', 'المصدر', 'الحالة', 'ورقي', 'أنشئ'],
                        (m.registration_dossiers || []).map(d => '<tr><td class="font-monospace">' + esc(d.reference) + '</td><td>' + esc(d.source) + '</td><td>' + esc(d.state) + '</td><td>' + (d.has_paper_form ? 'نعم' : '—') + '</td><td>' + dt(d.created_at) + '</td></tr>').join(''),
                        'لا ملف تسجيل مرتبط بهذا العميل', 'cc-registration-dossiers'));

            const yesNo = value => value
                ? '<span class="badge bg-success">موثّق</span>'
                : '<span class="badge bg-danger">غير موثّق</span>';
            const stateBadge = (value, positive = []) => {
                const good = positive.includes(value);
                const cls = good ? 'success'
                    : (['expired','rejected','mismatch','failed','blocked'].includes(value) ? 'danger'
                    : (['pending','collecting','due','needs_more_evidence','not_submitted'].includes(value)
                        ? 'warning text-dark' : 'secondary'));
                return `<span class="badge bg-${cls}">${esc(value || '—')}</span>`;
            };
            const blockerList = rows => rows?.length
                ? '<ul class="mb-0 ps-3">' + rows.map(x => `<li>${esc(x)}</li>`).join('') + '</ul>'
                : '<span class="text-success">لا عوائق مسجلة</span>';
            const tierName = tier => ({
                0:'عميل غير موثق', 1:'عميل موثق جزئياً',
                2:'عميل موثق بهوية', 3:'عميل موثق',
            })[Number(tier)] || ('المستوى ' + esc(tier));

            body.innerHTML = `
                <div class="alert alert-${esc(r.severity || 'secondary')} py-2" data-testid="cc-kyc-reconciliation">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <strong>${esc(r.label || 'حالة التوثيق')}</strong>
                        ${m.tier === null || m.tier === undefined ? '<span class="badge bg-secondary">تفاصيل المستوى محجوبة</span>' : '<span class="badge bg-dark">' + tierName(m.tier) + '</span>'}
                    </div>
                    <div class="small mt-1">${esc(r.description || '')}</div>
                    <div class="small mt-2">
                        فئة ملف المستندات: ${m.document_target_tier === null || m.document_target_tier === undefined ? 'محجوبة' : esc(m.document_target_tier)} •
                        ${c.complete === null || c.complete === undefined ? 'اكتمال التوثيق محجوب' : (c.complete ? 'مستندات الفئة ' + esc(c.tier) + ' مكتملة' : 'المطلوب للاستكمال: ' + (c.missing || []).map(esc).join('، '))}
                    </div>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-lg-4"><div class="card h-100 p-3">
                        <h6>📞 التحقق من وسائل الاتصال</h6>
                        ${contactHtml}
                    </div></div>

                    <div class="col-lg-4"><div class="card h-100 p-3">
                        <h6>🏠 إثبات الإقامة</h6>
                        ${residenceHtml}
                    </div></div>

                    <div class="col-lg-4"><div class="card h-100 p-3">
                        <h6>🪪 صلاحية الهوية</h6>
                        ${expiryHtml}
                    </div></div>
                </div>

                <div class="card p-3 mb-3">${regulatoryHtml}</div>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-lg-6"><div class="card h-100 p-3">
                        <h6>🔐 إثبات ملكية الهوية</h6>
                        ${ownership.hidden
                            ? '<div class="alert alert-danger small mb-0">تفاصيل الملكية محجوبة لأن الملف في مراجعة خصوصية مقيدة.</div>'
                            : `
                                <div class="mb-2"><strong>جاهزية المستوى 2:</strong>
                                    ${ownership.tier_2?.ready ? '<span class="badge bg-success">جاهز</span>' : '<span class="badge bg-warning text-dark">غير مكتمل</span>'}
                                </div>
                                <div class="small mb-3">${blockerList(ownership.tier_2?.blockers || [])}</div>
                                <div class="mb-2"><strong>جاهزية المستوى 3:</strong>
                                    ${ownership.tier_3?.ready ? '<span class="badge bg-success">جاهز</span>' : '<span class="badge bg-warning text-dark">غير مكتمل</span>'}
                                </div>
                                <div class="small">${blockerList(ownership.tier_3?.blockers || [])}</div>
                            `}
                    </div></div>

                    <div class="col-lg-6"><div class="card h-100 p-3">
                        <h6>🛡️ الخصوصية والتحقق الحيوي</h6>
                        <div class="mb-2">نمط المراجعة: <strong>${esc(privacy.review_mode_label || privacy.review_mode || '—')}</strong></div>
                        <div class="mb-2">طريقة إثبات الملكية: <strong>${esc(privacy.ownership_method_label || privacy.ownership_method || '—')}</strong></div>
                        <div class="mb-2">الحالة: ${stateBadge(privacy.status, ['verified'])}</div>
                        ${privacy.restricted_review ? '<span class="badge bg-danger">مراجعة مقيدة</span>' : '<span class="badge bg-secondary">مراجعة عادية</span>'}
                        ${privacy.hidden ? '<div class="alert alert-warning small mt-2 mb-0">التفاصيل الحساسة محجوبة عن صلاحيتك.</div>' : `
                            <div class="small mt-2">Liveness: ${esc(privacy.liveness?.status || 'not_configured')}</div>
                            <div class="small">Face Match: ${esc(privacy.face_match?.status || 'not_configured')}</div>
                            <div class="small">المزود الحيوي: ${privacy.biometric_available ? 'متاح' : 'غير مضبوط'}</div>
                        `}
                    </div></div>
                </div>

                <div class="card p-3 mb-3">
                    <h6>♻️ كشف تكرار الهوية والمستندات</h6>
                    ${reuse.hidden
                        ? '<div class="alert alert-warning small mb-0">نتائج فحص التكرار محجوبة بسبب المراجعة المقيدة.</div>'
                        : `
                            ${(reuse.blockers || []).length ? `<div class="alert alert-danger small"><strong>عوائق:</strong>${blockerList(reuse.blockers)}</div>` : ''}
                            ${(reuse.warnings || []).length ? `<div class="alert alert-warning small"><strong>تنبيهات:</strong>${blockerList(reuse.warnings)}</div>` : ''}
                            ${!(reuse.blockers || []).length && !(reuse.warnings || []).length ? '<div class="text-success small">لا توجد نتائج تكرار مسجلة.</div>' : ''}
                        `}
                </div>

                ${m.documents_hidden
                    ? '<div class="alert alert-danger mb-3"><strong>المستندات محجوبة:</strong> هذا الحساب في طابور مراجعة مقيد، ولا تملك صلاحية عرضه.</div>'
                    : table(['المستند', 'الحالة', 'القراءة الآلية', 'ينتهي', 'المراجع', 'رُفع'],
                        (m.documents || []).map(d => `<tr>
                            <td>${esc(d.doc_label)}
                                <div><a target="_blank" rel="noopener" class="small" href="{{ url('admin/amial/kyc/documents') }}/${encodeURIComponent(d.id)}/file">عرض آمن</a></div>
                            </td>
                            <td><span class="badge bg-${d.status === 'approved' ? 'success' : (d.status === 'rejected' ? 'danger' : 'warning text-dark')}">${esc(d.status_label || d.status)}</span>
                                ${d.rejection_reason ? `<div class="small text-muted">${esc(d.rejection_reason)}</div>` : ''}</td>
                            <td class="small">${esc(d.ocr_status)}</td>
                            <td class="small">${esc(d.expires_at || '—')}</td>
                            <td class="small">${esc(d.reviewer || '—')}</td>
                            <td class="small">${dt(d.uploaded_at)}</td></tr>`).join(''),
                        'لا مستندات', 'cc-kyc')}

                <div class="card p-3 mb-3"><h6>🔄 طلبات تحديث بيانات هذا العميل</h6>${changesHtml}</div>
                </div>

                <div class="card p-3 mb-3">
                    <h6>📊 مستويات KYC وحدودها الحالية</h6>
                    ${table(['المستوى', 'الاسم', 'الرصيد', 'العملية', 'اليومي', 'الشهري', 'السنوي'],
                        policies.map(p => `<tr class="${Number(p.tier) === Number(m.tier) ? 'table-primary' : ''}">
                            <td>${esc(p.tier)}</td><td>${esc(p.name_ar || tierName(p.tier))}</td>
                            <td>${money(p.max_balance)}</td><td>${money(p.max_single_transaction)}</td>
                            <td>${money(p.max_daily_total)}</td><td>${money(p.max_monthly_total)}</td>
                            <td>${money(p.max_annual_total)}</td>
                        </tr>`).join(''), 'لا سياسات مستويات')}
                </div>

                ${dossiersHtml}
                    '')}

                <div class="card p-3 mt-3">
                    <h6>أدوات KYC المتخصصة</h6>
                    <div class="d-flex flex-wrap gap-2">
                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.amial.hub.muwathaq-openings.index') }}">لجنة التحقق والهوية</a>
                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.amial.kyc.residence.page') }}">إثبات الإقامة</a>
                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.amial.kyc.changes.page') }}">طلبات تحديث البيانات</a>
                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.amial.hub.verification') }}">طابور التحقق العام</a>
                        <a class="btn btn-sm btn-outline-danger" href="{{ route('admin.amial.kyc.privacy.page') }}">الخصوصية والتتبّع</a>
                        <a class="btn btn-sm btn-outline-dark" id="cc-print-dossier" target="_blank" rel="noopener"
                           href="{{ url('admin/amial/hub/account') }}/${encodeURIComponent(current)}/print">
                           🖨 طباعة ملفّ الحساب
                        </a>
                    </div>
                    <div class="small text-muted mt-2">
                        هذه الأدوات باقية كمسارات تشغيل متخصصة، لكن الحقيقة الخاصة بالعميل أصبحت ظاهرة هنا دون الحاجة للبحث عنه مرة أخرى.
                    </div>
                </div>`;
        },

        risk(m, body) {
            const p = m.profile;
            const flagged = m.flagged || [];
            const investigations = m.investigations || [];
            const flagHeaders = ['المرجع', 'دور العميل', 'نوع العملية', 'المبلغ', 'الخطر', 'الحالة'];
            if (CAN_AML_DECIDE) flagHeaders.push('قرار المراجعة');
            const flagRows = flagged.map(f => {
                const pending = f.status === 'pending_review';
                const actions = CAN_AML_DECIDE && pending
                    ? `<button type="button" class="btn btn-sm btn-outline-success m-1 js-cc-flag-review"
                            data-flag-ulid="${esc(f.flag_ulid)}" data-decision="approve">تسجيل قبول المراجعة</button>
                       <button type="button" class="btn btn-sm btn-outline-danger m-1 js-cc-flag-review"
                            data-flag-ulid="${esc(f.flag_ulid)}" data-decision="reject">تسجيل رفض المراجعة</button>`
                    : '—';
                return `<tr><td class="font-monospace small">${esc(String(f.flag_ulid).slice(0, 10))}…</td>
                    <td class="small">${esc(f.customer_role_label || '—')}</td>
                    <td class="small">${esc(f.transaction_type || '—')}</td>
                    <td>${money(f.amount)}</td><td>${esc(f.risk_score)}</td>
                    <td class="small">${esc(f.status)}</td>
                    ${CAN_AML_DECIDE ? `<td class="text-nowrap">${actions}</td>` : ''}
                </tr>`;
            }).join('');
            body.innerHTML = `
                <div class="row g-3 mb-3">
                    ${card('درجة الخطر',
                           p.state === 'measured' ? esc(p.score) : '—',
                           p.state === 'measured' ? esc(p.level) : 'لم يُحتسب بعد',
                           p.state === 'unassessed' ? 'border-warning'
                               : (['high','very_high','critical'].includes(p.level) ? 'border-danger' : ''))}
                    ${card('الاستثناء اليدويّ', esc(p.override), esc(p.override_reason || ''),
                           p.override === 'whitelist' ? 'border-warning' : '')}
                    ${(() => { const labels = {not_screened: 'لم يُجرَ فحص موثّق', clear: 'لا تطابق موثّق', flagged: 'تطابق محتمل', blocked: 'تطابق مؤكد'};
                        return card('العقوبات', esc(labels[m.sanction_status] || 'حالة غير موثقة'),
                            m.sanction_status === 'not_screened' ? 'لا نتيجة فحص قابلة للإثبات' : '',
                            m.sanction_status === 'blocked' ? 'border-danger' : (m.sanction_status === 'not_screened' ? 'border-warning' : '')); })()}
                    ${card('تحقيقات', investigations.length)}
                </div>
                ${CAN_AML_DECIDE ? '<div class="alert alert-info py-2 small">قرار قبول/رفض المراجعة يسجّل نتيجة التدقيق فقط؛ لا يعيد تنفيذ العملية المالية التي رُفضت سابقاً.</div>' : ''}
                <div class="row g-3">
                    <div class="col-lg-6"><div class="card p-3"><h6>عمليات معلّقة</h6>
                        ${table(flagHeaders, flagRows, 'لا شيء')}</div></div>
                    <div class="col-lg-6"><div class="card p-3"><h6>القضايا</h6>
                        ${table(['القضية', 'الحالة', 'الأولوية', 'العمر'],
                            investigations.map(i => `<tr><td class="font-monospace small">${esc(i.case_number)}</td>
                            <td class="small">${esc(i.status)}</td><td class="small">${esc(i.priority)}</td>
                            <td class="small">${i.age_hours} س</td></tr>`).join(''), 'لا قضايا')}</div></div>
                </div>`;
        },

        support(m, body) {
            const directions = {outgoing: 'طلبه العميل', incoming: 'طُلب منه'};
            const statuses = {pending: 'بانتظار الموافقة', paid: 'مدفوع', declined: 'مرفوض', cancelled: 'ملغى', expired: 'منتهٍ'};
            const ticketStatuses = {
                open: 'مفتوحة', investigating: 'قيد المعالجة',
                waiting_customer: 'بانتظار العميل', resolved: 'تم الحل', closed: 'مغلقة',
            };
            const transitions = {
                open: [['investigating', 'بدء المعالجة']],
                investigating: [['waiting_customer', 'انتظار العميل'], ['resolved', 'حل التذكرة']],
                waiting_customer: [['investigating', 'استئناف المعالجة'], ['resolved', 'حل التذكرة']],
                resolved: [['closed', 'إغلاق التذكرة']],
                closed: [],
            };
            const ticketHeaders = ['الرقم', 'الموضوع', 'الحالة', 'الأولوية', 'آخر تحديث'];
            if (CAN_MANAGE_TICKETS) ticketHeaders.push('الإجراء');
            const ticketRows = (m.tickets || []).map(t => {
                const id = Number(t.id);
                const canUpdate = CAN_MANAGE_TICKETS && Number.isSafeInteger(id) && id > 0;
                const buttons = canUpdate ? (transitions[t.status] || []).map(([nextStatus, label]) =>
                    `<button type="button" class="btn btn-sm btn-outline-primary m-1 js-cc-ticket-status"
                        data-ticket-id="${id}" data-next-status="${nextStatus}" data-label="${esc(label)}">${esc(label)}</button>`
                ).join('') : '';
                return `<tr>
                    <td class="font-monospace small">${esc(t.ticket_number)}</td>
                    <td>${esc(t.subject)}</td>
                    <td>${esc(ticketStatuses[t.status] || t.status)}</td>
                    <td>${esc(t.priority)}</td>
                    <td class="small">${dt(t.updated_at)}</td>
                    ${CAN_MANAGE_TICKETS ? `<td class="text-nowrap">${buttons || '—'}</td>` : ''}
                </tr>`;
            }).join('');

            const paymentRequestsHtml = m.payment_requests_status === 'restricted'
                ? '<div class="alert alert-secondary small mb-0">تفاصيل طلبات الأموال محجوبة؛ تتطلب صلاحية عرض المعاملات المالية.</div>'
                : (m.payment_requests_status === 'unavailable'
                    ? '<div class="alert alert-warning small mb-0">مصدر طلبات الأموال غير متاح.</div>'
                    : table(['الرمز', 'الاتجاه/الطرف', 'المبلغ', 'الحالة', 'رقم العملية', 'التاريخ'],
                        (m.payment_requests || []).map(r => `<tr>
                            <td class="font-monospace small" title="${esc(r.request_ulid)}">${esc(r.short_code)}</td>
                            <td class="small"><span class="badge bg-light text-dark">${esc(directions[r.direction] || r.direction)}</span>
                                ${esc(r.counterparty)}<div class="text-muted font-monospace">${esc(r.counterparty_phone)}</div></td>
                            <td class="text-end fw-bold">${money(r.amount)}</td>
                            <td>${esc(statuses[r.status] || r.status)}</td>
                            <td class="font-monospace small">${esc(r.paid_transaction_id || '—')}</td>
                            <td class="small">${dt(r.paid_at || r.created_at)}</td></tr>`).join(''),
                        'لا طلبات أموال', 'cc-payment-requests'));
            body.innerHTML = `
                <div class="card p-3 mb-3"><h6>طلبات الأموال المرتبطة بالعميل</h6>
                    ${paymentRequestsHtml}
                </div>
                <div class="card p-3"><h6>تذاكر الدعم</h6>
                    ${CAN_MANAGE_TICKETS
                        ? '<div class="small text-muted mb-2">يمكن تحديث حالة التذكرة مع تسجيل سبب الإجراء في سجلها.</div>'
                        : '<div class="small text-muted mb-2">عرض فقط — إدارة التذاكر تتطلب صلاحية مستقلة.</div>'}
                    ${table(ticketHeaders, ticketRows, 'لا تذاكر', 'cc-support')}
                </div>`;
        },

        notifications(m, body) {
            if (m.status === 'unavailable') {
                body.innerHTML = '<div class="alert alert-warning">مصدر الإشعارات غير متاح؛ لا يمكن استنتاج عدم وجود إشعارات.</div>';
                return;
            }
            // إنشاء الإشعار وقبول مزوّد الخدمة وقراءة العميل ثلاث حالات منفصلة.
            body.innerHTML = table(['النوع', 'العنوان', 'إنشاء الإشعار', 'حالة التسليم', 'القراءة'],
                m.items.map(n => `<tr class="${n.is_read ? '' : 'table-light'}">
                    <td class="small font-monospace">${esc(n.type)}</td>
                    <td class="small">${esc(n.title)}<div class="text-muted">${esc(n.body)}</div></td>
                    <td class="small">${dt(n.created_at)}</td>
                    <td class="small">${esc(n.delivery_label || 'غير متاح')}<div class="text-muted">${esc(n.delivery_channel || '')}</div></td>
                    <td class="small">${n.is_read ? dt(n.read_at) : '<span class="badge bg-warning text-dark">لم يُقرأ</span>'}</td>
                    </tr>`).join(''), 'لا إشعارات', 'cc-notifications');
        },

        audit(m, body) {
            const eventRows = (m.event_items || m.items || []).map(a => {
                const badge = a.severity === 'critical' ? 'danger'
                    : (a.severity === 'warning' ? 'warning text-dark' : 'secondary');
                return '<tr><td><span class="badge bg-' + badge + '">' + esc(a.source) + '</span></td>'
                    + '<td class="small">' + esc(a.action_label || a.action)
                    + '<div class="text-muted font-monospace">' + esc(a.action) + '</div></td>'
                    + '<td class="small">' + esc(a.note) + '</td>'
                    + '<td class="small">' + esc(a.actor) + '</td>'
                    + '<td class="small">' + dt(a.at) + '</td></tr>';
            }).join('');
            const accessRows = (m.access_items || []).map(a =>
                '<tr><td>' + esc(a.action_label || 'اطلاع') + '</td>'
                + '<td class="small">' + esc(a.actor) + '</td>'
                + '<td class="small">' + dt(a.at) + '</td>'
                + '<td class="small">' + esc(a.note || '—') + '</td></tr>'
            ).join('');

            body.innerHTML = '<div class="card p-3 mb-3"><h6>قرارات وأحداث تخص العميل</h6>'
                + table(['المصدر', 'الحدث', 'التفصيل', 'المنفّذ', 'التاريخ'],
                    eventRows, 'لا قرارات أو أحداث مسجلة', 'cc-audit-events')
                + '</div><div class="card p-3"><h6>سجل الاطلاع على بيانات العميل</h6>'
                + table(['نوع الاطلاع', 'الموظف', 'التاريخ', 'السبب'],
                    accessRows, 'لا سجلات اطلاع', 'cc-audit-access')
                + '</div>';
        },
    };

    // ---------- الإجراءات ----------
    const ACTION_STYLE = {
        freeze: 'danger', unfreeze: 'success', suspend: 'warning', activate: 'success',
        reset_pin: 'warning', revoke_sessions: 'secondary', require_kyc: 'info',
        update_limits: 'primary', add_note: 'secondary', escalate_risk: 'danger',
        close: 'dark', mark_deceased: 'dark', reissue_activation: 'primary',
        clear_security_hold: 'success',
    };

    function showActions() {
        if (!ALLOWED_ACTIONS.length || !currentOverview) return;
        const status = currentOverview.status || {};
        const reasons = status.reasons || [];
        const lifecycle = String(status.lifecycle_state || status.status || '').toUpperCase();
        const frozen = Boolean(status.is_frozen);
        const terminal = ['CLOSED', 'DECEASED'].includes(lifecycle);
        const actions = ALLOWED_ACTIONS.filter(a => {
            if (terminal) return a.code === 'add_note';
            if (a.code === 'freeze') return !frozen;
            if (a.code === 'unfreeze') return frozen;
            if (a.code === 'activate') return ['SUSPENDED', 'INACTIVE'].includes(lifecycle);
            if (a.code === 'suspend') return lifecycle !== 'SUSPENDED';
            if (a.code === 'require_kyc') return !currentOverview.kyc?.update_required;
            if (a.code === 'escalate_risk') return !(currentOverview.counters?.open_investigations > 0);
            return true;
        });
        if (!actions.length) return;
        document.getElementById('cc-actions')?.remove();
        const html = actions.map(a => `
            <button class="btn btn-sm btn-outline-${ACTION_STYLE[a.code] || 'secondary'} m-1 js-cc-act" data-act="${a.code}"
                    data-label="${esc(a.label)}" data-testid="cc-act-${a.code}">${esc(a.label)}</button>`).join('');

        document.getElementById('cc-tab-body').insertAdjacentHTML('afterbegin', `
            <div class="card p-3 mb-3" id="cc-actions">
                <div class="d-flex align-items-center mb-2">
                    <h6 class="mb-0">الإجراءات السريعة</h6>
                    <span class="small text-muted ms-auto">
                        السبب إلزاميّ في كلّ إجراء — يُراجعه بعد شهرٍ من لم يحضر المكالمة.
                    </span>
                </div>
                <div>${html}</div>
            </div>`);
    }

    document.addEventListener('click', async e => {
        const b = e.target.closest('.js-cc-act');
        if (!b || b.dataset.busy === '1') return;

        const dialog = window.amialDialog;
        if (!dialog) return;

        const act = b.dataset.act;
        const originalText = b.textContent;
        b.dataset.busy = '1';

        try {
            const reason = await dialog.request(
                'سبب «' + b.dataset.label + '» (١٠ أحرف على الأقل — يُسجَّل في التدقيق):',
                {title: 'تأكيد إجراء على العميل', okLabel: 'متابعة', danger: ['close', 'mark_deceased'].includes(act)},
            );
            if (reason === null) return;
            if (reason.trim().length < 10) {
                await dialog.show('السبب إلزامي ويجب أن يتكوّن من ١٠ أحرف على الأقل.', 'بيانات ناقصة');
                return;
            }

            let payload = {};
            if (act === 'update_limits') {
                const single = await dialog.request('أقصى عملية (اتركه فارغاً دون تغيير):', {title: 'تعديل الحدود', okLabel: 'التالي'});
                if (single === null) return;
                const daily = await dialog.request('الحد اليومي (اتركه فارغاً دون تغيير):', {title: 'تعديل الحدود', okLabel: 'التالي'});
                if (daily === null) return;
                const monthly = await dialog.request('الحد الشهري (اتركه فارغاً دون تغيير):', {title: 'تعديل الحدود', okLabel: 'حفظ'});
                if (monthly === null) return;
                payload = {
                    max_single_transaction: single || undefined,
                    max_daily_total: daily || undefined,
                    max_monthly_total: monthly || undefined,
                };
            } else if (act === 'add_note') {
                const pin = await dialog.ask('هل تريد تثبيت الملاحظة أعلى الملفّ؟', {title: 'إضافة ملاحظة', okLabel: 'تثبيت'});
                payload = {body: reason, pin};
            } else if (act === 'close' || act === 'mark_deceased') {
                const confirmed = await dialog.ask(
                    '«' + b.dataset.label + '» إجراء لا يُتراجع عنه من هذه الشاشة. متابعة؟',
                    {title: 'تأكيد نهائي', okLabel: 'نعم، متابعة', danger: true},
                );
                if (!confirmed) return;
            }

            b.disabled = true;
            b.textContent = 'جارٍ الحفظ…';

            // يضيف مُرسل اللوحة Idempotency-Key إلى الطلب ويعيد استعماله
            // عند انقطاع الشبكة ما دام عنوان الطلب وجسده لم يتغيرا.
            const j = await post('/' + current + '/action', {
                action: act, reason: reason.trim(), payload,
            });
            await dialog.show(j.message || (j.success ? 'تم' : 'فشل'), j.success ? 'تم الإجراء' : 'تعذّر الإجراء');
            if (j.success) loadTab('overview');
        } catch (error) {
            await dialog.show(
                'تعذّر تأكيد النتيجة. عند إعادة المحاولة استخدم السبب والبيانات نفسيهما حتى يُعاد فحص الطلب السابق بمفتاحه نفسه.',
                'تعذّر الإجراء',
            );
        } finally {
            b.disabled = false;
            b.dataset.busy = '0';
            b.textContent = originalText;
        }
    });
    if (Number.isInteger(requestedCustomer) && requestedCustomer > 0) {
        openCustomer(requestedCustomer);
    }
})();
</script>
@endsection
