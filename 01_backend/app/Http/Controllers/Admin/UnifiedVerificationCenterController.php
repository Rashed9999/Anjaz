<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\KycDocument;
use App\Models\AgentProfile;
use App\Models\MerchantProfile;
use App\Models\MerchantVerificationRequest;
use App\Models\User;
use App\Services\MerchantVerificationService;
use App\Services\EncryptionService;
use App\Services\Admin\KycEvidenceService;
use App\Services\Kyc\KycPrivacyService;
use App\Services\Kyc\ResidenceVerificationService;
use App\Services\KycTierService;
use App\Services\PiiAccessAuditService;
use App\Services\Verification\VerificationCaseService;
use App\Services\Verification\AccountVerificationDecisionService;
use App\Support\YemenGovernorates;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * AMIAL-KYC-ONE-CENTER-001 — شاشة القضية الواحدة، لا ثلاثة روابط.
 * قراءة فقط: كلّ القرارات تمرّ بالخدمات والمسارات المحروسة الموجودة.
 */
class UnifiedVerificationCenterController extends Controller
{
    public function page()
    {
        return view('admin-views.amial.kyc.center', [
            'governorates' => YemenGovernorates::all(),
        ]);
    }

    public function queue(Request $request, ResidenceVerificationService $residence, PiiAccessAuditService $pii, EncryptionService $encryption): JsonResponse
    {
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
        ]);
        $reviewer = $request->user();
        $canRestricted = $reviewer->hasPlatformPermission('platform.customers.kyc.restricted.view');
        $canRevealPii = $reviewer->hasPlatformPermission('platform.customers.pii.reveal');
        $canViewStaffSecurity = $reviewer->hasPlatformPermission('platform.staff.security.view');
        $visibleTypes = [CUSTOMER_TYPE, AGENT_TYPE];
        if ($canViewStaffSecurity) $visibleTypes[] = ADMIN_TYPE;
        $q = trim((string) ($input['q'] ?? ''));

        // كُلّ مصدر يصل إلى نفس القائمة: تسجيل جديد، مستند، سكن، ترقية هوية.
        // الأولوية للطلبات الفعلية حتى لا تطمر حسابات Tier 0 الحديثة طابور المراجعة.
        $pendingDocumentIds = KycDocument::query()
            ->where('status', KycDocument::STATUS_PENDING)
            ->orderBy('created_at')->limit(200)->pluck('user_id')->all();
        $pendingResidence = collect($residence->pendingQueue(200));
        $pendingResidenceIds = $pendingResidence->pluck('user_id')->all();
        // طلب التاجر كان يعيش في طابور منفصل، فيختفي من المركز إذا لم
        // يرفع وثيقة KYC حديثة. نجلب المعرف فقط؛ الأدلة تبقى محمية في
        // ملف الحساب ولا تُرسل إلى الطابور.
        $pendingMerchantIds = MerchantVerificationRequest::query()
            ->whereIn('status', ['pending_review', 'resubmission_required'])
            ->orderBy('created_at')->limit(200)->pluck('merchant_user_id')->all();
        $pendingAgentIds = Schema::hasTable('agent_profiles')
            ? AgentProfile::query()->whereIn('status', ['pending_approval', 'suspended'])
                ->orderBy('updated_at')->limit(200)->pluck('user_id')->all()
            : [];

        $newAccountIds = User::query()
            ->whereIn('type', [CUSTOMER_TYPE, AGENT_TYPE])
            ->where(fn ($builder) => $builder->whereNull('is_kyc_verified')
                ->orWhere('is_kyc_verified', 0))
            ->orderByDesc('id')->limit(150)->pluck('id')->all();
        $staffSecurityIds = [];
        if ($canViewStaffSecurity) {
            $staffSecurityQuery = User::query()->where('users.type', ADMIN_TYPE);
            if (Schema::hasTable('admin_user_roles')) {
                $staffSecurityQuery->leftJoin('admin_user_roles as aur', 'aur.user_id', '=', 'users.id')
                    ->select('users.id')->distinct();
            }
            $staffSecurityQuery->where(fn ($builder) => $builder->whereNull('users.two_factor_enabled')
                ->orWhere('users.two_factor_enabled', false)
                ->orWhereNull('users.two_factor_confirmed_at')
                ->when(Schema::hasTable('admin_user_roles'), fn ($nested) => $nested->orWhereNull('aur.user_id')));
            $staffSecurityIds = $staffSecurityQuery->orderByDesc('users.id')->limit(150)
                ->pluck('users.id')->all();
        }

        // يظل طلب ترقية المستوى الثالث ظاهرًا بعد اعتماد آخر وثيقة.
        $identityCandidateIds = KycDocument::query()
            ->where('status', KycDocument::STATUS_APPROVED)
            ->whereIn('doc_type', [
                KycDocument::TYPE_ID_FRONT,
                KycDocument::TYPE_ID_BACK,
                KycDocument::TYPE_ADDRESS_PROOF,
            ])
            ->orderByDesc('id')->limit(220)->pluck('user_id')->all();

        $ids = array_values(array_unique(array_map('intval', array_merge(
            $pendingDocumentIds, $pendingResidenceIds, $pendingMerchantIds, $pendingAgentIds, $newAccountIds,
            $staffSecurityIds, $identityCandidateIds
        ))));

        $usersQuery = User::query()
            ->whereIn('type', $visibleTypes);

        // New opening requests are decided exclusively by Muwathaq and the
        // final administration gate. Exclude them from the historical KYC queue
        // so the same applicant never receives two competing approval workflows.
        if (Schema::hasTable('muwathaq_account_opening_applications')) {
            $usersQuery->whereNotIn('users.id', function ($subquery) {
                $subquery->select('user_id')->from('muwathaq_account_opening_applications')
                    ->whereIn('status', ['submitted', 'under_review', 'needs_more_info', 'awaiting_admin_approval']);
            });
        }

        if (Schema::hasTable('muwathaq_review_requests')) {
            $usersQuery->whereNotIn('users.id', function ($subquery) {
                $subquery->select('user_id')->from('muwathaq_review_requests')->where('kind', \App\Models\MuwathaqReviewRequest::KIND_TIER_UPGRADE)->whereIn('status', \App\Models\MuwathaqReviewRequest::OPEN);
            });
        }

        // البحث لا يتقيّد بآخر 150 تسجيلًا: يستطيع المراجع فتح طلبٍ أقدم
        // برقم الحساب أو الهاتف، ولو خرج من نافذة الطابور السريع.
        if ($q === '') {
            $usersQuery->whereIn('id', $ids);
        } else {
            $usersQuery->where(function ($builder) use ($q, $canRevealPii) {
                if (ctype_digit($q)) {
                    $builder->orWhere('id', (int) $q);
                }
                if ($canRevealPii) {
                    $builder->orWhere('phone', 'like', '%'.$q.'%');
                }
                $builder->orWhere('f_name', 'like', '%'.$q.'%')
                    ->orWhere('l_name', 'like', '%'.$q.'%')
                    ->orWhere('declared_legal_name', 'like', '%'.$q.'%');
            });
        }

        $users = $usersQuery->orderByDesc('id')->limit(350)->get([
            'id', 'type', 'f_name', 'l_name', 'phone', 'is_kyc_verified',
            'kyc_tier', 'kyc_tier_updated_at', 'created_at',
        ]);
        $visibleIds = $users->pluck('id')->all();

        $documents = KycDocument::query()->whereIn('user_id', $visibleIds)
            ->whereIn('status', [
                KycDocument::STATUS_PENDING, KycDocument::STATUS_APPROVED,
            ])->get()->groupBy('user_id');
        $residenceByUser = $pendingResidence->keyBy('user_id');
        $agentProfiles = Schema::hasTable('agent_profiles')
            ? AgentProfile::query()->whereIn('user_id', $visibleIds)->get()->keyBy('user_id')
            : collect();

        // الفلترة داخل الخادم قبل تسليم أي اسم أو رقم هاتف أو عدد تفصيلي.
        $restrictedIds = Schema::hasTable('kyc_verification_cases')
            ? DB::table('kyc_verification_cases')->whereIn('user_id', $visibleIds)
                ->where('restricted_review', true)->pluck('user_id')->mapWithKeys(
                    fn ($id) => [(int) $id => true]
                )->all()
            : [];

        $rows = [];
        foreach ($users as $user) {
            $restricted = isset($restrictedIds[(int) $user->id]);
            if ($restricted && !$canRestricted) {
                continue;
            }

            $userDocs = $documents->get($user->id, collect());
            $pending = $userDocs->where('status', KycDocument::STATUS_PENDING);
            $approved = $userDocs->filter(fn (KycDocument $doc) => $doc->isUsable())
                ->pluck('doc_type')->unique()->all();
            $hasResidence = $residenceByUser->has($user->id);
            $tier = (int) ($user->kyc_tier ?? 0);
            $verified = (int) $user->is_kyc_verified === 1;
            $agentProfile = $agentProfiles->get($user->id);
            $agentNeedsReview = (int) $user->type === AGENT_TYPE && $agentProfile
                && in_array($agentProfile->status, ['pending_approval', 'suspended'], true);

            $displayPhone = $reviewer->hasPlatformPermission('platform.customers.pii.reveal')
            ? $user->phone
            : ($encryption->maskPhone((string) ($user->phone ?? '')) ?? '—');

        if ((int) $user->type === ADMIN_TYPE) {
                $rows[] = [
                    'id' => (int) $user->id,
                    'name' => trim((string) ($user->f_name.' '.$user->l_name)) ?: '—',
                    'phone' => $displayPhone,
                    'role' => 'موظف إدارة',
                    'stage' => 'security',
                    'restricted' => false,
                    'pending_documents' => 0,
                    'residence_pending' => false,
                    'tier' => 0,
                    'registered_at' => $user->created_at?->format('Y-m-d H:i'),
                ];
                continue;
            }

            $hasBasicIdentity = in_array(KycDocument::TYPE_ID_FRONT, $approved, true)
                && in_array(KycDocument::TYPE_ID_BACK, $approved, true);
            $hasNewTierThreeEvidence = $tier === 2
                && $userDocs->contains(fn (KycDocument $doc) =>
                    $doc->doc_type === KycDocument::TYPE_ADDRESS_PROOF
                    && $doc->isUsable()
                    && (!$user->kyc_tier_updated_at
                        || $doc->created_at?->greaterThan($user->kyc_tier_updated_at)));

            // لا يظهر حساب قديم معتمد لمجرد وجود صورة هوية في أرشيفه.
            if ($verified && !$agentNeedsReview && !$hasResidence && $pending->isEmpty() && !$hasNewTierThreeEvidence) {
                continue;
            }

            $stage = $agentNeedsReview ? 'agent'
                : ($hasResidence ? 'residence'
                : ($pending->isNotEmpty() ? 'documents'
                    : (($hasBasicIdentity || $hasNewTierThreeEvidence) ? 'decision' : 'new')));

            $rows[] = [
                'id' => (int) $user->id,
                'name' => trim((string) ($user->f_name.' '.$user->l_name)) ?: '—',
                'phone' => (string) ($user->phone ?? ''),
                'role' => match ((int) $user->type) {
                    MERCHANT_TYPE => 'تاجر',
                    AGENT_TYPE => 'وكيل',
                    default => 'عميل',
                },
                'stage' => $stage,
                'restricted' => $restricted,
                'pending_documents' => $pending->count(),
                'residence_pending' => $hasResidence,
                'tier' => $tier,
                'registered_at' => $user->created_at?->format('Y-m-d H:i'),
            ];
        }

        $priority = ['decision' => 0, 'agent' => 1, 'residence' => 2, 'documents' => 3, 'new' => 4, 'security' => 5];
        usort($rows, static fn ($a, $b) =>
            ($priority[$a['stage']] <=> $priority[$b['stage']])
            ?: strcmp((string) $a['registered_at'], (string) $b['registered_at'])
        );
        $counts = array_count_values(array_column($rows, 'stage'));

        $pii->logBatchAccess(
            actorUserId: (int) $reviewer->id,
            subjectType: 'user',
            subjectIds: array_column($rows, 'id'),
            fieldName: 'kyc_unified_queue',
            accessType: $q !== '' ? 'search' : 'view',
            accessReason: $q !== '' ? 'بحث في طابور مراجعة الهوية' : 'عرض طابور مراجعة الهوية',
            requireRecorded: true,
        );

        if (! $canRevealPii) {
            foreach ($rows as &$row) {
                $row['phone'] = $encryption->maskPhone((string) ($row['phone'] ?? '')) ?? '—';
            }
            unset($row);
        }

        return response()->json([
            'success' => true,
            'data' => array_values($rows),
            'meta' => [
                'counts' => [
                    'all' => count($rows),
                    'new' => $counts['new'] ?? 0,
                    'residence' => $counts['residence'] ?? 0,
                    'documents' => $counts['documents'] ?? 0,
                    'decision' => $counts['decision'] ?? 0,
                    'agent' => $counts['agent'] ?? 0,
                    'security' => $counts['security'] ?? 0,
                ],
                'scope' => 'recent_candidates',
                'restricted_visible' => $canRestricted,
            ],
        ]);
    }

    public function account(
        Request $request,
        int $id,
        KycEvidenceService $evidence,
        ResidenceVerificationService $residence,
        KycPrivacyService $privacy,
        KycTierService $tiers,
        PiiAccessAuditService $pii,
        EncryptionService $encryption,
        VerificationCaseService $workflow,
    ): JsonResponse {
        $reviewer = $request->user();
        $visibleTypes = [CUSTOMER_TYPE, AGENT_TYPE];
        if ($reviewer->hasPlatformPermission('platform.staff.security.view')) $visibleTypes[] = ADMIN_TYPE;
        $user = User::query()->whereIn('type', $visibleTypes)->findOrFail($id);

        try {
            $privacy->assertReviewerAccess($user, $reviewer, false);
        } catch (DomainException) {
            abort(403, 'هذه الحالة مخصّصة لفريق المراجعة المقيدة.');
        }

        // فتح ملفّ هوية شخصية حدث حسّاس، ولو لم يفتح الموظّف صورة المستند.
        // لا يُسجّل وصولٌ إلى حالة مقيدة رُفض عرضها أعلاه.
        $pii->logAccess((int) $reviewer->id, 'user', (int) $user->id,
            'kyc_verification_dossier', 'view', 'فتح ملف التحقق والهوية الموحد', requireRecorded: true);

        $displayPhone = $reviewer->hasPlatformPermission('platform.customers.pii.reveal')
            ? (string) ($user->phone ?? '')
            : ($encryption->maskPhone((string) ($user->phone ?? '')) ?? '—');

        if ((int) $user->type === ADMIN_TYPE) {
            $caseTimeline = [];
            try {
                $unifiedCase = $workflow->snapshot($user);
                $caseTimeline = $workflow->administrativeTimeline($user);
            } catch (DomainException) {
                $unifiedCase = null;
            }
            $roles = Schema::hasTable('admin_user_roles')
                ? DB::table('admin_user_roles')->where('user_id', $user->id)->count()
                : 0;

            return response()->json([
                'success' => true,
                'data' => [
                    'account' => [
                        'id' => (int) $user->id,
                        'name' => trim((string) ($user->f_name.' '.$user->l_name)) ?: '—',
                        'phone' => $displayPhone,
                        'type' => (int) $user->type,
                        'role' => 'موظف إدارة',
                        'tier' => 0,
                        'effective_tier' => 0,
                        'verified' => false,
                        'phone_verified' => (bool) ($user->is_phone_verified ?? false),
                        'registered_at' => $user->created_at?->format('Y-m-d H:i'),
                        'target_tier' => 0,
                        'restricted' => false,
                    ],
                    'unified_case' => $unifiedCase,
                    'case_timeline' => $caseTimeline,
                    'staff_security' => [
                        'two_factor_enabled' => (bool) ($user->two_factor_enabled ?? false),
                        'two_factor_confirmed_at' => $user->two_factor_confirmed_at?->toIso8601String(),
                        'operator_roles_count' => $roles,
                    ],
                    'permissions' => [
                        'review_documents' => false,
                        'view_documents' => false,
                        'view_biometric' => false,
                        'review_residence' => false,
                        'decide_account' => false,
                        'activate_ready' => false,
                    ],
                ],
            ]);
        }

        $restricted = $privacy->isRestricted($user);
        $updateRequired = (int) ($user->kyc_update_required ?? 0) === 1;
        $targetTier = $updateRequired && (int) ($user->kyc_update_previous_tier ?? 0) >= 2
            ? min(3, (int) $user->kyc_update_previous_tier)
            : ((int) ($user->kyc_tier ?? 0) >= 2 ? 3 : 2);

        $decisionEvidence = $evidence->for($user, $targetTier, $reviewer);
        // الصور القديمة غير المائية لا تُعرض في المركز؛ المصدر هو سجل KYC فقط.
        unset($decisionEvidence['legacy_images']);

        $docIds = array_column($decisionEvidence['documents'] ?? [], 'id');
        $mimes = KycDocument::query()->where('user_id', $user->id)
            ->whereIn('id', $docIds)->pluck('original_mime', 'id')->all();
        foreach ($decisionEvidence['documents'] as &$document) {
            $document['mime'] = $mimes[$document['id']] ?? null;
        }
        unset($document);

        $residenceState = $residence->forUser($user);
        $residenceReview = null;
        if (($residenceState['status'] ?? '') === ResidenceVerificationService::STATUS_PENDING
            && !empty($residenceState['verification_id'])) {
            $row = DB::table('residence_verifications')
                ->where('id', $residenceState['verification_id'])
                ->where('user_id', $user->id)->first();
            if ($row) {
                $residenceReview = [
                    'id' => (int) $row->id,
                    'document_id' => (int) ($row->kyc_document_id ?? 0),
                    'document_name' => (string) ($row->document_name ?? ''),
                    'name_review_note' => (string) ($row->name_review_note ?? ''),
                    'evidence_strength' => (string) $row->evidence_strength,
                    'evidence_type' => (string) $row->evidence_type,
                ];
            }
        }

        $canDecide = !$restricted
            || $reviewer->hasPlatformPermission('platform.customers.kyc.restricted.decide');
        $canReviewDocuments = $canDecide
            && $reviewer->hasPlatformPermission('platform.customers.freeze');
        $canActivate = $canDecide
            && $reviewer->hasPlatformPermission('platform.approvals.decide')
            && $decisionEvidence['complete']
            && ($decisionEvidence['blockers'] ?? []) === [];

        $merchantVerification = null;
        if ((int) $user->type === MERCHANT_TYPE) {
            $profile = MerchantProfile::query()->where('user_id', $user->id)->first();
            $requestRow = MerchantVerificationRequest::query()
                ->where('merchant_user_id', $user->id)->latest('id')->first();
            if ($requestRow) {
                $merchantVerification = [
                    'status' => $requestRow->status,
                    'business_name' => (string) $requestRow->business_name,
                    'business_category' => (string) ($requestRow->business_category ?? ''),
                    'city' => (string) ($requestRow->city ?? ''),
                    'address' => (string) ($requestRow->address ?? ''),
                    'has_id_front' => !empty($requestRow->id_card_front_path),
                    'has_id_back' => !empty($requestRow->id_card_back_path),
                    'has_commercial_register' => !empty($requestRow->commercial_register_path),
                    'has_store_photo' => !empty($requestRow->store_photo_path),
                    'admin_note' => (string) ($requestRow->admin_note ?? ''),
                    'can_decide' => $reviewer->hasPlatformPermission('platform.merchants.compliance')
                        && $reviewer->hasPlatformPermission('platform.approvals.decide'),
                    'documents' => $this->merchantDocuments($requestRow,
                        $reviewer->hasPlatformPermission('platform.merchants.compliance')),
                ];
            } else {
                // لا نُخفي البطاقة عند غياب الطلب: الاختفاء يوحي بأن زر
                // الاعتماد معطّل، بينما لا يوجد ملف قانوني يجوز اعتماده.
                $merchantVerification = [
                    'status' => 'not_submitted',
                    'business_name' => '',
                    'business_category' => (string) ($profile?->business_type ?? ''),
                    'business_type' => (string) ($profile?->business_type ?? ''),
                    'city' => '',
                    'address' => '',
                    'has_id_front' => false,
                    'has_id_back' => false,
                    'has_commercial_register' => false,
                    'has_store_photo' => false,
                    'admin_note' => '',
                    'can_decide' => false,
                    'documents' => [],
                ];
            }
        }

        $agentOperating = null;
        if ((int) $user->type === AGENT_TYPE) {
            $profile = Schema::hasTable('agent_profiles')
                ? AgentProfile::query()->where('user_id', $user->id)->first()
                : null;
            $agentOperating = [
                'status' => $profile?->status ?? 'not_created',
                'agent_number' => (string) ($user->agent_number ?? ''),
                'zone_code' => (string) ($profile?->zone_code ?: $user->zone_code ?: 'UNKNOWN'),
                'business_name' => (string) ($profile?->business_name ?? ''),
                'can_decide' => $canDecide
                    && $reviewer->hasPlatformPermission('platform.customers.freeze')
                    && $reviewer->hasPlatformPermission('platform.approvals.decide'),
            ];
        }

        $caseTimeline = [];
        try {
            $unifiedCase = $workflow->snapshot($user);
            $caseTimeline = $workflow->administrativeTimeline($user);
        } catch (\DomainException) {
            $unifiedCase = null;
        }

        return response()->json([
            'success' => true,
            'data' => [
                'account' => [
                    'id' => (int) $user->id,
                    'name' => trim((string) ($user->f_name.' '.$user->l_name)) ?: '—',
                    'phone' => $displayPhone,
                    'type' => (int) $user->type,
                    'role' => match ((int) $user->type) {
                        MERCHANT_TYPE => 'تاجر',
                        AGENT_TYPE => 'وكيل',
                        default => 'عميل',
                    },
                    'tier' => (int) ($user->kyc_tier ?? 0),
                    'effective_tier' => $user->type === CUSTOMER_TYPE
                        ? $tiers->effectiveTier($user)
                        : (int) ($user->kyc_tier ?? 0),
                    'verified' => (int) $user->is_kyc_verified === 1,
                    'phone_verified' => (bool) ($user->is_phone_verified ?? false),
                    'governorate' => YemenGovernorates::codeFromName(
                        (string) ($user->residence_governorate ?? '')
                    ),
                    'registered_at' => $user->created_at?->format('Y-m-d H:i'),
                    'target_tier' => $targetTier,
                    'restricted' => $restricted,
                ],
                'evidence' => $decisionEvidence,
                'residence' => $residenceState,
                'residence_review' => $residenceReview,
                'privacy' => [
                    'review_mode' => $privacy->forUser($user)['review_mode'] ?? 'standard',
                ],
                'unified_case' => $unifiedCase,
                'case_timeline' => $caseTimeline,
                'merchant_verification' => $merchantVerification,
                'agent_operating' => $agentOperating,
                'permissions' => [
                    'review_documents' => $canReviewDocuments,
                    'view_documents' => $reviewer->hasPlatformPermission('platform.customers.freeze'),
                    'view_biometric' => $reviewer->hasPlatformPermission(
                        'platform.customers.kyc.biometric.view'
                    ),
                    'review_residence' => $canReviewDocuments,
                    'decide_account' => $canDecide
                        && $reviewer->hasPlatformPermission('platform.approvals.decide'),
                    'activate_ready' => $canActivate,
                ],
            ],
        ]);
    }

    public function decide(Request $request, int $id, AccountVerificationDecisionService $decisions): JsonResponse
    {
        $input = $request->validate([
            'status' => ['required', 'integer', 'in:1,2'],
            'target_tier' => ['required', 'integer', 'in:2,3'],
            'governorate' => ['nullable', 'string', 'max:100'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $account = User::query()->whereIn('type', [CUSTOMER_TYPE, AGENT_TYPE])
            ->findOrFail($id);
        // Legacy identity decisions must not bypass an open Muwathaq case.
        if (\App\Models\MuwathaqAccountOpeningApplication::query()
            ->where('user_id', $account->id)
            ->whereIn('status', ['submitted', 'under_review', 'needs_more_info', 'awaiting_admin_approval'])
            ->exists()) {
            return response()->json([
                'success' => false, 'code' => 'MUWATHAQ_OPENING_IN_PROGRESS',
                'message' => 'قرار فتح هذا الحساب يصدر من موثّق ثم بوابة الاعتماد النهائي، لا من التوثيق السابق.',
            ], 409);
        }
        $approved = (int) $input['status'] === 1;

        if (!$approved && mb_strlen(trim((string) ($input['reason'] ?? ''))) < 5) {
            return response()->json(['message' => 'سبب الرفض مطلوب، خمسة أحرف على الأقل.'], 422);
        }

        try {
            $decisions->decide(
                account: $account,
                reviewer: $request->user(),
                approve: $approved,
                targetTier: (int) $input['target_tier'],
                requestedGovernorate: $input['governorate'] ?? null,
                reason: $input['reason'] ?? null,
            );
        } catch (DomainException $e) {
            $code = $e->getMessage();
            $message = match ($code) {
                'KYC_TIER_TARGET_INVALID' => 'مستوى التوثيق المطلوب غير صالح.',
                'MISSING_RESIDENCE_GOVERNORATE' => 'اختر محافظة السكن قبل اعتماد الحساب.',
                default => $code,
            };
            return response()->json([
                'success' => false,
                'message' => $message,
                'code' => $code,
            ], str_contains($code, 'KYC_TIER_SEQUENCE_VIOLATION') ? 409 : 422);
        }

        return response()->json([
            'success' => true,
            'message' => $approved ? 'تم اعتماد الهوية وتسجيل القرار في القضية الموحدة.' : 'تم رفض طلب توثيق الهوية وتسجيل السبب.',
        ]);
    }

    public function decideMerchant(Request $request, int $id, MerchantVerificationService $merchants): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', 'in:approve,reject,resubmit'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'tier' => ['nullable', 'in:standard,premium,gold'],
        ]);
        $merchant = User::query()->where('type', MERCHANT_TYPE)->findOrFail($id);
        if (\App\Models\MuwathaqAccountOpeningApplication::query()
            ->where('user_id', $merchant->id)
            ->whereIn('status', ['submitted', 'under_review', 'needs_more_info', 'awaiting_admin_approval'])
            ->exists()) {
            return response()->json([
                'success' => false, 'code' => 'MUWATHAQ_OPENING_IN_PROGRESS',
                'message' => 'هذا التاجر يتبع مراجعة موثّق، ولا يمكن اتخاذ قرار موازٍ من المسار القديم.',
            ], 409);
        }
        $verification = MerchantVerificationRequest::query()
            ->where('merchant_user_id', $merchant->id)->latest('id')->firstOrFail();
        $action = (string) $input['action'];
        $reason = trim((string) ($input['reason'] ?? ''));
        if ($action !== 'approve' && mb_strlen($reason) < 5) {
            return response()->json(['message' => 'سبب واضح من خمسة أحرف على الأقل مطلوب.'], 422);
        }

        try {
            $updated = match ($action) {
                'approve' => $merchants->approve($verification, (int) $request->user()->id, $input['tier'] ?? null),
                'reject' => $merchants->reject($verification, (int) $request->user()->id, $reason),
                'resubmit' => $merchants->requestResubmission($verification, (int) $request->user()->id, $reason),
            };
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => match ($action) {
                'approve' => 'تم اعتماد المنشأة. يبقى توثيق هوية المالك قراراً مستقلاً.',
                'reject' => 'تم رفض طلب توثيق المنشأة مع إبلاغ التاجر بالسبب.',
                default => 'تم طلب استكمال وثائق أو بيانات المنشأة.',
            },
            'status' => $updated->status,
        ]);
    }

    public function decideAgent(Request $request, int $id, AccountVerificationDecisionService $decisions): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', 'in:approve,suspend'],
            'governorate' => ['nullable', 'string', 'max:100'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $agent = User::query()->where('type', AGENT_TYPE)->findOrFail($id);
        $approve = $input['action'] === 'approve';

        try {
            $profile = $decisions->decideAgent(
                agent: $agent,
                reviewer: $request->user(),
                approve: $approve,
                requestedGovernorate: $input['governorate'] ?? null,
                reason: $input['reason'] ?? null,
            );
        } catch (DomainException $e) {
            $code = $e->getMessage();
            $message = match ($code) {
                'MISSING_RESIDENCE_GOVERNORATE' => 'اختر محافظة السكن قبل اعتماد تشغيل الوكيل.',
                'AGENT_NUMBER_REQUIRED' => 'لا يمكن اعتماد التشغيل قبل إنشاء رقم وكيل فريد عند التسجيل.',
                'AGENT_SUSPENSION_REASON_REQUIRED' => 'سبب التعليق مطلوب، خمسة أحرف على الأقل.',
                default => $code,
            };
            return response()->json(['success' => false, 'message' => $message, 'code' => $code], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $approve ? 'تم اعتماد ملف تشغيل الوكيل ونطاقه الجغرافي.' : 'تم تعليق ملف تشغيل الوكيل مع تسجيل السبب.',
            'status' => $profile->status,
        ]);
    }

    public function merchantDocument(int $id, string $type)
    {
        $merchant = User::query()->where('type', MERCHANT_TYPE)->findOrFail($id);
        $request = MerchantVerificationRequest::query()->where('merchant_user_id', $merchant->id)
            ->latest('id')->firstOrFail();
        $documents = $this->merchantDocumentMap();
        $document = $documents[$type] ?? null;
        if (!$document) abort(404);
        $path = $request->{$document['column']};
        if (!$path || !Storage::disk('local')->exists($path)) abort(404);

        return Storage::disk('local')->response($path);
    }

    /** @return array<int,array{type:string,label:string,uploaded:bool,url:?string}> */
    private function merchantDocuments(MerchantVerificationRequest $request, bool $canView): array
    {
        $out = [];
        foreach ($this->merchantDocumentMap() as $type => $document) {
            $uploaded = !empty($request->{$document['column']});
            $out[] = [
                'type' => $type,
                'label' => $document['label'],
                'uploaded' => $uploaded,
                'url' => $uploaded && $canView
                    ? route('admin.amial.kyc.center.merchant-document', ['id' => $request->merchant_user_id, 'type' => $type])
                    : null,
            ];
        }
        return $out;
    }

    /** @return array<string,array{column:string,label:string}> */
    private function merchantDocumentMap(): array
    {
        return [
            'id_card_front' => ['column' => 'id_card_front_path', 'label' => 'هوية المالك — الوجه'],
            'id_card_back' => ['column' => 'id_card_back_path', 'label' => 'هوية المالك — الظهر'],
            'commercial_register' => ['column' => 'commercial_register_path', 'label' => 'السجل التجاري'],
            'store_photo' => ['column' => 'store_photo_path', 'label' => 'صورة نقطة البيع'],
            'address_proof' => ['column' => 'address_proof_path', 'label' => 'إثبات العنوان'],
            'profession_license' => ['column' => 'profession_license_path', 'label' => 'رخصة المهنة'],
            'optional_document' => ['column' => 'optional_document_path', 'label' => 'مستند إضافي'],
        ];
    }
}
