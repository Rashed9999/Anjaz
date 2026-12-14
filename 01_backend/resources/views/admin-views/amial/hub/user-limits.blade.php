@extends('layouts.admin.app')

@section('title', 'مركز حدود المستخدمين')

@section('content')
@include('admin-views.amial.partials.review-link',['reviewArea'=>'limits'])

<div class="content container-fluid" id="limit-center">
    <div class="d-flex align-items-center gap-3 mb-4 flex-wrap">
        <div><h2 class="page-header-title mb-1">مركز حدود المستخدمين</h2>
            <p class="text-muted mb-0">الحدود يقررها الخادم؛ هنا نعرضها ونعدلها بسببٍ موثّق.</p></div>
        <span class="badge badge-soft-info ms-auto">AMIAL-USER-LIMIT-CENTER-001</span>
    </div>
    <div class="row g-3 mb-4">
        <div class="col-md-3 col-6"><div class="card p-3 h-100"><small>العملاء</small><strong class="fs-3" id="stat-customers">…</strong><span class="small text-muted" id="stat-overrides"></span></div></div>
        <div class="col-md-3 col-6"><div class="card p-3 h-100"><small>الوكلاء</small><strong class="fs-3" id="stat-agents">…</strong><span class="small text-muted" id="stat-active"></span></div></div>
        <div class="col-md-3 col-6"><div class="card p-3 h-100"><small>سقف شحن التسوية للطلب</small><strong class="fs-5" id="stat-settlement">…</strong><span class="small text-muted">يخضع للاعتماد والرصيد</span></div></div>
    </div>

    <div class="card mb-4">
        <div class="card-header d-flex align-items-center justify-content-between gap-2 flex-wrap">
            <div>
                <h5 class="mb-1">سياسة حدود مستويات العميل</h5>
                <small class="text-muted">يمكن خفض الحدود التشغيلية فقط داخل السقف الأعلى المعتمد لكل مستوى. كل تعديل يُسجّل في التدقيق.</small>
            </div>
            <span class="badge badge-soft-warning">سياسة مالية حرجة</span>
        </div>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>المستوى</th><th>الرصيد</th><th>العملية</th><th>اليومي</th>
                        <th>الشهري</th><th>السنوي</th><th></th>
                    </tr>
                </thead>
                <tbody id="tier-policy-rows">
                    <tr><td colspan="7" class="text-center text-muted py-4">جارٍ تحميل السياسة…</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <div class="card-header d-flex gap-2 flex-wrap align-items-center">
            <div class="btn-group" role="group">
                <button class="btn btn-primary kind-btn" data-kind="customer">العملاء</button>
                <button class="btn btn-outline-primary kind-btn" data-kind="agent">الوكلاء</button>
            </div>
            <input id="search" class="form-control ms-auto" style="max-width:280px" placeholder="بحث بالاسم أو الهاتف">
        </div>
        <div class="table-responsive"><table class="table table-hover align-middle mb-0">
            <thead class="table-light"><tr><th>الحساب</th><th>الرصيد</th><th>الحدود المطبقة</th><th>الحالة</th><th></th></tr></thead>
            <tbody id="rows"><tr><td colspan="5" class="text-center text-muted py-4">جارٍ التحميل…</td></tr></tbody>
        </table></div>
    </div>
</div>

<div class="modal fade" id="limit-modal" tabindex="-1" aria-hidden="true"><div class="modal-dialog"><div class="modal-content">
    <form id="limit-form"><div class="modal-header"><h5 class="modal-title">تعديل الحدود</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body"><div id="limit-fields" class="row g-3"></div>
        <div class="mt-3"><label class="form-label">سبب التعديل</label><textarea class="form-control" id="reason" required minlength="10" maxlength="500" placeholder="سبب واضح يمكن مراجعته لاحقاً"></textarea></div>
        <div class="text-danger small mt-2" id="form-error"></div></div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">إلغاء</button><button class="btn btn-primary" type="submit">حفظ وتوثيق</button></div>
    </form></div></div></div>

<div class="modal fade" id="tier-modal" tabindex="-1" aria-hidden="true"><div class="modal-dialog"><div class="modal-content">
    <form id="tier-form"><div class="modal-header"><h5 class="modal-title" id="tier-modal-title">تعديل سياسة المستوى</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body">
        <div class="alert alert-warning small">هذه القيم تطبق على جميع عملاء المستوى. لا يمكن تجاوز السقف الأعلى المعتمد.</div>
        <div id="tier-fields" class="row g-3"></div>
        <div class="mt-3"><label class="form-label">سبب تعديل السياسة</label><textarea class="form-control" id="tier-reason" required minlength="10" maxlength="500" placeholder="سبب واضح ومحدد للتغيير"></textarea></div>
        <div class="text-danger small mt-2" id="tier-error"></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">إلغاء</button><button class="btn btn-danger" type="submit">حفظ السياسة وتوثيقها</button></div>
    </form></div></div></div>
@endsection

@push('script')
<script nonce="{{ request()->attributes->get('csp_nonce') }}">
(() => {
 const base='{{ url('admin/amial/hub/limits') }}', csrf=document.querySelector('meta[name="csrf-token"]').content;
 const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','>':'&gt;','<':'&lt;','"':'&quot;',"'":'&#39;'}[c]));
 const money=n=>Number(n??0).toLocaleString('en-US',{maximumFractionDigits:2})+' ر.ي';
 let kind='customer', selected=null, modal, tierModal, selectedTier=null, tierPolicies=[], canManageTierPolicy=false;
 const limits = u => {
   const p=u.profile||{};
   if(kind==='customer'){
     const l=u.kyc?.limits||{};
     const annual=Number(l.max_annual_total||0)>0?money(l.max_annual_total):'لا سقف سنوي إضافي';
     return `عملية: ${money(l.max_single_transaction)}<br>يومي: ${money(l.max_daily_total)}<br>شهري: ${money(l.max_monthly_total)}<br>سنوي: ${annual}`;
   }
   if(kind==='merchant') return `عملية: ${money(p.single_receive_limit)}<br>يومي: ${money(p.daily_receive_limit)}<br>شهري: ${money(p.monthly_receive_limit)}`;
   return `عملية: ${money(p.single_transaction_limit)}<br>إيداع: ${money(p.daily_cash_in_limit)}<br>سحب: ${money(p.daily_cash_out_limit)}`;
 };
 const state = u => kind==='customer' ? (u.kyc?.tier_name||'—') : (kind==='merchant' ? (u.profile?.verification_status||'بلا ملف') : (u.profile?.status||'بلا ملف'));
 async function load(){const q=encodeURIComponent(document.getElementById('search').value); const r=await fetch(`${base}/users.json?kind=${kind}&search=${q}`); const j=await r.json(); document.getElementById('rows').innerHTML=(j.users||[]).map(u=>`<tr><td><strong>${esc(u.name||'—')}</strong><br><small class="text-muted">${esc(u.phone)}</small></td><td>${money(u.balance)}</td><td class="small">${limits(u)}</td><td>${esc(state(u))}</td><td><button class="btn btn-sm btn-outline-primary edit" data-id="${u.id}">تعديل</button></td></tr>`).join('')||'<tr><td colspan="5" class="text-center py-4 text-muted">لا توجد حسابات</td></tr>'; window.centerUsers=j.users||[];}
 async function overview(){
   const r=await fetch(`${base}/overview.json`), j=await r.json();
   document.getElementById('stat-customers').textContent=j.customers.total;
   document.getElementById('stat-overrides').textContent=`${j.customers.overrides} استثناءات فردية`;
   document.getElementById('stat-agents').textContent=j.agents.total;
   document.getElementById('stat-active').textContent=`${j.agents.active} نشط`;
   document.getElementById('stat-settlement').textContent=money(j.settlement.max_topup_per_request);
   tierPolicies=j.tier_policies||[];
   canManageTierPolicy=!!j.can_manage_tier_policy;
   const rows=document.getElementById('tier-policy-rows');
   rows.innerHTML=tierPolicies.map(p=>{
     const l=p.limits||{}, annual=Number(l.max_annual_total||0)>0?money(l.max_annual_total):'غير مطبق';
     const edit=canManageTierPolicy?`<button class="btn btn-sm btn-outline-danger tier-edit" data-tier="${p.tier}">تعديل السياسة</button>`:'';
     return `<tr><td><strong>${esc(l.name_ar||('المستوى '+p.tier))}</strong></td><td>${money(l.max_balance)}</td><td>${money(l.max_single_transaction)}</td><td>${money(l.max_daily_total)}</td><td>${money(l.max_monthly_total)}</td><td>${annual}</td><td>${edit}</td></tr>`;
   }).join('')||'<tr><td colspan="7" class="text-center text-muted py-4">لا توجد سياسة حدود</td></tr>';
 }
 function field(name,label,value){return `<div class="col-12"><label class="form-label">${label}</label><input class="form-control limit-input" type="number" min="0" step="0.0001" name="${name}" value="${esc(value??0)}" required></div>`}
 function tierField(name,label,value,ceiling){
   const noExtra=name==='max_annual_total'&&Number(ceiling||0)===0;
   const hint=noExtra?'لا يوجد سقف سنوي إضافي لهذا المستوى':`السقف الأعلى: ${money(ceiling)}`;
   return `<div class="col-12"><label class="form-label">${label}</label><input class="form-control tier-limit-input" type="number" min="0" step="0.0001" name="${name}" value="${esc(value??0)}" ${noExtra?'readonly':''} required><div class="form-text">${hint}</div></div>`;
 }
 document.querySelectorAll('.kind-btn').forEach(b=>b.onclick=()=>{kind=b.dataset.kind; document.querySelectorAll('.kind-btn').forEach(x=>x.className='btn btn-outline-primary kind-btn');b.className='btn btn-primary kind-btn';load();});
 document.getElementById('search').addEventListener('input',()=>{clearTimeout(window.st);window.st=setTimeout(load,250)});
 document.getElementById('rows').onclick=e=>{
   const b=e.target.closest('.edit');if(!b)return;
   selected=(window.centerUsers||[]).find(u=>u.id==b.dataset.id);if(!selected)return;
   let p=selected.profile||{},l=selected.kyc?.limits||{};
   document.getElementById('limit-fields').innerHTML=kind==='customer'
     ? field('max_balance','الحد الأقصى للرصيد',l.max_balance)
       +field('max_single_transaction','حد العملية الواحدة',l.max_single_transaction)
       +field('max_daily_total','الحد اليومي',l.max_daily_total)
       +field('max_monthly_total','الحد الشهري',l.max_monthly_total)
       +field('max_annual_total','الحد السنوي (0 = لا قيد سنوي إضافي)',l.max_annual_total)
     : kind==='merchant'
       ? field('single_receive_limit','حد الاستلام للعملية',p.single_receive_limit)
         +field('daily_receive_limit','حد الاستلام اليومي',p.daily_receive_limit)
         +field('monthly_receive_limit','حد الاستلام الشهري',p.monthly_receive_limit)
       : field('single_transaction_limit','حد العملية الواحدة',p.single_transaction_limit)
         +field('daily_cash_in_limit','حد الإيداع النقدي اليومي',p.daily_cash_in_limit)
         +field('daily_cash_out_limit','حد السحب النقدي اليومي',p.daily_cash_out_limit);
   document.getElementById('reason').value='';
   document.getElementById('form-error').textContent='';
   modal.show();
 };
 function reviewLimits(form,target) {
   const changes = Array.from(form.querySelectorAll('input[type=number]'))
     .filter(field=>field.value!==field.defaultValue)
     .map(field=>field.parentElement.querySelector('label').textContent+' من '+field.defaultValue+' إلى '+field.value);
   return window.confirm(target+'\n'+(changes.join('\n') || 'لم تتغير الأرقام المعروضة')+'\nتأكيد الحفظ؟');
 }
 document.getElementById('limit-form').onsubmit=async e=>{e.preventDefault(); if(!reviewLimits(e.target,'الحساب #'+selected.id))return; const data=new FormData(e.target);data.append('reason',document.getElementById('reason').value);const r=await fetch(`${base}/users/${selected.id}`,{method:'POST',headers:{'X-CSRF-TOKEN':csrf,'Accept':'application/json','X-Idempotency-Key':`limit-${selected.id}-${Date.now()}`},body:data});const j=await r.json();if(!r.ok){document.getElementById('form-error').textContent=j.message||'تعذر الحفظ';return;}modal.hide();load();};
 document.getElementById('tier-policy-rows').onclick=e=>{
   const b=e.target.closest('.tier-edit');if(!b)return;
   selectedTier=tierPolicies.find(p=>p.tier==b.dataset.tier);if(!selectedTier)return;
   const l=selectedTier.limits||{}, cap=selectedTier.ceiling||{};
   document.getElementById('tier-modal-title').textContent=`تعديل سياسة ${l.name_ar||('المستوى '+selectedTier.tier)}`;
   document.getElementById('tier-fields').innerHTML=
     tierField('max_balance','أقصى رصيد',l.max_balance,cap.max_balance)
     +tierField('max_single_transaction','حد العملية الواحدة',l.max_single_transaction,cap.max_single_transaction)
     +tierField('max_daily_total','الحد اليومي',l.max_daily_total,cap.max_daily_total)
     +tierField('max_monthly_total','الحد الشهري',l.max_monthly_total,cap.max_monthly_total)
     +tierField('max_annual_total','الحد السنوي',l.max_annual_total,cap.max_annual_total);
   document.getElementById('tier-reason').value='';
   document.getElementById('tier-error').textContent='';
   tierModal.show();
 };
 document.getElementById('tier-form').onsubmit=async e=>{
   e.preventDefault();if(!selectedTier || !reviewLimits(e.target,'سياسة المستوى '+selectedTier.tier+' لكل حسابات الفئة'))return;
   const data=new FormData(e.target);
   data.append('reason',document.getElementById('tier-reason').value);
   const r=await fetch(`${base}/tiers/${selectedTier.tier}`,{
     method:'POST',
     headers:{'X-CSRF-TOKEN':csrf,'Accept':'application/json','X-Idempotency-Key':`tier-policy-${selectedTier.tier}-${Date.now()}`},
     body:data
   });
   const j=await r.json();
   if(!r.ok){document.getElementById('tier-error').textContent=j.message||'تعذر حفظ السياسة';return;}
   tierModal.hide();await overview();await load();
 };
 modal=new bootstrap.Modal(document.getElementById('limit-modal'));
 tierModal=new bootstrap.Modal(document.getElementById('tier-modal'));
 overview();load();
})();
</script>
@endpush
