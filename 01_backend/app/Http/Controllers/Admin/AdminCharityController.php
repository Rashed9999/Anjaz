<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CharityCampaign;
use App\Models\CharityOrganization;
use App\Models\CharitySettlement;
use App\Services\CharityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * AMIAL-DONATIONS-001 (v1.2) — admin endpoints
 */
class AdminCharityController extends Controller
{
    public function __construct(
        private readonly CharityService $service,
    ) {}

    // ============== Organizations ==============

    public function indexOrgs(Request $request): JsonResponse
    {
        $query = CharityOrganization::query();
        if ($status = $request->query('status')) {
            $query->where('verification_status', $status);
        }
        $items = $query->orderByDesc('id')->paginate(20);
        return $this->ok([
            'pagination' => $this->pag($items),
            'items' => $items->items(),
        ]);
    }

    public function showOrg(string $ulid): JsonResponse
    {
        $org = CharityOrganization::where('org_ulid', $ulid)
            ->withCount(['campaigns', 'donations'])
            ->first();
        if (!$org) return $this->error('NOT_FOUND', 'Organization not found', 404);

        // Admin يرى أيضاً بيانات بنكية
        $org->makeVisible(['bank_account_number', 'bank_swift', 'license_document_path']);
        return $this->ok(['organization' => $org]);
    }

    public function createOrg(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'name_ar' => 'required|string|max:200',
            'name_en' => 'sometimes|nullable|string|max:200',
            'license_number' => 'required|string|max:100',
            'description_ar' => 'required|string|max:5000',
            'contact_phone' => 'required|string|max:50',
            'contact_email' => 'sometimes|nullable|email|max:255',
            'address_ar' => 'sometimes|nullable|string|max:500',
            'bank_name' => 'sometimes|nullable|string|max:100',
            'bank_account_number' => 'sometimes|nullable|string|max:100',
            'bank_account_holder' => 'sometimes|nullable|string|max:200',
            'logo_url' => 'sometimes|nullable|url',
            'cover_image_url' => 'sometimes|nullable|url',
        ]);
        if ($v->fails()) return $this->validationError($v);

        try {
            $org = $this->service->createOrganization($v->validated(), $request->user());
        } catch (\RuntimeException $e) {
            return $this->error('CREATE_FAILED', $e->getMessage(), 422);
        }

        return $this->ok(['organization' => $org], 'CREATED', 'تم إنشاء المنظمة', 201);
    }

    public function verifyOrg(Request $request, string $ulid): JsonResponse
    {
        $data = $request->validate([
            'owner_code' => ['sometimes', 'required', 'string', 'regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
            'owner_reason' => 'required_with:owner_code|string|min:10|max:255',
        ]);
        $org = CharityOrganization::where('org_ulid', $ulid)->first();
        if (!$org) return $this->error('NOT_FOUND', 'الجمعية غير موجودة', 404);

        try {
            $org = $this->service->verifyOrganization($org, $request->user(), $data['owner_code'] ?? null, $data['owner_reason'] ?? null);
        } catch (\RuntimeException $e) {
            return $this->error('VERIFY_FAILED', $e->getMessage() ?: 'تعذّر توثيق الجمعية', 422);
        }

        return $this->ok(['organization' => $org], 'VERIFIED', 'تم التوثيق');
    }

    public function rejectOrg(Request $request, string $ulid): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'reason' => 'required|string|min:10|max:500',
        ]);
        if ($v->fails()) return $this->validationError($v);

        $org = CharityOrganization::where('org_ulid', $ulid)->first();
        if (!$org) return $this->error('NOT_FOUND', 'Not found', 404);

        $org = $this->service->rejectOrganization($org, $request->user(), $request->input('reason'));
        return $this->ok(['organization' => $org], 'REJECTED', 'تم الرفض');
    }

    public function suspendOrg(Request $request, string $ulid): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'reason' => 'required|string|min:10|max:500',
        ]);
        if ($v->fails()) return $this->validationError($v);

        $org = CharityOrganization::where('org_ulid', $ulid)->first();
        if (!$org) return $this->error('NOT_FOUND', 'Not found', 404);

        $org = $this->service->suspendOrganization($org, $request->user(), $request->input('reason'));
        return $this->ok(['organization' => $org], 'SUSPENDED', 'تم الإيقاف');
    }

    // ============== Campaigns ==============

    public function dashboard(): JsonResponse
    {
        $donations = \App\Models\Donation::query()->completed();
        return $this->ok([
            'accepting_campaigns' => CharityCampaign::query()->acceptingDonations()->count(),
            'campaigns' => CharityCampaign::query()->count(),
            'organizations' => CharityOrganization::query()->count(),
            'donors' => (clone $donations)->distinct()->count('donor_user_id'),
            'totals_by_zone' => (clone $donations)->selectRaw('zone_code, SUM(amount) as gross_amount')
                ->groupBy('zone_code')->orderBy('zone_code')->get(),
        ]);
    }

    public function indexCampaigns(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:200',
            'status' => 'nullable|string|max:40',
            'org_id' => 'nullable|integer|min:1',
        ]);
        $query = CharityCampaign::with(['organization:id,name_ar', 'category']);
        if ($status = $filters['status'] ?? null) $query->where('status', $status);
        if ($orgId = $filters['org_id'] ?? null) $query->where('org_id', $orgId);
        if ($term = trim($filters['q'] ?? '')) {
            $query->where(function ($q) use ($term) {
                $q->where('title_ar', 'like', '%' . $term . '%')
                    ->orWhere('campaign_ulid', $term);
            });
        }
        $items = $query->orderByDesc('id')->paginate(20);
        return $this->ok([
            'pagination' => $this->pag($items),
            'items' => $items->items(),
        ]);
    }

    /**
     * AMIAL-CHARITY-META-001 — **تصنيفاتُ الحملات للوحة.**
     *
     * ══════════════════════════════════════════════════════════════════
     * وكان في الشاشة سببان لِـ«— لا تصنيفات مسجَّلة —»، لا سبب:
     *   ① الجدولُ فارغ — بذرةٌ مسجَّلةٌ في `DatabaseSeeder` لا يشغّلها
     *      النشر. (عولج بهجرة `2026_08_14_140000`.)
     *   ② **ولا نقطةَ إداريّةٌ تقرؤه أصلاً** — الشاشةُ تنادي
     *      `admin/amial/charity/categories` وهو مسارٌ لا وجود له، فكلُّ
     *      نداءٍ يسقط ويُبتلع في `catch`.
     *
     * فلو زُرع الجدولُ وحدَه لبقيت الخانةُ فارغةً — **وعطلٌ واحدٌ له
     * سببان يُصلَح أحدُهما فيبدو أنّ الإصلاح لم ينفع.**
     * ══════════════════════════════════════════════════════════════════
     */
    public function categories(): JsonResponse
    {
        return $this->ok([
            'categories' => \App\Models\CharityCategory::where('is_active', true)
                ->orderBy('sort_order')->get(['id', 'code', 'name_ar', 'icon']),
        ]);
    }

    /**
     * AMIAL-CHARITY-UPLOAD-001 — **الصورةُ تُرفع من الجهاز لا تُلصق برابط.**
     *
     * ══════════════════════════════════════════════════════════════════
     * **الثمن الذي دُفع:** قال صاحبُ المشروع: «المفترض رفع صور من الجهاز
     * وليس رابط». وكان النموذجُ يطلب `https://…` — أي أنّ من ينشئ حملةً
     * لازمه أن يرفع الصورةَ في مكانٍ آخرَ أوّلاً ثمّ ينسخ رابطَها.
     *
     * **وهذا ليس نقصَ ميزةٍ بل بابٌ لا يُفتح**: لا أحدَ في مكتبِ جمعيّةٍ
     * يملك مستضيفَ صور. فالنتيجةُ حملةٌ بلا صورة، أو لا حملةَ أصلاً.
     * ══════════════════════════════════════════════════════════════════
     *
     * يظهر في : لوحة الإدارة ← التبرّعات ← الحملات ← خانتا الصور
     */
    public function uploadImage(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            // **النوعُ يُقيَّد صراحةً**: `image` وحدها تقبل SVG، وSVG يحمل
            // نصّاً برمجيّاً يُنفَّذ في متصفّح من يفتحه.
            'file' => 'required|file|mimes:jpg,jpeg,png,webp|max:5120',
        ], [], ['file' => 'الصورة']);
        if ($v->fails()) return $this->validationError($v);

        // **المصغِّرُ المحدود، لا `Helpers::upload`.** تلك سقفُها ٢٥٠٠ بكسل
        // و**webp تُنسخ بلا تصغيرٍ إطلاقاً** — وقد وُصفت «قاتلة» في
        // `CatalogImageService` لهذا السبب بعينه، ثمّ استُعملت هنا لحملةٍ
        // تحمل غلافاً ومعرضاً من عشر صور. تناقضٌ في الجولة نفسِها.
        try {
            $stored = app(\App\Services\Catalog\CatalogImageService::class)
                ->store($request->file('file'));
        } catch (\RuntimeException $e) {
            return $this->error('UPLOAD_FAILED', $e->getMessage(), 422);
        }

        return $this->ok([
            'path' => $stored,
            'url' => asset('storage/' . $stored),
        ], 'UPLOADED', 'رُفعت الصورة', 201);
    }

    public function createCampaign(Request $request, string $orgUlid): JsonResponse
    {
        $org = CharityOrganization::where('org_ulid', $orgUlid)->first();
        if (!$org) return $this->error('ORG_NOT_FOUND', 'Org not found', 404);

        $deadlineRules = ['sometimes', 'nullable', 'date', 'after:tomorrow'];
        if ($request->filled('start_at')) {
            $deadlineRules[] = 'after:start_at';
        }

        $v = Validator::make($request->all(), [
            'save_as_draft' => 'sometimes|boolean',
            'category_id' => 'required|integer|exists:charity_categories,id',
            'title_ar' => 'required|string|max:200',
            'description_ar' => 'required|string|max:5000',
            'story_md' => 'sometimes|nullable|string|max:50000',
            'target_amount' => 'required|numeric|min:1',
            'beneficiary_count' => 'sometimes|nullable|integer|min:1',
            'beneficiary_description_ar' => 'sometimes|nullable|string|max:500',
            'location_ar' => 'sometimes|nullable|string|max:200',
            'cover_image_url' => 'sometimes|nullable|url',
            'gallery_images' => 'sometimes|nullable|array|max:10',
            'gallery_images.*' => 'url|max:500',
            // AMIAL-CHARITY-META-001 — **بدايةٌ ونهاية، لا نهايةٌ وحدها.**
            // كان النموذجُ يسأل عن تاريخ الانتهاء فقط، وحملةٌ بلا بدايةٍ
            // تُنشر ساعةَ اعتمادها — فلا تُجهَّز حملةُ رمضانَ في شعبان.
            'start_at' => 'sometimes|nullable|date',
            'deadline_at' => $deadlineRules,
            'is_featured' => 'sometimes|boolean',
            // **«عاجل» حكمٌ إداريّ**: يرفع الحملةَ في ترتيب التطبيق ويضع
            // عليها علامةً حمراء — فلا يُترك للجمعيّة تُعلنه عن نفسها.
            'is_urgent' => 'sometimes|boolean',
        ]);
        if ($v->fails()) return $this->validationError($v);

        try {
            $data = $v->validated();
            $draft = (bool) ($data['save_as_draft'] ?? false);
            unset($data['save_as_draft']);
            $campaign = $this->service->createCampaign($org, $data, $request->user(), $draft);
        } catch (\RuntimeException $e) {
            return $this->error('CREATE_FAILED', $e->getMessage(), 422);
        }

        return $this->ok(['campaign' => $campaign], 'CREATED', 'تم إنشاء الحملة', 201);
    }

    public function submitCampaignDraft(Request $request, string $ulid): JsonResponse
    {
        $campaign = CharityCampaign::where('campaign_ulid', $ulid)->first();
        if (!$campaign) return $this->error('NOT_FOUND', 'الحملة غير موجودة', 404);
        try {
            $campaign = $this->service->submitCampaignDraft($campaign, $request->user());
        } catch (\RuntimeException $e) {
            return $this->error('SUBMIT_FAILED', $e->getMessage(), 422);
        }
        return $this->ok(['campaign' => $campaign], 'SUBMITTED', 'أرسلت الحملة للاعتماد');
    }

    public function approveCampaign(Request $request, string $ulid): JsonResponse
    {
        $data = $request->validate([
            'owner_code' => ['sometimes', 'required', 'string', 'regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
            'owner_reason' => 'required_with:owner_code|string|min:10|max:255',
        ]);
        $campaign = CharityCampaign::where('campaign_ulid', $ulid)->first();
        if (!$campaign) return $this->error('NOT_FOUND', 'Not found', 404);

        try {
            $campaign = $this->service->approveCampaign($campaign, $request->user(), $data['owner_code'] ?? null, $data['owner_reason'] ?? null);
        } catch (\RuntimeException $e) {
            return $this->error('APPROVE_FAILED', $e->getMessage(), 422);
        }

        return $this->ok(['campaign' => $campaign], 'APPROVED', 'تم اعتماد الحملة');
    }

    public function pauseCampaign(Request $request, string $ulid): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'reason' => 'required|string|min:10|max:500',
        ]);
        if ($v->fails()) return $this->validationError($v);

        $campaign = CharityCampaign::where('campaign_ulid', $ulid)->first();
        if (!$campaign) return $this->error('NOT_FOUND', 'Not found', 404);

        try {
            $campaign = $this->service->pauseCampaign($campaign, $request->user(), $request->input('reason'));
        } catch (\RuntimeException $e) {
            return $this->error('PAUSE_FAILED', $e->getMessage(), 422);
        }

        return $this->ok(['campaign' => $campaign], 'PAUSED', 'تم إيقاف الحملة');
    }

    public function deleteCampaign(Request $request, string $ulid): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'reason' => 'required|string|min:10|max:500',
        ]);
        if ($v->fails()) return $this->validationError($v);

        $campaign = CharityCampaign::where('campaign_ulid', $ulid)->first();
        if (!$campaign) return $this->error('NOT_FOUND', 'Not found', 404);

        try {
            $this->service->deleteCampaign($campaign, $request->user(), $request->input('reason'));
        } catch (\RuntimeException $e) {
            return $this->error('DELETE_FAILED', $e->getMessage(), 422);
        }

        return $this->ok([], 'DELETED', 'تم حذف الحملة الموقوفة');
    }

    // ============== دورة حياة الحملة (AMIAL-OWNER-CONTROL-360) ==============

    public function updateCampaign(Request $request, string $ulid): JsonResponse
    {
        $data = $request->validate([
            'title_ar' => 'sometimes|string|min:3|max:255',
            'description_ar' => 'sometimes|string|min:10|max:5000',
            'story_md' => 'sometimes|nullable|string|max:20000',
            'location_ar' => 'sometimes|nullable|string|max:255',
            'category_id' => 'sometimes|integer|exists:charity_categories,id',
            'target_amount' => 'sometimes|numeric|min:0.0001',
            'beneficiary_count' => 'sometimes|integer|min:0',
            'beneficiary_description_ar' => 'sometimes|nullable|string|max:2000',
            'cover_image_url' => 'sometimes|nullable|string|max:500',
            'start_at' => 'sometimes|nullable|date',
            'deadline_at' => 'sometimes|nullable|date|after:now',
            'is_urgent' => 'sometimes|boolean',
            'reason' => 'sometimes|string|min:10|max:255',
            'owner_code' => ['sometimes', 'required', 'string', 'regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
        ]);

        $campaign = CharityCampaign::where('campaign_ulid', $ulid)->first();
        if (!$campaign) return $this->error('NOT_FOUND', 'Not found', 404);

        try {
            $campaign = $this->service->updateCampaign($campaign, $data, $request->user(), $data['owner_code'] ?? null);
        } catch (\RuntimeException $e) {
            return $this->error('UPDATE_FAILED', $e->getMessage(), 422);
        }

        return $this->ok(['campaign' => $campaign], 'UPDATED', 'تم تعديل مسودة الحملة');
    }

    public function rejectCampaign(Request $request, string $ulid): JsonResponse
    {
        $data = $request->validate([
            'reason' => 'required|string|min:10|max:500',
            'owner_code' => ['sometimes', 'required', 'string', 'regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
        ]);

        $campaign = CharityCampaign::where('campaign_ulid', $ulid)->first();
        if (!$campaign) return $this->error('NOT_FOUND', 'Not found', 404);

        try {
            $campaign = $this->service->rejectCampaign($campaign, $request->user(), $data['reason'], $data['owner_code'] ?? null);
        } catch (\RuntimeException $e) {
            return $this->error('REJECT_FAILED', $e->getMessage(), 422);
        }

        return $this->ok(['campaign' => $campaign], 'REJECTED', 'تم رفض الحملة');
    }

    public function reopenCampaign(Request $request, string $ulid): JsonResponse
    {
        $data = $request->validate([
            'reason' => 'required|string|min:10|max:500',
            'owner_code' => ['sometimes', 'required', 'string', 'regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
        ]);

        $campaign = CharityCampaign::where('campaign_ulid', $ulid)->first();
        if (!$campaign) return $this->error('NOT_FOUND', 'Not found', 404);

        try {
            $campaign = $this->service->reopenCampaign($campaign, $request->user(), $data['reason'], $data['owner_code'] ?? null);
        } catch (\RuntimeException $e) {
            return $this->error('REOPEN_FAILED', $e->getMessage(), 422);
        }

        return $this->ok(['campaign' => $campaign], 'DRAFT', 'أُعيدت الحملة مسودةً للتصحيح');
    }

    public function cancelCampaign(Request $request, string $ulid): JsonResponse
    {
        $data = $request->validate([
            'reason' => 'required|string|min:10|max:500',
            'owner_code' => ['sometimes', 'required', 'string', 'regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
        ]);

        $campaign = CharityCampaign::where('campaign_ulid', $ulid)->first();
        if (!$campaign) return $this->error('NOT_FOUND', 'Not found', 404);

        try {
            $campaign = $this->service->cancelCampaign($campaign, $request->user(), $data['reason'], $data['owner_code'] ?? null);
        } catch (\RuntimeException $e) {
            return $this->error('CANCEL_FAILED', $e->getMessage(), 422);
        }

        return $this->ok(['campaign' => $campaign], 'CANCELLED', 'أُلغيت الحملة، وتبرّعاتها محفوظة');
    }

    public function closeCampaign(Request $request, string $ulid): JsonResponse
    {
        $data = $request->validate([
            'reason' => 'required|string|min:10|max:500',
            'owner_code' => ['sometimes', 'required', 'string', 'regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
        ]);

        $campaign = CharityCampaign::where('campaign_ulid', $ulid)->first();
        if (!$campaign) return $this->error('NOT_FOUND', 'Not found', 404);

        try {
            $campaign = $this->service->closeCampaign($campaign, $request->user(), $data['reason'], $data['owner_code'] ?? null);
        } catch (\RuntimeException $e) {
            return $this->error('CLOSE_FAILED', $e->getMessage(), 422);
        }

        return $this->ok(['campaign' => $campaign], 'COMPLETED', 'أُغلقت الحملة');
    }

    public function archiveCampaign(Request $request, string $ulid): JsonResponse
    {
        $data = $request->validate([
            'reason' => 'required|string|min:10|max:500',
            'owner_code' => ['sometimes', 'required', 'string', 'regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
        ]);

        $campaign = CharityCampaign::where('campaign_ulid', $ulid)->first();
        if (!$campaign) return $this->error('NOT_FOUND', 'Not found', 404);

        try {
            $campaign = $this->service->archiveCampaign($campaign, $request->user(), $data['reason'], $data['owner_code'] ?? null);
        } catch (\RuntimeException $e) {
            return $this->error('ARCHIVE_FAILED', $e->getMessage(), 422);
        }

        return $this->ok(['campaign' => $campaign], 'ARCHIVED', 'أُرشفت الحملة');
    }

    // ============== Settlements ==============

    /**
     * **متبرّعو حملةٍ بعينها.**
     *
     * ══════════════════════════════════════════════════════════════════
     * قالها صاحبُ المشروع: «يجب إظهار المتبرّعين». وكان الجدولُ `donations`
     * مكتوباً منذ بُنيت الحملات — **ولا نقطةَ تقرؤه للإدارة**، فلا سبيل
     * إلى معرفة من تبرّع لحملةٍ إلّا بفتح القاعدة.
     *
     * **والمجهوليّةُ تُحترم**: من تبرّع `is_anonymous` لا يُكشف اسمُه —
     * ولو للمدير. فذاك وعدٌ قُطع للمتبرّع في التطبيق، وكشفُه هنا يجعله
     * كذباً. ويبقى مبلغُه ظاهراً لأنّ المالَ يُحاسَب عليه.
     */
    public function campaignDonors(Request $request, string $ulid): JsonResponse
    {
        $campaign = CharityCampaign::where('campaign_ulid', $ulid)->first();

        if (! $campaign) {
            return $this->error('CAMPAIGN_NOT_FOUND', 'الحملة غير موجودة', 404);
        }

        $rows = \Illuminate\Support\Facades\DB::table('donations as d')
            ->leftJoin('users as u', 'u.id', '=', 'd.donor_user_id')
            ->where('d.campaign_id', $campaign->id)
            ->orderByDesc('d.id')
            ->paginate(50, [
                'd.donation_ulid', 'd.amount', 'd.platform_fee', 'd.net_to_charity',
                'd.is_anonymous', 'd.donor_message', 'd.status', 'd.donated_at',
                'u.id as donor_id', 'u.f_name', 'u.l_name', 'u.phone',
            ]);

        $items = collect($rows->items())->map(function ($d) {
            $anon = (bool) $d->is_anonymous;

            return [
                'ulid' => $d->donation_ulid,
                'amount' => (string) $d->amount,
                'platform_fee' => (string) $d->platform_fee,
                'net_to_charity' => (string) $d->net_to_charity,
                'status' => $d->status,
                'donated_at' => (string) $d->donated_at,
                'message' => $d->donor_message,
                'is_anonymous' => $anon,
                // **الوعدُ يُحترم**: مجهولٌ يبقى مجهولاً في اللوحة أيضاً.
                'donor' => $anon ? null : [
                    'id' => $d->donor_id,
                    'name' => trim(($d->f_name ?? '') . ' ' . ($d->l_name ?? '')) ?: 'بلا اسم',
                    'phone' => $d->phone,
                ],
            ];
        })->all();

        return $this->ok([
            'campaign' => [
                'title' => $campaign->title_ar,
                'target_amount' => (string) $campaign->target_amount,
                'current_amount' => (string) $campaign->current_amount,
                'donor_count' => (int) $campaign->donor_count,
                // نسبةُ الاكتمال تُحسب من المبلغين لا من عمودٍ مخزَّن.
                'progress' => (float) $campaign->target_amount > 0
                    ? round(((float) $campaign->current_amount / (float) $campaign->target_amount) * 100, 1)
                    : null,
            ],
            'donors' => $items,
            'pagination' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'total' => $rows->total(),
            ],
        ]);
    }

    public function indexSettlements(Request $request): JsonResponse
    {
        $query = CharitySettlement::with('organization:id,name_ar');
        if ($status = $request->query('status')) $query->where('status', $status);
        $items = $query->orderByDesc('id')->paginate(20);
        $actor = $request->user();
        $canMove = $actor->hasPlatformPermission('platform.money.move');
        $solo = $canMove && $actor->isPlatformOwner()
            && app(\App\Services\OwnerGovernanceService::class)->allowsDirect();
        foreach ($items->items() as $row) {
            $own = (int) $row->generated_by_admin_id === (int) $actor->id;
            $row->owner_payout = $own && $solo;
            $row->payout_block = match (true) {
                $row->status !== 'pending' => 'NOT_PENDING',
                !$canMove => 'NO_PERMISSION',
                $own && !$solo => 'SECOND_OPERATOR_REQUIRED',
                $own && (!$actor->two_factor_enabled || !$actor->two_factor_confirmed_at || !$actor->two_factor_secret) => 'OWNER_2FA_REQUIRED',
                bccomp((string) $row->payable_amount, '0', 4) <= 0 => 'NO_BALANCE',
                default => null,
            };
        }
        return $this->ok([
            'pagination' => $this->pag($items),
            'items' => $items->items(),
        ]);
    }

    public function refundDonation(Request $request, string $ulid): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'reason' => 'required|string|min:5|max:500',
        ]);
        if ($v->fails()) return $this->validationError($v);

        $donation = \App\Models\Donation::where('donation_ulid', $ulid)->first();
        if (!$donation) {
            return $this->error('NOT_FOUND', 'التبرع غير موجود', 404);
        }

        try {
            $refunded = app(\App\Services\DonationsService::class)->refundDonation(
                $donation,
                $request->user(),
                (string) $request->input('reason'),
            );
        } catch (\RuntimeException $e) {
            return $this->error('REFUND_FAILED', $e->getMessage(), 422);
        } catch (\Throwable $e) {
            return $this->error('REFUND_FAILED', 'تعذّر استرداد التبرع حالياً', 422);
        }

        return $this->ok(['donation' => $refunded], 'REFUNDED', 'تم استرداد التبرع بنجاح');
    }

    public function previewSettlement(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'org_ulid' => 'required|string|size:26',
            'period_start' => 'required|date_format:Y-m-d',
            'period_end' => 'required|date_format:Y-m-d|after_or_equal:period_start',
        ]);
        if ($v->fails()) return $this->validationError($v);
        $org = CharityOrganization::where('org_ulid', $request->input('org_ulid'))->first();
        if (!$org) return $this->error('ORG_NOT_FOUND', 'الجمعية غير موجودة', 404);
        return $this->ok(['preview' => $this->service->previewSettlement(
            $org, Carbon::parse($request->input('period_start'))->startOfDay(),
            Carbon::parse($request->input('period_end'))->endOfDay()
        )]);
    }

    public function generateSettlement(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'org_ulid' => 'required|string|size:26',
            'period_start' => 'required|date',
            'period_end' => 'required|date|after_or_equal:period_start',
        ]);
        if ($v->fails()) return $this->validationError($v);

        $org = CharityOrganization::where('org_ulid', $request->input('org_ulid'))->first();
        if (!$org) return $this->error('ORG_NOT_FOUND', 'الجمعية غير موجودة', 404);

        try {
            $settlement = $this->service->generateSettlement(
                $org,
                Carbon::parse($request->input('period_start'))->startOfDay(),
                Carbon::parse($request->input('period_end'))->endOfDay(),
                $request->user(),
            );
        } catch (\Illuminate\Database\QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            $msg = in_array($sqlState, ['23000', '23505'], true)
                ? 'توجد تسوية مسجَّلة مسبقاً لهذه الجمعية في نفس الفترة المحددة'
                : 'تعذّر إنشاء التسوية بسبب تعارض في قاعدة البيانات';
            return $this->error('DUPLICATE_SETTLEMENT_PERIOD', $msg, 422);
        } catch (\RuntimeException $e) {
            return $this->error('GENERATE_FAILED', $e->getMessage(), 422);
        }

        return $this->ok(['settlement' => $settlement], 'GENERATED', 'تم إنشاء التسوية', 201);
    }

    public function markTransferred(Request $request, string $ulid): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'bank_reference' => 'required|string|min:3|max:100',
            'notes' => 'sometimes|nullable|string|max:500',
        ]);
        if ($v->fails()) return $this->validationError($v);

        $settlement = CharitySettlement::where('settlement_ulid', $ulid)->first();
        if (!$settlement) return $this->error('NOT_FOUND', 'Not found', 404);

        try {
            $settlement = $this->service->markSettlementTransferred(
                $settlement, $request->user(),
                $request->input('bank_reference'),
                $request->input('notes'),
            );
        } catch (\RuntimeException $e) {
            return $this->error('TRANSFER_FAILED', $e->getMessage(), 422);
        }

        return $this->ok(['settlement' => $settlement], 'TRANSFERRED', 'تم تسجيل التحويل');
    }

    /**
     * AMIAL-CHARITY-PAYOUT-001 — صرفُ التسوية إلى محفظة أميال أو عبر وكيل
     * أو حوالةٍ بنكيّة.
     *
     * يظهر في : لوحة الإدارة ← التبرّعات ← تبويب «سحب المال» ← زرّ «صرف»
     * ويُوصل إليه من : القائمة الجانبيّة ← خدمات المنصّة ← التبرّعات
     */
    public function payoutSettlement(Request $request, string $ulid): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'method' => 'required|string|in:bank,wallet,agent',
            'owner_code' => ['sometimes','required','string','regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
            'owner_reason' => 'required_with:owner_code|string|min:10|max:255',
            'expected_amount' => ['required_with:owner_code','string','regex:/^\d{1,20}(?:\.\d{1,4})?$/D'],
            'reference' => 'sometimes|nullable|string|min:3|max:100',
            // **الهاتفُ لا المعرّف**: من يصرف يعرف رقمَ من يقبض، ولا يعرف
            // رقمَه الداخليّ في قاعدتنا.
            'recipient_phone' => 'required_unless:method,bank|nullable|string|max:32',
            'notes' => 'sometimes|nullable|string|max:500',
        ]);
        if ($v->fails()) return $this->validationError($v);

        $settlement = CharitySettlement::where('settlement_ulid', $ulid)->first();
        if (!$settlement) return $this->error('NOT_FOUND', 'Not found', 404);

        if ($settlement->status !== 'pending') {
            return $this->error('NOT_PENDING', 'راجع حالة التسوية ومرجعها قبل اتخاذ أي إجراء.', 422);
        }
        if ((int) $settlement->generated_by_admin_id === (int) $request->user()->id
            && (!$request->user()->isPlatformOwner() || !$request->filled('owner_code'))) {
            return $this->error('SECOND_OPERATOR_REQUIRED', 'يلزم مسؤول آخر مخوّل بالصرف لهذه التسوية.', 422);
        }

        $method = (string) $request->input('method');
        $reference = trim((string) $request->input('reference'));
        if ($method === 'bank' && $reference === '') {
            return $this->error('BANK_REFERENCE_REQUIRED', 'رقم مرجع الحوالة البنكية مطلوب', 422);
        }
        // المحفظة والوكيل عمليتان داخليتان؛ المرجع ليس معلومة يملكها
        // الموظف، بل معرّف تتبّع ثابت تنشئه المنصة ويرتبط بالتسوية.
        if ($method !== 'bank' && $reference === '') {
            $reference = 'AMIAL-' . $settlement->settlement_ulid;
        }
        $recipient = null;

        if ($method !== 'bank') {
            $phone = (string) $request->input('recipient_phone');
            $recipient = \App\Models\User::whereIn('phone', \App\Support\Phone::variants($phone))->first();
            if (!$recipient) {
                return $this->error('RECIPIENT_NOT_FOUND', 'لا حساب بهذا الرقم: ' . $phone, 422);
            }
        }

        try {
            $settlement = $this->service->payoutSettlement(
                $settlement,
                $request->user(),
                $method,
                $reference,
                $recipient,
                $request->input('notes'),
                $request->input('owner_code'),
                $request->input('owner_reason'),
                $request->input('expected_amount'),
            );
        } catch (\DomainException $e) {
            $code = match ($e->getMessage()) {
                'INDEPENDENT_APPROVAL_REQUIRED', 'OWNER_GOVERNANCE_NOT_READY' => 'SECOND_OPERATOR_REQUIRED',
                'OWNER_CODE_INVALID', 'OWNER_REASON_REQUIRED', 'OWNER_FORBIDDEN', 'OWNER_VERIFY_UNAVAILABLE',
                'STALE_PAYOUT', 'ORG_NOT_VERIFIED', 'INVALID_PAYOUT_RECIPIENT' => $e->getMessage(),
                default => 'PAYOUT_FAILED',
            };
            return $this->error($code, 'تعذّر اعتماد الصرف. راجع حالة التسوية.', 422);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'محفظة الصرف يجب أن تكون مرتبطة برقم الجمعية الموثّق') {
                return $this->error('ORG_WALLET_MISMATCH', $e->getMessage(), 422);
            }
            if ($e->getMessage() === 'الحساب المحدَّد ليس وكيلاً') {
                return $this->error('NOT_AGENT', $e->getMessage(), 422);
            }
            return $this->error('PAYOUT_FAILED', 'تعذر تأكيد الصرف. راجع حالة التسوية ومرجعها.', 422);
        }

        return $this->ok(
            ['settlement' => $settlement],
            'PAID',
            'تمّ صرفُ ' . $settlement->payable_amount . ' — ' . ($recipient
                ? 'إلى ' . trim(($recipient->f_name ?? '') . ' ' . ($recipient->l_name ?? ''))
                : 'حوالةً بنكيّة'),
        );
    }

    // ============================================================
    private function ok(array $meta, string $code = 'OK', string $message = 'OK', int $status = 200): JsonResponse
    {
        return new JsonResponse([
            'success' => true, 'code' => $code, 'message' => $message,
            'errors' => (object)[], 'meta' => $meta,
        ], $status);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'success' => false, 'code' => $code, 'message' => $message,
            'errors' => (object)[], 'meta' => (object)[],
        ], $status);
    }

    private function validationError($v): JsonResponse
    {
        return new JsonResponse([
            'success' => false, 'code' => 'VALIDATION_FAILED',
            'message' => 'بيانات غير صحيحة', 'errors' => $v->errors(), 'meta' => (object)[],
        ], 422);
    }

    private function pag($items): array
    {
        return [
            'total' => $items->total(),
            'per_page' => $items->perPage(),
            'current_page' => $items->currentPage(),
        ];
    }
}
