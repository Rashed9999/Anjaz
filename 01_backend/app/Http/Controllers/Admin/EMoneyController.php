<?php

namespace App\Http\Controllers\Admin;

use App\CentralLogics\helpers;
use App\Http\Controllers\Controller;
use App\Models\EMoney;
use App\Services\PlatformTreasuryService;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EMoneyController extends Controller
{
    public function __construct(
        private EMoney $eMoney,
        private readonly PlatformTreasuryService $treasury,
    )
    {
    }

    public function index(): View
    {
        $usedBalance = $this->eMoney->with('user')
            ->where('user_id', '!=', Helpers::get_admin_id())
            ->sum('current_balance');

        $unusedBalance = $this->eMoney->with('user')
            ->where('user_id', Helpers::get_admin_id())
            ->sum('current_balance');

        $pendingBalance = $this->eMoney->with('user')->sum('pending_balance');

        $totalBalance = $usedBalance + $unusedBalance;
        $chargeEarned = $this->eMoney->with('user')->find(Auth::id())->charge_earned ?? 0;

        $balance = [];
        $balance['total_balance'] = $totalBalance;
        $balance['used_balance'] = $usedBalance + $pendingBalance;
        $balance['unused_balance'] = $unusedBalance;
        $balance['total_earned'] = $chargeEarned;
        $issuances = \App\Models\ApprovalRequest::where('action_type', 'treasury_issuance')
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('id')->paginate(10, ['*'], 'requests')->withQueryString();
        $entries = \App\Models\Ledger\LedgerJournalEntry::where('source_type', 'treasury_issuance')
            ->orderByDesc('id')->paginate(10, ['*'], 'entries')->withQueryString();
        $keys = $issuances->getCollection()->map(fn ($item) =>
            'treasury:'.hash('sha256', $item->payload['reference'] ?? ''));
        $linked = \App\Models\Ledger\LedgerJournalEntry::whereIn('idempotency_key', $keys)
            ->pluck('entry_ulid', 'idempotency_key');

        // AMIAL-OWNER-CONTROL-360 · C — أدلّة التمويل: لا إصدار فرديّ بلا دليل.
        $fundingEvidence = \App\Models\Treasury\TreasuryFundingEvidence::with(['recorder', 'verifier'])
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 WHEN status = 'verified' THEN 1 ELSE 2 END")
            ->orderByDesc('id')->paginate(10, ['*'], 'evidence')->withQueryString();

        return view('admin-views.emoney.index', compact('balance', 'issuances', 'entries', 'linked', 'fundingEvidence'));
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'amount' => ['required', 'numeric', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'reference' => ['required', 'string', 'max:120'],
            'owner_code' => ['sometimes','nullable','string','regex:/^[0-9]{6}$/D'],
            'reason' => ['required', 'string', 'max:500'],
            // AMIAL-TREASURY-SOURCE-001 — الطرفُ المقابلُ في الدفتر يتبع
            // هذا الحقل. وغيابُه يعني أنّ كلَّ إصدارٍ يُقيَّد «نقدٌ في
            // الخزينة» — وهي كذبةٌ في ثلاثةٍ من خمسة مصادر.
            'funding_source' => ['nullable', 'string',
                \Illuminate\Validation\Rule::in(array_keys(PlatformTreasuryService::FUNDING_SOURCES))],
        ], [
            'amount.regex' => translate('Amount must be a valid number with up to 12 digits before the decimal point and up to 2 digits after the decimal point.'),
            'amount.required' => translate('Amount is required.'),
        ]);

        try {
            // AMIAL-TREASURY-MAKERCHECKER-001 — **الطلبُ لا الإصدار.**
            // والخدمةُ تقرّر: دون الحدّ تُصدر، وفوقه ترفع طلباً يعتمده
            // مشرفٌ آخر — **والمالُ يُخلَق لحظةَ الاعتماد لا لحظةَ الطلب**.
            $issued = $this->treasury->requestIssuance(
                $request->input('amount'), $request->user(),
                $request->input('reference'), $request->input('reason'),
                (string) $request->input('funding_source', 'treasury_supply'),
                $request->header('Idempotency-Key'),
                $request->filled('owner_code') ? (string)$request->input('owner_code') : null,
            );

            if (($issued['mode'] ?? '') === 'pending_approval') {
                Toastr::success(translate('أُنشئ طلب ').$issued['request']->request_number
                    .translate(' — ينتظر اعتماد مشرف آخر. لم يُصدَر رصيدٌ بعد.'));

                return back();
            }

            Helpers::send_transaction_notification(
                Helpers::get_admin_id(), (float) $request->input('amount'), CASH_IN);
            Toastr::success($issued['duplicate']
                ? translate('This treasury issuance was already recorded.')
                : translate('Treasury issuance posted successfully.'));
        } catch (\Throwable $e) {
            Toastr::error($e->getMessage() ?: translate('Something went wrong!'));
        }
        return back();
    }

    // ══════════════════════════════════════════════════════════════════
    // AMIAL-OWNER-CONTROL-360 · C — سجلّ أدلّة التمويل
    //
    // الإصدارُ الفرديّ المحروس كان يقبل مرجعًا نصّيًّا وحده — و«المرجعُ ليس
    // إثباتَ وصول الأموال» كما قال تعليقُ الخدمة نفسُه. فصار لكلّ إصدارٍ
    // مستندُ توريدٍ مسجَّلٌ ومُتحقَّقٌ منه بيد مشرفٍ آخر، ويُستهلك في
    // معاملة الإصدار. وهذه الشاشةُ هي مدخلُه الوحيد.
    // ══════════════════════════════════════════════════════════════════

    public function storeFundingEvidence(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'funding_source' => ['required', 'string', 'max:40'],
            'reference' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'received_at' => ['required', 'date', 'before_or_equal:today'],
            'document_hash' => ['required', 'string', 'regex:/^[a-fA-F0-9]{64}$/'],
            'document_path' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            app(\App\Services\Treasury\TreasuryFundingEvidenceService::class)
                ->record($data, $request->user());
            Toastr::success(translate('سُجّل دليل التمويل — يحتاج تحقّق مشرفٍ آخر قبل الإصدار.'));
        } catch (\RuntimeException $e) {
            Toastr::error($e->getMessage());
        }

        return back();
    }

    public function verifyFundingEvidence(Request $request, string $ulid): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);
        $evidence = \App\Models\Treasury\TreasuryFundingEvidence::where('evidence_ulid', $ulid)->firstOrFail();

        try {
            app(\App\Services\Treasury\TreasuryFundingEvidenceService::class)
                ->verify($evidence, $request->user(), $data['reason']);
            Toastr::success(translate('اعتُمد دليل التمويل — صار صالحًا لإصدارٍ واحد.'));
        } catch (\RuntimeException $e) {
            Toastr::error($e->getMessage());
        }

        return back();
    }

    public function rejectFundingEvidence(Request $request, string $ulid): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);
        $evidence = \App\Models\Treasury\TreasuryFundingEvidence::where('evidence_ulid', $ulid)->firstOrFail();

        try {
            app(\App\Services\Treasury\TreasuryFundingEvidenceService::class)
                ->reject($evidence, $request->user(), $data['reason']);
            Toastr::success(translate('رُفض دليل التمويل.'));
        } catch (\RuntimeException $e) {
            Toastr::error($e->getMessage());
        }

        return back();
    }

}
