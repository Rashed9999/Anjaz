<?php

namespace App\Http\Controllers\Api\V1\Amial;

use App\Http\Controllers\Controller;
use App\Models\KycDocument;
use App\Models\User;
use App\Services\Kyc\KycForensicWatermarkService;
use App\Services\KycDocumentService;
use App\Services\EncryptionService;
use App\Services\PiiAccessAuditService;
use App\Services\Verification\AccountVerificationDecisionService;
use App\Support\YemenGovernorates;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * AMIAL-KYC-DOCS-001 — طرفا الدائرة: العميل يرفع، والمراجع يبتّ.
 *
 * كان في لوحة الدعم زرُّ «طلب تحديث الهوية» ولا مكان يرفع إليه العميل. هذا
 * المتحكّم يغلق الدائرة من طرفيها.
 */
class KycDocumentController extends Controller
{
    public function __construct(
        private readonly KycDocumentService $kyc,
        private readonly PiiAccessAuditService $pii,
        private readonly EncryptionService $encryption,
    ) {
    }

    // ==================== جانب العميل ====================

    /** POST /me/kyc/documents  {doc_type, file} */
    public function upload(Request $request): JsonResponse
    {
        $request->validate([
            'doc_type' => 'required|string',
            'file' => 'required|file|max:8192',
        ]);

        try {
            // AMIAL-KYC-OCR-001: تُقرأ الوثيقة فور رفعها فيجد المراجع الحقول
            // مقترحةً أمامه. والقراءة لا تُفشل الرفع مهما جرى لها.
            $doc = $this->kyc->uploadAndRead(
                $request->user(),
                (string) $request->input('doc_type'),
                $request->file('file'),
            );
        } catch (DomainException $e) {
            return response()->json([
                'success' => false,
                'code' => 'KYC_UPLOAD_REJECTED',
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'تمّ الرفع — سيُراجَع خلال يوم عمل',
            'data' => [
                'id' => $doc->id,
                'doc_type' => $doc->doc_type,
                'status' => $doc->status,
            ],
        ]);
    }

    /** GET /me/kyc/documents — ما رفعه العميل وحالة كلٍّ منه. */
    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();

        $docs = KycDocument::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($d) => [
                'id' => (int) $d->id,
                'doc_type' => $d->doc_type,
                'doc_label' => KycDocument::TYPE_LABELS[$d->doc_type] ?? $d->doc_type,
                'status' => $d->status,
                // سببُ الرفض يُعرَض للعميل عمداً: بدونه يرفع الصورة نفسها
                // مرّةً بعد مرّة ويتّهم النظام بالعطل.
                'rejection_reason' => $d->rejection_reason,
                'uploaded_at' => $d->created_at?->toIso8601String(),
                'reviewed_at' => $d->reviewed_at?->toIso8601String(),
            ])->all();

        return response()->json([
            'success' => true,
            'data' => [
                'documents' => $docs,
                'required_types' => KycDocument::TYPE_LABELS,
                'completeness' => $this->kyc->completenessFor($user, 2),
            ],
        ]);
    }

    // ==================== جانب المراجع ====================

    /**
     * AMIAL-KYC-PANEL-001 — الشاشة التي كانت ناقصة.
     *
     * `queue` و`file` و`approve` و`reject` بُنيت كلّها ولم تُسجَّل إلّا على
     * سطح الـAPI. فالعميل صار يرفع مستنده، والمستند يصل، ولا مراجعَ يملك
     * شاشةً يفتحه فيها — أي أنّ الدائرة التي قيل إنها أُغلقت أُغلق طرفٌ منها
     * وحده.
     */
    public function page()
    {
        return view('admin-views.amial.kyc.index', [
            'governorates' => YemenGovernorates::all(),
        ]);
    }

    /** GET /admin/kyc/queue */
    public function queue(Request $request): JsonResponse
    {
        $rows = $this->auditAndMaskQueue(
            $request,
            $this->kyc->pendingQueue(),
            'kyc_document_pending_queue',
            'عرض طابور مستندات الهوية',
        );

        return response()->json([
            'success' => true,
            'data' => ['queue' => $rows],
        ]);
    }

    /**
     * حسابات اكتملت وثائقها لكن لم يصدر عليها قرار تفعيل نهائي بعد.
     *
     * فصل المستند عن قرار الحساب مقصود، لكن لا يجوز أن يختفي الحساب من
     * الطابور بمجرد اعتماد آخر صورة؛ لذلك لهذا القرار طابور مستقل ظاهر.
     */
    public function activationQueue(Request $request): JsonResponse
    {
        $rows = $this->auditAndMaskQueue(
            $request,
            $this->kyc->activationQueue(),
            'kyc_document_activation_queue',
            'عرض طابور تفعيل الهوية',
        );

        return response()->json([
            'success' => true,
            'data' => ['queue' => $rows],
        ]);
    }

    /**
     * اعتماد الحساب النهائي بعد اكتمال الوثائق.
     *
     * محافظة السكن إلزامية هنا حتى لا تُرسل المنصة رسالة نجاح لحساب تبقى
     * منطقته UNKNOWN، فيصبح موثَّقاً ظاهرياً وعاجزاً عن استقبال التحويلات.
     */
    public function activateAccount(
        Request $request,
        int $id,
        AccountVerificationDecisionService $decisions,
    ): JsonResponse
    {
        $request->validate([
            'target_tier' => ['required', 'integer', Rule::in([2, 3])],
            'governorate' => ['required', 'string', Rule::in(YemenGovernorates::codes())],
        ]);

        $account = User::query()
            ->whereIn('type', [CUSTOMER_TYPE, MERCHANT_TYPE, AGENT_TYPE])
            ->findOrFail($id);

        try {
            // هذا مدخل توافق لواجهة قديمة فقط. لا يملك منطق قرار خاصاً:
            // المسار الحديث والقديم يمران من الخدمة المركزية نفسها، بما في
            // ذلك المراجع المخول، التسلسل، الخصوصية، التنبيهات، وسجل القضية.
            $account = $decisions->decide(
                account: $account,
                reviewer: $request->user(),
                approve: true,
                targetTier: (int) $request->input('target_tier'),
                requestedGovernorate: (string) $request->input('governorate'),
            );
        } catch (DomainException $e) {
            return response()->json([
                'success' => false,
                'code' => 'KYC_ACCOUNT_ACTIVATION_REJECTED',
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'تم اعتماد الهوية وأصبح الحساب بحالة عميل موثق بهوية.',
            'data' => [
                'user_id' => (int) $account->id,
                'is_kyc_verified' => (int) $account->is_kyc_verified === 1,
                'kyc_tier' => (int) $account->kyc_tier,
                'residence_governorate' => $account->residence_governorate,
                'zone_code' => $account->zone_code,
            ],
        ]);
    }

    /**
     * GET /admin/kyc/documents/{id}/file — نسخة مشاهدة جنائية لا الأصل.
     *
     * كل فتح يولّد Trace جديداً ويحرق رقم الموظف والوقت والرمز داخل بكسلات
     * الصورة. السيلفي أكثر حساسية من وثيقة الهوية نفسها، لذلك يحتاج مفتاحاً
     * إضافياً ولا تكفي صلاحية مراجعة KYC العامة.
     */
    public function file(Request $request, int $id)
    {
        $doc = KycDocument::findOrFail($id);
        $viewer = $request->user();
        $this->assertDocumentAccess($doc, $viewer, false);

        if ($doc->doc_type === KycDocument::TYPE_SELFIE
            && !$viewer->hasPlatformPermission('platform.customers.kyc.biometric.view')) {
            abort(403, 'صورة الوجه محمية بصلاحية بيومترية مستقلة.');
        }

        try {
            $preview = app(KycForensicWatermarkService::class)->render(
                $doc,
                $viewer,
                (string) $request->query('reason', 'مراجعة مستند هوية'),
            );
        } catch (RuntimeException $e) {
            // لا fallback إلى الأصل أبداً: إن تعذّر الحرق، تتعطل المعاينة
            // ولا تتعطل الخصوصية. يُطلب تحويل المستند إلى JPG/PNG آمن.
            return response()->json([
                'success' => false,
                'code' => $e->getMessage(),
                'message' => 'تعذّرت المعاينة الآمنة لهذا الملف. حوّله إلى JPG أو PNG؛ الأصل لن يُرسل بلا علامة مائية.',
            ], 415, ['Cache-Control' => 'no-store, private']);
        }

        return response($preview['bytes'], 200, [
            'Content-Type' => $preview['mime'],
            'Cache-Control' => 'no-store, private, max-age=0',
            'Pragma' => 'no-cache',
            'Content-Disposition' => 'inline',
            'X-Amial-View-Trace' => $preview['trace_code'],
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * GET /admin/kyc/documents/{id}/ocr — ما قرأه المحرّك.
     *
     * يُقرأ منفصلاً عن الصورة لا مدمجاً بها: الصورة تُحمَّل في إطارٍ ثنائيّ،
     * وهذه بيانات. ودمجُهما يجعل عرض الحقول ينتظر تحميل صورةٍ بحجم ميغابايت.
     */
    public function ocr(Request $request, int $id): JsonResponse
    {
        $doc = KycDocument::findOrFail($id);
        $this->assertDocumentAccess($doc, $request->user(), false);
        $this->auditDocumentPiiRead($request, $doc, 'kyc_ocr_fields', 'عرض حقول OCR لمستند الهوية');

        return response()->json([
            'success' => true,
            'data' => app(\App\Services\KycOcrService::class)->forReviewer($doc),
        ]);
    }

    /** POST /admin/kyc/documents/{id}/fields — إقرار المراجع للحقول. */
    public function confirmFields(Request $request, int $id): JsonResponse
    {
        $doc = KycDocument::findOrFail($id);
        $this->assertDocumentAccess($doc, $request->user(), true);

        try {
            $doc = app(\App\Services\KycOcrService::class)
                ->confirmFields($doc, $request->user(), (array) $request->input('fields', []));
        } catch (DomainException $e) {
            return response()->json([
                'success' => false, 'code' => 'KYC_FIELDS_REJECTED',
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'أُقرّت الحقول',
            'data' => ['id' => $doc->id],
        ]);
    }

    /** POST /admin/kyc/documents/{id}/reread — إعادة القراءة. */
    public function reread(Request $request, int $id): JsonResponse
    {
        $doc = KycDocument::findOrFail($id);
        $this->assertDocumentAccess($doc, $request->user(), false);
        $this->auditDocumentPiiRead($request, $doc, 'kyc_ocr_reread', 'إعادة قراءة مستند الهوية');
        $doc = app(\App\Services\KycOcrService::class)->process($doc);

        return response()->json([
            'success' => true,
            'message' => 'أُعيدت القراءة',
            'data' => app(\App\Services\KycOcrService::class)->forReviewer($doc),
        ]);
    }

    /** POST /admin/kyc/documents/{id}/approve  {expires_at?} */
    public function approve(Request $request, int $id): JsonResponse
    {
        $doc = KycDocument::findOrFail($id);
        $this->assertDocumentAccess($doc, $request->user(), true);

        try {
            $doc = $this->kyc->approve(
                $doc, $request->user(), $request->input('expires_at'),
            );
        } catch (DomainException $e) {
            return response()->json([
                'success' => false, 'code' => 'KYC_REVIEW_REJECTED',
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'اعتُمد المستند',
            'data' => [
                'id' => $doc->id,
                'completeness' => $this->kyc->completenessFor(
                    User::findOrFail($doc->user_id), 2,
                ),
            ],
        ]);
    }

    /** POST /admin/kyc/documents/{id}/reject  {reason} */
    public function reject(Request $request, int $id): JsonResponse
    {
        $request->validate(['reason' => 'required|string|min:3']);

        $doc = KycDocument::findOrFail($id);
        $this->assertDocumentAccess($doc, $request->user(), true);

        try {
            $doc = $this->kyc->reject($doc, $request->user(), (string) $request->input('reason'));
        } catch (DomainException $e) {
            return response()->json([
                'success' => false, 'code' => 'KYC_REVIEW_REJECTED',
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'رُفض المستند وأُبلغ العميل بالسبب',
            'data' => ['id' => $doc->id, 'reason' => $doc->rejection_reason],
        ]);
    }

    private function auditAndMaskQueue(
        Request $request,
        array $rows,
        string $fieldName,
        string $reason,
    ): array {
        $viewer = $request->user();
        if (! $viewer || ! $viewer->hasPlatformPermission('platform.customers.kyc.view')) {
            abort(403, 'عرض طابور الهوية يتطلب صلاحية KYC.');
        }

        $this->pii->logBatchAccess(
            actorUserId: (int) $viewer->id,
            subjectType: 'user',
            subjectIds: array_column($rows, 'user_id'),
            fieldName: $fieldName,
            accessType: 'view',
            accessReason: $reason,
            requireRecorded: true,
        );

        if (! $viewer->hasPlatformPermission('platform.customers.pii.reveal')) {
            foreach ($rows as &$row) {
                if (array_key_exists('customer_phone', $row)) {
                    $row['customer_phone'] = $this->encryption->maskPhone((string) $row['customer_phone']) ?? '—';
                }
            }
            unset($row);
        }

        return $rows;
    }

    private function auditDocumentPiiRead(
        Request $request,
        KycDocument $document,
        string $fieldName,
        string $reason,
    ): void {
        $this->pii->logAccess(
            actorUserId: (int) $request->user()->id,
            subjectType: 'user',
            subjectId: (int) $document->user_id,
            fieldName: $fieldName,
            accessType: 'view',
            accessReason: $reason,
            requireRecorded: true,
        );
    }

    private function assertDocumentAccess(KycDocument $document, ?User $viewer, bool $decision): void
    {
        if (!$viewer || !$viewer->hasPlatformPermission('platform.customers.kyc.view')) {
            abort(403, 'عرض مستندات الهوية يتطلب صلاحية KYC.');
        }

        if ($document->doc_type === KycDocument::TYPE_SELFIE
            && !$viewer->hasPlatformPermission('platform.customers.kyc.biometric.view')) {
            abort(403, 'صورة الوجه محمية بصلاحية بيومترية مستقلة.');
        }

        try {
            app(\App\Services\Kyc\KycPrivacyService::class)
                ->assertReviewerAccess($document->user_id, $viewer, $decision);
        } catch (DomainException $e) {
            abort(403, $e->getMessage());
        }
    }

}
