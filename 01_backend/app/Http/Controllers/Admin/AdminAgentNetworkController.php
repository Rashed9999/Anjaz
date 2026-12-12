<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AgentProfile;
use App\Models\AgentSettlement;
use App\Models\User;
use App\Services\AgentNetworkService;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * AMIAL-AGENT-NETWORK-001 (v2.4) — admin management of agent network.
 */
class AdminAgentNetworkController extends Controller
{
    public function __construct(
        private readonly AgentNetworkService $network,
        private readonly AuditService $audit,
    ) {}

    /** GET /admin/amial/agents — قائمة الوكلاء */
    public function index(Request $request): JsonResponse
    {
        $query = AgentProfile::with('user:id,f_name,l_name,phone')
            ->orderByDesc('created_at');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($city = $request->query('city')) {
            $query->where('location_city', $city);
        }

        $agents = $query->limit(100)->get()->map(fn($a) => [
            'user_id' => $a->user_id,
            'business_name' => $a->business_name,
            'agent_level' => $a->agent_level,
            'city' => $a->location_city,
            'status' => $a->status,
            'float' => (string)(\App\Models\EMoney::where('user_id', $a->user_id)->value('current_balance') ?? '0'),
            'daily_cash_in_limit' => (string)$a->daily_cash_in_limit,
        ]);

        return $this->ok(['agents' => $agents]);
    }

    /** POST /admin/amial/agents/{userId}/approve — موافقة تسجيل وكيل */
    public function approve(Request $request, int $userId): JsonResponse
    {
        $profile = AgentProfile::where('user_id', $userId)->first();
        if (!$profile) return $this->error('NOT_FOUND', 'الوكيل غير موجود', 404);

        DB::transaction(function () use ($request, $profile, $userId): void {
            $profile->update(['status' => 'active']);
            User::where('id', $userId)->update(['is_active' => 1, 'is_temp_blocked' => 0]);

            $this->audit->record([
                'actor_type' => 'admin',
                'actor_user_id' => $request->user()?->id,
                'subject_type' => 'user',
                'subject_id' => (string) $userId,
                'action' => 'agent.network.approve',
                'decision_code' => 'APPROVED',
                'severity' => 'critical',
                'metadata' => ['profile_id' => $profile->id],
            ]);
        });

        return $this->ok(['user_id' => $userId, 'status' => 'active'], 'APPROVED', 'تم تفعيل الوكيل');
    }

    /** POST /admin/amial/agents/{userId}/suspend */
    public function suspend(Request $request, int $userId): JsonResponse
    {
        $v = Validator::make($request->all(), ['reason' => 'required|string|min:5|max:500']);
        if ($v->fails()) return $this->validationError($v);

        $profile = AgentProfile::where('user_id', $userId)->first();
        if (!$profile) return $this->error('NOT_FOUND', 'الوكيل غير موجود', 404);

        $reason = (string) $request->input('reason');

        DB::transaction(function () use ($request, $profile, $userId, $reason): void {
            $profile->update(['status' => 'suspended']);
            User::where('id', $userId)->update(['is_temp_blocked' => 1]);

            $this->audit->record([
                'actor_type' => 'admin',
                'actor_user_id' => $request->user()?->id,
                'subject_type' => 'user',
                'subject_id' => (string) $userId,
                'action' => 'agent.network.suspend',
                'decision_code' => 'SUSPENDED',
                'reason' => $reason,
                'severity' => 'critical',
                'metadata' => ['profile_id' => $profile->id],
            ]);
        });

        return $this->ok(['user_id' => $userId, 'status' => 'suspended'], 'SUSPENDED', 'تم إيقاف الوكيل');
    }

    /** PUT /admin/amial/agents/{userId}/limits — تعديل الحدود */
    public function updateLimits(Request $request, int $userId): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'daily_cash_in_limit' => 'sometimes|numeric|min:0',
            'daily_cash_out_limit' => 'sometimes|numeric|min:0',
            'single_transaction_limit' => 'sometimes|numeric|min:0',
            'min_float_balance' => 'sometimes|numeric|min:0',
            'commission_rate' => 'sometimes|numeric|min:0|max:100',
            'reason' => 'required|string|min:5|max:500',
        ]);
        if ($v->fails()) return $this->validationError($v);

        $agentUser = User::find($userId);
        if (!$agentUser) return $this->error('NOT_FOUND', 'الوكيل غير موجود', 404);

        $reason = (string) $request->input('reason');
        $operational = $request->only([
            'daily_cash_in_limit', 'daily_cash_out_limit', 'single_transaction_limit',
        ]);
        $extra = $request->only(['min_float_balance', 'commission_rate']);

        try {
            DB::transaction(function () use ($request, $agentUser, $userId, $operational, $extra, $reason): void {
                $profile = AgentProfile::where('user_id', $userId)->lockForUpdate()->first();
                if (!$profile) {
                    throw new \RuntimeException('ملف الوكيل غير موجود');
                }

                if ($operational !== []) {
                    $this->network->updateOperationalLimits($agentUser, $request->user(), $operational, $reason);
                }

                if ($extra !== []) {
                    $before = $profile->only(array_keys($extra));
                    $profile->refresh()->fill($extra)->save();
                    $this->audit->record([
                        'actor_type' => 'admin',
                        'actor_user_id' => $request->user()?->id,
                        'subject_type' => 'agent_profile',
                        'subject_id' => (string) $profile->id,
                        'action' => 'agent.network.extra_limits_updated',
                        'decision_code' => 'UPDATED',
                        'reason' => $reason,
                        'severity' => 'high',
                        'metadata' => ['before' => $before, 'after' => $extra],
                    ]);
                }
            });
        } catch (\RuntimeException $e) {
            $status = $e->getMessage() === 'ملف الوكيل غير موجود' ? 404 : 422;
            return $this->error('LIMITS_UPDATE_FAILED', $e->getMessage(), $status);
        }

        return $this->ok(['user_id' => $userId], 'UPDATED', 'تم تحديث الحدود');
    }

    /** GET /admin/amial/settlements/pending — تسويات بانتظار الموافقة */
    public function pendingSettlements(): JsonResponse
    {
        $settlements = AgentSettlement::pending()
            ->with('agent:id,f_name,l_name,phone')
            ->orderBy('created_at')
            ->limit(50)
            ->get();

        return $this->ok(['settlements' => $settlements]);
    }

    /** POST /admin/amial/settlements/{ulid}/approve */
    public function approveSettlement(Request $request, string $ulid): JsonResponse
    {
        $settlement = AgentSettlement::where('settlement_ulid', $ulid)->first();
        if (!$settlement) return $this->error('NOT_FOUND', 'التسوية غير موجودة', 404);

        try {
            $result = $this->network->approveSettlement($settlement, $request->user());
        } catch (\RuntimeException $e) {
            return $this->error('APPROVE_FAILED', $e->getMessage(), 422);
        }

        return $this->ok([
            'settlement_ulid' => $result->settlement_ulid,
            'status' => $result->status,
            'ledger_entry' => $result->ledger_entry_ulid,
        ], 'APPROVED', 'تم اعتماد التسوية وإضافة الرصيد');
    }

    /** GET /admin/amial/agents/network-stats — إحصاءات الشبكة */
    public function networkStats(): JsonResponse
    {
        $byStatus = AgentProfile::select('status', DB::raw('count(*) as total'))
            ->groupBy('status')->get();
        $byLevel = AgentProfile::select('agent_level', DB::raw('count(*) as total'))
            ->groupBy('agent_level')->get();
        $byCity = AgentProfile::select('location_city', DB::raw('count(*) as total'))
            ->whereNotNull('location_city')
            ->groupBy('location_city')->orderByDesc('total')->limit(10)->get();

        $pendingSettlements = AgentSettlement::pending()->count();

        return $this->ok([
            'by_status' => $byStatus,
            'by_level' => $byLevel,
            'top_cities' => $byCity,
            'pending_settlements' => $pendingSettlements,
        ]);
    }

    // ============================================================
    private function ok(array $meta, string $code = 'OK', string $message = 'OK'): JsonResponse
    {
        return new JsonResponse([
            'success' => true, 'code' => $code, 'message' => $message,
            'errors' => (object)[], 'meta' => $meta,
        ]);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'success' => false, 'code' => $code, 'message' => $message,
            'errors' => (object)[], 'meta' => (object)[],
        ], $status);
    }

    // ══════════════════════════════════════════════════════════════════
    // AMIAL-CASH-HANDOVER-001 — **الساقُ الورقيّةُ للتسوية.**
    //
    // قيدٌ في الدفتر لا يُثبت أنّ حقيبةً انتقلت. ورصيدٌ رقميٌّ سُلّم مقابل
    // نقدٍ لم يؤكّد أحدٌ استلامَه هو **مالٌ في الطريق** — وقد يكون في جيب.
    // ══════════════════════════════════════════════════════════════════

    /** تسليماتٌ لم يؤكّدها مستلِمُها بعد — الأقدمُ أوّلاً. */
    public function pendingHandovers(): JsonResponse
    {
        $disputes = \Illuminate\Support\Facades\DB::table('cash_handovers')
            ->where('status', 'disputed')->orderByDesc('updated_at')->limit(200)
            ->get(['handover_ulid', 'amount', 'reference', 'dispute_reason', 'updated_at']);
        $reviews = \Illuminate\Support\Facades\DB::table('report_reviews')
            ->where('topic', 'reconciliation')
            ->whereIn('reference', $disputes->map(fn ($row) => 'handover-'.$row->handover_ulid))
            ->get(['reference', 'state', 'due_on', 'owner_id'])->keyBy('reference');
        foreach ($disputes as $dispute) {
            $dispute->review = $reviews['handover-'.$dispute->handover_ulid] ?? null;
        }

        return new JsonResponse([
            'success' => true, 'code' => 'OK', 'message' => 'OK', 'errors' => (object) [],
            'meta' => [
                'disputes' => $disputes,
                'items' => array_map(static function ($row) {
                    $row['has_evidence'] = !empty($row['evidence_path']);
                    unset($row['evidence_path']);
                    return $row;
                }, app(\App\Services\CashHandoverService::class)->unconfirmed()),
                'directions' => \App\Services\CashHandoverService::DIRECTIONS,
            ],
        ]);
    }

    /** **المستلِمُ يؤكّد** — ولا يؤكّد المُسلِّمُ تسليمَ نفسِه. */
    public function confirmHandover(Request $request, string $ulid): JsonResponse
    {
        try {
            $row = app(\App\Services\CashHandoverService::class)
                ->confirm($ulid, $request->user(), $request->input('note'));
        } catch (\DomainException $e) {
            return $this->error('HANDOVER_REJECTED', $e->getMessage(), 422);
        }

        return new JsonResponse([
            'success' => true, 'code' => 'OK',
            'message' => 'أُكّد استلامُ النقد', 'errors' => (object) [],
            'meta' => ['handover' => $row],
        ]);
    }

    /** خلافٌ في العدّ — **يُرفَع ولا يُحذَف**. */
    public function disputeHandover(Request $request, string $ulid): JsonResponse
    {
        try {
            $data = $request->validate([
                'reason' => 'required|string|min:5|max:500',
                'due_on' => 'required|date_format:Y-m-d|after_or_equal:today',
            ]);
            $row = \Illuminate\Support\Facades\DB::transaction(function () use ($request, $ulid, $data) {
                $actor = $request->user();
                $handover = \Illuminate\Support\Facades\DB::table('cash_handovers')
                    ->where('handover_ulid', $ulid)->lockForUpdate()->first();
                if (!$handover || $handover->status !== 'pending') {
                    throw new \DomainException('سبق اتخاذ قرار على التسليم.');
                }
                $row = app(\App\Services\CashHandoverService::class)->dispute($ulid, $actor, $data['reason']);
                $key = ['topic' => 'reconciliation', 'reference' => 'handover-'.$ulid];
                $saved = \Illuminate\Support\Facades\DB::table('report_reviews')->insertOrIgnore($key + [
                    'state' => 'open', 'owner_id' => $actor->id, 'note' => $data['reason'],
                    'due_on' => $data['due_on'], 'revision' => 1, 'created_at' => now(), 'updated_at' => now(),
                ]);
                if (!$saved) {
                    throw new \DomainException('ملف المتابعة موجود مسبقًا. راجع مركز التقارير.');
                }
                app(\App\Services\AuditService::class)->recordCritical([
                    'actor_type' => 'admin', 'actor_user_id' => $actor->id, 'subject_type' => 'cash_handover',
                    'subject_id' => $ulid, 'action' => 'HANDOVER_DISPUTED', 'decision_code' => 'OPEN',
                    'reason' => mb_substr($data['reason'], 0, 255), 'context' => ['due_on' => $data['due_on']],
                ]);
                return $row;
            });
        } catch (\DomainException $e) {
            return $this->error('HANDOVER_DISPUTE_REJECTED', $e->getMessage(), 422);
        }

        return new JsonResponse([
            'success' => true, 'code' => 'OK',
            'message' => 'رُفع خلافٌ على التسليم', 'errors' => (object) [],
            'meta' => ['handover' => $row],
        ]);
    }

    private function validationError($v): JsonResponse
    {
        return new JsonResponse([
            'success' => false, 'code' => 'VALIDATION_FAILED',
            'message' => 'بيانات غير صحيحة', 'errors' => $v->errors(), 'meta' => (object)[],
        ], 422);
    }
}
