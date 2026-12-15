@extends('layouts.admin.app')
@section('title', 'Amial Control Center — مركز التحكم في أميال')

@section('content')
@php
    $total = count($features);
    $unconnected = $total - $connectedCount;
    $unknownBalances = count(array_filter($features, fn($f) => !($f['balance_verified'] ?? false)));
    $byKey = collect($features)->keyBy('key');
    $quickKeys = ['send_money', 'cash_out', 'cash_in', 'safe_payment', 'payment_requests', 'family_fund', 'donations', 'bill_pay', 'whatsapp_bot', 'receipts'];
    $emergencyKeys = $byKey->where('connected', true)->keys()->all();
    $pendingByKey = $requests->filter(fn($item) => $item->status === 'pending' && now()->lessThan($item->expires_at))->keyBy('feature_key');
    $activeTab = $section ?? 'home';
    $modeLabels = [
        'UNAVAILABLE' => 'السياسة غير متاحة',
        'RUNNING' => 'تشغيل طبيعي (استقبال مفتوح)',
        'PAUSE_NEW' => 'تصريف فقط — وقف استقبال الجديد',
        'MAINTENANCE' => 'وضع الصيانة',
        'EMERGENCY_LOCK' => 'قفل طوارئ',
    ];
@endphp

<style nonce="{{ request()->attributes->get('csp_nonce') }}">
.acc-root {font-family:Tahoma,Arial,sans-serif; color:#182b49; direction:rtl; padding:14px 0 28px}
.acc-shell {display:grid;grid-template-columns:minmax(0,1fr) 210px; gap:17px;direction:ltr;align-items:start}
.acc-body {direction:rtl;min-width:0}.acc-side{direction:rtl;position:sticky;top:15px;background:#fff;border:1px solid #e5ebf4;border-radius:16px;min-height:530px;padding:18px 11px;box-shadow:0 4px 22px #172d4a08}
.acc-brand{font-weight:800;font-size:16px;white-space:nowrap;direction:ltr;text-align:center;padding-bottom:22px;border-bottom:1px solid #edf1f6;margin-bottom:17px}
.acc-brand span{color:#0a88c6}.acc-nav-link{display:flex;align-items:center;gap:10px;text-decoration:none;color:#42516c;padding:12px 10px;margin:4px 0;border-radius:10px;font-size:13px;font-weight:700}
.acc-nav-link:hover,.acc-nav-link.active{color:#1661ce;background:#eaf2ff;text-decoration:none}
.acc-top{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:17px;flex-wrap:wrap}
.acc-top h1{font-size:25px;margin:0;font-weight:800;line-height:1.4}.acc-sub{margin:4px 0 0;color:#65748f;font-size:12px}
.acc-head-tag{border:1px solid #dce6f2;border-radius:8px;padding:8px 12px;background:#fff;color:#4a5c77;font-size:12px}
.acc-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:16px}
.acc-card,.acc-panel{background:white;border:1px solid #dfe7f1;border-radius:14px;box-shadow:0 4px 18px #19345507}
.acc-card{padding:15px;min-width:0}.acc-card .acc-k{font-size:12px;color:#65748f;font-weight:600}
.acc-card .acc-v{font-size:25px;font-weight:800;margin:7px 0 5px}
.acc-card.green{background:#f0fbf6;border-color:#ceefdf}.acc-card.orange{background:#fff8ed;border-color:#f5e6c9}
.acc-card.blue{background:#f2f7ff;border-color:#d7e8ff}.acc-card.red{background:#fff5f5;border-color:#f8dddd}
.acc-panel{padding:17px;margin-bottom:14px}.acc-panel-title{font-weight:800;font-size:15px;display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:15px}
.acc-panel-title small{font-weight:400;color:#72819a;font-size:11px}
.acc-platforms{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}
.acc-platform{border:1px solid #e3eaf3;background:#fbfcff;border-radius:11px;padding:14px;min-width:0}
.acc-platform strong{font-size:13px;display:block}.acc-platform p{font-size:11px;color:#6e7c93;line-height:1.7;margin:8px 0 13px;min-height:37px}
.acc-tag{display:inline-flex;align-items:center;justify-content:center;border-radius:100px;padding:4px 9px;font-size:10px;font-weight:800;white-space:nowrap}
.acc-tag.ok{color:#00885a;background:#e1f6ed}.acc-tag.warn{color:#ad6200;background:#fff0d5}.acc-tag.muted{color:#586783;background:#edf1f7}.acc-tag.bad{color:#c1273f;background:#ffebee}
.acc-list{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
.acc-switch-card{border:1px solid #e2e9f2;border-radius:11px;background:#fbfcff;padding:13px;display:flex;justify-content:space-between;align-items:center;gap:8px;min-height:84px}
.acc-switch-card strong{font-size:12px;display:block}.acc-switch-card small{font-size:10px;color:#63748f;display:block;margin-top:5px}
.acc-btn{border:0;border-radius:9px;padding:9px 13px;font-size:12px;font-weight:800;cursor:pointer;background:#236cda;color:white}
.acc-btn:hover{filter:brightness(.94)}.acc-btn:disabled{cursor:not-allowed;opacity:.5}
.acc-btn.light{background:#edf4ff;color:#225ab7}.acc-btn.danger{background:#fff1f1;color:#c9273e;border:1px solid #ffcdd5}
.acc-btn.green{background:#16a477}.acc-btn.sm{padding:6px 9px;font-size:11px}
.acc-btn.outline{background:#fff;color:#2e66bc;border:1px solid #d4e3fa}
.acc-split{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.acc-table-scroll{overflow:auto}.acc-table{width:100%;border-collapse:separate;border-spacing:0 7px;min-width:660px;font-size:12px}
.acc-table th{font-size:11px;color:#63738d;padding:9px}.acc-table td{background:#fbfcff;padding:11px 9px;vertical-align:middle;border-top:1px solid #e5eaf2;border-bottom:1px solid #e5eaf2}
.acc-table td:first-child{border-right:1px solid #e5eaf2;border-radius:0 9px 9px 0}.acc-table td:last-child{border-left:1px solid #e5eaf2;border-radius:9px 0 0 9px}
.acc-table tr.acc-selected td{background:#f2f7ff;border-color:#96bfff}
.acc-mute{color:#77859a;font-size:11px}.acc-toolbar{display:flex;gap:9px;flex-wrap:wrap;margin-bottom:15px}
.acc-field{border:1px solid #dce4f1;background:white;border-radius:9px;padding:9px 11px;font-size:12px;color:#34445f;min-width:140px}
.acc-flex{display:grid;grid-template-columns:minmax(0,2fr) minmax(250px,1fr);gap:13px}
.acc-details{padding:14px;border-radius:12px;background:#fafcff;border:1px solid #dfe8f6}
.acc-detail-line{display:flex;justify-content:space-between;align-items:center;gap:7px;padding:11px 0;border-bottom:1px solid #e9eef6;font-size:12px}
.acc-detail-line:last-child{border-bottom:0}.acc-notice{padding:12px 14px;border-radius:10px;background:#ecf5ff;border:1px solid #d7eaff;color:#2c527f;font-size:12px;line-height:1.8}
.acc-warning{background:#fff8ec;border-color:#f8e4c7;color:#935c18}.acc-danger{background:#fff1f1;border-color:#f4d4d8;color:#943c46}
.acc-dialog{border:1px solid #dbe6f3;border-radius:16px;padding:22px;max-width:540px;width:calc(100% - 32px);box-shadow:0 18px 55px #152a4a26;direction:rtl}
.acc-dialog::backdrop{background:#1227478c}.acc-dialog h3{margin:0 0 10px;font-size:18px;font-weight:800}
.acc-dialog textarea,.acc-dialog select{width:100%;border:1px solid #cad7e8;border-radius:9px;padding:11px;font-size:13px}
.acc-dialog textarea{min-height:105px;resize:vertical}
.acc-dialog .acc-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:14px}
.acc-dialog label{font-size:12px;color:#42536f;font-weight:700;display:block;margin:10px 0 7px}
.acc-status{padding:11px;margin-top:8px;display:none;border-radius:8px;font-size:12px}
.acc-status.visible{display:block}.acc-status.error{background:#ffedf0;color:#bd233c}.acc-status.success{background:#e3f7ed;color:#167851}
@media(max-width:1100px){.acc-shell{grid-template-columns:minmax(0,1fr)}.acc-side{position:static;grid-row:1;min-height:auto;display:flex;overflow:auto;gap:5px;padding:9px}.acc-brand{border:0;margin:0;padding:9px}.acc-nav-link{white-space:nowrap}.acc-grid,.acc-platforms{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:700px){.acc-grid,.acc-platforms,.acc-split,.acc-flex,.acc-list{grid-template-columns:1fr}.acc-top h1{font-size:21px}.acc-shell{gap:8px}.acc-panel{padding:12px}}
</style>

<div class="content container-fluid acc-root" data-testid="amial-control-center">
<div class="acc-shell">
<main class="acc-body">
    <header class="acc-top">
        <div>
            <h1>{{ $section === 'home' ? 'مركز التحكم في أميال' : ($section === 'services' ? 'التحكم التشغيلي بالخدمات' : 'الطوارئ والموافقات المزدوجة') }}</h1>
            <p class="acc-sub">إدارة مركزية للخدمات المالية والقنوات والقرارات التشغيلية الحيّة — مربوطة بحرّاس API ومعاملات قاعدة البيانات</p>
        </div>
        <span class="acc-head-tag">● البيئة: {{ app()->environment('production') ? 'الإنتاج' : 'غير الإنتاج' }} · حوكمة Maker-Checker نشطة</span>
    </header>

    @if(! $ready)
        <div class="acc-notice acc-danger mb-3" role="alert">
            قاعدة الموافقات غير مهيأة. تعرض اللوحة الحالات للقراءة فقط حتى يُطبّق الترحيل المعتمد.
        </div>
    @endif

    @if($canRequest && !config('amial.control_owner_id'))
        <div class="acc-notice mb-3">لم يُربط حساب المالك بعد. رقم حسابك الإداري #{{ auth('user')->id() }}. تبقى الموافقات المعتادة سارية حتى الربط.</div>
    @endif
    @if($ownerIdentity)
        <section class="acc-panel">
            <div class="acc-panel-title">حوكمة المالك <span class="acc-tag muted">{{ $governance['mode'] === 'solo' ? 'إدارة فردية' : 'إدارة جماعية' }}</span></div>
            <p>الإدارة الفردية تتيح القرارات المباشرة المسجلة بعد المصادقة. الإدارة الجماعية توقف استثناء المالك وتعيد تطبيق الفصل بين طالب القرار ومعتمده. لا يرفع أي وضع الضوابط المالية والقانونية الإلزامية.</p>
            @if($hasAuthenticator && $governance['revision'])
                <form id="owner-governance-form" method="POST" action="{{ route('admin.amial.control-center.governance.change') }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $governance['revision'] }}">
                    <label>الوضع المطلوب <select class="acc-field" name="mode"><option value="solo" @selected($governance['mode']==='solo')>فردية</option><option value="team" @selected($governance['mode']==='team')>جماعية</option></select></label>
                    <label>سبب التغيير <input class="acc-field" name="reason" required minlength="20" maxlength="500"></label>
                    <label>رمز المصادقة أو رمز الاسترداد <input class="acc-field" name="owner_code" type="password" required pattern="([0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})" maxlength="9" inputmode="text" autocomplete="one-time-code"></label>
                    <button class="acc-btn" type="submit">حفظ وضع الإدارة</button>
                    <p id="owner-governance-result" role="status"></p>
                </form>
            @else
                <p>يلزم تفعيل المصادقة الثنائية وتهيئة سجل الحوكمة.</p>
            @endif
        </section>
    @endif
    @if($owner && $hasAuthenticator)
        <div class="acc-notice mb-3">تحكم المالك المباشر · يسري قرار التشغيل والإيقاف والصيانة والقفل فور التحقق برمز جديد.</div>
    @elseif($owner)
        <a class="acc-notice" href="{{ route('admin.amial.2fa.page') }}">فعّل المصادقة الثنائية لقرارات المالك المباشرة</a>
    @endif
    <div class="acc-grid">
        <div class="acc-card green"><div class="acc-k">الخدمات الفعالة المرتبطة</div><div class="acc-v">{{ $activeCount }}</div><span class="acc-tag ok">من أصل {{ $connectedCount }} خدمة محروسة فعلياً</span></div>
        <div class="acc-card blue"><div class="acc-k">الخصائص المسجّلة</div><div class="acc-v">{{ $total }}</div><span class="acc-tag muted">كتالوج أميال</span></div>
        <div class="acc-card orange"><div class="acc-k">الموافقات المعلّقة</div><div class="acc-v">{{ $pendingCount }}</div><span class="acc-tag warn">قرارات تحتاج موظفًا ثانيًا</span></div>
        <div class="acc-card red"><div class="acc-k">مؤجلة / غير مربوطة</div><div class="acc-v">{{ $unconnected }}</div><span class="acc-tag bad">تشمل خدمات التجار المؤجلة</span></div>
    </div>

    @if($section === 'home')
        <section class="acc-panel">
            <div class="acc-panel-title">▤ المنصات ونطاق الإطلاق الحالي <small>العملاء + الوكلاء + موثّق + أنظمة أميال باي (التجار مؤجّلون)</small></div>
            <div class="acc-platforms">
                <div class="acc-platform"><strong>💳 أميال باي للعملاء</strong><p>التحويلات، السحب، طلبات المال، الدفع الآمن، الصندوق العائلي، التبرعات، الفواتير.</p><span class="acc-tag ok">{{ $connectedCount }} حارس خدمة متصل</span></div>
                <div class="acc-platform"><strong>👥 أميال الوكلاء</strong><p>شبابيك الإيداع والسحب النقدي وسياسات التسوية اليومية.</p><span class="acc-tag ok">محروس عبر cash_in / cash_out</span></div>
                <div class="acc-platform"><strong>🛡️ جسر موثّق والهوية</strong><p>أوضاع ترقية المستوى، مراجعة السكن، وإثبات ملكية الهاتف.</p><a class="acc-tag ok" href="{{ Route::has('admin.amial.runtime-settings.index') ? route('admin.amial.runtime-settings.index', ['tab' => 'muwathaq']) : '#' }}">متصل بالإعدادات التشغيلية</a></div>
                <div class="acc-platform"><strong>🏪 أميال أعمال (التجار)</strong><p>مؤجّل بقرار تشغيلي من مرحلة الإطلاق الحالية.</p><span class="acc-tag muted">مؤجّل — مجمد عن الجمهور</span></div>
            </div>
        </section>

        <section class="acc-panel">
            <div class="acc-panel-title">⚡ التحكم السريع بالخدمات الحيّة <a class="acc-btn outline sm" href="{{ route('admin.amial.control-center.services') }}">جدول جميع الخدمات</a></div>
            <div class="acc-list">
                @foreach($quickKeys as $key)
                    @php $f = $byKey->get($key); @endphp
                    @if($f)
                        @php
                            $mode = $f['mode'] ?? ($f['enabled'] ? 'RUNNING' : 'PAUSE_NEW');
                            $modeText = $modeLabels[$mode] ?? $mode;
                        @endphp
                        <div class="acc-switch-card" data-testid="control-{{ $key }}">
                            <div>
                                <strong>{{ $f['name_ar'] }}</strong>
                                <small>{{ $f['connected'] ? $modeText : 'غير مربوط بحارس API فعّال' }}</small>
                            </div>
                            @if($pendingByKey->has($key))
                                <a class="acc-btn outline sm" href="{{ route('admin.amial.control-center.emergency') }}#decision-{{ $pendingByKey[$key]->id }}">مراجعة الطلب #{{ $pendingByKey[$key]->id }}</a>
                            @elseif($f['connected'] && $ready && $canRequest)
                                <div style="display:flex;gap:6px;flex-wrap:wrap">
                                    <button class="acc-btn {{ $f['enabled'] ? 'danger' : 'green' }} sm js-change"
                                            data-key="{{ $f['key'] }}" data-name="{{ $f['name_ar'] }}"
                                            data-enabled="{{ $f['enabled'] ? '0' : '1' }}"
                                            data-current-mode="{{ $mode }}">
                                        {{ $f['enabled'] ? 'وقف الجديد / وضع التشغيل' : 'استئناف التشغيل' }}
                                    </button>
                                </div>
                            @else
                                <span class="acc-tag muted">{{ $f['connected'] ? 'عرض فقط' : 'غير متصل' }}</span>
                            @endif
                        </div>
                    @endif
                @endforeach
            </div>
        </section>

        <div class="acc-split">
            @include('admin-views.amial.control-center.partials.events')
            <section class="acc-panel">
                <div class="acc-panel-title">🛡️ مؤشرات سلامة وحوكمة التغيير</div>
                <div class="acc-detail-line"><strong>التحقق من الأموال المحتجزة</strong><span class="acc-tag {{ $unknownBalances ? 'warn' : 'ok' }}">{{ $unknownBalances ? $unknownBalances.' حالة غير مؤكدة' : 'متاح ومقاس' }}</span></div>
                <div class="acc-detail-line"><strong>الموافقة المزدوجة (Maker-Checker)</strong><span class="acc-tag ok">لطلبات الموظفين الحساسة</span></div>
                <div class="acc-detail-line"><strong>حماية الأموال القائمة (PAUSE_NEW)</strong><span class="acc-tag ok">الإلغاء والتسوية والاسترداد لا تُحجب</span></div>
                <div class="acc-detail-line"><strong>قفل المعاملات المالية</strong><span class="acc-tag ok">فحص على HTTP وداخل DB Transaction</span></div>
                <div class="acc-notice mt-3">إيقاف استقبال العمليات الجديدة (PAUSE_NEW) يمنع إنشاء عمليات جديدة فوراً مع إبقاء مسارات التسوية والإلغاء وصرف المبالغ المحتجزة مفتوحة حتى لا تُحبس أموال العملاء.</div>
            </section>
        </div>
    @elseif($section === 'services')
        <section class="acc-panel">
            <div class="acc-panel-title">▤ الخدمات والخصائص <small>{{ $total }} خاصية مسجلة ({{ $connectedCount }} مربوطة بحرّاس فعليين)</small></div>
            <div class="acc-toolbar">
                <input id="acc-search" class="acc-field" style="flex:1" placeholder="ابحث عن خدمة أو خاصية..." aria-label="بحث">
                <select id="acc-category" class="acc-field" aria-label="الفئة">
                    <option value="">الفئة: الكل</option><option value="financial">مالية</option><option value="merchant">تجارية (مؤجلة)</option><option value="channel">قنوات</option><option value="general">عامة</option>
                </select>
                <select id="acc-filter" class="acc-field" aria-label="حالة الربط">
                    <option value="">الحالة: الكل</option><option value="connected">مرتبطة</option><option value="unconnected">غير مرتبطة</option>
                </select>
            </div>
            <div class="acc-flex">
                <div class="acc-table-scroll">
                    <table class="acc-table" data-testid="control-services-table">
                        <thead><tr><th>الخاصية / الخدمة</th><th>الفئة</th><th>الوضع الحالي</th><th>الحوكمة</th><th>التحكم</th></tr></thead>
                        <tbody>
                        @foreach($features as $f)
                            @php
                                $mode = $f['mode'] ?? ($f['enabled'] ? 'RUNNING' : 'PAUSE_NEW');
                                $tagClass = ! $f['connected'] ? 'muted' : ($mode === 'RUNNING' ? 'ok' : ($mode === 'PAUSE_NEW' ? 'warn' : 'bad'));
                            @endphp
                            <tr data-feature-row tabindex="0" data-key="{{ $f['key'] }}" data-text="{{ mb_strtolower($f['name_ar'].' '.$f['key']) }}" data-category="{{ $f['category'] }}" data-connection="{{ $f['connected'] ? 'connected' : 'unconnected' }}">
                                <td><strong>{{ $f['name_ar'] }}</strong><div class="acc-mute">{{ $f['description_ar'] }}</div></td>
                                <td>{{ ['financial'=>'مالية','merchant'=>'تجارية','general'=>'عامة','channel'=>'قنوات'][$f['category']] ?? $f['category'] }}</td>
                                <td><span class="acc-tag {{ $tagClass }}">{{ $f['connected'] ? ($modeLabels[$mode] ?? $mode) : 'غير مربوط' }}</span></td>
                                <td><span class="acc-tag {{ $f['approval_required'] ? 'warn' : 'ok' }}">{{ $owner && $f['connected'] ? 'قرار المالك برمز المصادقة' : ($f['approval_required'] ? 'موافقة مزدوجة' : 'تنفيذ مباشر مدقّق') }}</span></td>
                                <td>
                                    @if($pendingByKey->has($f['key']))
                                        <a class="acc-btn outline sm" href="{{ route('admin.amial.control-center.emergency') }}#decision-{{ $pendingByKey[$f['key']]->id }}">مراجعة الطلب</a>
                                    @elseif($f['connected'] && $canRequest && $ready)
                                        <button class="acc-btn sm {{ $f['enabled'] ? 'danger' : 'green' }} js-change"
                                            data-key="{{ $f['key'] }}" data-name="{{ $f['name_ar'] }}"
                                            data-enabled="{{ $f['enabled'] ? '0' : '1' }}"
                                            data-current-mode="{{ $mode }}">
                                            {{ $f['enabled'] ? 'تغيير الوضع / إيقاف' : 'استئناف التشغيل' }}
                                        </button>
                                    @else
                                        <span class="acc-tag muted">غير متصل</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <aside class="acc-details">
                    <h4 id="acc-selected-name" style="font-size:15px;font-weight:800">تفاصيل الخدمة</h4>
                    <p class="acc-sub" id="acc-selected-desc">اختر خدمة من الجدول لمراجعة خصائصها.</p>
                    <div class="acc-detail-line"><strong>الوضع الحالي</strong><span id="acc-selected-state" class="acc-tag muted">غير محدد</span></div>
                    <div class="acc-detail-line"><strong>الربط الفعلي</strong><span id="acc-selected-link">—</span></div>
                    <div class="acc-detail-line"><strong>السياسة</strong><span id="acc-selected-policy">—</span></div>
                    <div class="acc-detail-line"><strong>التحقق المالي</strong><span id="acc-selected-balance">—</span></div>
                    <div class="acc-detail-line"><strong>آخر ملاحظة</strong><span id="acc-selected-note">—</span></div>
                    <div class="acc-notice mt-3">
                        <strong>أوضاع التشغيل الأربعة:</strong>
                        <div>RUNNING (تشغيل) · PAUSE_NEW (تصريف القائم فقط) · MAINTENANCE (صيانة) · EMERGENCY_LOCK (قفل طوارئ).</div>
                    </div>
                </aside>
            </div>
        </section>
    @else
        <div class="acc-notice mb-3">{{ $owner ? 'قرارك نافذ فور التحقق برمز المصادقة، دون انتظار موظف آخر.' : 'تخضع طلبات الموظفين الحساسة للموافقة المزدوجة.' }} إيقاف استقبال عمليات جديدة لا يلغي التسويات أو الاستردادات المستحقة للعملاء.</div>
        <section class="acc-panel">
            <div class="acc-panel-title">⚠️ إجراءات الطوارئ السريعة <small>لقفل استقبال العمليات الجديدة عند رصد خلل تشغيلي</small></div>
            <div class="acc-platforms" style="grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr))">
                @foreach($emergencyKeys as $key)
                    @php
                        $f = $byKey->get($key);
                        $mode = $f['mode'] ?? (($f['enabled'] ?? false) ? 'RUNNING' : 'PAUSE_NEW');
                    @endphp
                    @if($f)
                    <div class="acc-platform">
                        <strong>{{ $f['name_ar'] }}</strong>
                        <p>{{ $f['description_ar'] }}</p>
                        <div class="mb-2"><span class="acc-tag {{ $f['connected'] ? ($f['enabled'] ? 'ok' : 'bad') : 'muted' }}">{{ $f['connected'] ? ($modeLabels[$mode] ?? $mode) : 'غير مرتبط' }}</span></div>
                        @if($pendingByKey->has($key))
                            <a href="#decision-{{ $pendingByKey[$key]->id }}">مراجعة القرار المعلّق</a>
                            @if($owner && $hasAuthenticator && $f['connected'])
                                <button type="button" class="acc-btn danger sm js-change" data-key="{{ $key }}" data-name="{{ $f['name_ar'] }}" data-preferred-mode="{{ $pendingByKey[$key]->desired_mode ?? ($pendingByKey[$key]->desired_enabled ? 'RUNNING' : 'PAUSE_NEW') }}" data-override="1">قرار المالك بدل الطلب المعلّق</button>
                            @endif
                        @elseif($f['connected'] && $ready && $canRequest)
                            <button class="acc-btn {{ $f['enabled'] ? 'danger' : 'green' }} sm js-change"
                                data-key="{{ $key }}" data-name="{{ $f['name_ar'] }}"
                                data-enabled="{{ $f['enabled'] ? '0' : '1' }}"
                                data-current-mode="{{ $mode }}"
                                data-preferred-mode="{{ $f['enabled'] ? 'EMERGENCY_LOCK' : 'RUNNING' }}">
                                {{ $owner ? 'تغيير الحالة برمز المصادقة' : ($f['enabled'] ? 'طلب قفل طوارئ / تعليق' : 'طلب استئناف التشغيل') }}
                            </button>
                        @else
                            <span class="acc-mute">غير متصل</span>
                        @endif
                    </div>
                    @endif
                @endforeach
            </div>
        </section>
        <section class="acc-panel">
            <div class="acc-panel-title">👥 قرارات الموافقة المزدوجة (Maker-Checker) <small>طالب القرار لا يستطيع اعتماد طلبه</small></div>
            <div class="acc-table-scroll">
                <table class="acc-table" data-testid="control-approval-table">
                    <thead><tr><th>الطلب</th><th>الخدمة والوضع المطلوب</th><th>طالب التنفيذ</th><th>الحالة</th><th>الموافق الثاني</th><th>الإجراء</th></tr></thead>
                    <tbody>
                    @forelse($requests as $req)
                        @php
                            $reqTargetMode = $req->desired_mode ?? ($req->desired_enabled ? 'RUNNING' : 'PAUSE_NEW');
                        @endphp
                        <tr id="decision-{{ $req->id }}">
                            <td>#{{ $req->id }}<div class="acc-mute">{{ $req->created_at }}</div></td>
                            <td>
                                <strong>{{ $byKey->get($req->feature_key)['name_ar'] ?? $req->feature_key }}</strong>
                                <div class="acc-mute">الانتقال إلى: {{ $modeLabels[$reqTargetMode] ?? $reqTargetMode }}</div>
                            </td>
                            <td>{{ $requesterNames[$req->requested_by] ?? 'الموظف' }} #{{ $req->requested_by }}
                                <details><summary>تفاصيل الطلب</summary>
                                    <p style="white-space:normal;overflow-wrap:anywhere">{{ $req->reason }}</p>
                                    <div>انتهاء المهلة {{ $req->expires_at }} UTC</div>
                                    @if($req->review_note)<p>{{ $req->review_note }}</p>@endif
                                </details>
                            </td>
                            <td><span class="acc-tag {{ $req->status === 'pending' ? 'warn' : ($req->status === 'approved' ? 'ok' : 'bad') }}">{{ $req->status === 'pending' && now()->gte($req->expires_at) ? 'انتهت المهلة' : (['pending'=>'بانتظار الموافقة دون تنفيذ','cancelled'=>'أُلغي الطلب','superseded'=>'استُبدل بقرار فوري','approved'=>'اعتُمد','rejected'=>'رُفض'][$req->status] ?? $req->status) }}</span></td>
                            <td>{{ $req->reviewed_by ? 'الموظف #'.$req->reviewed_by : '—' }}</td>
                            <td>
                                @if($req->status === 'pending' && now()->lessThan($req->expires_at) && $canRequest && $owner && $hasAuthenticator)
                                    @if($canApprove && in_array($req->feature_key, \App\Services\ServiceControlRegistry::CONNECTED_KEYS,true))
                                        <button class="acc-btn green sm js-decide" data-request="{{ $req->id }}" data-decision="approve" data-owner="1">اعتماد بقرار المالك</button>
                                        <button class="acc-btn danger sm js-decide" data-request="{{ $req->id }}" data-decision="reject" data-owner="1">رفض بقرار المالك</button>
                                    @endif
                                    <button class="acc-btn danger sm js-decide" data-request="{{ $req->id }}" data-decision="cancel" data-owner="1">إلغاء الطلب بقرار المالك</button>
                                @elseif($req->status === 'pending' && now()->lessThan($req->expires_at) && $canRequest && (int)$req->requested_by === (int)auth('user')->id())
                                    <button class="acc-btn danger sm js-decide" data-request="{{ $req->id }}" data-decision="cancel">إلغاء طلبي</button>
                                @elseif($req->status === 'pending' && now()->lessThan($req->expires_at) && $canApprove && (int)$req->requested_by !== (int)auth('user')->id())
                                    <button class="acc-btn green sm js-decide" data-request="{{ $req->id }}" data-decision="approve">اعتماد</button>
                                    <button class="acc-btn danger sm js-decide" data-request="{{ $req->id }}" data-decision="reject">رفض</button>
                                @else
                                    <span class="acc-tag muted">{{ $req->status === 'pending' && now()->lessThan($req->expires_at) ? 'بانتظار موظف ثانٍ' : 'محفوظ' }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" style="text-align:center;color:#73829a">لا توجد طلبات قرارات مسجّلة.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </section>
        <div class="acc-split">
            @include('admin-views.amial.control-center.partials.events')
            <section class="acc-panel">
                <div class="acc-panel-title">🛡️ سلامة التنفيذ</div>
                <div class="acc-detail-line"><strong>التحقق من الأرصدة</strong><span class="acc-tag {{ $unknownBalances ? 'warn' : 'ok' }}">{{ $unknownBalances ? 'يتطلب تحققًا' : 'متاح' }}</span></div>
                <div class="acc-detail-line"><strong>توقيع القرار</strong><span class="acc-tag ok">{{ $governance['mode']==='solo' ? 'قرار مالك موثّق أو موظفان' : 'موظفان مختلفان' }}</span></div>
                <div class="acc-detail-line"><strong>فحص رقم مراجعة السياسة (Revision)</strong><span class="acc-tag ok">إلزامي لمنع القرارات المتقادمة</span></div>
                <div class="acc-detail-line"><strong>السجلات</strong><span class="acc-tag ok">مرتبطة بالموظف والسبب</span></div>
            </section>
        </div>
    @endif
</main>
<aside class="acc-side">
    <div class="acc-brand"><span>▥</span> Amial Control Center</div>
    <a href="{{ route('admin.amial.control-center.home') }}" class="acc-nav-link {{ $section === 'home' ? 'active' : '' }}">⌂ الرئيسية</a>
    <a href="{{ route('admin.amial.control-center.services') }}" class="acc-nav-link {{ $section === 'services' ? 'active' : '' }}">▤ الخدمات والخصائص</a>
    <a href="{{ route('admin.amial.control-center.emergency') }}" class="acc-nav-link {{ $section === 'emergency' ? 'active' : '' }}">⚠ الطوارئ والموافقات</a>
    @if(Route::has('admin.amial.runtime-settings.index'))
        <a href="{{ route('admin.amial.runtime-settings.index') }}" class="acc-nav-link">⚙ الإعدادات التشغيلية والتطبيق</a>
    @endif
    @if(Route::has('admin.amial.otp.page'))
        <a href="{{ route('admin.amial.otp.page') }}" class="acc-nav-link">✉ بوابات OTP والرسائل</a>
    @endif
    @if(auth('user')->user()?->hasPlatformPermission('platform.ops.view'))
        <a href="{{ route('admin.amial.ops.index') }}" class="acc-nav-link">◉ مراقبة العمليات</a>
    @endif
    <a href="{{ route('admin.maintenance.index') }}" class="acc-nav-link">⛭ الصيانة الأولية</a>
    <div class="acc-notice acc-warning" style="margin-top:22px;font-size:11px">
        <strong>مصدر الحقيقة:</strong> جدول سياسات التحكم `control_center_policies` المحروس على طبقة HTTP وداخل المعاملات المالية.
    </div>
</aside>
</div>
</div>

<dialog class="acc-dialog" id="acc-control-dialog" aria-labelledby="acc-dialog-title">
    <form id="acc-form" method="dialog">
        <h3 id="acc-dialog-title">طلب قرار تشغيلي</h3>
        <p class="acc-sub" id="acc-dialog-desc">يُفحص أثر القرار قبل تطبيقه.</p>

        <div id="acc-mode-wrap" style="display:none">
            <label for="acc-mode-select">الوضع التشغيلي المطلوب</label>
            <select id="acc-mode-select">
                <option value="RUNNING">تشغيل طبيعي — استقبال العمليات الجديدة مفتوح (RUNNING)</option>
                <option value="PAUSE_NEW">تصريف فقط — وقف استقبال الجديد وإبقاء التسويات والإلغاءات (PAUSE_NEW)</option>
                <option value="MAINTENANCE">صيانة — إشعار صيانة للعمليات الجديدة (MAINTENANCE)</option>
                <option value="EMERGENCY_LOCK">قفل طوارئ — حجب الاستقبال بقرار طارئ (EMERGENCY_LOCK)</option>
            </select>
        </div>

        <label for="acc-reason">سبب القرار التشغيلي (20 حرفًا على الأقل)</label>
        <textarea id="acc-reason" required minlength="20" maxlength="1000" placeholder="اكتب السبب التشغيلي والأثر المتوقع بوضوح لتوثيقه في سجل التدقيق"></textarea>
        <input hidden disabled id="owner-code" type="password" autocomplete="one-time-code" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" aria-label="رمز تطبيق المصادقة" placeholder="رمز تطبيق المصادقة من 6 أرقام">
        <div id="impact" class="acc-notice acc-warning mt-3"></div>
        <div id="acc-result" class="acc-status" role="status"></div>
        <div class="acc-actions">
            <button type="button" class="acc-btn outline" id="acc-cancel">إلغاء</button>
            <button type="submit" class="acc-btn" id="acc-confirm">إرسال القرار</button>
        </div>
    </form>
</dialog>

<script nonce="{{ request()->attributes->get('csp_nonce') }}">
(function () {
    'use strict';
    const modal = document.getElementById('acc-control-dialog');
    const form = document.getElementById('acc-form');
    const label = document.getElementById('acc-dialog-title');
    const desc = document.getElementById('acc-dialog-desc');
    const modeWrap = document.getElementById('acc-mode-wrap');
    const modeSelect = document.getElementById('acc-mode-select');
    const reason = document.getElementById('acc-reason');
    const result = document.getElementById('acc-result');
    const submit = document.getElementById('acc-confirm');
    const base = @json(url('admin/amial/control-center'));
    const token = @json(csrf_token());
    const governanceForm = document.getElementById('owner-governance-form');
    governanceForm?.addEventListener('submit', async event => {
        event.preventDefault();
        const fields = governanceForm.elements;
        const payload = {mode:fields.mode.value,revision:Number(fields.revision.value),reason:fields.reason.value.trim(),owner_code:fields.owner_code.value};
        fields.owner_code.value = '';
        const button = governanceForm.querySelector('button[type=submit]');
        const status = document.getElementById('owner-governance-result');
        button.disabled = true;
        try {
            const response = await fetch(base+'/governance',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':token},body:JSON.stringify(payload)});
            const body = await response.json();
            if (!response.ok || !body.success) throw new Error(body.message || 'تعذر تغيير الوضع');
            status.textContent = body.message;
            window.location.reload();
        } catch (error) { status.textContent = error.message; button.disabled = false; }
    });
    const features = @json($features);
    const modeLabels = @json($modeLabels);
    const owner = @json($owner);
    const direct = owner && @json($hasAuthenticator);
    const code = document.getElementById('owner-code');
    let action = null;
    function updateImpact() {
        const f = featureByKey.get(action.key);
        const immediate = (f && direct) || (action.type === 'approve' && action.ownerDecision && direct);
        code.value = '';
        code.hidden = code.disabled = !immediate;
        code.required = !code.hidden;
        const review = f && f.approval_required && !owner;
        submit.disabled = Boolean((f && owner && !direct) || (action.ownerDecision && !direct));
        submit.textContent = !f ? 'تأكيد القرار' : review ? 'إرسال للموافقة' : 'تطبيق فوري';
        document.getElementById('impact').textContent = !f ? '' : submit.disabled ? 'فعّل المصادقة الثنائية أولًا'
            : review ? 'الحالة الحالية تبقى نافذة حتى اعتماد موظف آخر.'
            : action.override ? 'سيحل قرارك محل الطلب المعلّق عند تغيير الوضع.' : 'يسري التغيير فور التأكيد.';
    }
    modeSelect.onchange = updateImpact;

    function openDialog(next) {
        action = next;
        reason.value = '';
        result.className = 'acc-status';
        result.textContent = '';

        if (next.type === 'approve') {
            modeWrap.style.display = 'none';
            label.textContent = (next.decision === 'cancel' ? 'إلغاء طلب التغيير #' : next.decision === 'approve' ? 'اعتماد طلب رقم #' : 'رفض طلب رقم #') + next.id;
            desc.textContent = next.decision === 'cancel' ? 'ستبقى حالة الخدمة كما هي. اكتب سبب إلغاء الطلب.' : next.ownerDecision ? 'قرار المالك موثّق برمز المصادقة؛ تبقى مراجعة حالة الخدمة ورقم نسختها إلزامية.' : 'الموافق الثاني يجب أن يكون مختلفًا عن طالب التغيير.';
        } else {
            modeWrap.style.display = 'block';
            const defaultTarget = next.preferredMode || (next.enabled ? 'RUNNING' : 'PAUSE_NEW');
            modeSelect.value = defaultTarget;
            label.textContent = 'تغيير الوضع التشغيلي: ' + next.name;
            desc.textContent = 'وقف استقبال العمليات الجديدة لا يجمّد التسويات أو الإلغاءات أو استرداد الأموال المحتجزة القائمة.';
        }

        modeSelect.disabled = false;
        updateImpact();
        modal.showModal();
        reason.focus();
    }

    document.querySelectorAll('.js-change').forEach(button => {
        button.addEventListener('click', () => openDialog({
            type: 'change',
            key: button.dataset.key,
            name: button.dataset.name,
            enabled: button.dataset.enabled === '1',
            override: button.dataset.override === '1',
            preferredMode: button.dataset.preferredMode || ''
        }));
    });
    document.querySelectorAll('.js-decide').forEach(button => {
        button.addEventListener('click', () => openDialog({
            type: 'approve', id: button.dataset.request, decision: button.dataset.decision, ownerDecision: button.dataset.owner === '1'
        }));
    });
    document.getElementById('acc-cancel').addEventListener('click', () => modal.close());

    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (!action || reason.value.trim().length < 20) {
            result.textContent = 'يجب توضيح السبب في 20 حرفًا على الأقل.';
            result.className = 'acc-status visible error';
            return;
        }
        const url = action.type === 'approve'
            ? base + '/approvals/' + encodeURIComponent(action.id) + (action.decision === 'cancel' ? '/cancel' : '')
            : base + '/features/' + encodeURIComponent(action.key);
        const chosenMode = modeSelect.value;
        const payload = action.type === 'approve'
            ? {decision: action.decision, reason: reason.value.trim()}
            : {mode: chosenMode, expected_revision: featureByKey.get(action.key)?.policy_revision, enabled: chosenMode === 'RUNNING' ? 1 : 0, reason: reason.value.trim()};
        if (!code.disabled) payload.owner_code = code.value;
        code.value = '';
        submit.disabled = true;
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':token},
                body: JSON.stringify(payload)
            });
            const body = await response.json();
            if (!response.ok || !body.success) throw new Error(body.message || 'تعذّر تنفيذ الطلب.');
            result.textContent = body.message;
            result.className = 'acc-status visible success';
            setTimeout(() => window.location.reload(), 900);
        } catch (err) {
            result.textContent = err.message;
            result.className = 'acc-status visible error';
            submit.disabled = false;
        }
    });

    const featureByKey = new Map(features.map(f => [f.key, f]));
    const selectedName = document.getElementById('acc-selected-name');
    function showDetails(key) {
        const f = featureByKey.get(key);
        if (!f || !selectedName) return;
        const m = f.mode || (f.enabled ? 'RUNNING' : 'PAUSE_NEW');
        document.getElementById('acc-selected-name').textContent = f.name_ar;
        document.getElementById('acc-selected-desc').textContent = f.description_ar || 'بدون وصف';
        const state = document.getElementById('acc-selected-state');
        state.textContent = f.connected ? (modeLabels[m] || m) : 'غير مرتبط';
        state.className = 'acc-tag ' + (f.connected ? (m === 'RUNNING' ? 'ok' : (m === 'PAUSE_NEW' ? 'warn' : 'bad')) : 'muted');
        document.getElementById('acc-selected-link').textContent = f.connected ? 'حارس API + قفل معاملة DB' : 'مؤجل / غير مربوط';
        document.getElementById('acc-selected-policy').textContent = owner && f.connected ? 'قرار المالك بعد التحقق' : f.approval_required ? 'موافقة مزدوجة (Maker-Checker)' : 'تنفيذ مباشر بصلاحية الإدارة';
        document.getElementById('acc-selected-balance').textContent = f.balance_verified
            ? 'القيمة المحتجزة: ' + f.outstanding_amount : 'غير مؤكد';
        document.getElementById('acc-selected-note').textContent = f.last_note || 'لا توجد';
        document.querySelectorAll('[data-feature-row]').forEach(row =>
            row.classList.toggle('acc-selected', row.dataset.key === key));
    }
    document.querySelectorAll('[data-feature-row]').forEach(row => {
        row.addEventListener('click', () => showDetails(row.dataset.key));
        row.addEventListener('keydown', event => {
            if (event.key === 'Enter') showDetails(row.dataset.key);
        });
    });
    if (document.querySelector('[data-feature-row]')) {
        showDetails(document.querySelector('[data-feature-row]').dataset.key);
    }

    const q = document.getElementById('acc-search');
    const category = document.getElementById('acc-category');
    const connection = document.getElementById('acc-filter');
    function filter() {
        const term = (q?.value || '').trim().toLowerCase();
        document.querySelectorAll('[data-feature-row]').forEach(row => {
            row.hidden = !(
                row.dataset.text.includes(term)
                && (!category?.value || category.value === row.dataset.category)
                && (!connection?.value || connection.value === row.dataset.connection)
            );
        });
    }
    [q,category,connection].filter(Boolean).forEach(el => el.addEventListener('input', filter));
})();
</script>
@endsection
