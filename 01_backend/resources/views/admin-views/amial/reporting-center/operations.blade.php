@php
    $prefix = 'admin.amial.reporting-center.';
    $links = [
        ['fees-commissions transaction-exceptions', 'platform.fees.view', 'admin.amial.fees.index', 'التسعيرات والعمولات'],
        ['queue-operations system-health-history', 'platform.ops.view', 'admin.amial.ops.index', 'إدارة المهام المتعثرة'],
        ['liquidity reconciliation transaction-exceptions', 'platform.audit.view', 'admin.amial.ledger.page', 'حالات المطابقة', 'reconciliation'],
        ['liquidity reconciliation transaction-exceptions', 'platform.audit.view', 'admin.amial.ledger.page', 'سجل المطابقات', 'runs'],
        ['subscriptions merchant-portfolio', 'platform.settings.manage', 'admin.amial.hub.subscriptions', 'تغيير الباقة أو تمديد الاشتراك'],
        ['kyc-pipeline', 'platform.customers.kyc.view', 'admin.amial.kyc.page', 'معالجة طلبات التحقق'],
        ['support-operations', 'platform.tickets.view', 'admin.support-center.index', 'إدارة التذاكر'],
        ['auth-security email-otp', 'platform.settings.update', 'admin.amial.otp.page', 'إدارة التحقق والمزودين'],
        ['system-health-history queue-operations', 'platform.audit.view', 'admin.amial.system.health', 'تشخيص المكونات'],
        ['system-health-history auth-security email-otp', 'platform.settings.manage', 'admin.amial.runtime-settings.index', 'إعدادات التشغيل والتنبيهات'],
    ];
    $states = ['open'=>'مفتوحة', 'investigating'=>'قيد التحقيق', 'escalated'=>'مصعّدة', 'closed'=>'مغلقة'];
@endphp
<section class="card p-3 mb-4" id="report-followup" dir="rtl">
    @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <h5 class="m-0">إجراءات التشغيل</h5>
        <select id="operation-topic" class="form-select w-auto" aria-label="مجال المتابعة">
            @foreach($topics as $code => $label)
                <option value="{{ $code }}">{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="d-flex flex-wrap gap-2 mb-2">
        @foreach($links as $link)
            @php([$scope, $permission, $destination, $label] = $link)
            @if($actor->hasPlatformPermission($permission) && Route::has($destination))
                <a hidden data-scope="{{ $scope }}" class="btn btn-outline-primary btn-sm" href="{{ route($destination, isset($link[4]) ? ['tab' => $link[4]] : []) }}">{{ $label }}</a>
            @endif
        @endforeach
        @if($actor->hasPlatformPermission('platform.settings.manage'))
            <button hidden data-scope="liquidity transaction-exceptions reconciliation" type="button"
                    class="btn btn-outline-primary btn-sm" id="show-switches">تعليق الخدمات واستئنافها</button>
        @endif
    </div>
    @if($actor->hasPlatformPermission('platform.settings.manage'))
        <details hidden data-scope="subscriptions merchant-portfolio" id="expired-subscriptions" class="py-2"
                 data-list="{{ route('admin.amial.hub.subscriptions.list') }}">
            <summary>تمديد اشتراك منتهٍ من اليوم دون تحصيل رسوم</summary>
            <div data-merchants></div>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-prev>السابق</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-next>التالي</button>
        </details>
    @endif
    @if($actor->hasPlatformPermission('platform.settings.update'))
        <button hidden data-scope="system-health-history auth-security email-otp" type="button" class="btn btn-sm btn-outline-primary"
                id="test-notifications" data-url="{{ route('admin.amial.runtime-settings.test-alert') }}">إرسال إنذار اختباري</button>
    @endif
    <p class="small mb-1" id="ops-feedback" role="status"></p>
    @if($actor->hasPlatformPermission('platform.ops.retry'))
        @if($actor->hasPlatformPermission('platform.audit.view'))
            <details hidden data-scope="liquidity transaction-exceptions reconciliation" class="mb-2">
                <summary>تشغيل مطابقة شاملة الآن</summary>
                <form id="report-manual-match" method="post" action="{{ route($prefix.'match-now') }}" class="mt-2">
                    @csrf
                    <p class="small">تفحص جميع العملات والمحافظ والدفتر والخزائن والمخزون، وتسجّل حالات الفروقات دون تعديل الأرصدة.</p>
                    <input required minlength="12" maxlength="500" class="form-control mb-2" name="reason" placeholder="سبب المطابقة، 12 حرفًا على الأقل">
                    <button class="btn btn-primary btn-sm">تأكيد تشغيل المطابقة</button>
                </form>
            </details>
        @endif
        <form hidden data-scope="system-health-history queue-operations" method="post" action="{{ route('admin.amial.system.health.run-check') }}">
            @csrf
            <button class="btn btn-primary btn-sm">فحص نبض المنصة الآن</button>
        </form>
        @if(session('backup_result'))<p role="status">{{ session('backup_result') }}</p>@endif
    @endif
    @include('admin-views.amial.reporting-center.controls')
    @if($reviews)
        <details id="new-review" class="py-2">
            <summary>فتح حالة متابعة باسمي</summary>
            <form method="post" action="{{ route($prefix.'reviews') }}" class="mt-2">
                @csrf
                <input type="hidden" name="topic" value="liquidity">
                <input type="hidden" name="state" value="open">
                <input type="hidden" name="revision" value="0">
                <label>مرجع الحالة أو رمز العملة والفترة</label>
                <input name="reference" required maxlength="80" pattern="[a-zA-Z0-9_.\-]+" placeholder="YER-2026-12-10" dir="ltr" class="form-control mb-2">
                <textarea required name="note" minlength="12" maxlength="500" class="form-control mb-2" placeholder="وصف المشكلة دون بيانات شخصية أو رموز سرية"></textarea>
                <button class="btn btn-primary btn-sm">فتح الحالة</button>
            </form>
        </details>
        <details class="py-2" @if(request()->has('reviews') || session('success') || $errors->any()) open @endif>
            <summary>سجل المتابعة لجميع المجالات ({{ $reviews->total() }})</summary>
            @foreach($reviews as $review)
                <article class="border rounded p-2 my-2">
                    <strong>{{ $topics[$review->topic] }} · {{ $review->reference }} · {{ $states[$review->state] }}</strong>
                    <div class="small">المسؤول #{{ $review->owner_id }} ·
                        @if($review->due_on ?? null)
                            <strong class="{{ $review->due_on < today()->toDateString() && $review->state !== 'closed' ? 'text-danger' : '' }}">المهلة {{ $review->due_on }}</strong>
                        @endif
                        · {{ $review->updated_at }}</div>
                    <p class="text-break">{{ $review->note }}</p>
                    <form method="post" action="{{ route($prefix.'reviews') }}">
                        @csrf
                        @foreach(['topic','reference','revision'] as $field)
                            <input type="hidden" name="{{ $field }}" value="{{ $review->$field }}">
                        @endforeach
                        <label>تعديل المهلة<input class="form-control" type="date" name="due_on" min="{{ today()->toDateString() }}"></label>
                        <label>إسناد للموظف رقم<input class="form-control" type="number" name="owner_id" min="1" value="{{ $review->owner_id }}"></label>
                        <input required name="note" minlength="12" maxlength="500" class="form-control mb-2" placeholder="سبب القرار أو دليل المعالجة">
                        @if($review->state === 'closed')
                            <button name="state" value="open" class="btn btn-sm btn-outline-primary">إعادة الفتح</button>
                        @elseif($review->state === 'investigating')
                            @if((int)$review->owner_id === (int)$actor->id)
                                <button name="state" value="closed" class="btn btn-sm btn-success">إغلاق المتابعة بعد التحقق</button>
                            @endif
                            <button name="state" value="escalated" class="btn btn-sm btn-outline-danger">تصعيد</button>
                        @else
                            <button name="state" value="investigating" class="btn btn-sm btn-primary">تولّي التحقيق</button>
                        @endif
                    </form>
                </article>
            @endforeach
            {{ $reviews->links() }}
        </details>
    @endif
    @if($canExport)
    <details class="border-top pt-2 mt-2" @if(session('digest_saved') || $digest?->failed_at) open @endif>
        <summary>ملخص السيولة والحركة والاستثناءات · الجدولة والتصدير</summary>
        <p class="small my-2">يُحفظ آخر ملخص في حسابك داخل اللوحة. يغطّي آخر يوم أو أسبوع أو شهر مكتمل. يبدأ الأسبوع يوم الاثنين.</p>
        <form method="post" action="{{ route($prefix.'digest') }}" class="d-flex flex-wrap gap-2 align-items-end">
            @csrf
            <label>التكرار
                <select class="form-select" name="frequency">
                    @foreach(['off'=>'متوقف · إعداد يومي يدوي','daily'=>'يومي','weekly'=>'كل اثنين','monthly'=>'أول الشهر'] as $key => $title)
                        <option value="{{ $key }}" @selected(($digest?->frequency ?? 'off') === $key)>{{ $title }}</option>
                    @endforeach
                </select>
            </label>
            <label>بتوقيت عدن<input type="time" required class="form-control" name="local_time" value="{{ $digest?->local_time ?? '08:00' }}"></label>
            <button class="btn btn-sm btn-primary" name="operation" value="save">حفظ الجدولة</button>
            <button class="btn btn-sm btn-outline-primary" name="operation" value="generate">إعداد الآن دون تغيير الجدولة</button>
        </form>
        @if($digest?->next_run)
            <p class="small my-2">موعد التشغيل التالي بتوقيت عدن
                <bdi>{{ \Carbon\Carbon::parse($digest->next_run)->setTimezone('Asia/Aden')->format('Y-m-d H:i') }}</bdi>
            </p>
        @endif
        @if($digest?->failed_at)<div class="alert alert-warning">تعذر آخر تشغيل مجدول. ستُعاد المحاولة تلقائيًا.</div>@endif
        @if($snapshot)
            <p class="my-2">{{ $snapshot['from'] }} ← {{ $snapshot['to'] }} · أُعدّ في {{ $digest->generated_at }}</p>
            <div class="table-responsive"><table class="table table-sm">
                <thead><tr><th>المؤشر</th><th>العملة</th><th>القيمة</th></tr></thead>
                <tbody>@foreach($snapshot['rows'] as $row)
                    <tr><td>{{ $row[0] }}</td><td>{{ $row[1] }}</td><td dir="ltr">{{ $row[2] }}</td></tr>
                @endforeach</tbody>
            </table></div>
            @foreach(['pdf'=>'PDF', 'xlsx'=>'Excel', 'csv'=>'CSV'] as $extension => $format)
                <a class="btn btn-outline-success btn-sm" href="{{ route($prefix.'digest.'.$extension) }}">تنزيل {{ $format }}</a>
            @endforeach
        @endif
    </details>
    @endif
</section>
@push('script')
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
(() => {
    const panel = document.getElementById('report-followup');
    const topic = document.getElementById('operation-topic');
    const review = document.getElementById('new-review');
    panel.querySelectorAll('.watch-config').forEach(form => {
        const fields = form.elements;
        const output = form.querySelector('output');
        function preview() {
            const warning = Number(fields.warning_pct.value);
            const critical = Number(fields.critical_pct.value);
            const coverage = Number(form.dataset.coverage);
            const invalid = critical >= warning;
            fields.warning_pct.setCustomValidity(invalid ? 'يجب أن يزيد حد التحذير على الحد الحرج' : '');
            output.textContent = invalid ? 'راجع ترتيب الحدود' : fields.enabled.value === '0' ? 'ستتوقف المراقبة'
                : !form.dataset.coverage ? 'لا توجد نسبة سابقة للمحاكاة'
                : 'بحسب آخر قراءة مسجلة، ستكون الحالة ' + (coverage < critical ? 'حرجة' : coverage < warning ? 'تحذير' : 'ضمن الحدود');
        }
        form.oninput = preview;
        preview();
        form.onsubmit = async event => {
            event.preventDefault();
            const summary = fields.currency.value + ' — ' + output.textContent
                + (fields.enabled.value === '1' ? ' • ' + fields.external.selectedOptions[0].textContent : '');
            if (await amialDialog.ask('حفظ إعدادات المراقبة؟ ' + summary)) {
                form.querySelector('button').disabled = true;
                form.submit();
            }
        };
    });
    function choose(value, currency) {
        if (!Array.from(topic.options).some(option => option.value === value)) return;
        topic.value = value;
        try { sessionStorage.setItem('amial.report.topic', value); } catch {}
        panel.querySelectorAll('[data-scope]').forEach(item => {
            item.hidden = !item.dataset.scope.split(' ').includes(value);
        });
        if (review) {
            const form = review.querySelector('form');
            if (form.elements.topic.value !== value || currency) form.reset();
            form.elements.topic.value = value;
            if (currency) {
                const date = document.getElementById('ari-to')?.value;
                form.elements.reference.value = currency + (date ? '-' + date : '');
                review.open = true;
            }
        }
    }
    topic.onchange = () => choose(topic.value);
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-manage-topic], [data-report]');
        if (!button) return;
        choose(button.dataset.manageTopic || button.dataset.report, button.dataset.currency);
        if (button.dataset.manageTopic) panel.scrollIntoView({block:'center'});
    });
    document.getElementById('show-switches')?.addEventListener('click', () => {
        const switches = document.getElementById('service-switches');
        switches.open = true;
        switches.scrollIntoView({block:'start'});
    });
    document.getElementById('report-manual-match')?.addEventListener('submit', async event => {
        event.preventDefault();
        const form = event.currentTarget;
        if (!await amialDialog.ask('تشغيل الفحص الشامل وتحديث قضايا الفروق؟ قد ترتفع أولوية القضايا المتكررة.')) return;
        form.querySelector('button').disabled = true;
        form.submit();
    });
    const feedback = document.getElementById('ops-feedback');
    async function execute(button, url, data) {
        button.disabled = true;
        feedback.textContent = 'جارٍ التنفيذ…';
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json', 'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                },
                body: JSON.stringify(data)
            });
            const result = await response.json();
            feedback.textContent = result.message || 'تعذّر تأكيد النتيجة';
            return response.ok && result.success !== false;
        } catch {
            feedback.textContent = 'تعذّر تأكيد النتيجة. راجع الحالة قبل إعادة المحاولة.';
            return false;
        } finally {
            button.disabled = false;
        }
    }
    document.getElementById('test-notifications')?.addEventListener('click', async event => {
        const button = event.currentTarget;
        if (await amialDialog.ask('إرسال رسالة اختبار إلى قنوات الإنذار المضبوطة؟')) execute(button, button.dataset.url, {});
    });
    panel.querySelectorAll('[data-claim]').forEach(button => {
        button.onclick = async () => {
            if (await execute(button, button.dataset.claim, {claim_open:true})) {
                button.parentElement.remove();
            }
        };
    });
    document.getElementById('simulate-transfer')?.addEventListener('submit', async event => {
        event.preventDefault();
        const form = event.currentTarget;
        const output = document.getElementById('fee-output');
        const submit = form.querySelector('button');
        submit.disabled = true;
        output.textContent = 'جارٍ الحساب…';
        try {
            const response = await fetch(form.action, {method:'POST', body:new FormData(form), headers:{Accept:'application/json'}});
            const data = await response.json();
            if (!response.ok || !data.success) {
                output.textContent = data.message || 'تعذرت المحاكاة';
                return;
            }
            const result = data.result;
            output.textContent = 'الرسم ' + result.fee + ' · الخصم الكلي ' + result.total_debit + ' · صافي المستلم ' + result.net_credit;
        } catch {
            output.textContent = 'تعذر الاتصال بمحرك الرسوم';
        } finally {
            submit.disabled = false;
        }
    });
    panel.querySelectorAll('.tier-adjustment').forEach(form => {
        form.onsubmit = async event => {
            event.preventDefault();
            const expected = {};
            const changes = [];
            form.querySelectorAll('[data-label]').forEach(field => {
                expected[field.name] = field.defaultValue;
                if (field.value !== field.defaultValue) {
                    changes.push(field.dataset.label + ' من ' + field.defaultValue + ' إلى ' + field.value);
                }
            });
            if (!changes.length) {
                feedback.textContent = 'لم تتغير حدود المستوى';
                return;
            }
            if (!await amialDialog.ask('اعتماد التغييرات لكل عملاء المستوى ' + form.dataset.tier + '؟\n' + changes.join('\n'))) return;
            const body = Object.fromEntries(new FormData(form));
            body.expected_limits = expected;
            const button = form.querySelector('button');
            if (await execute(button, form.action, body)) {
                form.querySelectorAll('[data-label]').forEach(field => {
                    field.defaultValue = body[field.name];
                });
                form.elements.reason.value = '';
            }
        };
    });
    const verification = document.getElementById('report-kyc');
    if (verification) {
        const stages = {documents:'مستندات', residence:'سكن', decision:'قرار', agent:'وكلاء', new:'تسجيل'};
        verification.ontoggle = async () => {
            if (!verification.open) return;
            const list = verification.querySelector('div');
            list.textContent = 'جارٍ تحميل الملفات…';
            try {
                const response = await fetch(verification.dataset.source, {headers:{Accept:'application/json'}, cache:'no-store'});
                if (!response.ok) throw new Error();
                const result = await response.json();
                const files = result.data.filter(item => stages[item.stage]).slice(0, 12);
                list.textContent = files.length ? '' : 'لا توجد ملفات ظاهرة للمراجعة';
                for (const file of files) {
                    const link = document.createElement('a');
                    link.href = verification.dataset.page + '?review=' + encodeURIComponent(file.id);
                    link.className = 'btn btn-sm btn-outline-primary';
                    link.textContent = stages[file.stage] + ' · #' + file.id;
                    list.append(link);
                }
            } catch {
                list.textContent = 'تعذر تحميل ملفات التحقق';
            }
        };
    }
    const expired = document.getElementById('expired-subscriptions');
    if (expired) {
        const list = expired.querySelector('[data-merchants]');
        const prev = expired.querySelector('[data-prev]');
        const next = expired.querySelector('[data-next]');
        let page = 1;
        async function refresh(target) {
            prev.disabled = next.disabled = true;
            list.textContent = 'جارٍ التحميل…';
            try {
                const response = await fetch(expired.dataset.list + '?expired_only=1&page=' + target,
                    {headers: {Accept: 'application/json'}, cache: 'no-store'});
                if (!response.ok) throw new Error();
                const result = await response.json();
                page = result.current_page;
                list.textContent = result.data.length ? '' : 'لا توجد اشتراكات منتهية في هذه الصفحة';
                prev.disabled = page <= 1;
                next.disabled = page >= result.last_page;
                for (const merchant of result.data) {
                    const row = document.createElement('div');
                    row.className = 'd-flex flex-wrap gap-2 align-items-center my-2';
                    const description = merchant.name + ' #' + merchant.merchant_user_id + ' · ' + merchant.plan_label + ' · ' + merchant.expires_at;
                    row.textContent = description;
                    const days = document.createElement('input');
                    days.setAttribute('aria-label', 'عدد أيام التمديد');
                    Object.assign(days, {type:'number', min:'1', max:'365', required:true, className:'form-control w-auto', placeholder:'الأيام'});
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'btn btn-sm btn-primary';
                    button.textContent = 'تمديد';
                    button.onclick = async () => {
                        if (!days.reportValidity() || !await amialDialog.ask('تمديد مجاني لمدة ' + days.value + ' يومًا للحساب ' + description + '؟')) return;
                        if (await execute(button, merchant.extend_url, {days: Number(days.value), expired_only:true})) await refresh(page);
                    };
                    row.append(days, button);
                    list.append(row);
                }
            } catch {
                list.textContent = 'تعذّر تحميل الاشتراكات. أغلق القائمة ثم أعد فتحها.';
            }
        }
        expired.ontoggle = () => { if (expired.open) refresh(1); };
        prev.onclick = () => refresh(page - 1);
        next.onclick = () => refresh(page + 1);
    }
    const topicKey = 'amial.report.topic';
    let savedTopic;
    try { savedTopic = sessionStorage.getItem(topicKey); } catch {}
    choose(topic.value);
    if (savedTopic) choose(savedTopic);
    if (panel.querySelector('details[open]')) panel.scrollIntoView({block: 'start'});
})();
</script>
@endpush
