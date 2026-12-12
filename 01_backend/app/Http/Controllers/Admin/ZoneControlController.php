<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Aml\AmlAlert;
use App\Models\User;
use App\Services\AuditService;
use App\Services\KycGeoConsistencyService;
use App\Services\ZoneAssignmentService;
use App\Services\ZonePolicyService;
use App\Support\YemenGovernorates;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * AMIAL-ZONE-PANEL-001 — لوحة المناطق.
 *
 * سياسة المناطق أخطر ما في النظام (بنكان مركزيان وعملتان بسعرين)، وكانت
 * كلها غير مرئية: لا الأدمن يعرف كم حساباً عالق بلا منطقة، ولا كم عملية
 * رُفضت، ولا أن وكيلاً زاول من خارج النطاق. كلّها في جداول لا يفتحها أحد.
 *
 * هذه اللوحة تعرض الحالة كاملة من مصادر حقيقية:
 *   zone_assignment_logs — تاريخ إسناد المناطق
 *   audit_decisions      — الرفض بالمنطقة ومخالفات موقع الوكلاء
 *   aml_alerts           — الحسابات المصرف المغلق
 *   users                — التوزيع والعالقون
 */
class ZoneControlController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(): View
    {
        $policy = DB::table('operational_governorate_policies')
            ->where('is_active', true)->orderByDesc('version')->first();

        return view('admin-views.amial.hub.zones', [
            'operational' => $this->operationalTable(),
            'agentLocationMode' => (string) config('amial.agent_location_mode', 'soft'),
            'operationalPolicy' => $policy,
            'canManageOperationalPolicy' => (bool) auth('user')->user()?->hasPlatformPermission('platform.zones.policy.update'),
        ]);
    }

    /** جدول المحافظات مع نطاق التشغيل وأعداد الحسابات. */
    private function operationalTable(): array
    {
        $counts = User::query()
            ->whereNotNull('residence_governorate')
            ->selectRaw('residence_governorate AS gov, type, COUNT(*) AS c')
            ->groupBy('residence_governorate', 'type')
            ->get()
            ->groupBy('gov');

        $rows = [];
        foreach (YemenGovernorates::all() as $g) {
            $byType = $counts->get($g['code'], collect());
            $rows[] = [
                'code' => $g['code'],
                'name' => $g['name'],
                'operational' => YemenGovernorates::isOperational($g['code']),
                'customers' => (int) ($byType->firstWhere('type', CUSTOMER_TYPE)->c ?? 0),
                'agents' => (int) ($byType->firstWhere('type', AGENT_TYPE)->c ?? 0),
                'merchants' => (int) ($byType->firstWhere('type', MERCHANT_TYPE)->c ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * تغيير نطاق التشغيل — نسخة جديدة لا UPDATE صامت.
     */
    public function updateOperationalPolicy(Request $request)
    {
        $validated = $request->validate([
            'expected_version' => ['sometimes', 'integer', 'min:0'],
            'governorates' => ['required', 'array', 'min:1'],
            'governorates.*' => [
                'required',
                'string',
                \Illuminate\Validation\Rule::in(YemenGovernorates::codes()),
            ],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        $codes = array_values(array_unique($validated['governorates']));
        sort($codes);
        $actor = $request->user();
        abort_unless($actor, 401);

        $result = DB::transaction(function () use ($codes, $validated, $actor) {
            $current = DB::table('operational_governorate_policies')
                ->where('is_active', true)
                ->lockForUpdate()
                ->orderByDesc('version')
                ->first();

            if (isset($validated['expected_version']) && (int) $validated['expected_version'] !== (int) ($current->version ?? 0)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'governorates' => 'تغيّر نطاق التشغيل منذ فتح الصفحة. حدّثها وراجع التغييرات.',
                ]);
            }

            $before = $current
                ? (json_decode((string) $current->governorate_codes, true) ?: [])
                : (array) config('amial.operational_governorates', []);
            sort($before);

            if ($before === $codes) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'governorates' => 'لم يتغير نطاق التشغيل؛ لا توجد سياسة جديدة للحفظ.',
                ]);
            }

            $nextVersion = ((int) DB::table('operational_governorate_policies')->max('version')) + 1;

            DB::table('operational_governorate_policies')
                ->where('is_active', true)
                ->update(['is_active' => false, 'updated_at' => now()]);

            DB::table('operational_governorate_policies')->insert([
                'version' => $nextVersion,
                'governorate_codes' => json_encode($codes, JSON_UNESCAPED_UNICODE),
                'reason' => trim($validated['reason']),
                'created_by_admin_id' => $actor->id,
                'is_active' => true,
                'effective_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $auditId = $this->audit->record([
                'actor_type' => 'admin',
                'actor_user_id' => $actor->id,
                'subject_type' => 'platform',
                'subject_id' => 'operational_governorates',
                'action' => 'OPERATIONAL_GOVERNORATES_UPDATED',
                'decision_code' => 'ZONE_POLICY_UPDATED',
                'reason' => trim($validated['reason']),
                'severity' => 'critical',
                'context' => [
                    'version' => $nextVersion,
                    'before' => $before,
                    'after' => $codes,
                ],
            ]);

            if ($auditId === null) {
                throw new \RuntimeException('تعذر حفظ سجل التدقيق؛ لم تُغيّر سياسة نطاق التشغيل.');
            }

            return ['version' => $nextVersion, 'before' => $before, 'after' => $codes];
        });

        // الطلب الجاري يقرأ النسخة الجديدة أيضاً؛ الطلبات التالية تُحمّلها في boot.
        config(['amial.operational_governorates' => $codes]);

        return redirect()
            ->route('admin.amial.hub.zones.index')
            ->with('success', 'تم حفظ سياسة نطاق التشغيل — النسخة ' . $result['version']);
    }

    /**
     * GET zones/summary.json — الأرقام الحيّة.
     */
    public function summary(): JsonResponse
    {
        $byZone = User::whereIn('type', [CUSTOMER_TYPE, AGENT_TYPE, MERCHANT_TYPE])
            ->selectRaw('COALESCE(zone_code, \'UNKNOWN\') AS z, COUNT(*) AS c')
            ->groupBy('z')->pluck('c', 'z');

        // الحسابات المعتمدة العالقة بلا منطقة — العطل الذي كان يشلّها.
        $strandedQuery = User::whereIn('type', [CUSTOMER_TYPE, AGENT_TYPE, MERCHANT_TYPE])
            ->where('is_kyc_verified', 1)
            ->where(fn ($q) => $q->whereNull('zone_code')->orWhere('zone_code', 'UNKNOWN'));

        $since = now()->subDays(30);

        return response()->json([
            'zones' => [
                'SOUTH' => (int) ($byZone['SOUTH'] ?? 0),
                'NORTH' => (int) ($byZone['NORTH'] ?? 0),
                'MIDDLE' => (int) ($byZone['MIDDLE'] ?? 0),
                'OTHER' => (int) ($byZone['OTHER'] ?? 0),
                'UNKNOWN' => (int) ($byZone['UNKNOWN'] ?? 0),
            ],
            'stranded' => [
                'count' => $strandedQuery->count(),
                'sample' => $strandedQuery->clone()->latest('id')->limit(20)
                    ->get([
                        'id', 'f_name', 'l_name', 'phone', 'type', 'residence_governorate',
                        'verified_residence_governorate', 'residence_verified_at',
                    ])
                    ->map(function (User $u) {
                        $verified = YemenGovernorates::codeFromName(
                            (string) $u->verified_residence_governorate
                        );
                        $hasVerifiedResidence = $verified !== null && !empty($u->residence_verified_at);

                        return [
                            'id' => $u->id,
                            'name' => trim(($u->f_name ?? '') . ' ' . ($u->l_name ?? '')) ?: '—',
                            'phone' => $u->phone,
                            'role' => $this->roleName((int) $u->type),
                            // نُظهر تصريح العميل كما هو، ولا نخلط بينه وبين الوثيقة.
                            'governorate' => YemenGovernorates::name($u->residence_governorate),
                            'verified_governorate' => YemenGovernorates::name($verified),
                            // زر الإصلاح لا يُعرض إلا حين يملك مساراً آمناً فعلاً.
                            'fixable' => $hasVerifiedResidence,
                        ];
                    })->values(),
            ],
            'blocked_30d' => (int) DB::table('audit_decisions')
                ->whereIn('decision_code', ['TX_ZONE_BLOCKED', 'ACCOUNT_ZONE_UNKNOWN'])
                ->where('created_at', '>=', $since)->count(),
            'agent_violations_30d' => (int) DB::table('audit_decisions')
                ->where('action', 'AGENT_CASH_OUTSIDE_ZONE')
                ->where('created_at', '>=', $since)->count(),
            'sink_alerts_open' => AmlAlert::where('alert_code', 'SINK_ACCOUNT')
                ->where('status', 'open')->count(),
            'agent_location_mode' => (string) config('amial.agent_location_mode', 'soft'),
        ]);
    }

    /**
     * GET zones/events.json?type=blocked|violations|assignments|sink
     */
    public function events(Request $request): JsonResponse
    {
        $type = (string) $request->query('type', 'blocked');
        $limit = min(100, max(10, (int) $request->query('limit', 50)));

        return response()->json(['data' => match ($type) {
            'violations' => $this->auditRows(['AGENT_CASH_OUTSIDE_ZONE'], $limit, byAction: true),
            'assignments' => $this->assignmentRows($limit),
            'sink' => $this->sinkRows($limit),
            default => $this->auditRows(['TX_ZONE_BLOCKED', 'ACCOUNT_ZONE_UNKNOWN'], $limit),
        }]);
    }

    private function auditRows(array $codes, int $limit, bool $byAction = false): array
    {
        $q = DB::table('audit_decisions')
            ->when($byAction, fn ($x) => $x->whereIn('action', $codes))
            ->when(!$byAction, fn ($x) => $x->whereIn('decision_code', $codes))
            ->latest('created_at')->limit($limit)
            ->get(['actor_user_id', 'action', 'decision_code', 'reason', 'context', 'zone_code', 'severity', 'created_at']);

        $names = User::whereIn('id', $q->pluck('actor_user_id')->filter()->unique())
            ->pluck('phone', 'id');

        return $q->map(function ($r) use ($names) {
            $ctx = json_decode((string) $r->context, true) ?: [];
            $gov = $ctx['governorate'] ?? null;

            return [
                'user_id' => $r->actor_user_id,
                'phone' => $names[$r->actor_user_id] ?? '—',
                'action' => $r->action,
                'code' => $r->decision_code,
                'reason' => $r->reason,
                'zone' => $r->zone_code,
                'governorate' => $gov ? (YemenGovernorates::name($gov) ?? $gov) : null,
                'severity' => $r->severity,
                'at' => (string) $r->created_at,
            ];
        })->all();
    }

    /**
     * AMIAL-ZONE-PROVENANCE-001 — **والتعارضُ يُعرَض لا يُخزَّن فقط.**
     *
     * فصفٌّ يقول `admin_decision` لا يقول إن كان القرارُ **يخالف وثيقةً
     * موثّقة**. ومن يقرأ اللوحةَ يرى إسناداً إداريّاً عاديّاً بينما هو
     * نطاقٌ أُعطي ضدَّ ما تقوله الهويّة — **والنطاقُ يحكم حركةَ المال**.
     */
    private function assignmentRows(int $limit): array
    {
        $rows = DB::table('zone_assignment_logs')
            ->latest('created_at')->limit($limit)
            ->get(['user_id', 'assigned_zone', 'method', 'is_override',
                'overrides_source', 'kyc_zone', 'confidence', 'signals', 'created_at']);

        $names = User::whereIn('id', $rows->pluck('user_id')->unique())->pluck('phone', 'id');

        return $rows->map(function ($r) use ($names) {
            $signals = json_decode((string) $r->signals, true) ?: [];

            return [
                'user_id' => $r->user_id,
                'phone' => $names[$r->user_id] ?? '—',
                'zone' => $r->assigned_zone,
                'method' => $r->method,
                'method_ar' => self::METHOD_LABELS[$r->method] ?? $r->method,
                'is_override' => (bool) $r->is_override,
                'kyc_zone' => $r->kyc_zone,
                'documented_city' => $signals['documented_city'] ?? ($signals['declared_city'] ?? null),
                'reason' => $signals['reason'] ?? null,
                // **و«غير معروف» ليس «موثوقاً»** (القاعدة السابعة):
                // الصفوفُ الأقدمُ من هذه الأعمدة تُعيد `null`، فتقولها
                // الشاشةُ «لم يُقَس» ولا تعرضها درجةً.
                'confidence' => $r->confidence,
                'note' => (bool) $r->is_override
                    ? 'يخالف الوثيقة: تقول ' . ($r->kyc_zone ?? '—')
                    : null,
                'at' => (string) $r->created_at,
            ];
        })->all();
    }

    /** @var array<string,string> */
    private const METHOD_LABELS = [
        'registration' => 'عند التسجيل',
        'kyc_verification' => 'من وثيقة موثّقة',
        'admin_decision' => 'قرارُ موظّف',
    ];

    private function sinkRows(int $limit): array
    {
        return AmlAlert::where('alert_code', 'SINK_ACCOUNT')
            ->latest('created_at')->limit($limit)->get()
            ->map(fn (AmlAlert $a) => [
                'user_id' => $a->subject_id,
                'title' => $a->title_ar,
                'message' => $a->message_ar,
                'status' => $a->status,
                'at' => optional($a->created_at)->format('Y-m-d H:i'),
            ])->all();
    }

    /**
     * POST zones/users/{id}/reassign — إسناد المنطقة من إقامة موثّقة.
     *
     * يفكّ عقدة الحسابات التي اعتُمدت قبل إصلاح مسار الاعتماد وبقيت
     * UNKNOWN: معتمدة ولا تستطيع عملية واحدة. إصلاحها بلا هذا الزر يعني
     * فتح كل حساب يدوياً في شاشة أخرى.
     */
    public function reassign(Request $request, int $id): JsonResponse
    {
        $user = User::findOrFail($id);
        $verified = YemenGovernorates::codeFromName((string) $user->verified_residence_governorate);
        if ($verified === null || empty($user->residence_verified_at)) {
            return response()->json([
                'message' => 'لا توجد محافظة سكن موثّقة لهذا الحساب — راجع إثبات الإقامة أولاً.',
                'code' => 'RESIDENCE_NOT_VERIFIED_FOR_ZONE',
            ], 422);
        }

        // لا نسمح لطلبٍ يدوي أن يستبدل الدليل الموثّق بتصريح أو بمحافظة الأصل.
        $requested = $request->filled('governorate')
            ? YemenGovernorates::codeFromName((string) $request->input('governorate'))
            : null;
        if ($request->filled('governorate') && $requested === null) {
            return response()->json([
                'message' => 'المحافظة المطلوبة غير معروفة.',
                'code' => 'RESIDENCE_GOVERNORATE_INVALID',
            ], 422);
        }
        if ($requested !== null && !hash_equals($verified, $requested)) {
            return response()->json([
                'message' => 'المحافظة المطلوبة لا تطابق إثبات الإقامة الموثّق.',
                'code' => 'RESIDENCE_ZONE_SOURCE_MISMATCH',
            ], 422);
        }

        $actor = $request->user();
        abort_unless($actor, 401);

        $zone = app(ZoneAssignmentService::class)->assignFromKyc(
            $user,
            YemenGovernorates::name($verified) ?? '',
            $actor->id,
        );

        $this->audit->record([
            'actor_type' => 'admin',
            'actor_user_id' => $actor->id,
            'subject_type' => 'user',
            'subject_id' => (string) $user->id,
            'action' => 'ZONE_ASSIGNED_FROM_KYC',
            'decision_code' => 'ZONE_KYC_SET',
            'reason' => 'إعادة إسناد من محافظة السكن الموثقة',
            'zone_code' => $zone,
            'severity' => 'notice',
            'context' => ['assignment_method' => 'kyc_reassignment'],
        ]);

        return response()->json([
            'message' => 'أُسندت المنطقة: ' . ZonePolicyService::zoneNameAr($zone),
            'zone' => $zone,
            'governorate' => YemenGovernorates::name($verified),
        ]);
    }

    /** GET zones/users/{id}/geo-check.json — المطابقة الجغرافية لحساب. */
    public function geoCheck(int $id): JsonResponse
    {
        $user = User::findOrFail($id);

        return response()->json(
            app(KycGeoConsistencyService::class)->evaluate($user)
        );
    }

    private function roleName(int $type): string
    {
        return match ($type) {
            AGENT_TYPE => 'وكيل',
            MERCHANT_TYPE => 'تاجر',
            default => 'عميل',
        };
    }
}
