@extends('layouts.admin.app')
@section('title', translate('أرباح المنصّة'))
@section('content')
<div class="content container-fluid" dir="rtl">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h4 class="fw-bold mb-1">💰 {{ translate('أرباح المنصّة — من أين تأتي وأين تذهب') }}</h4>
            <div class="text-muted small">{{ translate('كل رقم هنا مقروءٌ من الدفتر لا من شاشةٍ تحسب بنفسها.') }}</div>
        </div>
        <a href="{{ route('admin.amial.fees.profit') }}" class="btn btn-sm btn-outline-secondary">← {{ translate('تقرير الرسوم التفصيلي') }}</a>
    </div>

    @if (($governanceMode ?? 'team') === 'solo')
        <div class="alert alert-info">
            {{ translate('وضع الإدارة الفردية: المالك المهيّأ يستطيع اعتماد سحب أرباح المنصة بعد تحقق المصادقة الثنائية، مع بقاء المطابقة والاحتياطي وإثبات التحويل إلزامية.') }}
        </div>
        @if (($ownerSolo ?? false) && !($ownerStepUpReady ?? false))
            <div class="alert alert-warning">{{ translate('فعّل المصادقة الثنائية وأكّدها على حساب المالك قبل اعتماد السحب الفردي.') }}</div>
        @endif
    @else
        <div class="alert alert-secondary">
            {{ translate('وضع الإدارة الجماعية: يجب أن يعتمد طلب السحب مسؤول آخر غير منشئ الطلب.') }}
        </div>
    @endif

    @if (!$assessment)
        <div class="alert alert-warning">{{ translate('تحتاج صلاحية «عرض المال» لرؤية الأرقام.') }}</div>
    @else
        {{-- مسار المال --}}
        <div class="card border-0 shadow-sm mb-3" style="border-radius:14px">
            <div class="card-body">
                <div class="d-flex flex-wrap gap-3 align-items-stretch small">
                    <div class="p-3 rounded" style="background:#eef4ff;flex:1;min-width:170px">
                        <div class="fw-bold">١) {{ translate('رسوم محقّقة') }}</div>
                        <div class="fs-5 money">{{ number_format((float) $assessment['settled_fees'], 2) }} ر.ي</div>
                        <div class="text-muted">{{ translate('تدخل حساب PLATFORM_FEE في الدفتر') }}</div>
                    </div>
                    <div class="align-self-center">→</div>
                    <div class="p-3 rounded" style="background:#f6f0ff;flex:1;min-width:170px">
                        <div class="fw-bold">٢) {{ translate('حقوق ملكية قابلة للتوزيع') }}</div>
                        <div class="fs-5 money">{{ number_format((float) $assessment['available'], 2) }} ر.ي</div>
                        <div class="text-muted">{{ translate('بعد خصم الموزَّع والاحتياطي وفائض النقد') }}</div>
                    </div>
                    <div class="align-self-center">→</div>
                    <div class="p-3 rounded" style="background:#fff6e6;flex:1;min-width:170px">
                        <div class="fw-bold">٣) {{ translate('أرباح معتمدة مستحقة لك') }}</div>
                        <div class="fs-5 money">{{ number_format((float) $assessment['payable'], 2) }} ر.ي</div>
                        <div class="text-muted">PLATFORM_PROFIT_PAYABLE</div>
                    </div>
                    <div class="align-self-center">→</div>
                    <div class="p-3 rounded" style="background:#eaf7ef;flex:1;min-width:170px">
                        <div class="fw-bold">٤) {{ translate('صُرف خارجيًا بإثبات') }}</div>
                        <div class="fs-5 money">{{ number_format((float) $assessment['distributed'], 2) }} ر.ي</div>
                        <div class="text-muted">{{ translate('إلى حسابك البنكي/محفظتك بمرجعٍ موثّق') }}</div>
                    </div>
                </div>
                <div class="row g-3 mt-2 small text-muted">
                    <div class="col-md-3">{{ translate('النقد المتاح') }}: <b>{{ number_format((float) $assessment['cash'], 2) }}</b></div>
                    <div class="col-md-3">{{ translate('الالتزامات') }}: <b>{{ number_format((float) $assessment['liabilities'], 2) }}</b></div>
                    <div class="col-md-3">{{ translate('الاحتياطي الأدنى') }}: <b>{{ $assessment['reserve'] ? number_format((float) $assessment['reserve'], 2) : '—' }}</b></div>
                    <div class="col-md-3">{{ translate('المصدر') }}: <b>{{ $assessment['policy_source'] ?? 'config' }}</b> · rev {{ $assessment['policy_revision'] ?? 0 }}</div>
                </div>
            </div>
        </div>

        {{-- ما يمنع السحب الآن --}}
        @if (!$readiness['ready'] || !empty($assessment['blockers']))
            <div class="alert alert-warning">
                <b>{{ translate('ما الذي يمنع إنشاء توزيع أرباح جديد؟') }}</b>
                <ul class="mb-0 mt-1 small">
                    @foreach ($readiness['missing'] as $m) <li>{{ $m }}</li> @endforeach
                    @foreach ($assessment['blockers'] as $b) <li>{{ translate('مانع محاسبيّ') }}: <code>{{ $b }}</code></li> @endforeach
                </ul>
            </div>
        @endif
        @if (!($readiness['ready'] ?? false) && ($canPay ?? false))
            <div class="alert alert-info">
                {{ translate('التوزيع الجديد متوقف، لكن توجد أرباح معتمدة مستحقة. يمكنك تسجيل صرفها بعد تنفيذ التحويل الخارجي فعليًا، ما دام المستفيد والاحتياطي والمطابقة المالية سليمة.') }}
            </div>
        @endif

        @if ($canManage)
            <div class="row g-3">
                {{-- سياسة التوزيع: تعديلها للمالك في وضع فردي موثّق فقط --}}
                @if ($canManageSettings ?? false)
                <div class="col-lg-5">
                    <div class="card border-0 shadow-sm h-100" style="border-radius:14px">
                        <div class="card-header border-0 fw-bold">{{ translate('سياسة التوزيع (من اللوحة)') }}</div>
                        <div class="card-body">
                            <form method="POST" action="{{ route('admin.amial.fees.profits.settings') }}">
                                @csrf
                                <input type="hidden" name="revision" value="{{ $readiness['settings']['revision'] }}">
                                <div class="form-check form-switch mb-3">
                                    <input class="form-check-input" type="checkbox" name="enabled" value="1" id="dist-enabled"
                                           @checked($readiness['settings']['enabled'])>
                                    <label class="form-check-label" for="dist-enabled">{{ translate('تفعيل توزيع الأرباح') }}</label>
                                </div>
                                <div class="mb-2">
                                    <label class="form-label small">{{ translate('مرجع المستفيد (آيبان/محفظة)') }}</label>
                                    <input name="beneficiary" class="form-control" maxlength="160"
                                           value="{{ $readiness['settings']['beneficiary'] }}" placeholder="YE00 0000 0000 0000 0000">
                                </div>
                                <div class="mb-2">
                                    <label class="form-label small">{{ translate('الاحتياطي الأدنى (لا يُصرف منه)') }}</label>
                                    <input name="reserve" class="form-control" inputmode="decimal"
                                           value="{{ $readiness['settings']['reserve'] }}" placeholder="500000">
                                </div>
                                <div class="mb-2">
                                    <label class="form-label small">{{ translate('سبب التغيير (10 أحرف)') }}</label>
                                    <input name="reason" class="form-control" maxlength="255" required minlength="10">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label small">{{ translate('رمز المصادقة أو رمز الاسترداد') }}</label>
                                    <input name="owner_code" class="form-control" inputmode="text" pattern="([0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})" maxlength="9" required autocomplete="one-time-code">
                                </div>
                                <button class="btn btn-primary w-100">{{ translate('حفظ السياسة') }}</button>
                                <div class="form-text mt-2">{{ translate('كل تغيير يُكتب في التدقيق الحرج مع القيم قبل/بعد.') }}</div>
                            </form>
                        </div>
                    </div>
                </div>
                @else
                    <div class="col-12">
                        @if ($isOwner ?? false)
                            @if (($governanceMode ?? 'team') === 'team')
                                <div class="alert alert-info">{{ translate('لتغيير سياسة توزيع الأرباح أو تفعيلها، حوّل وضع حوكمة المالك إلى «إدارة فردية» من مركز التحكم، ثم أكمل المصادقة الثنائية.') }}</div>
                            @else
                                <div class="alert alert-warning">{{ translate('فعّل المصادقة الثنائية وأكّدها على حساب المالك قبل تعديل سياسة الأرباح.') }}</div>
                            @endif
                        @else
                            <div class="alert alert-secondary">{{ translate('إعداد المستفيد والاحتياطي وتفعيل سياسة الأرباح محصور بالمالك؛ يمكنك تقديم طلبات السحب وإثبات الصرف حسب صلاحياتك.') }}</div>
                        @endif
                    </div>
                @endif

                {{-- طلب التوزيع --}}
                <div class="{{ ($canManageSettings ?? false) ? 'col-lg-7' : 'col-12' }}">
                    <div class="card border-0 shadow-sm mb-3" style="border-radius:14px">
                        <div class="card-header border-0 fw-bold">{{ translate('سحب أرباح المنصة — بدء طلب السحب') }}</div>
                        <div class="card-body">
                            <form method="POST" action="{{ route('admin.amial.fees.profits.request') }}" class="row g-2">
                                @csrf
                                <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                <div class="col-md-4">
                                    <label class="form-label small">{{ translate('المبلغ') }}</label>
                                    <input name="amount" class="form-control" inputmode="decimal" required
                                           placeholder="{{ number_format((float) $assessment['available'], 2, '.', '') }}">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label small">{{ translate('مرجع القرار') }}</label>
                                    <input name="reference" class="form-control" maxlength="160" required placeholder="PROFIT-2026-01">
                                </div>
                                <div class="col-md-4 d-flex align-items-end">
                                    <button class="btn btn-primary w-100"
                                            @disabled(!($readiness['ready'] ?? false) || !empty($assessment['blockers'] ?? []))>
                                        {{ translate('بدء سحب الأرباح') }}
                                    </button>
                                </div>
                                <div class="col-12">
                                    <label class="form-label small">{{ translate('السبب (10 أحرف)') }}</label>
                                    <input name="reason" class="form-control" maxlength="500" required minlength="10">
                                </div>
                                @if ($ownerStepUpReady ?? false)
                                    <div class="col-12">
                                        <label class="form-label small">{{ translate('رمز المصادقة أو رمز الاسترداد لتأكيد السحب') }}</label>
                                        <input name="owner_code" type="password" class="form-control" inputmode="text"
                                               pattern="([0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})" maxlength="9"
                                               required autocomplete="one-time-code">
                                    </div>
                                @endif
                            </form>
                            @if (($ownerStepUpReady ?? false))
                                <div class="form-text mt-2">{{ translate('في وضع الإدارة الفردية، إدخال رمز المالك يعتمد تخصيص الأرباح فورًا في نفس العملية. التحويل البنكي الفعلي لا يتم من داخل المنصة.') }}</div>
                            @elseif (($governanceMode ?? 'team') === 'solo')
                                <div class="form-text mt-2">{{ translate('فعّل المصادقة الثنائية على حساب المالك لاعتماد السحب مباشرة؛ وإلا سيبقى الطلب بانتظار معتمد مخوّل.') }}</div>
                            @else
                                <div class="form-text mt-2">{{ translate('في وضع الفريق يبقى الطلب بانتظار اعتماد مسؤول آخر. لا يُرسل البنك تحويلًا آليًا من هذه الشاشة.') }}</div>
                            @endif
                        </div>
                    </div>

                    <div class="card border-0 shadow-sm" style="border-radius:14px">
                        <div class="card-header border-0 fw-bold">{{ translate('تأكيد وصول السحب وإثبات التحويل') }}</div>
                        <div class="card-body">
                            <p class="small text-muted">{{ translate('بعد تنفيذ التحويل فعليًا إلى حساب المستفيد خارج المنصة، أدخل مرجع البنك أو سند الصرف هنا. لا تسجل صرفًا لم يحدث.') }}</p>
                            <form method="POST" action="{{ route('admin.amial.fees.profits.pay') }}" class="row g-2">
                                @csrf
                                <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                <div class="col-md-3">
                                    <label class="form-label small">{{ translate('رقم طلب التخصيص') }}</label>
                                    <input name="allocation_id" class="form-control" inputmode="numeric" required>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small">{{ translate('من أين خرج المال') }}</label>
                                    <select name="cash_account" class="form-select">
                                        <option value="TREASURY_BANK">{{ translate('الحساب البنكي') }}</option>
                                        <option value="TREASURY_CASH_RESERVE">{{ translate('نقد الخزينة') }}</option>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small">{{ translate('مرجع الحوالة') }}</label>
                                    <input name="proof" class="form-control" maxlength="160" required placeholder="SWIFT/إشعار تحويل">
                                </div>
                                <div class="col-md-3 d-flex align-items-end">
                                    <button class="btn btn-outline-success w-100"
                                            @disabled(!($canPay ?? false))>
                                        {{ translate('تأكيد الصرف وتسجيله') }}
                                    </button>
                                </div>
                                <div class="col-12">
                                    <label class="form-label small">{{ translate('السبب') }}</label>
                                    <input name="reason" class="form-control" maxlength="500" required minlength="10">
                                </div>
                                @if ($ownerStepUpReady ?? false)
                                    <div class="col-12">
                                        <label class="form-label small">{{ translate('رمز المصادقة أو رمز الاسترداد لتأكيد الصرف') }}</label>
                                        <input name="owner_code" type="password" class="form-control" inputmode="text"
                                               pattern="([0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})" maxlength="9"
                                               required autocomplete="one-time-code">
                                    </div>
                                @endif
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    @endif

    {{-- السجل --}}
    <div class="row g-3 mt-1">
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm" style="border-radius:14px">
                <div class="card-header border-0 fw-bold">{{ translate('طلبات التوزيع والصرف') }}</div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 align-middle">
                        <thead><tr>
                            <th>#</th><th>{{ translate('النوع') }}</th><th>{{ translate('المبلغ') }}</th>
                            <th>{{ translate('الحالة') }}</th><th>{{ translate('القرار') }}</th>
                        </tr></thead>
                        <tbody>
                        @forelse ($requests as $r)
                            <tr>
                                <td>{{ $r->id }}</td>
                                <td class="small">{{ $r->action_type }}</td>
                                <td class="money">{{ number_format((float) ($r->payload['amount'] ?? 0), 2) }}</td>
                                <td><span class="badge bg-{{ $r->status === 'approved' ? 'success' : ($r->status === 'pending' ? 'warning' : 'secondary') }}">{{ $r->status }}</span></td>
                                <td style="min-width:220px">
                                    @if ($r->status === 'pending' && ($canDecide ?? false)
                                        && ((int) $r->maker_admin_id !== (int) auth('user')->id()
                                            || (($ownerSolo ?? false) && ($ownerStepUpReady ?? false))))
                                        <form method="POST" action="{{ route('admin.amial.fees.profits.decide', $r->id) }}" class="d-flex flex-wrap gap-1">
                                            @csrf
                                            <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                            <input name="note" class="form-control form-control-sm" placeholder="{{ translate('سبب القرار (10 أحرف على الأقل للمالك)') }}" required minlength="{{ ($ownerSolo ?? false) ? 10 : 5 }}" maxlength="500">
                                            @if ($ownerSolo ?? false)
                                                <input name="owner_code" type="password" class="form-control form-control-sm" inputmode="text"
                                                       pattern="([0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})" maxlength="9"
                                                       placeholder="{{ translate('رمز 2FA أو رمز الاسترداد') }}" required autocomplete="one-time-code">
                                            @endif
                                            <button name="decision" value="approve" class="btn btn-sm btn-success">{{ translate('اعتماد السحب') }}</button>
                                            <button name="decision" value="reject" class="btn btn-sm btn-outline-danger">{{ translate('رفض') }}</button>
                                        </form>
                                    @elseif ($r->status === 'pending' && ($ownerSolo ?? false)
                                        && (int) $r->maker_admin_id === (int) auth('user')->id()
                                        && !($ownerStepUpReady ?? false))
                                        <small class="text-warning">{{ translate('فعّل المصادقة الثنائية على حساب المالك لاعتماد هذا الطلب.') }}</small>
                                    @else
                                        <small class="text-muted">{{ $r->checker_note ?? '—' }}</small>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-4">{{ translate('لا طلبات بعد') }}</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm" style="border-radius:14px">
                <div class="card-header border-0 fw-bold">{{ translate('قيود الدفتر') }}</div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>{{ translate('النوع') }}</th><th>{{ translate('المبلغ') }}</th><th>{{ translate('القيد') }}</th></tr></thead>
                        <tbody>
                        @forelse ($entries as $e)
                            <tr>
                                <td class="small">{{ $e->source_type }}</td>
                                <td class="money">{{ number_format((float) $e->total_amount, 2) }}</td>
                                <td class="text-monospace small">{{ \Illuminate\Support\Str::limit($e->entry_ulid, 10, '…') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="text-center text-muted py-4">{{ translate('لا قيود بعد') }}</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
