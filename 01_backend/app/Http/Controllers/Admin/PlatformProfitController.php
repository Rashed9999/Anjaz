<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\ApprovalService;
use App\Models\Ledger\LedgerJournalEntry;
use App\Services\PlatformProfitDistributionService;
use App\Services\OwnerGovernanceService;
use App\Services\Treasury\ProfitDistributionSettings;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * AMIAL-OWNER-CONTROL-360 · C — **مركزُ أرباح المنصّة.**
 *
 * المشكلةُ التي قالها المالك: «الرسومُ تُفرض ولا أعرف أين تذهب، ولا كيف
 * أسحبها، رغم أنّ الأنظمة موجودة». والسببُ المقيس: المحرّكُ كان يعمل
 * بمفاتيح بيئةٍ معطّلة افتراضًا، وشاشتُه كانت مدفونةً في «الرسوم» بلا
 * رابطٍ مباشرٍ من المالية ولا شرحٍ لمسار المال. فأُضيف مدخلٌ واضحٌ وصارت الشاشةُ:
 *
 *   ١) تقول أين المال: رسومٌ محقّقة · نقدٌ · مستحقٌّ للمالك · موزَّع.
 *   ٢) تقول ما يمنع السحبَ **الآن** بسببٍ واحدٍ صريح.
 *   ٣) تُتيح تفعيلَ السياسة من اللوحة بإثبات مالك (لا env).
 *   ٤) تُدير الدورة: طلب → اعتماد مستقل في وضع الفريق أو إثبات مالك محروس في الوضع الفردي → إثبات صرف خارجي.
 */
class PlatformProfitController extends Controller
{
    public function index(Request $request): View
    {
        $operator = Auth::guard('user')->user();
        $service = app(PlatformProfitDistributionService::class);
        $governance = app(OwnerGovernanceService::class)->state();
        $ownerStepUpReady = $this->ownerStepUpReady($operator);

        $canView = $operator && $operator->hasPlatformPermission('platform.money.view');
        $assessment = $canView ? $service->assessment() : null;
        $readiness = $service->readiness();

        $requests = $canView
            ? ApprovalRequest::whereIn('action_type', ['profit_distribution', 'profit_distribution_paid'])
                ->orderByDesc('id')->limit(40)->get()
            : collect();

        $entries = $canView
            ? LedgerJournalEntry::whereIn('source_type', ['profit_distribution', 'profit_distribution_paid'])
                ->orderByDesc('id')->limit(20)->get()
            : collect();

        return view('admin-views.amial.profits.index', [
            'assessment' => $assessment,
            'readiness' => $readiness,
            'requests' => $requests,
            'entries' => $entries,
            'canManage' => (bool) ($operator?->hasPlatformPermission('platform.treasury.issue')),
            'canPay' => (bool) ($operator?->hasPlatformPermission('platform.treasury.issue')
                && $assessment
                && empty($assessment['blockers'])
                && bccomp((string) $assessment['payable'], '0', 4) > 0
                && ($readiness['settings']['beneficiary'] ?? '') !== ''
                && bccomp((string) ($readiness['settings']['reserve'] ?? '0'), '0', 4) > 0),
            'canManageSettings' => (bool) ($ownerStepUpReady
                && $operator?->hasPlatformPermission('platform.treasury.issue')),
            'canDecide' => (bool) ($operator?->hasPlatformPermission('platform.treasury.issue')
                && $operator?->hasPlatformPermission('platform.approvals.decide')),
            'isOwner' => (bool) $operator?->isPlatformOwner(),
            'governanceMode' => $governance['mode'],
            'ownerSolo' => (bool) ($operator?->isPlatformOwner() && $governance['mode'] === 'solo'),
            'ownerStepUpReady' => $ownerStepUpReady,
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'beneficiary' => ['nullable', 'string', 'max:160'],
            'reserve' => ['nullable', 'string', 'max:32'],
            'revision' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'min:10', 'max:255'],
            'owner_code' => ['required', 'string', 'regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
        ]);

        try {
            app(ProfitDistributionSettings::class)->update(
                $request->user(),
                [
                    'enabled' => $request->boolean('enabled'),
                    'beneficiary' => (string) ($data['beneficiary'] ?? ''),
                    'reserve' => (string) ($data['reserve'] ?? ''),
                ],
                (int) $data['revision'],
                $data['reason'],
                $data['owner_code'],
            );
            Toastr::success('حُفظت سياسة توزيع الأرباح.');
        } catch (\Throwable $e) {
            Toastr::error($e->getMessage());
        }

        return back();
    }

    public function request(Request $request): RedirectResponse
    {
        $ownerStepUpReady = $this->ownerStepUpReady($request->user());
        $data = $request->validate([
            'amount' => ['required', 'regex:/^\d{1,16}(\.\d{1,4})?$/'],
            'reference' => ['required', 'string', 'max:160'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'owner_code' => [$ownerStepUpReady ? 'required' : 'prohibited', 'string',
                'regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
        ]);

        try {
            if ($ownerStepUpReady) {
                $approval = DB::transaction(function () use ($request, $data) {
                    $created = app(PlatformProfitDistributionService::class)->requestAllocation(
                        $request->user(), $data['amount'], $data['reason'], $data['reference']
                    );
                    app(ApprovalService::class)->approve(
                        $request->user(), $created->id, $data['reason'], ownerCode: $data['owner_code']
                    );
                    return $created->fresh();
                }, 3);

                $message = 'اعتمد المالك طلب سحب الأرباح رقم '.$approval->request_number.' بعد المصادقة. أُثبت الاستحقاق محاسبيًا؛ لم يُنفّذ تحويل بنكي من داخل المنصة.';
                Toastr::success($message);
                return back()->with('profit_decision', $message);
            }

            $approval = app(PlatformProfitDistributionService::class)->requestAllocation(
                $request->user(), $data['amount'], $data['reason'], $data['reference']
            );
            $message = 'رُفع طلب توزيع برقم '.$approval->request_number.' — ينتظر اعتمادًا مستوفيًا لوضع الحوكمة.';
            Toastr::success($message);
            return back()->with('profit_approval', $message);
        } catch (\DomainException|\RuntimeException $e) {
            Toastr::error($e->getMessage());
            return back()->withErrors(['distribution' => $e->getMessage()]);
        }
    }

    public function decide(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'note' => ['required', 'string', 'min:5', 'max:500'],
            'owner_code' => ['nullable', 'string', 'regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
        ]);

        $approval = ApprovalRequest::whereKey($id)
            ->whereIn('action_type', ['profit_distribution', 'profit_distribution_paid'])
            ->firstOrFail();

        try {
            $service = app(ApprovalService::class);
            $data['decision'] === 'approve'
                ? $service->approve($request->user(), $approval->id, $data['note'], ownerCode: $data['owner_code'] ?? null)
                : $service->reject($request->user(), $approval->id, $data['note'], $data['owner_code'] ?? null);
            $message = 'سُجّل القرار وقُيّد في الدفتر إن كان اعتمادًا.';
            Toastr::success($message);
            return back()->with('profit_decision', $message);
        } catch (\DomainException|\RuntimeException $e) {
            Toastr::error($e->getMessage());
            return back()->withErrors(['distribution' => $e->getMessage()]);
        }
    }

    public function pay(Request $request): RedirectResponse
    {
        $ownerStepUpReady = $this->ownerStepUpReady($request->user());
        $data = $request->validate([
            'allocation_id' => ['required', 'integer', 'min:1'],
            'cash_account' => ['required', 'in:TREASURY_CASH_RESERVE,TREASURY_BANK'],
            'proof' => ['required', 'string', 'min:5', 'max:160'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'owner_code' => [$ownerStepUpReady ? 'required' : 'prohibited', 'string',
                'regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
        ]);

        try {
            if ($ownerStepUpReady) {
                $approval = DB::transaction(function () use ($request, $data) {
                    $created = app(PlatformProfitDistributionService::class)->requestPaymentRecord(
                        $request->user(), (int) $data['allocation_id'], $data['cash_account'], $data['proof'], $data['reason']
                    );
                    app(ApprovalService::class)->approve(
                        $request->user(), $created->id, $data['reason'], ownerCode: $data['owner_code']
                    );
                    return $created->fresh();
                }, 3);

                $message = 'سجّل المالك إثبات صرف الأرباح رقم '.$approval->request_number.' بعد التحقق. تأكد أن التحويل الخارجي نُفّذ فعلًا قبل استخدام هذا الإجراء.';
                Toastr::success($message);
                return back()->with('profit_decision', $message);
            }

            $approval = app(PlatformProfitDistributionService::class)->requestPaymentRecord(
                $request->user(), (int) $data['allocation_id'], $data['cash_account'], $data['proof'], $data['reason']
            );
            $message = 'رُفع إثبات الصرف برقم '.$approval->request_number.' — ينتظر اعتمادًا مستوفيًا لوضع الحوكمة.';
            Toastr::success($message);
            return back()->with('profit_approval', $message);
        } catch (\DomainException|\RuntimeException $e) {
            Toastr::error($e->getMessage());
            return back()->withErrors(['distribution' => $e->getMessage()]);
        }
    }

    private function ownerStepUpReady(?User $operator): bool
    {
        return (bool) ($operator?->isPlatformOwner()
            && app(OwnerGovernanceService::class)->allowsDirect()
            && $operator?->two_factor_enabled
            && $operator?->two_factor_confirmed_at
            && $operator?->two_factor_secret);
    }
}
