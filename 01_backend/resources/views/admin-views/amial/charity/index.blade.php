@extends('layouts.admin.app')

{{-- AMIAL-CHARITY-ADMIN-UI-002 — **لوحةُ التبرّعات كاملةً.**

     ══════════════════════════════════════════════════════════════════
     **الثمن الذي دُفع:** فتح صاحبُ المشروع اللوحة فوجد جدولاً واحداً
     عالقاً على «جارٍ التحميل…»، وقال: «لا يوجد إنشاء تبرّعات… يجب إنشاء
     تبرّعات مع التفاصيل من صور ومبلغ وتاريخ… ويجب إظهار المتبرّعين
     وطريقة سحب المال».

     **والخادمُ كان كاملاً منذ زمن**: إنشاءُ منظّمةٍ · إنشاءُ حملةٍ
     باستهدافٍ وصورةِ غلافٍ ومعرضٍ ومهلة · اعتمادٌ وإيقاف · توليدُ تسوية.
     **وواجهتُه كانت جدولَ منظّماتٍ بثلاثة أزرار.** مبنيٌّ ولا يُوصَل
     إليه — نمطُ العطل الأكثر تكراراً هنا.

     والمتبرّعون وحدَهم كانوا ناقصين من الخادم أيضاً، فأُضيفت نقطتُهم.
     ══════════════════════════════════════════════════════════════════ --}}

@section('title', translate('لوحة التبرعات'))

@section('content')
@include('admin-views.amial.partials.review-link',['reviewArea'=>'charities'])

<div class="content container-fluid" dir="rtl">
    <h4 class="fw-bold mb-3" style="color:var(--amial-primary)">🎗️ {{ translate('لوحة التبرعات — الجمعيات الخيرية') }}</h4>

    <div class="row g-2 mb-3" id="charity-dashboard" aria-live="polite">
        <div class="col-6 col-lg-3"><div class="card card-body"><small>الحملات المتاحة للتبرع</small><h4 id="charity-active">—</h4></div></div>
        <div class="col-6 col-lg-3"><div class="card card-body"><small>إجمالي الحملات</small><h4 id="charity-campaigns">—</h4></div></div>
        <div class="col-6 col-lg-3"><div class="card card-body"><small>عدد المتبرعين الفريدين</small><h4 id="charity-donors">—</h4></div></div>
        <div class="col-6 col-lg-3"><div class="card card-body"><small>التبرعات المكتملة حسب المنطقة</small><div id="charity-totals">—</div></div></div>
        <div class="col-12 text-danger small" id="charity-dashboard-error"></div>
    </div>
    <ul class="nav nav-tabs mb-3" role="tablist">
        <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-orgs" type="button">الجمعيات</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-camps" type="button">الحملات</button></li>
        <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-settle" type="button">سحب المال (التسويات)</button></li>
    </ul>

    <div class="tab-content">

        {{-- ═══ الجمعيات ═══ --}}
        <div class="tab-pane fade show active" id="tab-orgs">
            <div class="card mb-3">
                <div class="card-header"><h5 class="card-header-title mb-0">➕ جمعية جديدة</h5></div>
                <div class="card-body">
                    <form id="org-form" data-testid="org-create-form">
                        <div class="row g-2">
                            <div class="col-md-4"><label class="form-label small">الاسم بالعربيّة *</label>
                                <input name="name_ar" class="form-control" required maxlength="200"></div>
                            <div class="col-md-4"><label class="form-label small">رقم الترخيص *</label>
                                <input name="license_number" class="form-control" required maxlength="100"></div>
                            <div class="col-md-4"><label class="form-label small">هاتف التواصل *</label>
                                <input name="contact_phone" class="form-control" required dir="ltr"></div>
                            <div class="col-md-6"><label class="form-label small">البريد الإلكتروني</label><input name="contact_email" type="email" maxlength="255" class="form-control" dir="ltr"></div>
                            <div class="col-md-6"><label class="form-label small">عنوان الجمعية</label><input name="address_ar" maxlength="500" class="form-control"></div>
                            <div class="col-12"><label class="form-label small">الوصف *</label>
                                <textarea name="description_ar" class="form-control" rows="2" required maxlength="5000"></textarea></div>
                            <div class="col-md-4"><label class="form-label small">البنك</label>
                                <input name="bank_name" class="form-control"></div>
                            <div class="col-md-4"><label class="form-label small">رقم الحساب البنكيّ</label>
                                <input name="bank_account_number" class="form-control" dir="ltr"></div>
                            <div class="col-md-4"><label class="form-label small">صاحب الحساب</label>
                                <input name="bank_account_holder" class="form-control"></div>
                            {{-- AMIAL-CHARITY-UPLOAD-001 — من الجهاز هنا أيضاً.
                                 فالشكوى واحدةٌ في النموذجين، ولا معنى لأن
                                 يُرفع غلافُ الحملة ويُلصق شعارُ الجمعيّة. --}}
                            <div class="col-md-6"><label class="form-label small">شعار الجمعية</label>
                                <input type="file" id="org-logo-file" class="form-control"
                                       accept="image/jpeg,image/png,image/webp" data-testid="org-logo-file">
                                <input type="hidden" name="logo_url" id="org-logo-url">
                                <div class="mt-2" id="org-logo-preview"></div></div>
                            <div class="col-md-6"><label class="form-label small">صورة الغلاف</label>
                                <input type="file" id="org-cover-file" class="form-control"
                                       accept="image/jpeg,image/png,image/webp" data-testid="org-cover-file">
                                <input type="hidden" name="cover_image_url" id="org-cover-url">
                                <div class="mt-2" id="org-cover-preview"></div></div>
                        </div>
                        <button class="btn btn-primary mt-3" type="submit">إنشاء الجمعية</button>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h5 class="card-header-title mb-0">الجمعيات</h5></div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0" id="orgsTable">
                        <thead class="thead-light"><tr>
                            <th>الجمعية</th><th>الحالة</th><th>الحملات</th>
                            <th>إجمالي التبرعات</th><th>إجراءات</th>
                        </tr></thead>
                        <tbody><tr><td colspan="5" class="text-muted">جارٍ التحميل…</td></tr></tbody>
                    </table>
                </div>
                <div class="card-footer d-flex justify-content-between align-items-center" id="orgs-pagination"></div>
            </div>
        </div>

        {{-- ═══ الحملات ═══ --}}
        <div class="tab-pane fade" id="tab-camps">
            <div class="card mb-3">
                <div class="card-header"><h5 class="card-header-title mb-0">➕ حملة تبرّع جديدة</h5></div>
                <div class="card-body">
                    <form id="camp-form" data-testid="campaign-create-form">
                        <div class="row g-2">
                            <div class="col-md-4"><label class="form-label small">الجمعية *</label>
                                <select name="org_ulid" id="camp-org" class="form-select" required></select></div>
                            <div class="col-md-4"><label class="form-label small">التصنيف *</label>
                                <select name="category_id" id="camp-cat" class="form-select" required></select></div>
                            <div class="col-md-4"><label class="form-label small">المبلغ المستهدف *</label>
                                <input name="target_amount" type="number" min="1" step="1" class="form-control" required></div>
                            <div class="col-12"><label class="form-label small">عنوان الحملة *</label>
                                <input name="title_ar" class="form-control" required maxlength="200"></div>
                            <div class="col-12"><label class="form-label small">الوصف *</label>
                                <textarea name="description_ar" class="form-control" rows="2" required maxlength="5000"></textarea></div>
                            {{-- AMIAL-CHARITY-META-001 — **بدايةٌ ونهاية.** كان
                                 النموذجُ يسأل عن الانتهاء وحده، فحملةٌ تُجهَّز
                                 مقدَّماً تُنشر ساعةَ اعتمادها لا ساعةَ موسمها. --}}
                            <div class="col-md-3"><label class="form-label small">تاريخ البداية</label>
                                <input name="start_at" type="date" class="form-control">
                                <div class="form-text">فارغٌ = تبدأ فور الاعتماد.</div></div>
                            <div class="col-md-3"><label class="form-label small">تاريخ الانتهاء</label>
                                <input name="deadline_at" type="date" class="form-control">
                                <div class="form-text">بعد الغد فأبعد.</div></div>
                            <div class="col-md-3"><label class="form-label small">عدد المستفيدين</label>
                                <input name="beneficiary_count" type="number" min="1" class="form-control"></div>
                            <div class="col-md-3"><label class="form-label small">الموقع</label>
                                <input name="location_ar" class="form-control" maxlength="200"></div>

                            {{-- **العلامات.** «عاجل» حكمٌ إداريّ يرفع الحملةَ في
                                 ترتيب التطبيق ويضع عليها شارةً حمراء — لا وصفٌ
                                 تكتبه الجمعيّةُ عن نفسها. --}}
                            <div class="col-12">
                                <div class="border rounded p-2 d-flex flex-wrap gap-4">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" value="1"
                                               name="is_urgent" id="camp-urgent" data-testid="campaign-urgent">
                                        <label class="form-check-label" for="camp-urgent">
                                            <span class="badge bg-danger">عاجل</span>
                                            <small class="text-muted d-block">يتصدّر قائمة التطبيق</small>
                                        </label>
                                    </div>
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" value="1"
                                               name="is_featured" id="camp-featured" data-testid="campaign-featured">
                                        <label class="form-check-label" for="camp-featured">
                                            <span class="badge bg-warning text-dark">مميّزة</span>
                                            <small class="text-muted d-block">تظهر في شريط الواجهة</small>
                                        </label>
                                    </div>
                                </div>
                            </div>

                            {{-- AMIAL-CHARITY-UPLOAD-001 — **من الجهاز لا برابط.**
                                 مكتبُ جمعيّةٍ لا يملك مستضيفَ صور، فطلبُ رابطٍ
                                 يعني حملةً بلا صورة — أو لا حملةَ أصلاً. --}}
                            <div class="col-md-6">
                                <label class="form-label small">صورة الغلاف</label>
                                <input type="file" id="camp-cover-file" class="form-control"
                                       accept="image/jpeg,image/png,image/webp"
                                       data-testid="campaign-cover-file">
                                <input type="hidden" name="cover_image_url" id="camp-cover-url">
                                <div class="mt-2" id="camp-cover-preview"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small">صور إضافية</label>
                                <input type="file" id="camp-gallery-file" class="form-control" multiple
                                       accept="image/jpeg,image/png,image/webp"
                                       data-testid="campaign-gallery-file">
                                <div class="form-text">عشرةٌ حدّاً أقصى · ٥ ميغابايت للصورة.</div>
                                <div class="mt-2 d-flex flex-wrap gap-2" id="camp-gallery-preview"></div>
                            </div>
                        </div>
                        <button class="btn btn-primary mt-3" type="submit"
                                data-testid="campaign-submit">إرسال للاعتماد</button>
                        <button class="btn btn-outline-primary mt-3" type="submit" name="save_as_draft" value="1">حفظ كمسودة</button>
                        <button class="btn btn-outline-secondary mt-3" type="button" id="campaign-preview">معاينة الحملة</button>
                        <button class="btn btn-outline-secondary mt-3" type="reset">إلغاء</button>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h5 class="card-header-title mb-0">الحملات</h5></div>
                <div class="card-body">
                    <form id="charity-campaign-search" class="row g-2">
                        <div class="col"><input class="form-control" name="q" maxlength="200" placeholder="بحث باسم الحملة أو رقمها" aria-label="بحث الحملات"></div>
                        <div class="col-auto"><select name="status" class="form-select" aria-label="حالة الحملة">
                            <option value="">جميع الحالات</option><option value="pending_approval">بانتظار الاعتماد</option>
                            <option value="active">نشطة</option><option value="paused">متوقفة</option>
                            <option value="completed">مكتملة</option>
                        </select></div>
                        <div class="col-auto"><button class="btn btn-primary" type="submit">بحث وتصفية</button></div>
                        <div class="col-auto"><button class="btn btn-outline-secondary" type="reset">مسح البحث</button></div>
                    </form>
                </div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0" id="campsTable">
                        <thead class="thead-light"><tr>
                            <th>الحملة</th><th>الجمعية</th><th>الاكتمال</th>
                            <th>المتبرّعون</th><th>الحالة</th><th>إجراءات</th>
                        </tr></thead>
                        <tbody><tr><td colspan="6" class="text-muted">جارٍ التحميل…</td></tr></tbody>
                    </table>
                </div>
                <div class="card-footer d-flex justify-content-between align-items-center" id="camps-pagination"></div>
            </div>
        </div>

        {{-- ═══ التسويات: كيف يخرج المال إلى الجمعية ═══ --}}
        <div class="tab-pane fade" id="tab-settle">
            <div class="alert alert-soft-info">
                <strong>كيف يخرج مالُ التبرّعات:</strong>
                يتبرّع المستخدمُ من محفظته فيُخصم فوراً ويُضاف إلى رصيد الحملة،
                وتحتفظ المنصّةُ برسمها. ثمّ تُولَّد <strong>تسويةٌ لفترةٍ محدّدة</strong>
                تجمع صافي المستحقات. <strong>إنشاء التسوية لا يصرف المال.</strong>
                يصرفها مسؤول آخر مخوّل، أو المالك في الوضع الفردي بعد التحقق من هويته. اختر محفظة الجمعية أو الوكيل للصرف الداخلي.
                خيار البنك يوثّق حوالة منفذة سابقاً فقط.
            </div>

            <div class="card mb-3">
                <div class="card-header"><h5 class="card-header-title mb-0">توليد تسوية</h5></div>
                <div class="card-body">
                    <form id="settle-form" data-testid="settlement-form">
                        <div class="row g-2 align-items-end">
                            <div class="col-12 col-xl-5"><label class="form-label small">الجمعية *</label>
                                <select name="org_ulid" id="settle-org" class="form-select" required></select></div>
                            <div class="col-6 col-xl-3"><label class="form-label small">من *</label>
                                <input name="period_start" type="date" class="form-control" required></div>
                            <div class="col-6 col-xl-3"><label class="form-label small">إلى *</label>
                                <input name="period_end" type="date" class="form-control" required></div>
                            <div class="col-12 d-flex flex-wrap gap-2">
                                <button class="btn btn-outline-primary" type="button" id="settlement-preview-button">معاينة المستحقات</button>
                                <button class="btn btn-primary" type="submit">إنشاء التسوية</button>
                            </div>
                            <div class="col-12" id="settlement-preview-result" aria-live="polite"></div>
                        </div>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><h5 class="card-header-title mb-0">التسويات</h5></div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0" id="settleTable">
                        <thead class="thead-light"><tr>
                            <th>الجمعية</th><th>الفترة</th><th>الصافي</th>
                            <th>الحالة</th><th>قناة الصرف</th><th>أُنشئت</th><th></th>
                        </tr></thead>
                        <tbody><tr><td colspan="7" class="text-muted">جارٍ التحميل…</td></tr></tbody>
                    </table>
                </div>
                <div class="card-footer d-flex justify-content-between align-items-center" id="settle-pagination"></div>
            </div>
        </div>
    </div>

    {{-- لوحُ المتبرّعين --}}
    <div class="modal fade" id="donors-modal" tabindex="-1" aria-hidden="true">
      <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title">متبرّعو الحملة</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="إغلاق"></button>
          </div>
          <div class="modal-body" id="donors-body" data-testid="donors-body">جارٍ التحميل…</div>
        </div>
      </div>
    </div>

    {{-- AMIAL-CHARITY-PAYOUT-001 — **لوحُ صرف المال.**

         ثلاثُ قنواتٍ لا واحدة، والمستلمُ يُطلب برقم هاتفه لا برقمه
         الداخليّ. ونافذةُ المشروع لا نافذةُ المتصفّح: هذا نموذجٌ فيه
         خياراتٌ وحقول، و`prompt` لا تحمل غيرَ سطرٍ واحد. --}}
    <div class="modal fade" id="payout-modal" tabindex="-1" aria-hidden="true">
      <div class="modal-dialog">
        <div class="modal-content">
          <form id="payout-form" data-testid="payout-form">
            <div class="modal-header">
              <h5 class="modal-title">صرف مال التبرّعات</h5>
              <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="إغلاق"></button>
            </div>
            <div class="modal-body">
              <div class="alert alert-soft-warning mb-3">
                المبلغ المستحقّ: <b id="payout-amount" data-testid="payout-amount">—</b> ر.ي.
                <div class="small mt-1">
                  يُخصم من <b>عهدة التبرّعات</b> في الدفتر، ولا يُصرف مرّتين.
                </div>
              </div>
              <input type="hidden" name="_ulid" id="payout-ulid">
              <fieldset id="payout-owner" hidden disabled class="mb-3">
                <legend class="h6">صرف المالك في الوضع الفردي</legend>
                <input type="hidden" name="expected_amount" id="payout-expected">
                <label class="form-label" for="payout-reason">سبب الصرف (10 أحرف على الأقل)</label>
                <textarea class="form-control" name="owner_reason" id="payout-reason" required minlength="10" maxlength="255"></textarea>
                <label class="form-label mt-2" for="payout-code">رمز المصادقة أو رمز الاسترداد</label>
                <input class="form-control" type="password" inputmode="text" id="payout-code" name="owner_code"
                       autocomplete="one-time-code" required pattern="([0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})" maxlength="9">
              </fieldset>
              <div class="mb-2">
                <label class="form-label small">قناة الصرف *</label>
                <select name="method" id="payout-method" class="form-select" required>
                  <option value="wallet">إلى محفظة أميال باي — يُشحن الرصيد فوراً</option>
                  <option value="agent">عبر وكيل — يدفع نقداً ويأخذ رصيداً مقابله</option>
                  <option value="bank">تسجيل حوالة بنكية منفّذة خارج المنصة</option>
                </select>
              </div>
              <div class="mb-2" id="payout-recipient-wrap">
                <label class="form-label small">رقم هاتف المستلم *</label>
                <input name="recipient_phone" id="payout-recipient" class="form-control" dir="ltr"
                       placeholder="7XXXXXXXX">
                <div class="form-text" id="payout-recipient-hint">رقم محفظة الجمعية المطابق لرقمها الموثّق.</div>
              </div>
              <div class="mb-2" id="payout-reference-wrap">
                <label class="form-label small">رقم مرجع الحوالة البنكية *</label>
                <input name="reference" id="payout-reference" class="form-control" minlength="3" maxlength="100"
                       placeholder="الرقم الصادر من البنك">
                <div class="form-text">لا يُطلب لصرف المحفظة أو الوكيل؛ المنصة تنشئ مرجع التتبع تلقائياً.</div>
              </div>
              <div class="mb-0">
                <label class="form-label small">ملاحظات</label>
                <textarea name="notes" class="form-control" rows="2" maxlength="500"></textarea>
              </div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">إلغاء</button>
              <button type="submit" class="btn btn-success" data-testid="payout-submit">صرف</button>
            </div>
          </form>
        </div>
      </div>
    </div>
</div>
@endsection

@push('script')
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
(() => {
    const base = '{{ url('admin/amial/charity') }}';
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c =>
        ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const fmt = (n) => Number(n || 0).toLocaleString('en-US', {maximumFractionDigits: 4});

    let orgs = [];
    let orgsPage = 1;
    let campsPage = 1;
    const charityOwner = @json(app(\App\Services\ControlCenterService::class)->isControlOwner(auth('user')->user()) && app(\App\Services\OwnerGovernanceService::class)->allowsDirect());
    async function ownerDirective() {
        const reason = await amialDialog.request('سبب قرار المالك المباشر (10 أحرف على الأقل)', {title: 'قرار المالك'});
        if (!reason || reason.trim().length < 10 || reason.length > 255) return null;
        const code = await amialDialog.request('أدخل رمز المصادقة من 6 أرقام أو رمز الاسترداد', {title: 'تأكيد هوية المالك', inputType: 'password'});
        if (!code || !/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/.test(code)) return null;
        return {owner_code: code, owner_reason: reason.trim()};
    }
    let campaignSearch = '';
    let campaignStatus = '';
    let settlePage = 1;

    function renderPagination(containerId, pag, onPage) {
        const el = document.getElementById(containerId);
        if (!el) return;
        const total = Number(pag?.total ?? 0);
        const perPage = Number(pag?.per_page ?? 20) || 20;
        const current = Number(pag?.current_page ?? 1) || 1;
        const last = Math.max(1, Math.ceil(total / perPage));

        el.innerHTML = `
            <small class="text-muted">صفحة ${current} من ${last} (الإجمالي: ${fmt(total)})</small>
            <div class="btn-group btn-group-sm">
                <button type="button" class="btn btn-outline-secondary" data-pg-prev ${current <= 1 ? 'disabled' : ''}>السابق</button>
                <button type="button" class="btn btn-outline-secondary" data-pg-next ${current >= last ? 'disabled' : ''}>التالي</button>
            </div>`;
        el.querySelector('[data-pg-prev]')?.addEventListener('click', () => {
            if (current > 1) onPage(current - 1);
        });
        el.querySelector('[data-pg-next]')?.addEventListener('click', () => {
            if (current < last) onPage(current + 1);
        });
    }

    async function loadVerifiedOrgsDropdown() {
        const selects = ['camp-org', 'settle-org'].map(id => document.getElementById(id));
        try {
            const list = [];
            let page = 1;
            let last = 1;
            do {
                const j = await api(`${base}/organizations?status=verified&page=${page}`);
                list.push(...pick(j, 'organizations', 'items', 'orgs').filter(o => o.verification_status === 'verified' && o.is_active !== false));
                const p = j.meta?.pagination ?? j.pagination;
                last = Math.max(1, Math.ceil(Number(p?.total ?? 0) / Number(p?.per_page || 20)));
                page++;
            } while (page <= last);
            const opts = list.length
                ? list.map(o => `<option value="${esc(o.org_ulid ?? o.ulid)}">${esc(o.name_ar ?? o.name)}</option>`).join('')
                : '<option value="">— لا جمعيات موثّقة بعد —</option>';
            for (const el of selects) {
                const previous = el.value;
                el.innerHTML = opts;
                if ([...el.options].some(o => o.value === previous)) el.value = previous;
                el.disabled = !list.length;
            }
        } catch (e) {
            for (const el of selects) {
                el.innerHTML = `<option value="">تعذّر تحميل الجمعيات: ${esc(e.message)}</option>`;
                el.disabled = true;
            }
        }
    }

    async function api(url, opts = {}) {
        // مفتاح التفرّد تضيفه `amial-idempotency.js` المحمّل من قالب الإدارة
        // قبل هذا الملف. ذلك الملف يملك fallback للـ WebView القديم؛ النداء
        // المباشر لـ crypto.randomUUID كان يرمي قبل أن يصل زر الإيقاف/التسوية
        // إلى الخادم، ويحوّل زرّاً حقيقياً إلى زرٍ يوهم المستخدم بالعمل.
        const headers = {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf};
        const r = await fetch(url, {
            headers,
            ...opts,
        });
        const j = await r.json();
        if (!r.ok || j.success === false) {
            const error = new Error(j.message || ('خطأ ' + r.status));
            if (r.status === 422 && j.success === false) error.payoutCode = j.code;
            throw error;
        }
        return j;
    }

    const pick = (j, ...keys) => {
        for (const k of keys) {
            if (j?.meta?.[k]) return j.meta[k];
            if (j?.data?.[k]) return j.data[k];
            if (j?.[k]) return j[k];
        }
        return [];
    };

    // ── الجمعيات ───────────────────────────────────────────────────
    async function loadOrgs(page = orgsPage) {
        orgsPage = page;
        const tb = document.querySelector('#orgsTable tbody');
        try {
            const j = await api(`${base}/organizations?page=${page}`);
            orgs = pick(j, 'organizations', 'items', 'orgs');

            tb.innerHTML = orgs.length ? orgs.map(o => `
                <tr>
                    <td><b>${esc(o.name_ar ?? o.name ?? '')}</b>
                        <small class="text-muted d-block text-monospace">${esc(o.org_ulid ?? o.ulid ?? '')}</small></td>
                    <td><span class="badge badge-soft-secondary">${esc(o.verification_status ?? o.status ?? '—')}</span></td>
                    <td>${fmt(o.campaigns_count ?? o.total_campaigns)}</td>
                    <td>${fmt(o.total_collected ?? o.total_donations)}</td>
                    <td>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-org-details="${esc(o.org_ulid ?? o.ulid)}">عرض</button>
                        ${['suspended', 'rejected'].includes(o.verification_status) ? `<button type="button" class="btn btn-sm btn-success" data-org-act="verify" data-ulid="${esc(o.org_ulid ?? o.ulid)}">إعادة التوثيق</button>` : ''}
                        ${o.verification_status === 'pending_verification' ? `<button class="btn btn-sm btn-success" data-org-act="verify" data-ulid="${esc(o.org_ulid ?? o.ulid)}">اعتماد</button>
                        <button class="btn btn-sm btn-outline-danger" data-org-act="reject" data-ulid="${esc(o.org_ulid ?? o.ulid)}">رفض</button>` : ''}
                        ${o.verification_status === 'verified' ? `<button class="btn btn-sm btn-outline-secondary" data-org-act="suspend" data-ulid="${esc(o.org_ulid ?? o.ulid)}">تعليق</button>` : ''}
                    </td>
                </tr>`).join('')
                : '<tr><td colspan="5" class="text-muted">لا جمعيات بعد — أنشئ واحدة من الأعلى</td></tr>';

            renderPagination('orgs-pagination', j.meta?.pagination ?? j.pagination, loadOrgs);
            await loadVerifiedOrgsDropdown();
        } catch (e) {
            tb.innerHTML = `<tr><td colspan="5" class="text-danger">${esc(e.message)}</td></tr>`;
        }
    }

    // ── الحملات ────────────────────────────────────────────────────
    let campsCache = [];
    async function loadCamps(page = campsPage) {
        campsPage = page;
        const tb = document.querySelector('#campsTable tbody');
        try {
            const j = await api(`${base}/campaigns?${new URLSearchParams({page, q: campaignSearch, status: campaignStatus})}`);
            const camps = pick(j, 'campaigns', 'items');
            campsCache = camps;   // AMIAL-OWNER-CONTROL-360: التعديل يحتاج قيم الصفّ كاملة

            tb.innerHTML = camps.length ? camps.map(c => {
                const target = Number(c.target_amount || 0);
                const cur = Number(c.current_amount || 0);
                // **نسبةُ الاكتمال تُحسب من المبلغين** لا من عمودٍ مخزَّن.
                // وهدفٌ صفرٌ لا يُقسم عليه — تُقال «بلا هدف».
                const pct = target > 0 ? Math.min(100, Math.round((cur / target) * 100)) : null;

                // **العلاماتُ تُرى حيث تُتَّخذ القرارات** — ولوحةٌ تُخزّن
                // «عاجل» ولا تعرضه تجعل المديرَ يعيد ضبطَ ما ضبطه.
                const tags = [
                    c.is_urgent ? '<span class="badge bg-danger">عاجل</span>' : '',
                    c.is_featured ? '<span class="badge bg-warning text-dark">مميّزة</span>' : '',
                    c.category?.name_ar
                        ? `<span class="badge badge-soft-info">${esc(c.category.name_ar)}</span>` : '',
                ].filter(Boolean).join(' ');

                const window_ = [
                    c.start_at ? `من ${esc(String(c.start_at).slice(0, 10))}` : '',
                    c.deadline_at ? `إلى ${esc(String(c.deadline_at).slice(0, 10))}` : '',
                ].filter(Boolean).join(' · ');

                return `<tr>
                    <td>
                        @if(auth('user')->user()?->hasPlatformPermission('platform.approvals.decide'))
                        ${c.status === 'active' ? `<button class="btn btn-sm btn-outline-danger mb-1" data-camp-act="pause" data-ulid="${esc(c.campaign_ulid)}">إيقاف الحملة</button>` : ''}
                        ${c.status === 'paused' ? `<button class="btn btn-sm btn-success mb-1" data-camp-act="approve" data-ulid="${esc(c.campaign_ulid)}">استئناف الحملة</button>` : ''}
                        @endif
                        ${c.cover_image_url
                            ? `<img src="${esc(c.cover_image_url)}" alt="" loading="lazy"
                                    style="width:56px;height:40px;object-fit:cover;border-radius:6px"
                                    class="float-start ms-2">` : ''}
                        <b>${esc(c.title_ar ?? '')}</b>
                        <div class="mt-1">${tags || '<span class="text-muted small">بلا علامات</span>'}</div>
                        ${window_ ? `<small class="text-muted d-block">${window_}</small>` : ''}
                        <small class="text-muted d-block text-monospace">${esc(c.campaign_ulid ?? '')}</small></td>
                    <td><small>${esc(c.organization?.name_ar ?? '—')}</small></td>
                    <td style="min-width:160px">
                        ${pct === null
                            ? '<span class="text-muted small">بلا هدف محدَّد</span>'
                            : `<div class="progress" style="height:16px">
                                 <div class="progress-bar bg-success" style="width:${pct}%">${pct}%</div>
                               </div>
                               <small class="text-muted">${fmt(cur)} / ${fmt(target)}</small>`}
                    </td>
                    <td>${fmt(c.donor_count)}</td>
                    <td><span class="badge badge-soft-secondary">${esc(c.status ?? '')}</span></td>
                    <td>
                        <button class="btn btn-sm btn-outline-primary" data-donors="${esc(c.campaign_ulid)}">المتبرّعون</button>
                        ${c.status === 'draft' ? `<button class="btn btn-sm btn-outline-primary" data-camp-act="edit" data-ulid="${esc(c.campaign_ulid)}">تعديل المسودة</button>` : ''}
                        ${c.status === 'draft' ? `<button class="btn btn-sm btn-primary" data-camp-act="submit" data-ulid="${esc(c.campaign_ulid)}">إرسال للاعتماد</button>` : ''}
                        ${c.status === 'pending_approval' ? `<button class="btn btn-sm btn-success" data-camp-act="approve" data-ulid="${esc(c.campaign_ulid)}">اعتماد</button>` : ''}
                        {{-- AMIAL-OWNER-CONTROL-360 — رفضٌ يبقى في السجلّ، لا حذفٌ يمحو السبب --}}
                        ${c.status === 'pending_approval' ? `<button class="btn btn-sm btn-outline-danger" data-camp-act="reject" data-ulid="${esc(c.campaign_ulid)}">رفض</button>` : ''}
                        ${c.status === 'rejected' ? `<button class="btn btn-sm btn-outline-primary" data-camp-act="reopen" data-ulid="${esc(c.campaign_ulid)}">إعادة للتصحيح</button>` : ''}
                        ${['active', 'paused'].includes(c.status) ? `<button class="btn btn-sm btn-outline-warning" data-camp-act="close" data-ulid="${esc(c.campaign_ulid)}">إغلاق (اكتمل/انتهى)</button>` : ''}
                        ${['active', 'paused'].includes(c.status) ? `<button class="btn btn-sm btn-outline-danger" data-camp-act="cancel" data-ulid="${esc(c.campaign_ulid)}">إلغاء نهائي</button>` : ''}
                        ${['completed', 'cancelled', 'rejected'].includes(c.status) ? `<button class="btn btn-sm btn-outline-secondary" data-camp-act="archive" data-ulid="${esc(c.campaign_ulid)}">أرشفة</button>` : ''}

                        ${c.status === 'paused' ? `<button class="btn btn-sm btn-outline-danger" data-camp-act="delete" data-ulid="${esc(c.campaign_ulid)}">حذف</button>` : ''}
                    </td>
                </tr>`;
            }).join('') : '<tr><td colspan="6" class="text-muted">لا حملات بعد</td></tr>';
            renderPagination('camps-pagination', j.meta?.pagination ?? j.pagination, loadCamps);
        } catch (e) {
            tb.innerHTML = `<tr><td colspan="6" class="text-danger">${esc(e.message)}</td></tr>`;
        }
    }

    async function loadCats() {
        try {
            const j = await api(`${base}/categories`);
            const cats = pick(j, 'categories', 'items');
            const icons = {
                emergency: '🚨', food: '🍚', medical: '🏥', water: '💧', home: '🏠',
                school: '📚', child: '🧒', mosque: '🕌', heart: '❤️',
            };
            document.getElementById('camp-cat').innerHTML = cats.map(c =>
                `<option value="${c.id}">${icons[c.icon] ?? '•'} ${esc(c.name_ar ?? c.code)}</option>`
            ).join('');
        } catch (e) {
            // **الغيابُ يُقال بسببه** — «لا تصنيفات» وحدها تُقرأ «الجدولُ
            // فارغ»، وقد يكون المسارُ ساقطاً. والفرقُ يغيّر ما يُفعل.
            document.getElementById('camp-cat').innerHTML =
                `<option value="">— تعذّر جلبُ التصنيفات: ${esc(e.message)} —</option>`;
        }
    }

    const payoutReasons = new Map([
        ['OWNER_2FA_REQUIRED', 'فعّل المصادقة الثنائية للمالك أولاً.'],
        ['OWNER_CODE_INVALID', 'الرمز غير صالح أو استُخدم سابقاً. استخدم رمزاً جديداً.'],
        ['OWNER_FORBIDDEN', 'تعذر التحقق من صلاحية المالك. حدّث القائمة.'],
        ['OWNER_REASON_REQUIRED', 'اكتب سبب الصرف في عشرة أحرف على الأقل.'],
        ['OWNER_VERIFY_UNAVAILABLE', 'خدمة تحقق المالك غير متاحة حالياً.'],
        ['STALE_PAYOUT', 'تغيّرت بيانات التسوية. راجع حالتها ومبلغها.'],
        ['ORG_NOT_VERIFIED', 'يجب أن تكون الجمعية نشطة وموثقة.'],
        ['INVALID_PAYOUT_RECIPIENT', 'راجع أهلية المستفيد ورقم حسابه. لا يمكن الصرف لحساب المالك.'],
        ['SECOND_OPERATOR_REQUIRED', 'أنت منشئ هذه التسوية ووضع الإدارة الحالي هو وضع الفريق؛ يلزم منفّذ آخر. إذا كنت تدير المنصة وحدك، فعّل «الإدارة الفردية» من إعدادات حوكمة المالك ثم حدّث قائمة التسويات.'],
        ['NO_PERMISSION', 'لا تملك صلاحية تحريك الأموال.'],
        ['NO_BALANCE', 'لا يوجد صافي مستحق للصرف.'],
        ['NOT_PENDING', 'التسوية غير معلقة. راجع حالتها ومرجعها.'],
        ['RECIPIENT_NOT_FOUND', 'لم يُعثر على حساب بالرقم المدخل.'],
        ['ORG_WALLET_MISMATCH', 'يجب أن يطابق رقم المحفظة رقم الجمعية الموثّق.'],
        ['NOT_AGENT', 'الحساب المحدد ليس حساب وكيل.'],
        ['BANK_REFERENCE_REQUIRED', 'أدخل مرجع الحوالة المنفذة في البنك.'],
        ['VALIDATION_FAILED', 'راجع بيانات المستلم أو مرجع الحوالة.'],
    ]);

    async function loadSettlements(page = settlePage) {
        settlePage = page;
        const tb = document.querySelector('#settleTable tbody');
        try {
            const j = await api(`${base}/settlements?page=${page}`);
            const rows = pick(j, 'settlements', 'items');
            // **الاسمُ الحقيقيّ للعمود `payable_amount`.** كان السطر يقرأ
            // `net_amount ?? amount` — وكلاهما غيرُ موجود، فيُطبع «٠» على
            // تسويةٍ فيها مالٌ حقيقيّ. (القاعدة السادسة: الرقمُ من مصدره.)
            tb.innerHTML = rows.length ? rows.map(s => {
                const paid = s.status === 'transferred';
                const chan = {bank: 'حوالة بنكيّة', wallet: 'محفظة أميال', agent: 'وكيل'}[s.payout_method];
                return `
                <tr>
                    <td><small>${esc(s.organization?.name_ar ?? s.org_name ?? '—')}</small></td>
                    <td><small>${esc(s.period_start ?? '')} → ${esc(s.period_end ?? '')}</small></td>
                    <td class="fw-bold">${fmt(s.payable_amount)}</td>
                    <td><span class="badge badge-soft-${paid ? 'success' : 'warning'}">${esc(s.status ?? '')}</span></td>
                    <td><small>${paid ? esc(chan ?? '—') : '<span class="text-muted">لم تُصرف</span>'}</small></td>
                    <td><small>${esc(s.created_at ?? '')}</small></td>
                    <td>${paid
                        ? `<small class="text-muted">${esc(s.bank_transfer_reference ?? '')}</small>`
                        : s.status !== 'pending' || s.payout_block !== null
                        ? `<small class="text-muted" data-testid="payout-block">${esc(payoutReasons.get(s.payout_block) || 'تعذر التحقق من أهلية الصرف. حدّث القائمة.')}</small>`
                        : `<button class="btn btn-sm btn-success" data-payout="${esc(s.settlement_ulid)}"
                                   data-owner-payout="${s.owner_payout === true ? '1' : '0'}" data-org-name="${esc(s.organization?.name_ar ?? '')}"
                                   data-amount="${esc(s.payable_amount)}"
                                   data-testid="settlement-payout">${s.owner_payout ? 'صرف بتحقق المالك' : 'صرف المال'}</button>`}</td>
                </tr>`; }).join('')
                : '<tr><td colspan="7" class="text-muted">لا تسويات بعد</td></tr>';
            renderPagination('settle-pagination', j.meta?.pagination ?? j.pagination, loadSettlements);
        } catch (e) {
            tb.innerHTML = `<tr><td colspan="7" class="text-danger">${esc(e.message)}</td></tr>`;
        }
    }

    async function loadDonorsModal(campaignUlid, showModal = true, page = 1) {
        const body = document.getElementById('donors-body');
        body.innerHTML = 'جارٍ التحميل…';
        if (showModal) {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('donors-modal')).show();
        }
        try {
            const j = await api(`${base}/campaigns/${campaignUlid}/donors?page=${page}`);
            const d = j.meta ?? j.data ?? j;
            const list = d.donors ?? [];

            body.innerHTML = `
                <div class="mb-3">
                    <b>${esc(d.campaign?.title ?? '')}</b>
                    <div class="small text-muted">${fmt(d.campaign?.current_amount)} من ${fmt(d.campaign?.target_amount)}
                    ${d.campaign?.progress === null ? '' : `· ${d.campaign?.progress}%`}</div>
                </div>
                ${list.length ? `<div class="table-responsive"><table class="table table-sm align-middle">
                    <thead><tr><th>المتبرّع</th><th>المبلغ</th><th>رسم المنصّة</th><th>صافي الجمعية</th><th>الحالة</th><th>الوقت</th><th>إجراءات</th></tr></thead>
                    <tbody>${list.map(x => `<tr>
                        <td>${x.is_anonymous
                            ? '<span class="text-muted">متبرّع مجهول</span>'
                            : `${esc(x.donor?.name ?? '—')}<small class="text-muted d-block text-monospace">${esc(x.donor?.phone ?? '')}</small>`}
                            ${x.message ? `<small class="d-block fst-italic">${esc(x.message)}</small>` : ''}</td>
                        <td class="fw-bold">${fmt(x.amount)}</td>
                        <td>${fmt(x.platform_fee)}</td>
                        <td class="text-success">${fmt(x.net_to_charity)}</td>
                        <td><small>${esc(x.status)}</small></td>
                        <td><small>${esc(x.donated_at)}</small></td>
                        <td>${x.status === 'completed'
                            ? `<button type="button" class="btn btn-sm btn-outline-danger" data-refund-donation="${esc(x.ulid)}" data-campaign-ulid="${esc(campaignUlid)}">استرداد</button>`
                            : '<span class="text-muted small">—</span>'}</td>
                    </tr>`).join('')}</tbody></table></div>`
                : '<div class="text-muted">لا متبرّعين بعد</div>'}
                <div id="charity-donors-pagination" class="d-flex justify-content-between align-items-center mt-2"></div>`;
            renderPagination('charity-donors-pagination', {...d.pagination, per_page: 50}, p => loadDonorsModal(campaignUlid, false, p));
        } catch (err) {
            body.innerHTML = `<div class="alert alert-danger mb-0">${esc(err.message)}</div>`;
        }
    }

    // ── الأفعال ────────────────────────────────────────────────────
    document.addEventListener('click', async (e) => {
        const org = e.target.closest('[data-org-act]');
        const camp = e.target.closest('[data-camp-act]');
        const donors = e.target.closest('[data-donors]');
        const orgDetails = e.target.closest('[data-org-details]');
        if (orgDetails) {
            try {
                const j = await api(`${base}/organizations/${encodeURIComponent(orgDetails.dataset.orgDetails)}`);
                const o = j.meta?.organization;
                if (!o) throw new Error('تعذّر قراءة تفاصيل الجمعية');
                await amialDialog.show([
                    o.name_ar, 'الترخيص: ' + (o.license_number ?? '—'),
                    'الحالة: ' + (o.verification_status ?? '—'),
                    'الحملات: ' + fmt(o.campaigns_count),
                    'عمليات التبرع: ' + fmt(o.donations_count),
                    'إجمالي التبرعات: ' + fmt(o.total_collected),
                    'سبب الرفض: ' + (o.rejection_reason ?? '—'),
                    'سبب التعليق: ' + (o.suspension_reason ?? '—')
                ].join('\n'));
            } catch (err) { await amialDialog.show(err.message); }
            return;
        }

        if (org) {
            const label = {verify: 'اعتماد', reject: 'رفض', suspend: 'تعليق'}[org.dataset.orgAct];
            // **نافذةُ المشروع لا نافذةُ المتصفّح** (AMIAL-UI-DIALOGS-002).
            if (!await amialDialog.ask(`${label} هذه الجمعية؟`, {okLabel: label, danger: org.dataset.orgAct !== 'verify'})) return;
            let reason = null;
            if (org.dataset.orgAct !== 'verify') {
                reason = await amialDialog.request('اكتب سبب القرار (10 أحرف على الأقل):', {title: label, okLabel: label});
                if (!reason || reason.trim().length < 10) return;
            }
            const directive = charityOwner && org.dataset.orgAct === 'verify' ? await ownerDirective() : {};
            if (directive === null) return;
            try { await api(`${base}/organizations/${org.dataset.ulid}/${org.dataset.orgAct}`, {method: 'POST', body: JSON.stringify({...directive, ...(reason ? {reason: reason.trim()} : {})})});
                  await amialDialog.show('تمّ'); loadOrgs(); loadCamps(); loadDashboard(); }
            catch (err) { await amialDialog.show(err.message); }
        }

        if (camp && camp.dataset.campAct === 'edit') {
            // AMIAL-OWNER-CONTROL-360 · F — **مسودةٌ قابلةٌ للتعديل.**
            // كان الطريقُ الوحيد لتصحيح مسودةٍ حذفُها وإعادةُ إنشائها،
            // فيضيع رقمُها ورابطُها. والنموذجُ نفسُه يُعاد استعمالُه.
            const row = campsCache.find(x => x.campaign_ulid === camp.dataset.ulid);
            if (!row) { await amialDialog.show('لم أجد الحملة في الصفحة الحالية — حدّث القائمة.'); return; }
            const form = document.getElementById('camp-form');
            form.dataset.editing = row.campaign_ulid;
            const set = (name, value) => { const el = form.elements[name]; if (el) el.value = value ?? ''; };
            set('title_ar', row.title_ar);
            set('description_ar', row.description_ar);
            set('target_amount', row.target_amount);
            set('location_ar', row.location_ar);
            set('beneficiary_count', row.beneficiary_count);
            set('category_id', row.category_id);
            set('start_at', String(row.start_at ?? '').slice(0, 10));
            set('deadline_at', String(row.deadline_at ?? '').slice(0, 10));
            if (form.elements['is_urgent']) form.elements['is_urgent'].checked = !!row.is_urgent;
            form.querySelector('[type=submit]').textContent = 'حفظ التعديل';
            form.scrollIntoView({behavior: 'smooth', block: 'center'});
            return;
        }

        if (camp) {
            const label = camp.textContent.trim();
            const destructive = ['delete', 'cancel', 'reject'].includes(camp.dataset.campAct);
            if (!await amialDialog.ask(`${label} — ${camp.closest('tr').querySelector('b')?.textContent || camp.dataset.ulid}؟`, {okLabel: label, danger: destructive})) return;
            let reason = null;
            if (['pause', 'delete', 'reject', 'cancel', 'close', 'archive', 'reopen'].includes(camp.dataset.campAct)) {
                const questions = {
                    delete: 'اكتب سبب الحذف (10 أحرف على الأقل). لا تُحذف الحملة إن كان لها تبرعات.',
                    pause: 'اكتب سبب الإيقاف (10 أحرف على الأقل):',
                    reject: 'اكتب سبب الرفض (10 أحرف على الأقل) — يبقى ظاهراً لصاحب الحملة:',
                    cancel: 'اكتب سبب الإلغاء (10 أحرف على الأقل). التبرّعات والإيصالات تبقى محفوظة.',
                    close: 'اكتب سبب الإغلاق (10 أحرف على الأقل) — لا تُغلق إلا حملةٌ بلغت هدفها أو انقضى أجلها:',
                    archive: 'اكتب سبب الأرشفة (10 أحرف على الأقل):',
                    reopen: 'اكتب سبب إعادة الحملة للتصحيح (10 أحرف على الأقل) — تعود مسودةً ويبقى سجلّ الرفض:',
                };
                reason = await amialDialog.request(questions[camp.dataset.campAct], {title: label, okLabel: label, danger: destructive});
                if (!reason || reason.trim().length < 10) return;
            }
            const directive = charityOwner && camp.dataset.campAct === 'approve' ? await ownerDirective() : {};
            if (directive === null) return;
            try { await api(`${base}/campaigns/${camp.dataset.ulid}/${camp.dataset.campAct}`, {method: 'POST', body: JSON.stringify({...directive, ...(reason ? {reason: reason.trim()} : {})})});
                  await amialDialog.show('تمّ'); loadCamps(); loadDashboard(); }
            catch (err) { await amialDialog.show(err.message); }
        }

        if (donors) {
            await loadDonorsModal(donors.dataset.donors, true);
        }

        const refundBtn = e.target.closest('[data-refund-donation]');
        if (refundBtn) {
            const donationUlid = refundBtn.dataset.refundDonation;
            const campaignUlid = refundBtn.dataset.campaignUlid;
            if (!await amialDialog.ask('استرداد هذا التبرع وإعادة المبلغ إلى محفظة المتبرع؟', {okLabel: 'استرداد', danger: true})) return;
            const reason = await amialDialog.request('اكتب سبب الاسترداد (5 أحرف على الأقل):', {title: 'استرداد التبرع', okLabel: 'تأكيد الاسترداد', danger: true});
            if (!reason || reason.trim().length < 5) return;
            try {
                await api(`${base}/donations/${donationUlid}/refund`, {
                    method: 'POST',
                    body: JSON.stringify({reason: reason.trim()}),
                });
                await amialDialog.show('تم استرداد التبرع بنجاح');
                await loadDonorsModal(campaignUlid, false);
                loadCamps(); loadDashboard();
            } catch (err) {
                await amialDialog.show(err.message);
            }
        }

        // AMIAL-CHARITY-PAYOUT-001 — فتحُ لوح الصرف.
        const pay = e.target.closest('[data-payout]');
        if (pay) {
            document.getElementById('payout-ulid').value = pay.dataset.payout;
            document.getElementById('payout-amount').textContent = fmt(pay.dataset.amount);
            document.getElementById('payout-form').reset();
            const fields = document.getElementById('payout-owner');
            fields.hidden = fields.disabled = pay.dataset.ownerPayout !== '1';
            document.getElementById('payout-expected').value = pay.dataset.amount;
            document.getElementById('payout-form').dataset.orgName = pay.dataset.orgName;
            document.getElementById('payout-ulid').value = pay.dataset.payout;
            syncRecipient();
            bootstrap.Modal.getOrCreateInstance(document.getElementById('payout-modal')).show();
        }
    });

    // **الحقلُ يُخفى ويُنزع إلزامُه معاً.** ولو خُفي وبقي `required` لرفض
    // المتصفّحُ الإرسالَ بلا رسالةٍ مرئيّة — زرٌّ يُضغط ولا يحدث شيء.
    function syncRecipient() {
        const m = document.getElementById('payout-method').value;
        const wrap = document.getElementById('payout-recipient-wrap');
        const input = document.getElementById('payout-recipient');
        const hint = document.getElementById('payout-recipient-hint');
        const referenceWrap = document.getElementById('payout-reference-wrap');
        const reference = document.getElementById('payout-reference');
        const needed = m !== 'bank';
        wrap.style.display = needed ? '' : 'none';
        input.required = needed;
        if (!needed) input.value = '';
        referenceWrap.style.display = needed ? 'none' : '';
        reference.required = !needed;
        if (needed) reference.value = '';
        hint.textContent = m === 'agent'
            ? 'رقمُ الوكيل — يُشحن رصيدُه ويدفع النقدَ الورقيّ للجمعية.'
            : 'رقم محفظة الجمعية المطابق لرقمها الموثّق.';
    }
    document.getElementById('payout-method').addEventListener('change', syncRecipient);

    const formData = (f) => Object.fromEntries(new FormData(f).entries());

    document.getElementById('org-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        try {
            const d = formData(e.target);
            Object.keys(d).forEach(k => { if (d[k] === '') delete d[k]; });
            await api(`${base}/organizations`, {method: 'POST', body: JSON.stringify(d)});
            await amialDialog.show('أُنشئت الجمعية — اعتمدها لتظهر في التطبيق');
            e.target.reset();
            document.getElementById('org-logo-url').value = '';
            document.getElementById('org-cover-url').value = '';
            ['org-logo-preview', 'org-cover-preview'].forEach(id =>
                document.getElementById(id).innerHTML = '');
            loadOrgs(1);
        } catch (err) { await amialDialog.show(err.message); }
    });

    // ── AMIAL-CHARITY-UPLOAD-001: الصور من الجهاز ──────────────────
    //
    // **الرفعُ لا يمرّ بـ`api()`**: تلك تفرض `Content-Type: application/json`،
    // ومع `FormData` يجب تركُ المتصفّح يضع `multipart/form-data` بحدوده —
    // وإلّا وصل الملفُّ ولا يُقرأ، والرسالةُ «الصورة مطلوبة» على ملفٍّ أُرسل.
    async function uploadOne(file) {
        const fd = new FormData();
        fd.append('file', file);
        const r = await fetch(`${base}/uploads`, {
            method: 'POST',
            // يدير قالب الإدارة Idempotency-Key مع إعادة المحاولة بأمان.
            headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': csrf},
            body: fd,
        });
        const j = await r.json().catch(() => ({}));
        if (!r.ok || j.success === false) throw new Error(j.message || `تعذّر رفعُ ${file.name}`);
        return (j.meta ?? j.data ?? j).url;
    }

    let galleryUrls = [];

    /** صورةٌ واحدةٌ: تُرفع، ويُملأ الحقلُ المخفيّ، وتُعرض معاينتُها. */
    function wireSingleUpload(fileId, urlId, previewId) {
        document.getElementById(fileId).addEventListener('change', async (e) => {
            const f = e.target.files[0];
            const box = document.getElementById(previewId);
            const hidden = document.getElementById(urlId);
            if (!f) { box.innerHTML = ''; hidden.value = ''; return; }
            box.innerHTML = '<span class="text-muted small">جارٍ الرفع…</span>';
            try {
                const url = await uploadOne(f);
                hidden.value = url;
                // **المعاينةُ إقرارُ وصول**: بلا صورةٍ تُرى، لا يعرف الرافعُ
                // أوصلت أم لا حتّى تُنشر الحملةُ بلا غلاف.
                box.innerHTML = `<img src="${esc(url)}" alt="" style="max-height:90px;border-radius:8px">`;
            } catch (err) {
                // **ويُفرَّغ الحقلُ عند الفشل** — رابطٌ قديمٌ باقٍ بعد رفعةٍ
                // ساقطةٍ يحفظ صورةً غيرَ التي اختارها.
                hidden.value = '';
                e.target.value = '';
                box.innerHTML = `<span class="text-danger small">${esc(err.message)}</span>`;
            }
        });
    }

    wireSingleUpload('camp-cover-file', 'camp-cover-url', 'camp-cover-preview');
    wireSingleUpload('org-logo-file', 'org-logo-url', 'org-logo-preview');
    wireSingleUpload('org-cover-file', 'org-cover-url', 'org-cover-preview');

    document.getElementById('camp-gallery-file').addEventListener('change', async (e) => {
        const files = Array.from(e.target.files);
        const box = document.getElementById('camp-gallery-preview');
        if (!files.length) return;

        const prevErr = box.querySelector('.gallery-limit-error');
        if (prevErr) prevErr.remove();

        if (galleryUrls.length + files.length > 10) {
            const errEl = document.createElement('div');
            errEl.className = 'gallery-limit-error w-100 text-danger small';
            errEl.textContent = 'الحدّ الأقصى 10 صور للمعرض — لم تُضَف الصور الزائدة.';
            box.prepend(errEl);
            e.target.value = '';
            return;
        }

        for (const f of files) {
            const cell = document.createElement('div');
            cell.className = 'small text-muted';
            cell.textContent = `${f.name}…`;
            box.appendChild(cell);
            try {
                const url = await uploadOne(f);
                galleryUrls.push(url);
                cell.className = '';
                cell.innerHTML = `<img src="${esc(url)}" alt=""
                     style="width:64px;height:64px;object-fit:cover;border-radius:6px">`;
            } catch (err) {
                cell.className = 'small text-danger';
                cell.textContent = err.message;
            }
        }
        e.target.value = '';
    });

    document.getElementById('campaign-preview').addEventListener('click', async () => {
        const form = document.getElementById('camp-form');
        if (!form.reportValidity()) return;
        const d = formData(form);
        await amialDialog.show('معاينة غير منشورة: ' + d.title_ar + ' | الهدف: ' + d.target_amount + ' | ' + d.description_ar);
    });
    document.getElementById('camp-form').addEventListener('reset', () => {
        delete document.getElementById('camp-form').dataset.editing;
        document.getElementById('camp-form').querySelector('[type=submit]').textContent = 'إنشاء الحملة';
        galleryUrls = [];
        document.getElementById('camp-cover-url').value = '';
        document.getElementById('camp-cover-preview').textContent = '';
        document.getElementById('camp-gallery-preview').textContent = '';
    });
    document.getElementById('camp-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const d = formData(e.target);
        const editing = e.target.dataset.editing || '';
        const orgUlid = d.org_ulid; delete d.org_ulid;
        d.save_as_draft = e.submitter?.name === 'save_as_draft';

        // **الروابطُ تأتي من الرفع لا من حقلٍ نصّيّ.**
        if (galleryUrls.length) d.gallery_images = galleryUrls;

        // خانةُ التأشير تُرسل '1' حين تُؤشَّر ولا تُرسل أصلاً حين لا تُؤشَّر —
        // فالغيابُ يُقال صراحةً `false` لئلّا يبقى ما أُلغي مؤشَّراً.
        d.is_urgent = d.is_urgent ? 1 : 0;
        d.is_featured = d.is_featured ? 1 : 0;

        Object.keys(d).forEach(k => { if (d[k] === '') delete d[k]; });

        try {
            if (editing) {
                // **التعديلُ لا ينشئ حملةً ثانية**: مسارٌ مختلفٌ لمسودةٍ قائمة.
                delete d.org_ulid;
                d.reason = 'تعديل مسودةٍ من شاشة الحملات';
                await api(`${base}/campaigns/${editing}`, {method: 'PUT', body: JSON.stringify(d)});
                await amialDialog.show('حُفظ تعديل المسودة');
                delete e.target.dataset.editing;
                e.target.querySelector('[type=submit]').textContent = 'إنشاء الحملة';
            } else {
                await api(`${base}/organizations/${orgUlid}/campaigns`, {method: 'POST', body: JSON.stringify(d)});
                await amialDialog.show(d.save_as_draft ? 'حُفظت المسودة على الخادم' : 'أُنشئت الحملة — اعتمدها لتظهر في التطبيق');
            }
            e.target.reset();
            galleryUrls = [];
            document.getElementById('camp-cover-url').value = '';
            document.getElementById('camp-cover-preview').innerHTML = '';
            document.getElementById('camp-gallery-preview').innerHTML = '';
            loadCamps(); loadDashboard();
        } catch (err) { await amialDialog.show(err.message); }
    });

    const settleForm = document.getElementById('settle-form');
    const previewResult = document.getElementById('settlement-preview-result');
    async function previewSettlement() {
        const data = formData(settleForm);
        const j = await api(`${base}/settlements/preview?${new URLSearchParams(data)}`);
        const p = j.meta.preview;
        previewResult.textContent = 'عدد التبرعات: ' + p.donation_count + ' | المنطقة: ' + (p.zone_code ?? '—') +
            ' | الإجمالي: ' + p.total_donations + ' | الرسوم: ' + p.total_platform_fees + ' | الصافي: ' + p.payable_amount;
        return p;
    }
    settleForm.addEventListener('change', () => { previewResult.textContent = ''; });
    document.getElementById('settlement-preview-button').addEventListener('click', async () => {
        if (!settleForm.reportValidity()) return;
        try { await previewSettlement(); } catch (err) { previewResult.textContent = err.message; }
    });
    settleForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (settleForm.dataset.busy) return;
        settleForm.dataset.busy = '1';
        const data = formData(settleForm);
        try {
            const p = await previewSettlement();
            if (!p.donation_count) { await amialDialog.show('لا توجد تبرعات مستحقة لهذه الفترة'); return; }
            if (!await amialDialog.ask('إنشاء تسوية بصافي تقديري ' + p.payable_amount + '؟ يعيد الخادم احتساب المستحقات عند الإنشاء.', {okLabel: 'إنشاء التسوية'})) return;
            if (JSON.stringify(data) !== JSON.stringify(formData(settleForm))) { await amialDialog.show('تغيرت البيانات، أعد المعاينة'); return; }
            await api(`${base}/settlements/generate`, {method: 'POST', body: JSON.stringify(data)});
            previewResult.textContent = '';
            await loadSettlements(1);
            await amialDialog.show('أُنشئت التسوية ولم تُصرف. راجع حالة الصرف في قائمة التسويات.');
        } catch (err) { await amialDialog.show(err.message); }
        finally { delete settleForm.dataset.busy; }
    });

    document.getElementById('payout-modal').addEventListener('hidden.bs.modal', () => {
        document.getElementById('payout-code').value = '';
    });
    document.getElementById('payout-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const d = formData(e.target);
        const ulid = d._ulid; delete d._ulid;
        Object.keys(d).forEach(k => { if (d[k] === '') delete d[k]; });

        // **مالٌ يخرج — فيُسأل قبل خروجه**، والسؤالُ يذكر المبلغَ والقناة
        // لا «هل أنت متأكّد؟» وحدها.
        const label = {bank: 'تسجيل حوالة سابقة', wallet: 'إلى محفظة أميال', agent: 'عبر وكيل'}[d.method];
        const amount = document.getElementById('payout-amount').textContent;
        const external = d.method === 'bank';
        const question = external
            ? 'توثيق تحويل مصرفي سابق بمبلغ ' + amount + ' ر.ي؟ لا تُرسل حوالة جديدة للبنك.'
            : 'صرف ' + amount + ' ر.ي ' + label + ' للرقم المنتهي بـ ' + String(d.recipient_phone || '').slice(-4) + '؟';
        if (e.target.dataset.busy || !await amialDialog.ask((e.target.dataset.orgName || '') + ' · ' + question,
            {okLabel: external ? 'تسجيل الحوالة' : 'صرف', danger: true}) || e.target.dataset.busy) return;
        e.target.dataset.busy = '1';

        document.getElementById('payout-code').value = '';
        try {
            const j = await api(`${base}/settlements/${ulid}/payout`,
                                {method: 'POST', body: JSON.stringify(d)});
            bootstrap.Modal.getInstance(document.getElementById('payout-modal'))?.hide();
            await amialDialog.show(j.message ?? 'تمّ الصرف');
            loadSettlements();
        } catch (err) {
            bootstrap.Modal.getInstance(document.getElementById('payout-modal'))?.hide();
            await amialDialog.show(payoutReasons.get(err.payoutCode) || 'لم يتأكد الصرف. راجع حالة التسوية والمرجع قبل أي محاولة أخرى.');
            await loadSettlements();
        } finally { delete e.target.dataset.busy; }
    });

    async function loadDashboard() {
        const error = document.getElementById('charity-dashboard-error');
        try {
            const j = await api(`${base}/dashboard`);
            const d = j.meta ?? j.data ?? {};
            document.getElementById('charity-active').textContent = fmt(d.accepting_campaigns);
            document.getElementById('charity-campaigns').textContent = fmt(d.campaigns);
            document.getElementById('charity-donors').textContent = fmt(d.donors);
            document.getElementById('charity-totals').textContent = (d.totals_by_zone ?? [])
                .map(row => (row.zone_code ?? 'غير محدد') + ': ' + fmt(row.gross_amount)).join(' | ') || '0';
            error.textContent = '';
        } catch (e) {
            for (const id of ['charity-active', 'charity-campaigns', 'charity-donors', 'charity-totals']) {
                document.getElementById(id).textContent = '—';
            }
            error.textContent = e.message;
        }
    }
    const searchForm = document.getElementById('charity-campaign-search');
    searchForm.addEventListener('submit', e => {
        e.preventDefault();
        campaignSearch = searchForm.elements.q.value.trim();
        campaignStatus = searchForm.elements.status.value;
        loadCamps(1);
    });
    searchForm.addEventListener('reset', () => {
        campaignSearch = '';
        campaignStatus = '';
        loadCamps(1);
    });
    loadDashboard();
    loadOrgs(); loadCamps(); loadCats(); loadSettlements();
})();
</script>
@endpush
