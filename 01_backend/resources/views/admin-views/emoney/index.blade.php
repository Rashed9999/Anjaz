@extends('layouts.admin.app')
{{-- AMIAL-EMONEY-001: رصيد المنصّة — نظرة عامّة + إنشاء رصيد (كانت الواجهة مفقودة). --}}
@section('title', translate('رصيد المنصّة'))
@section('content')
<div class="content container-fluid" dir="rtl">
    <h4 class="fw-bold mb-3" style="color:var(--amial-primary)">🏦 {{ translate('رصيد المنصّة (E-Money)') }}</h4>

    {{-- نظرة عامّة --}}
    @php
        $cards = [
            ['label'=>'إجمالي الرصيد المُصدَر','value'=>$balance['total_balance'] ?? 0,'icon'=>'🏦','color'=>'#053391'],
            ['label'=>'الأموال المتداولة (محافظ المستخدمين)','value'=>$balance['used_balance'] ?? 0,'icon'=>'💳','color'=>'#1D4FB8'],
            ['label'=>'رصيد الخزينة (غير المتداول)','value'=>$balance['unused_balance'] ?? 0,'icon'=>'💰','color'=>'#12694E'],
            ['label'=>'أرباح الرسوم','value'=>$balance['total_earned'] ?? 0,'icon'=>'📈','color'=>'#B8860B'],
        ];
    @endphp
    <div class="row g-3 mb-4">
        @foreach($cards as $c)
        <div class="col-6 col-md-3">
            <div class="card h-100 border-0 shadow-sm" style="border-radius:14px;border-bottom:3px solid {{ $c['color'] }}">
                <div class="card-body py-3">
                    <span style="font-size:20px">{{ $c['icon'] }}</span>
                    <div class="fw-bold mt-1" style="font-size:18px;color:{{ $c['color'] }}">
                        {{ \App\CentralLogics\Helpers::set_symbol((float)$c['value']) }}
                    </div>
                    <small class="text-muted" style="font-size:11px">{{ translate($c['label']) }}</small>
                </div>
            </div>
        </div>
        @endforeach
    </div>

    {{-- ══════════════════════════════════════════════════════════════════
         AMIAL-OWNER-CONTROL-360 · C — **دليلُ التمويل قبل خلق المال.**
         الإصدارُ الفرديُّ المحروس كان يقبل مرجعًا نصّيًّا؛ والمرجعُ ليس
         إثباتَ وصول الأموال. هنا يُسجَّل مستندُ التوريد، ويتحقّق منه مشرفٌ
         آخر، ثم يُستهلك في معاملة الإصدار — لا يُستعمل مرّتين.
         ══════════════════════════════════════════════════════════════════ --}}
    <div class="card border-0 shadow-sm mb-4" style="border-radius:16px" data-testid="treasury-evidence">
        <div class="card-header border-0 d-flex justify-content-between align-items-center">
            <span class="fw-bold">📑 {{ translate('أدلّة تمويل الخزينة') }}</span>
            <span class="badge badge-soft-warning">{{ translate('الإصدار الفردي المحروس يتطلب دليلًا معتمدًا') }}</span>
        </div>
        <div class="card-body">
            <form method="POST" action="{{ route('admin.emoney.funding_evidence.store') }}" class="row g-2 mb-3">
                @csrf
                <div class="col-md-3">
                    <label class="form-label small">{{ translate('المصدر') }}</label>
                    <select name="funding_source" class="form-select" required>
                        @foreach (\App\Services\PlatformTreasuryService::FUNDING_SOURCES as $key => $src)
                            <option value="{{ $key }}">{{ $src['label'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small">{{ translate('مرجع سند التوريد') }}</label>
                    <input name="reference" class="form-control" maxlength="120" required placeholder="BANK-2026-0001">
                </div>
                <div class="col-md-2">
                    <label class="form-label small">{{ translate('المبلغ') }}</label>
                    <input name="amount" type="number" step="0.01" min="0.01" class="form-control" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label small">{{ translate('تاريخ الاستلام') }}</label>
                    <input name="received_at" type="date" max="{{ now()->toDateString() }}" class="form-control" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label small">{{ translate('بصمة المستند (SHA-256)') }}</label>
                    <input name="document_hash" class="form-control" pattern="[a-fA-F0-9]{64}" required
                           placeholder="64 hex">
                </div>
                <div class="col-md-10">
                    <label class="form-label small">{{ translate('ملاحظات') }}</label>
                    <input name="notes" class="form-control" maxlength="500" placeholder="{{ translate('كشف بنكي، إشعار تحويل، محضر تسليم…') }}">
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <button class="btn btn-outline-primary w-100">{{ translate('تسجيل الدليل') }}</button>
                </div>
            </form>

            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr>
                        <th>{{ translate('المرجع') }}</th><th>{{ translate('المصدر') }}</th>
                        <th>{{ translate('المبلغ') }}</th><th>{{ translate('الحالة') }}</th>
                        <th>{{ translate('سجّله') }}</th><th>{{ translate('تحقّق منه') }}</th>
                        <th>{{ translate('إجراء') }}</th>
                    </tr></thead>
                    <tbody>
                    @forelse ($fundingEvidence as $ev)
                        <tr>
                            <td class="text-monospace small">{{ $ev->reference }}</td>
                            <td class="small">{{ \App\Services\PlatformTreasuryService::FUNDING_SOURCES[$ev->funding_source]['label'] ?? $ev->funding_source }}</td>
                            <td class="fw-bold">{{ \App\CentralLogics\Helpers::set_symbol((float) $ev->amount) }} {{ $ev->currency }}</td>
                            <td>
                                @php($badge = ['pending'=>'warning','verified'=>'success','consumed'=>'secondary','rejected'=>'danger'][$ev->status] ?? 'secondary')
                                <span class="badge bg-{{ $badge }}">{{ $ev->status }}</span>
                            </td>
                            <td class="small">{{ $ev->recorder?->f_name ?? '—' }}</td>
                            <td class="small">{{ $ev->verifier?->f_name ?? '—' }}</td>
                            <td style="min-width:260px">
                                @if ($ev->status === 'pending')
                                    <form method="POST" action="{{ route('admin.emoney.funding_evidence.verify', $ev->evidence_ulid) }}" class="d-flex gap-1 mb-1">
                                        @csrf
                                        <input name="reason" class="form-control form-control-sm" placeholder="{{ translate('سبب الاعتماد') }}" required minlength="5" maxlength="255">
                                        <button class="btn btn-sm btn-success">{{ translate('اعتماد') }}</button>
                                    </form>
                                @endif
                                @if (in_array($ev->status, ['pending','verified'], true))
                                    <form method="POST" action="{{ route('admin.emoney.funding_evidence.reject', $ev->evidence_ulid) }}" class="d-flex gap-1">
                                        @csrf
                                        <input name="reason" class="form-control form-control-sm" placeholder="{{ translate('سبب الرفض') }}" required minlength="5" maxlength="255">
                                        <button class="btn btn-sm btn-outline-danger">{{ translate('رفض') }}</button>
                                    </form>
                                @endif
                                @if ($ev->status === 'consumed')
                                    <small class="text-muted">{{ translate('استُهلك في إصدار') }} {{ $ev->consumed_entry_ulid }}</small>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-muted text-center py-3">{{ translate('لا أدلّة تمويل مسجّلة بعد.') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-2">{{ $fundingEvidence->links() }}</div>
        </div>
    </div>

    {{-- إنشاء رصيد المنصّة --}}
    <div class="row justify-content-center">
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm" style="border-radius:16px">
                <div class="card-header border-0"><span class="fw-bold">{{ translate('إنشاء / شحن رصيد المنصّة') }}</span></div>
                <div class="card-body">
                    <div class="alert alert-warning small">
                        ⚠️ {{ translate('هذه العملية تُصدر رصيداً مقابل احتياطي خزينة موثق. المرجع والسبب إلزاميان، والقيد المزدوج وسجل التدقيق يُنشآن معاً.') }}
                    </div>
                    <form method="POST" action="{{ route('admin.emoney.store') }}" id="issuance"
                          data-threshold="{{ \App\Services\MoneyService::normalize((string) config('amial.treasury.approval_threshold', '0')) }}"
                          data-balance="{{ \App\Services\MoneyService::normalize($balance['unused_balance'] ?? 0) }}">
                        @csrf
                        {{-- AMIAL-TREASURY-SOURCE-001 — **يبدأ الطلبُ من
                             «أين وصل المالُ الحقيقيّ؟»**، والطرفُ المقابلُ
                             في الدفتر يتبع هذا الاختيار. وكلُّ إصدارٍ كان
                             يُقيَّد «نقدٌ في الخزينة» — كذبةٌ في ثلاثةٍ من
                             خمسة، ومن جرَد الخزنةَ وجدها ناقصةً بمقدار كلّ
                             إيداعٍ بنكيٍّ منذ النشأة. --}}
                        <div class="mb-3">
                            <label class="form-label">{{ translate('أين وصل المال الحقيقي؟') }}</label>
                            <select name="funding_source" class="form-select" required
                                    data-testid="emoney-funding-source">
                                @foreach (\App\Services\PlatformTreasuryService::FUNDING_SOURCES as $key => $src)
                                    <option data-account="{{ $src['account'] }}" value="{{ $key }}">{{ $src['label'] }}</option>
                                @endforeach
                            </select>
                            <div class="form-text">
                                {{ translate('الطرف المقابل في الدفتر يتبع هذا الاختيار — نقد الخزينة، أو رصيد بنكي، أو حقوق ملكية، أو حساب معلّق.') }}
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">{{ translate('المبلغ') }} (ر.ي)</label>
                            <input type="number" name="amount" step="0.01" min="0.01" class="form-control form-control-lg"
                                   required placeholder="0.00" style="font-weight:bold;color:var(--amial-primary)">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">{{ translate('مرجع الإثبات / سند التوريد') }}</label>
                            <input type="text" name="reference" maxlength="120" class="form-control" required
                                   placeholder="TREASURY-2026-0001">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">{{ translate('سبب الإصدار') }}</label>
                            <textarea name="reason" maxlength="500" class="form-control" rows="2" required
                                      placeholder="توريد نقد موثق إلى خزينة المنصة"></textarea>
                        </div>
                        @if(auth('user')->user()?->isPlatformOwner() && app(\App\Services\OwnerGovernanceService::class)->allowsDirect())
                            <div class="mb-3">
                                <label class="form-label">رمز المصادقة للإصدار الفردي المحروس (اختياري)</label>
                                <input type="password" name="owner_code" class="form-control" pattern="[0-9]{6}" maxlength="6" inputmode="numeric" autocomplete="one-time-code">
                                <div class="form-text">إدخال الرمز يطلب ترحيلًا مباشرًا ضمن السقوف المعتمدة للعملية واليوم والمصدر فقط. تحقق من وصول التمويل والمرجع والمعاينة قبل الإرسال. لا يشمل التصحيح المحاسبي أو تسوية الوكيل. تركه فارغًا يبقي المسار المعتاد.</div>
                            </div>
                        @endif
                        <output id="issuance-impact" class="alert alert-info d-block" aria-live="polite"></output>
                        <button type="submit" class="btn w-100 text-white" style="background:var(--amial-primary)">
                            <i class="tio-add-circle"></i> {{ translate('سجّل طلب الإصدار') }}
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
<section class="card p-3 mt-3">
    <h5>طلبات اعتماد الإصدار</h5>
    @forelse($issuances as $item)
        <div class="border-bottom py-2 text-break">
            {{ $item->request_number }} · سند {{ $item->payload['reference'] ?? '—' }} · {{ $item->payload['amount'] ?? '—' }} ر.ي
            · {{ ['pending'=>'بانتظار الاعتماد', 'approved'=>'مقبول', 'rejected'=>'مرفوض', 'expired'=>'منتهي', 'failed'=>'تعذّر التنفيذ'][$item->status] ?? $item->status }}
            @if($item->executed_at)
                · القيد {{ $linked['treasury:'.hash('sha256', $item->payload['reference'] ?? '')] ?? 'غير مرتبط' }}
            @endif
        </div>
    @empty
        <small>لا توجد طلبات</small>
    @endforelse
    {{ $issuances->links() }}
    <h5 class="mt-3">قيود الإصدار المنفذة</h5>
    @foreach($entries as $entry)
        <div class="border-bottom py-2 text-break">
            سند {{ $entry->metadata['reference'] ?? '—' }} · {{ $entry->total_amount }} {{ $entry->currency }}
            · {{ $entry->posted_at }} · القيد {{ $entry->entry_ulid }}
        </div>
    @endforeach
    {{ $entries->links() }}
</section>
@endsection

@push('script')
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
(() => {
    const form = document.getElementById('issuance');
    if (!form) return;
    const output = document.getElementById('issuance-impact');
    const units = value => {
        const [whole, part = ''] = value.replace(/^-/, '').split('.');
        return (value.startsWith('-') ? -1n : 1n) * BigInt(whole + part.padEnd(4, '0'));
    };
    const format = amount => {
        const digits = String(amount < 0n ? -amount : amount).padStart(5, '0');
        return (amount < 0n ? '-' : '') + digits.slice(0, -4) + '.' + digits.slice(-4);
    };
    function preview() {
        const raw = form.elements.amount.value;
        if (!/^\d+(\.\d{1,2})?$/.test(raw) || units(raw) <= 0n) {
            output.textContent = 'أدخل مبلغاً موجباً حتى منزلتين عشريتين.';
            return false;
        }
        const amount = units(raw);
        const source = form.elements.funding_source.selectedOptions[0];
        const mode = amount <= units(form.dataset.threshold) ? 'إصدار مباشر' : 'طلب يحتاج اعتماد مشرف ثانٍ';
        output.textContent = mode + ' • مدين ' + source.dataset.account + ' • دائن محفظة الإدارة ' + raw +
            ' ر.ي • الحالي ' + form.dataset.balance + ' ر.ي • الرصيد التقديري بعد الإصدار ' + format(units(form.dataset.balance) + amount) + ' ر.ي';
        return true;
    }
    form.addEventListener('input', preview);
    form.addEventListener('submit', event => {
        if (!preview() || !confirm(output.textContent + '\nمرجع السند ' + form.elements.reference.value + '\nهل تؤكد؟')) {
            event.preventDefault();
        }
    });
    preview();
})();
</script>
@endpush
