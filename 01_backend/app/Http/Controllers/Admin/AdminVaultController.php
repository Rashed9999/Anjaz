<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Vault\ArchiveDocument;
use App\Models\Vault\ArchiveLegalHold;
use App\Services\ApprovalService;
use App\Services\Vault\DigitalVaultService;
use App\Services\Vault\FinancialTimeMachineService;
use App\Services\Vault\MoneyFlowExplorerService;
use App\Services\Vault\VaultArchiveSearchService;
use App\Services\Vault\VaultIntegrityService;
use App\Services\Vault\VaultLegalHoldService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * AMIAL-VAULT-ADMIN-001 — مركز الأرشيف والذاكرة المالية الرقمية (AMIAL VAULT / AFRAC).
 *
 * يوحّد الوصول الرقابي والمحاسبي إلى:
 * - البحث الشامل عبر الحسابات والمعاملات والقيود والإيصالات والوثائق (مع قناع PII تلقائي)
 * - آلة الزمن المالية (Financial Time Machine) بدقة 4 خانات عشرية من الدفتر المزدوج
 * - مستكشف حركة الأموال (Money Flow Explorer) بفصل صريح بين المثبت محاسبياً والاستنتاج التحليلي
 * - الخزنة الرقمية (Digital Vault) ببصمات SHA-256 غير القابلة للاستبدال
 * - التجميد القانوني والتصدير الخاضعين لمبدأ العينين الأربع (4-Eyes Maker-Checker)
 * - فحص سلامة السجلات والأدلة الرقمية وملف أرشيف الوكلاء والحسابات المغلقة
 */
class AdminVaultController extends Controller
{
    public function __construct(
        private readonly VaultArchiveSearchService $search,
        private readonly DigitalVaultService $vault,
        private readonly FinancialTimeMachineService $timeMachine,
        private readonly MoneyFlowExplorerService $flowExplorer,
        private readonly VaultLegalHoldService $legalHolds,
        private readonly VaultIntegrityService $integrity,
        private readonly ApprovalService $approvals,
    ) {}

    public function index(Request $request): View
    {
        /** @var User $actor */
        $actor = $request->user('user');

        $metrics = $this->search->dashboardMetrics();

        // 1) البحث الموحّد
        $searchQuery = trim((string) $request->query('q', ''));
        $searchResults = $searchQuery !== ''
            ? $this->search->unifiedSearch($searchQuery, $actor)
            : null;

        // 2) آلة الزمن المالية
        $tmUserId = (int) $request->query('tm_user_id', 0);
        $tmAsOf = trim((string) $request->query('tm_as_of', ''));
        $timeMachineResult = null;
        $timeMachineError = null;
        if ($tmUserId > 0 && $tmAsOf !== '') {
            try {
                $timeMachineResult = $this->timeMachine->balanceAt(
                    userId: $tmUserId,
                    asOf: $tmAsOf,
                    actorUserId: (int) $actor->id,
                    accessReason: 'استعلام آلة الزمن المالية من لوحة الأرشيف المصرفي',
                );
            } catch (Throwable $e) {
                $timeMachineError = $e->getMessage();
            }
        }

        // 3) مستكشف حركة الأموال
        $flowRef = trim((string) $request->query('flow_ref', ''));
        $flowHours = max(1, min(168, (int) $request->query('flow_hours', 24)));
        $moneyFlowResult = null;
        if ($flowRef !== '') {
            $moneyFlowResult = $this->flowExplorer->trace(
                reference: $flowRef,
                includeDownstreamHeuristics: true,
                windowHours: $flowHours,
                actorUserId: (int) $actor->id,
            );
        }

        // 4) أرشيف الوكلاء
        $agentUserId = (int) $request->query('agent_user_id', 0);
        $agentArchive = $agentUserId > 0
            ? $this->search->agentArchiveSummary($agentUserId)
            : null;

        // 5) القوائم الرقابية والأرشيفية
        $closedAccounts = $this->search->closedAccountsList(20);

        $recentDocuments = Schema::hasTable('archive_documents')
            ? DB::table('archive_documents')->orderByDesc('id')->limit(20)->get()->all()
            : [];

        $legalHoldsList = Schema::hasTable('archive_legal_holds')
            ? DB::table('archive_legal_holds')->orderByDesc('id')->limit(25)->get()->all()
            : [];

        $recentExports = Schema::hasTable('report_exports')
            ? DB::table('report_exports')
                ->where('report_type', 'vault_package')
                ->orderByDesc('id')
                ->limit(15)
                ->get()
                ->all()
            : [];

        $integrityRuns = Schema::hasTable('archive_integrity_runs')
            ? DB::table('archive_integrity_runs')->orderByDesc('id')->limit(10)->get()->all()
            : [];

        return view('admin-views.amial.vault.index', [
            'metrics' => $metrics,
            'searchQuery' => $searchQuery,
            'searchResults' => $searchResults,
            'tmUserId' => $tmUserId > 0 ? $tmUserId : null,
            'tmAsOf' => $tmAsOf,
            'timeMachineResult' => $timeMachineResult,
            'timeMachineError' => $timeMachineError,
            'flowRef' => $flowRef,
            'flowHours' => $flowHours,
            'moneyFlowResult' => $moneyFlowResult,
            'agentUserId' => $agentUserId > 0 ? $agentUserId : null,
            'agentArchive' => $agentArchive,
            'closedAccounts' => $closedAccounts,
            'recentDocuments' => $recentDocuments,
            'legalHoldsList' => $legalHoldsList,
            'recentExports' => $recentExports,
            'integrityRuns' => $integrityRuns,
            'canDownloadDocs' => $actor->hasPlatformPermission('platform.vault.documents.download'),
            'canRequestHold' => $actor->hasPlatformPermission('platform.vault.legal_hold.request'),
            'canRequestExport' => $actor->hasPlatformPermission('platform.vault.export.request'),
            'canRunIntegrity' => $actor->hasPlatformPermission('platform.vault.integrity.run'),
            'canRevealPii' => $actor->hasPlatformPermission('platform.customers.pii.reveal'),
        ]);
    }

    public function downloadDocument(string $ulid, Request $request): Response|RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user('user');

        $document = ArchiveDocument::where('vault_ulid', $ulid)->firstOrFail();
        $reason = trim((string) $request->query('reason', 'تنزيل وثيقة مختومة من مركز الأرشيف المصرفي'));

        try {
            $payload = $this->vault->readContent($document, (int) $actor->id, $reason);
        } catch (DomainException $e) {
            return redirect()
                ->route('admin.amial.vault.index')
                ->with('error', $e->getMessage());
        }

        $ext = pathinfo((string) $document->storage_path, PATHINFO_EXTENSION) ?: 'bin';
        $filename = sprintf('%s_v%d.%s', $document->vault_ulid, (int) $document->version, $ext);

        return response($payload['content'], 200, [
            'Content-Type' => $payload['mime_type'],
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'X-Vault-ULID' => $payload['vault_ulid'],
            'X-Vault-SHA256' => $payload['sha256_hash'],
        ]);
    }

    public function requestLegalHold(Request $request): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user('user');

        $data = $request->validate([
            'subject_type' => ['required', 'string', 'in:user,transaction,journal_entry,archive_document,agent_profile'],
            'subject_id' => ['required', 'string', 'max:64'],
            'reason_ar' => ['required', 'string', 'min:5', 'max:1000'],
            'case_reference' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $hold = $this->legalHolds->requestPlaceHold(
                maker: $actor,
                subjectType: (string) $data['subject_type'],
                subjectId: (string) $data['subject_id'],
                reasonAr: (string) $data['reason_ar'],
                caseReference: $data['case_reference'] ?? null,
            );
        } catch (DomainException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('admin.amial.vault.index')
            ->with('success', 'تم تقديم طلب التجميد القانوني (' . $hold->hold_ulid . ') وهو بانتظار اعتماد الموظف الثاني (أربع عيون).');
    }

    public function requestReleaseLegalHold(int $id, Request $request): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user('user');

        $data = $request->validate([
            'reason_ar' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $hold = ArchiveLegalHold::findOrFail($id);

        try {
            $approval = $this->legalHolds->requestReleaseHold(
                maker: $actor,
                hold: $hold,
                reasonAr: (string) $data['reason_ar'],
            );
        } catch (DomainException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('admin.amial.vault.index')
            ->with('success', 'تم تقديم طلب رفع التجميد القانوني (' . $approval->request_number . ') بانتظار اعتماد الموظف الثاني.');
    }

    public function requestExport(Request $request): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user('user');

        $data = $request->validate([
            'scope_type' => ['required', 'string', 'in:customer_360,agent_archive,ledger_period,money_flow,closed_accounts'],
            'target_ref' => ['required', 'string', 'max:120'],
            'format' => ['required', 'string', 'in:pdf,csv,excel'],
            'reason_ar' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $exportUlid = (string) Str::ulid();

        $approval = DB::transaction(function () use ($actor, $data, $exportUlid) {
            $paramsJson = json_encode([
                'scope_type' => $data['scope_type'],
                'target_ref' => $data['target_ref'],
                'reason_ar' => $data['reason_ar'],
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            $insert = [
                'export_ulid' => $exportUlid,
                'requested_by_user_id' => (int) $actor->id,
                'requester_type' => 'admin',
                'report_type' => 'vault_package',
                'format' => $data['format'],
                'parameters' => $paramsJson,
                'status' => 'pending',
                'zone_code' => (string) ($actor->zone_code ?: 'SOUTH'),
                'created_at' => now(),
                'updated_at' => now(),
            ];

            if (Schema::hasColumn('report_exports', 'classification')) {
                $insert['classification'] = 'confidential';
            }
            if (Schema::hasColumn('report_exports', 'sha256_hash')) {
                $insert['sha256_hash'] = hash('sha256', $exportUlid . '|' . $paramsJson);
            }

            $exportId = (int) DB::table('report_exports')->insertGetId($insert);

            $req = $this->approvals->submit(
                maker: $actor,
                actionType: 'vault_export',
                subjectUserId: (int) $actor->id,
                reason: (string) $data['reason_ar'],
                payload: [
                    'export_id' => $exportId,
                    'export_ulid' => $exportUlid,
                    'scope_type' => $data['scope_type'],
                    'target_ref' => $data['target_ref'],
                    'format' => $data['format'],
                ],
            );

            if (Schema::hasColumn('report_exports', 'approval_request_id')) {
                DB::table('report_exports')
                    ->where('id', $exportId)
                    ->update(['approval_request_id' => $req->id]);
            }

            return $req;
        });

        return redirect()
            ->route('admin.amial.vault.index')
            ->with('success', 'تم تسجيل طلب تصدير الحزمة الأرشيفية (' . $approval->request_number . ') بانتظار الموافقة الثنائية.');
    }

    public function runIntegrity(Request $request): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user('user');

        $data = $request->validate([
            'scope' => ['nullable', 'string', 'in:full,audit_chain,ledger_zero_sum,vault_hashes,time_machine_parity'],
        ]);

        $run = $this->integrity->run(
            scope: (string) ($data['scope'] ?? 'full'),
            triggeredByUserId: (int) $actor->id,
        );

        if ($run->status === 'passed') {
            return redirect()
                ->route('admin.amial.vault.index')
                ->with('success', 'اكتملت جولة فحص سلامة الأرشيف بنجاح (' . $run->checked_count . ' عنصر مفحوص — 0 تعارض).');
        }

        return redirect()
            ->route('admin.amial.vault.index')
            ->with('error', 'رصدت جولة فحص السلامة (' . $run->mismatch_count . ') حالة تعارض تتطلب المراجعة الفورية.');
    }
}
