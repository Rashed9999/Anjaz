@extends('layouts.admin.app')

@section('title', 'الأرشيف المصرفي والخزنة الرقمية — AMIAL VAULT')

@section('content')
@include('admin-views.amial.partials.review-link',['reviewArea'=>'archive'])
<div class="alert alert-info">استعراض الحالة التاريخية للقراءة فقط. لا يغيّر الأرصدة أو يعكس قيودًا.
    @if(auth('user')->user()?->hasPlatformPermission('platform.audit.view'))
        <a href="{{ route('admin.amial.audit.index') }}">فتح سجل القرارات</a>
    @endif
</div>

<div class="content container-fluid" id="amial-vault-center" data-testid="amial-vault-center">

    {{-- الرأس ومؤشرات الذاكرة المؤسسية --}}
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-3">
        <div>
            <h2 class="page-header-title mb-1">🏛️ مركز الأرشيف والذاكرة المالية الرقمية (AMIAL VAULT)</h2>
            <div class="small text-muted">
                Amial Financial Records &amp; Archive Center (AFRAC) — سجل غير قابل للعبث مدعوم بالدفتر المزدوج وبصمات SHA-256 والموافقة الثنائية
            </div>
        </div>
        <div class="d-flex gap-2 flex-wrap">
            <a href="{{ route('admin.amial.ledger.page') }}" class="btn btn-sm btn-outline-secondary">📚 مركز الدفتر</a>
            <a href="{{ route('admin.amial.customer.page') }}" class="btn btn-sm btn-outline-secondary">👥 مركز العملاء 360°</a>
        </div>
    </div>

    @if(session('success'))
        <div class="alert alert-success py-2">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger py-2">{{ session('error') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger py-2">
            <ul class="mb-0 ps-3">
                @foreach($errors->all() as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- بطاقات المؤشرات الحية من المصادر الأصلية --}}
    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-2">
            <div class="card p-3 h-100">
                <div class="small text-muted">الوثائق المختومة</div>
                <div class="fs-4 fw-bold">{{ number_format((int) ($metrics['sealed_documents'] ?? 0)) }}</div>
                <div class="small text-secondary">SHA-256</div>
            </div>
        </div>
        <div class="col-6 col-lg-2">
            <div class="card p-3 h-100">
                <div class="small text-muted">القيود المؤرشفة</div>
                <div class="fs-4 fw-bold">{{ number_format((int) ($metrics['journal_entries'] ?? 0)) }}</div>
                <div class="small text-secondary">دفتر مزدوج</div>
            </div>
        </div>
        <div class="col-6 col-lg-2">
            <div class="card p-3 h-100">
                <div class="small text-muted">لقطات آلة الزمن</div>
                <div class="fs-4 fw-bold">{{ number_format((int) ($metrics['balance_snapshots'] ?? 0)) }}</div>
                <div class="small text-secondary">نقاط ارتكاز HMAC</div>
            </div>
        </div>
        <div class="col-6 col-lg-2">
            <div class="card p-3 h-100">
                <div class="small text-muted">تجميد قانوني نشط</div>
                <div class="fs-4 fw-bold text-danger">{{ number_format((int) ($metrics['active_legal_holds'] ?? 0)) }}</div>
                <div class="small text-secondary">بانتظار اعتماد: {{ (int) ($metrics['pending_legal_holds'] ?? 0) }}</div>
            </div>
        </div>
        <div class="col-6 col-lg-2">
            <div class="card p-3 h-100">
                <div class="small text-muted">حسابات مغلقة نظامياً</div>
                <div class="fs-4 fw-bold">{{ number_format((int) ($metrics['closed_accounts'] ?? 0)) }}</div>
                <div class="small text-secondary">محتفظ بها نظامياً</div>
            </div>
        </div>
        <div class="col-6 col-lg-2">
            <div class="card p-3 h-100">
                <div class="small text-muted">آخر فحص سلامة</div>
                @php $latestRun = $metrics['latest_integrity_run'] ?? null; @endphp
                @if($latestRun)
                    <div class="fw-bold {{ $latestRun->status === 'passed' ? 'text-success' : 'text-danger' }}">
                        {{ $latestRun->status === 'passed' ? '✓ سليم' : '⚠ تعارض (' . $latestRun->mismatch_count . ')' }}
                    </div>
                    <div class="small text-secondary">{{ $latestRun->completed_at ?? $latestRun->started_at }}</div>
                @else
                    <div class="fw-bold text-muted">لم يُشغَّل بعد</div>
                    <div class="small text-secondary">جاهز للفحص</div>
                @endif
            </div>
        </div>
    </div>

    {{-- ١. البحث الأرشيفي الموحّد --}}
    <div class="card p-3 mb-4">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
            <h5 class="mb-0">🔍 البحث الموحّد في الذاكرة المالية</h5>
            <span class="badge {{ $canRevealPii ? 'bg-warning text-dark' : 'bg-secondary' }}">
                {{ $canRevealPii ? 'كشف PII مفعّل ومُسجَّل' : 'إخفاء PII التلقائي مفعّل' }}
            </span>
        </div>
        <form method="GET" action="{{ route('admin.amial.vault.index') }}" class="row g-2 align-items-end">
            <div class="col-12 col-md-9">
                <label class="form-label small mb-1">ابحث برقم الحساب، المعرّف، الهاتف، رقم المعاملة، ULID القيد، رقم الإيصال، أو بصمة SHA-256</label>
                <input type="search" name="q" value="{{ $searchQuery }}" class="form-control"
                       placeholder="مثال: 10025 أو TX-9001 أو 01J..." autocomplete="off">
            </div>
            <div class="col-12 col-md-3 d-grid">
                <button type="submit" class="btn btn-primary">بحث في الأرشيف</button>
            </div>
        </form>

        @if($searchResults !== null)
            <hr class="my-3">
            <div class="row g-3">
                <div class="col-12 col-lg-6">
                    <h6 class="fw-bold">الحسابات المطابقة ({{ count($searchResults['accounts']) }})</h6>
                    @if($searchResults['accounts'] === [])
                        <div class="small text-muted">لا توجد حسابات مطابقة.</div>
                    @else
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead>
                                    <tr><th>#</th><th>النوع</th><th>الاسم</th><th>الهاتف</th><th>الحالة</th><th>ملف 360°</th></tr>
                                </thead>
                                <tbody>
                                @foreach($searchResults['accounts'] as $acc)
                                    <tr>
                                        <td>{{ $acc['id'] }}</td>
                                        <td>{{ $acc['type_label'] }}</td>
                                        <td>{{ $acc['name'] }}</td>
                                        <td dir="ltr">{{ $acc['phone'] }}</td>
                                        <td><span class="badge bg-secondary">{{ $acc['lifecycle_state'] }}</span></td>
                                        <td>
                                            <a href="{{ route('admin.amial.vault.index', ['tm_user_id' => $acc['id'], 'tm_as_of' => now()->toDateTimeString()]) }}"
                                               class="btn btn-xs btn-outline-primary">آلة الزمن</a>
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>

                <div class="col-12 col-lg-6">
                    <h6 class="fw-bold">المعاملات والقيود والإيصالات والوثائق</h6>
                    <div class="small">
                        معاملات: <strong>{{ count($searchResults['transactions']) }}</strong> ·
                        قيود محاسبية: <strong>{{ count($searchResults['journal_entries']) }}</strong> ·
                        إيصالات: <strong>{{ count($searchResults['receipts']) }}</strong> ·
                        وثائق خزنة: <strong>{{ count($searchResults['documents']) }}</strong>
                    </div>
                    @foreach($searchResults['transactions'] as $tx)
                        <div class="border rounded p-2 mt-2 small d-flex justify-content-between align-items-center">
                            <span>معاملة <code>{{ $tx->transaction_id }}</code> ({{ $tx->transaction_type }}) — مدين: {{ $tx->debit }} / دائن: {{ $tx->credit }}</span>
                            <a href="{{ route('admin.amial.vault.index', ['flow_ref' => $tx->transaction_id]) }}" class="btn btn-xs btn-outline-dark">تتبع التدفق</a>
                        </div>
                    @endforeach
                    @foreach($searchResults['journal_entries'] as $je)
                        <div class="border rounded p-2 mt-2 small d-flex justify-content-between align-items-center">
                            <span>قيد <code>{{ $je->entry_ulid }}</code> ({{ $je->status }}) — {{ $je->total_amount }}</span>
                            <a href="{{ route('admin.amial.vault.index', ['flow_ref' => $je->entry_ulid]) }}" class="btn btn-xs btn-outline-dark">تتبع القيد</a>
                        </div>
                    @endforeach
                    @foreach($searchResults['documents'] as $doc)
                        <div class="border rounded p-2 mt-2 small d-flex justify-content-between align-items-center">
                            <span>وثيقة <code>{{ $doc->vault_ulid }}</code> — {{ $doc->title_ar }} (v{{ $doc->version }})</span>
                            @if($canDownloadDocs)
                                <a href="{{ route('admin.amial.vault.documents.download', ['ulid' => $doc->vault_ulid]) }}" class="btn btn-xs btn-outline-primary">تنزيل مختوم</a>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>

    <div class="row g-4 mb-4">
        {{-- ٢. آلة الزمن المالية Financial Time Machine --}}
        <div class="col-12 col-xl-6">
            <div class="card p-3 h-100">
                <h5 class="mb-1">⏳ آلة الزمن المالية (Financial Time Machine)</h5>
                <div class="small text-muted mb-3">
                    إعادة بناء الرصيد المحاسبي الدقيق (4 خانات عشرية — BCMath) لأي عميل أو وكيل في أي لحظة سابقة من الدفتر المزدوج دون لمس الرصيد الحالي.
                </div>
                <form method="GET" action="{{ route('admin.amial.vault.index') }}" class="row g-2 align-items-end">
                    <div class="col-12 col-sm-4">
                        <label class="form-label small mb-1">معرّف الحساب (User ID)</label>
                        <input type="number" name="tm_user_id" min="1" value="{{ $tmUserId }}" class="form-control form-control-sm" required placeholder="مثال: 128">
                    </div>
                    <div class="col-12 col-sm-5">
                        <label class="form-label small mb-1">التاريخ واللحظة الزمنية</label>
                        <input type="text" name="tm_as_of" value="{{ $tmAsOf ?: now()->format('Y-m-d H:i:s') }}" class="form-control form-control-sm" required placeholder="YYYY-MM-DD HH:MM:SS">
                    </div>
                    <div class="col-12 col-sm-3 d-grid">
                        <button type="submit" class="btn btn-sm btn-primary">استرجاع الحالة</button>
                    </div>
                </form>

                @if($timeMachineError)
                    <div class="alert alert-danger py-2 mt-3 mb-0 small">{{ $timeMachineError }}</div>
                @endif

                @if($timeMachineResult)
                    <div class="mt-3">
                        <div class="small text-muted mb-2">
                            الحالة التاريخية للحساب <strong>#{{ $timeMachineResult['user_id'] }}</strong> كما في <code dir="ltr">{{ $timeMachineResult['as_of'] }}</code>:
                        </div>
                        @if($timeMachineResult['by_currency'] === [])
                            <div class="alert alert-secondary py-2 small mb-0">لا توجد حسابات دفترية مسجلة لهذا المستخدم حتى اللحظة المحددة.</div>
                        @else
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered align-middle mb-2">
                                    <thead>
                                        <tr><th>العملة</th><th>الرصيد في اللحظة المحددة</th><th>رصيد نهاية اليوم السابق</th><th>التغير اليومي</th></tr>
                                    </thead>
                                    <tbody>
                                    @foreach($timeMachineResult['by_currency'] as $row)
                                        <tr>
                                            <td class="fw-bold">{{ $row['currency'] }}</td>
                                            <td dir="ltr" class="fw-bold">{{ $row['balance_at'] }}</td>
                                            <td dir="ltr">{{ $row['previous_day_balance'] }}</td>
                                            <td dir="ltr">{{ $row['delta_from_previous_day'] }}</td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        </div>

        {{-- ٣. مستكشف حركة الأموال Money Flow Explorer --}}
        <div class="col-12 col-xl-6">
            <div class="card p-3 h-100">
                <h5 class="mb-1">🧭 مستكشف حركة الأموال والعلاقات المالية</h5>
                <div class="small text-muted mb-3">
                    تتبع دورة الأموال مع الفصل الصارم بين الحقيقة المحاسبية المثبتة بالدفتر والاستنتاجات الزمنية التحليلية.
                </div>
                <form method="GET" action="{{ route('admin.amial.vault.index') }}" class="row g-2 align-items-end">
                    <div class="col-12 col-sm-6">
                        <label class="form-label small mb-1">مرجع المعاملة أو القيد أو الإيصال</label>
                        <input type="text" name="flow_ref" value="{{ $flowRef }}" class="form-control form-control-sm" required placeholder="TX-... أو ULID القيد أو رقم الإيصال">
                    </div>
                    <div class="col-6 col-sm-3">
                        <label class="form-label small mb-1">نافذة التحليل (ساعة)</label>
                        <input type="number" name="flow_hours" min="1" max="168" value="{{ $flowHours }}" class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-sm-3 d-grid">
                        <button type="submit" class="btn btn-sm btn-primary">تتبع المسار</button>
                    </div>
                </form>

                @if($moneyFlowResult)
                    <div class="mt-3">
                        {{-- الطبقة الأولى: مثبت محاسبياً --}}
                        <div class="border border-success rounded p-2 mb-2">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="badge bg-success">مُثبت محاسبياً بالدفتر (proven_accounting)</span>
                                <span class="small text-muted">المرجع: <code>{{ $moneyFlowResult['query_reference'] }}</code></span>
                            </div>
                            <div class="small">
                                معاملات مرتبطة: <strong>{{ count($moneyFlowResult['proven_accounting']['transactions']) }}</strong> ·
                                قيود مزدوجة: <strong>{{ count($moneyFlowResult['proven_accounting']['journal_entries']) }}</strong> ·
                                رسوم منصة: <strong>{{ count($moneyFlowResult['proven_accounting']['platform_fees']) }}</strong> ·
                                إيصالات: <strong>{{ count($moneyFlowResult['proven_accounting']['receipts']) }}</strong>
                            </div>
                            @foreach($moneyFlowResult['proven_accounting']['journal_entries'] as $entry)
                                <div class="mt-2 small bg-light p-2 rounded">
                                    <div>قيد <code>{{ $entry['entry_ulid'] }}</code> — مدين: <strong dir="ltr">{{ $entry['total_debit'] }}</strong> | دائن: <strong dir="ltr">{{ $entry['total_credit'] }}</strong> ({{ $entry['balanced'] ? 'متوازن ✓' : 'غير متوازن ⚠' }})</div>
                                </div>
                            @endforeach
                        </div>

                        {{-- الطبقة الثانية: استنتاج تحليلي غير قاطع --}}
                        <div class="border border-warning rounded p-2">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="badge bg-warning text-dark">استنتاج تحليلي غير قاطع (analytical_heuristic)</span>
                                <span class="small text-muted">خلال {{ $moneyFlowResult['analytical_heuristics']['window_hours'] }} ساعة</span>
                            </div>
                            <div class="small text-muted mb-1">{{ $moneyFlowResult['analytical_heuristics']['disclaimer_ar'] }}</div>
                            @if($moneyFlowResult['analytical_heuristics']['candidate_outflows'] === [])
                                <div class="small text-secondary">لا توجد تدفقات خارجة لاحقة مرشحة ضمن النافذة الزمنية.</div>
                            @else
                                <ul class="small mb-0 ps-3">
                                    @foreach($moneyFlowResult['analytical_heuristics']['candidate_outflows'] as $cand)
                                        <li>معاملة مرشحة <code>{{ $cand['transaction_id'] }}</code> من #{{ $cand['from_user_id'] }} إلى #{{ $cand['to_user_id'] ?? '—' }} بمبلغ <span dir="ltr">{{ $cand['debit'] }}</span></li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </div>

    {{-- ٤. الخزنة الرقمية + أرشيف الوكلاء والحسابات المغلقة --}}
    <div class="row g-4 mb-4">
        <div class="col-12 col-xl-7">
            <div class="card p-3 h-100">
                <h5 class="mb-2">🔐 الخزنة الرقمية للوثائق المختومة (Digital Vault)</h5>
                <div class="small text-muted mb-2">كل وثيقة مختومة ببصمة SHA-256 غير قابلة للاستبدال، وكل تنزيل يتحقق من البصمة اللحظية ويُسجَّل في سجل الوصول الحساس.</div>
                @if($recentDocuments === [])
                    <div class="text-muted small py-3">لا توجد وثائق مودعة في الخزنة الرقمية حالياً.</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr><th>المعرّف المختوم</th><th>التصنيف</th><th>العنوان</th><th>الإصدار</th><th>البصمة SHA-256</th><th>الاحتفاظ حتى</th><th>إجراء</th></tr>
                            </thead>
                            <tbody>
                            @foreach($recentDocuments as $doc)
                                <tr>
                                    <td><code>{{ $doc->vault_ulid }}</code></td>
                                    <td>{{ $doc->document_category }}</td>
                                    <td>{{ $doc->title_ar }}</td>
                                    <td>v{{ $doc->version }}</td>
                                    <td><code title="{{ $doc->sha256_hash }}">{{ substr((string) $doc->sha256_hash, 0, 12) }}…</code></td>
                                    <td>{{ $doc->retain_until }}</td>
                                    <td>
                                        @if($canDownloadDocs)
                                            <a href="{{ route('admin.amial.vault.documents.download', ['ulid' => $doc->vault_ulid]) }}"
                                               class="btn btn-xs btn-outline-primary">تنزيل</a>
                                        @else
                                            <span class="text-muted small">غير مصرَّح</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>

        <div class="col-12 col-xl-5">
            <div class="card p-3 h-100">
                <h5 class="mb-2">🤝 أرشيف الوكلاء والحسابات المغلقة</h5>
                <form method="GET" action="{{ route('admin.amial.vault.index') }}" class="d-flex gap-2 mb-3">
                    <input type="number" name="agent_user_id" min="1" value="{{ $agentUserId }}" class="form-control form-control-sm" placeholder="معرّف حساب الوكيل (Agent User ID)">
                    <button type="submit" class="btn btn-sm btn-outline-primary">عرض أرشيف الوكيل</button>
                </form>

                @if($agentUserId && ! $agentArchive)
                    <div class="alert alert-warning py-2 small">لم يُعثر على وكيل بهذا المعرّف.</div>
                @elseif($agentArchive)
                    <div class="border rounded p-2 mb-3 small">
                        <div class="fw-bold mb-1">الوكيل #{{ $agentArchive['agent_user_id'] }} — {{ $agentArchive['name'] }}</div>
                        <div>عدد الورديات المسجلة: <strong>{{ $agentArchive['shifts_count'] }}</strong> · التسويات الأخيرة: <strong>{{ count($agentArchive['recent_settlements']) }}</strong> · وثائق الخزنة: <strong>{{ count($agentArchive['vault_documents']) }}</strong></div>
                    </div>
                @endif

                <h6 class="fw-bold small mb-2">آخر الحسابات المغلقة نظامياً ({{ count($closedAccounts) }})</h6>
                @if($closedAccounts === [])
                    <div class="small text-muted">لا توجد حسابات مغلقة.</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm mb-0 small">
                            <thead><tr><th>#</th><th>الاسم</th><th>تاريخ الإغلاق</th><th>السبب</th></tr></thead>
                            <tbody>
                            @foreach($closedAccounts as $ca)
                                <tr>
                                    <td>{{ $ca->id }}</td>
                                    <td>{{ trim(($ca->f_name ?? '') . ' ' . ($ca->l_name ?? '')) ?: '—' }}</td>
                                    <td>{{ $ca->lifecycle_changed_at }}</td>
                                    <td>{{ \Illuminate\Support\Str::limit((string) ($ca->lifecycle_reason ?? ''), 40) }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>

    {{-- ٥. الرقابة والامتثال: التجميد القانوني + التصدير المزدوج + فحص السلامة --}}
    <div class="row g-4 mb-4">
        {{-- التجميد القانوني (أربع عيون) --}}
        <div class="col-12 col-xl-4">
            <div class="card p-3 h-100">
                <h5 class="mb-2">⚖️ التجميد القانوني للسجلات (Legal Hold)</h5>
                <div class="small text-muted mb-3">يمنع إغلاق الحساب أو إتلاف الوثائق طوال فترة النزاع أو التحقيق، ويخضع لموافقة موظف ثانٍ.</div>

                @if($canRequestHold)
                    <form method="POST" action="{{ route('admin.amial.vault.legal-holds.store') }}" class="mb-3">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::ulid() }}">
                        <div class="row g-2">
                            <div class="col-6">
                                <select name="subject_type" class="form-select form-select-sm" required>
                                    <option value="user">حساب مستخدم (user)</option>
                                    <option value="transaction">معاملة (transaction)</option>
                                    <option value="journal_entry">قيد محاسبي (journal_entry)</option>
                                    <option value="archive_document">وثيقة خزنة (archive_document)</option>
                                    <option value="agent_profile">ملف وكيل (agent_profile)</option>
                                </select>
                            </div>
                            <div class="col-6">
                                <input type="text" name="subject_id" class="form-control form-control-sm" required placeholder="معرّف السجل">
                            </div>
                            <div class="col-12">
                                <input type="text" name="case_reference" class="form-control form-control-sm" placeholder="مرجع القضية / البلاغ (اختياري)">
                            </div>
                            <div class="col-12">
                                <input type="text" name="reason_ar" class="form-control form-control-sm" required minlength="5" placeholder="سبب التجميد القانوني (٥ أحرف على الأقل)">
                            </div>
                            <div class="col-12 d-grid">
                                <button type="submit" class="btn btn-sm btn-danger">طلب فرض تجميد قانوني (٤ عيون)</button>
                            </div>
                        </div>
                    </form>
                @endif

                <div class="small fw-bold mb-1">سجل التجميدات القانونية</div>
                @if($legalHoldsList === [])
                    <div class="small text-muted">لا توجد تجميدات مسجلة.</div>
                @else
                    @foreach($legalHoldsList as $lh)
                        <div class="border rounded p-2 mb-2 small">
                            <div class="d-flex justify-content-between">
                                <span><code>{{ $lh->subject_type }}:{{ $lh->subject_id }}</code></span>
                                <span class="badge {{ $lh->status === 'active' ? 'bg-danger' : 'bg-secondary' }}">{{ $lh->status }}</span>
                            </div>
                            <div class="text-muted">{{ $lh->reason_ar }}</div>
                            @if($lh->status === 'active' && $canRequestHold)
                                <form method="POST" action="{{ route('admin.amial.vault.legal-holds.release', ['id' => $lh->id]) }}" class="d-flex gap-1 mt-1">
                                    @csrf
                                    <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::ulid() }}">
                                    <input type="text" name="reason_ar" class="form-control form-control-sm" required minlength="5" placeholder="سبب رفع التجميد">
                                    <button type="submit" class="btn btn-xs btn-outline-secondary">طلب رفع</button>
                                </form>
                            @endif
                        </div>
                    @endforeach
                @endif
            </div>
        </div>

        {{-- تصدير الحزم الأرشيفية (أربع عيون) --}}
        <div class="col-12 col-xl-4">
            <div class="card p-3 h-100">
                <h5 class="mb-2">📦 تصدير الحزم الأرشيفية الموقّعة</h5>
                <div class="small text-muted mb-3">يُسجَّل في جدول التقارير المؤسسية ببصمة SHA-256 ولا يُتاح إلا بعد اعتماد الموظف الثاني.</div>

                @if($canRequestExport)
                    <form method="POST" action="{{ route('admin.amial.vault.exports.store') }}" class="mb-3">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::ulid() }}">
                        <div class="row g-2">
                            <div class="col-7">
                                <select name="scope_type" class="form-select form-select-sm" required>
                                    <option value="customer_360">ملف العميل الشامل 360°</option>
                                    <option value="agent_archive">أرشيف الوكيل وتسوياته</option>
                                    <option value="ledger_period">قيود فترة محاسبية</option>
                                    <option value="money_flow">تتبع حركة أموال</option>
                                    <option value="closed_accounts">سجل الحسابات المغلقة</option>
                                </select>
                            </div>
                            <div class="col-5">
                                <select name="format" class="form-select form-select-sm" required>
                                    <option value="pdf">PDF</option>
                                    <option value="csv">CSV</option>
                                    <option value="excel">Excel</option>
                                </select>
                            </div>
                            <div class="col-12">
                                <input type="text" name="target_ref" class="form-control form-control-sm" required placeholder="المعرّف أو الفترة المستهدفة">
                            </div>
                            <div class="col-12">
                                <input type="text" name="reason_ar" class="form-control form-control-sm" required minlength="5" placeholder="مبرر التصدير الرقابي">
                            </div>
                            <div class="col-12 d-grid">
                                <button type="submit" class="btn btn-sm btn-outline-primary">طلب تصدير خاضع للموافقة الثنائية</button>
                            </div>
                        </div>
                    </form>
                @endif

                <div class="small fw-bold mb-1">طلبات التصدير الأرشيفي الأخيرة</div>
                @if($recentExports === [])
                    <div class="small text-muted">لا توجد طلبات تصدير أرشيفية بعد.</div>
                @else
                    @foreach($recentExports as $ex)
                        <div class="border rounded p-2 mb-2 small d-flex justify-content-between align-items-center">
                            <span><code>{{ $ex->export_ulid }}</code> ({{ strtoupper((string) $ex->format) }})</span>
                            <span class="badge bg-secondary">{{ $ex->status }}</span>
                        </div>
                    @endforeach
                @endif
            </div>
        </div>

        {{-- فحص سلامة الأدلة الرقمية وسياسات الاحتفاظ --}}
        <div class="col-12 col-xl-4">
            <div class="card p-3 h-100">
                <h5 class="mb-2">🛡️ الأدلة الرقمية وفحص سلامة السجلات</h5>
                <div class="small text-muted mb-3">يفحص سلسلة التدقيق، توازن القيود المحاسبية لكل عملة، بصمات وثائق الخزنة، وتواقيع لقطات آلة الزمن.</div>

                @if($canRunIntegrity)
                    <form method="POST" action="{{ route('admin.amial.vault.integrity.run') }}" class="d-flex gap-2 mb-3">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::ulid() }}">
                        <select name="scope" class="form-select form-select-sm">
                            <option value="full">فحص شامل (كل المحاور الأربعة)</option>
                            <option value="audit_chain">سلسلة بصمات التدقيق</option>
                            <option value="ledger_zero_sum">توازن المدين والدائن بالدفتر</option>
                            <option value="vault_hashes">بصمات وثائق الخزنة SHA-256</option>
                            <option value="time_machine_parity">تواقيع لقطات آلة الزمن</option>
                        </select>
                        <button type="submit" class="btn btn-sm btn-dark">افحص الآن</button>
                    </form>
                @endif

                <div class="small fw-bold mb-1">آخر جولات الفحص</div>
                @foreach($integrityRuns as $ir)
                    <div class="border rounded p-2 mb-2 small d-flex justify-content-between align-items-center">
                        <span><code>{{ $ir->scope }}</code> — فُحص {{ $ir->checked_count }}</span>
                        <span class="badge {{ $ir->status === 'passed' ? 'bg-success' : 'bg-danger' }}">
                            {{ $ir->status === 'passed' ? 'سليم' : 'تعارض: ' . $ir->mismatch_count }}
                        </span>
                    </div>
                @endforeach

                <hr class="my-2">
                <div class="small fw-bold mb-1">سياسات الاحتفاظ النظامي الفعّالة</div>
                <ul class="small mb-0 ps-3">
                    @foreach(($metrics['retention_policies'] ?? []) as $pol)
                        <li>{{ $pol->label_ar }} — <strong>{{ $pol->min_retention_years }} سنوات</strong> (حذف تلقائي: لا)</li>
                    @endforeach
                </ul>
            </div>
        </div>
    </div>

</div>
@endsection
