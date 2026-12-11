@extends('layouts.admin.app')
@section('title', 'الإعدادات التشغيلية وتطبيق العميل')

@section('content')
<style nonce="{{ request()->attributes->get('csp_nonce') }}">
    .rts-wrap { direction: rtl; color: #17253d; padding-bottom: 32px; }
    .rts-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 14px; flex-wrap: wrap; margin-bottom: 18px; }
    .rts-head h1 { margin: 0; font-size: 1.45rem; font-weight: 800; }
    .rts-sub { color: #64748b; font-size: .86rem; margin-top: 4px; }
    .rts-tabs { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 16px; }
    .rts-tab { border: 1px solid #dbe4f0; background: #fff; color: #334155; border-radius: 11px; padding: 9px 14px; font-size: .83rem; font-weight: 700; text-decoration: none; cursor: pointer; }
    .rts-tab.active, .rts-tab:hover { background: #0b4da2; color: #fff; border-color: #0b4da2; text-decoration: none; }
    .rts-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; box-shadow: 0 4px 18px rgba(15, 23, 42, .04); padding: 18px; margin-bottom: 18px; }
    .rts-field-box { border: 1px solid #e9eef5; background: #fbfdff; border-radius: 12px; padding: 13px; height: 100%; }
    .rts-help { color: #64748b; font-size: .75rem; margin-top: 4px; line-height: 1.5; }
    .rts-meta { color: #94a3b8; font-size: .7rem; margin-top: 5px; }
    .rts-badge-db { background: #e0f2fe; color: #0369a1; border-radius: 99px; padding: 2px 8px; font-size: .68rem; font-weight: 700; }
    .rts-badge-env { background: #f1f5f9; color: #475569; border-radius: 99px; padding: 2px 8px; font-size: .68rem; font-weight: 700; }
    .rts-badge-ok { background: #dcfce7; color: #166534; border-radius: 99px; padding: 2px 8px; font-size: .68rem; font-weight: 700; }
    .rts-badge-warn { background: #fee2e2; color: #991b1b; border-radius: 99px; padding: 2px 8px; font-size: .68rem; font-weight: 700; }
</style>

<div class="content container-fluid rts-wrap" data-testid="runtime-settings-console">
    <div class="rts-head">
        <div>
            <h1>الإعدادات التشغيلية الحيّة وتطبيق العميل</h1>
            <div class="rts-sub">تحكّم فوري بسلوك التطبيق وجسر موثّق والوكلاء والإنذارات دون تعديل ملفات البيئة أو إعادة نشر الخادم.</div>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a href="{{ route('admin.amial.control-center.home') }}" class="btn btn-outline-primary btn-sm">🎛️ مركز التحكم بالخدمات</a>
            <a href="{{ route('admin.amial.otp.page') }}" class="btn btn-outline-secondary btn-sm">🔐 مركز OTP وبوابات الرسائل</a>
        </div>
    </div>

    <div id="rts-banner" aria-live="polite"></div>

    <nav class="rts-tabs" role="tablist" aria-label="أقسام الإعدادات التشغيلية">
        @foreach($groupsMeta as $gKey => $gMeta)
            <button type="button"
                    class="rts-tab {{ $activeTab === $gKey ? 'active' : '' }}"
                    data-rts-tab="{{ $gKey }}"
                    data-testid="rts-tab-{{ $gKey }}">
                {{ $gMeta['icon'] }} {{ $gMeta['title'] }}
            </button>
        @endforeach
    </nav>

    @foreach($groupsMeta as $gKey => $gMeta)
        @php $items = $catalog[$gKey] ?? []; @endphp
        <section class="rts-card js-rts-pane {{ $activeTab === $gKey ? '' : 'd-none' }}"
                 id="rts-pane-{{ $gKey }}"
                 data-group="{{ $gKey }}">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3 pb-2 border-bottom">
                <div>
                    <h4 class="mb-1 fw-bold">{{ $gMeta['icon'] }} {{ $gMeta['title'] }}</h4>
                    <div class="rts-sub">{{ $gMeta['desc'] }}</div>
                </div>
                @if($gKey === 'alerts' && $canUpdate)
                    <button type="button" class="btn btn-outline-success btn-sm" id="rts-test-alert-btn" data-testid="rts-test-alert-btn">
                        🔔 إرسال إنذار تجريبي الآن
                    </button>
                @endif
            </div>

            <form class="js-rts-form" data-group="{{ $gKey }}">
                <div class="row g-3">
                    @foreach($items as $item)
                        @php $inputId = 'field-' . str_replace('.', '-', $item['key']); @endphp
                        <div class="col-md-6">
                            <div class="rts-field-box">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                                    <label class="form-label small fw-bold mb-0" for="{{ $inputId }}">{{ $item['label_ar'] }}</label>
                                    <span class="{{ $item['source'] === 'database' ? 'rts-badge-db' : 'rts-badge-env' }}">
                                        {{ $item['source'] === 'database' ? 'معدّل من اللوحة (v'.$item['version'].')' : 'القيمة الافتراضية' }}
                                    </span>
                                </div>

                                @if($item['is_secret'])
                                    <div class="mb-1">
                                        @if($item['configured'])
                                            <span class="rts-badge-ok">سر محفوظ ({{ $item['secret_hint'] }})</span>
                                        @else
                                            <span class="rts-badge-warn">غير مضبوط</span>
                                        @endif
                                    </div>
                                    <input type="password"
                                           class="form-control form-control-sm js-rts-input"
                                           id="{{ $inputId }}"
                                           data-key="{{ $item['key'] }}"
                                           data-type="secret"
                                           autocomplete="new-password"
                                           placeholder="اتركه فارغاً للاحتفاظ بالسر الحالي"
                                           {{ $canUpdate ? '' : 'disabled' }}>
                                @elseif($item['type'] === 'bool')
                                    <div class="form-check form-switch mt-2">
                                        <input class="form-check-input js-rts-input"
                                               type="checkbox"
                                               id="{{ $inputId }}"
                                               data-key="{{ $item['key'] }}"
                                               data-type="bool"
                                               {{ $item['value'] ? 'checked' : '' }}
                                               {{ $canUpdate ? '' : 'disabled' }}>
                                        <label class="form-check-label small" for="{{ $inputId }}">
                                            {{ $item['value'] ? 'مفعّل حالياً' : 'معطّل حالياً' }}
                                        </label>
                                    </div>
                                @elseif($item['type'] === 'enum')
                                    <select class="form-select form-select-sm mt-1 js-rts-input"
                                            id="{{ $inputId }}"
                                            data-key="{{ $item['key'] }}"
                                            data-type="enum"
                                            {{ $canUpdate ? '' : 'disabled' }}>
                                        @foreach(($item['options'] ?? []) as $optVal => $optLabel)
                                            <option value="{{ $optVal }}" {{ (string) $item['value'] === (string) $optVal ? 'selected' : '' }}>
                                                {{ $optLabel }}
                                            </option>
                                        @endforeach
                                    </select>
                                @else
                                    <input type="{{ $item['type'] === 'int' ? 'number' : 'text' }}"
                                           class="form-control form-control-sm mt-1 js-rts-input"
                                           id="{{ $inputId }}"
                                           data-key="{{ $item['key'] }}"
                                           data-type="{{ $item['type'] }}"
                                           value="{{ $item['value'] }}"
                                           @if($item['min'] !== null) min="{{ $item['min'] }}" @endif
                                           @if($item['max'] !== null) max="{{ $item['max'] }}" @endif
                                           {{ $canUpdate ? '' : 'disabled' }}>
                                @endif

                                @if(!empty($item['help_ar']))
                                    <div class="rts-help">{{ $item['help_ar'] }}</div>
                                @endif
                                <div class="rts-meta"><code>{{ $item['key'] }}</code> @if($item['updated_at']) · آخر تحديث: {{ $item['updated_at'] }} @endif</div>
                            </div>
                        </div>
                    @endforeach
                </div>

                @if($canUpdate)
                    <div class="row g-2 align-items-end mt-3 pt-3 border-top">
                        <div class="col-md-8">
                            <label class="form-label small fw-bold mb-1">سبب التعديل التشغيلي (إلزامي للتوثيق في سجل التدقيق)</label>
                            <input type="text" class="form-control form-control-sm js-rts-reason" required minlength="5" maxlength="500" placeholder="اكتب سبب التعديل والأثر المتوقع بوضوح...">
                        </div>
                        <div class="col-md-4">
                            <button type="submit" class="btn btn-primary btn-sm w-100 js-rts-submit" data-testid="rts-save-{{ $gKey }}">
                                حفظ وتطبيق إعدادات «{{ $gMeta['title'] }}»
                            </button>
                        </div>
                    </div>
                @else
                    <div class="alert alert-secondary small mt-3 mb-0">وضع قراءة فقط — يتطلب الحفظ صلاحية <code>platform.settings.update</code>.</div>
                @endif
            </form>
        </section>
    @endforeach

    <section class="rts-card">
        <h5 class="fw-bold mb-3">📜 سجل التعديلات التشغيلية المؤرخة (آخر 30 تعديلاً)</h5>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0" data-testid="runtime-settings-history">
                <thead>
                <tr>
                    <th>المفتاح</th>
                    <th>الإصدار</th>
                    <th>قبل</th>
                    <th>بعد</th>
                    <th>السبب</th>
                    <th>الموظف</th>
                    <th>التوقيت</th>
                </tr>
                </thead>
                <tbody>
                @forelse($history as $h)
                    <tr>
                        <td><code>{{ $h->setting_key }}</code></td>
                        <td>v{{ $h->version }}</td>
                        <td class="small text-muted">{{ \Illuminate\Support\Str::limit((string) $h->before_summary, 40) }}</td>
                        <td class="small fw-bold">{{ \Illuminate\Support\Str::limit((string) $h->after_summary, 40) }}</td>
                        <td class="small">{{ $h->reason }}</td>
                        <td class="small">{{ trim(($h->admin_f_name ?? '').' '.($h->admin_l_name ?? '')) ?: ('#'.($h->changed_by ?? '—')) }}</td>
                        <td class="small text-muted">{{ $h->created_at }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted py-3">لم تُسجّل تعديلات من اللوحة بعد؛ القيم الافتراضية سارية.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection

@push('script')
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
(function () {
    'use strict';
    const SAVE_URL = @json(route('admin.amial.runtime-settings.update'));
    const TEST_ALERT_URL = @json(route('admin.amial.runtime-settings.test-alert'));
    const TOKEN = @json(csrf_token());
    const bannerEl = document.getElementById('rts-banner');
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

    function notify(kind, msg) {
        bannerEl.innerHTML = `<div class="alert alert-${kind} alert-dismissible fade show py-2 small" role="alert">${esc(msg)}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="إغلاق"></button></div>`;
        window.scrollTo({top: 0, behavior: 'smooth'});
    }

    document.querySelectorAll('[data-rts-tab]').forEach(btn => {
        btn.addEventListener('click', () => {
            const target = btn.dataset.rtsTab;
            document.querySelectorAll('[data-rts-tab]').forEach(b => b.classList.toggle('active', b === btn));
            document.querySelectorAll('.js-rts-pane').forEach(p => p.classList.toggle('d-none', p.dataset.group !== target));
            const url = new URL(window.location.href);
            url.searchParams.set('tab', target);
            window.history.replaceState({}, '', url.toString());
        });
    });

    document.querySelectorAll('.js-rts-form').forEach(form => {
        form.addEventListener('submit', async function (e) {
            e.preventDefault();
            const group = form.dataset.group;
            const reasonInput = form.querySelector('.js-rts-reason');
            const submitBtn = form.querySelector('.js-rts-submit');
            const reason = (reasonInput?.value || '').trim();
            if (reason.length < 5) {
                notify('danger', 'يرجى كتابة سبب تشغيلي واضح (5 أحرف على الأقل).');
                reasonInput?.focus();
                return;
            }
            const settings = {};
            form.querySelectorAll('.js-rts-input').forEach(input => {
                const key = input.dataset.key;
                if (input.dataset.type === 'bool') {
                    settings[key] = input.checked ? '1' : '0';
                } else {
                    settings[key] = input.value;
                }
            });

            submitBtn.disabled = true;
            try {
                const res = await fetch(SAVE_URL, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': TOKEN},
                    body: JSON.stringify({group, settings, reason})
                });
                const body = await res.json();
                if (!res.ok || body.success === false) {
                    const firstErr = body.errors && typeof body.errors === 'object'
                        ? Object.values(body.errors).flat().filter(Boolean)[0]
                        : null;
                    throw new Error(firstErr || body.message || 'تعذّر حفظ الإعدادات.');
                }
                notify('success', body.message || 'تم الحفظ بنجاح.');
                setTimeout(() => window.location.reload(), 900);
            } catch (err) {
                notify('danger', err.message);
                submitBtn.disabled = false;
            }
        });
    });

    const testAlertBtn = document.getElementById('rts-test-alert-btn');
    if (testAlertBtn) {
        testAlertBtn.addEventListener('click', async function () {
            testAlertBtn.disabled = true;
            try {
                const res = await fetch(TEST_ALERT_URL, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': TOKEN},
                    body: JSON.stringify({})
                });
                const body = await res.json();
                notify(body.success ? 'success' : 'warning', body.message || 'اكتمل فحص الإنذار.');
            } catch (err) {
                notify('danger', 'تعذّر الاتصال بالخادم لإرسال الإنذار التجريبي.');
            } finally {
                testAlertBtn.disabled = false;
            }
        });
    }
})();
</script>
@endpush
