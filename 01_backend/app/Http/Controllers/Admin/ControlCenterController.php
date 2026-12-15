<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\FeatureBalanceUnknownException;
use App\Exceptions\FeatureHasFundsException;
use App\Http\Controllers\Controller;
use App\Services\ControlCenterService;
use App\Services\OwnerGovernanceService;
use App\Services\ServiceControlRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

final class ControlCenterController extends Controller
{
    public function __construct(private readonly ControlCenterService $controls) {}

    public function home(Request $request): View
    {
        return $this->page($request, 'home');
    }

    private function requesterNames(array $ids): array
    {
        return \App\Models\User::query()->useWritePdo()->whereIn('id', array_unique($ids))
            ->get(['id', 'f_name', 'l_name'])->mapWithKeys(fn ($u) => [
                $u->id => trim($u->f_name.' '.$u->l_name) ?: 'موظف',
            ])->all();
    }

    public function quick(Request $request): JsonResponse
    {
        if (! $this->ready() || ! Schema::hasColumn('control_center_requests', 'desired_mode')) {
            return $this->error('CONTROL_NOT_READY', 'يلزم إكمال ترحيل جداول التحكم.', 503);
        }

        $services = $this->controls->quickControls();
        $actor = $request->user();
        $names = $this->requesterNames(collect($services)->pluck('request.requested_by')->filter()->all());
        foreach ($services as &$service) {
            if ($row = $service['request']) {
                $row->name = $names[$row->requested_by] ?? 'موظف';
                $row->details = route('admin.amial.control-center.emergency').'#decision-'.$row->id;
                $row->can_cancel = ((int) $row->requested_by === (int) $actor->id || ($this->controls->isControlOwner($actor) && app(OwnerGovernanceService::class)->allowsDirect()))
                    && $actor->hasPlatformPermission('platform.settings.update');
            }
            $service['url'] = route('admin.amial.control-center.features.change', $service['key']);
        }
        unset($service);

        return response()->json([
            'services' => $services,
            'owner' => $this->controls->isControlOwner($actor) && app(OwnerGovernanceService::class)->allowsDirect(),
            'verifiedDevice' => (bool) ($actor->two_factor_enabled && $actor->two_factor_confirmed_at),
            'canRequest' => $request->user()->hasPlatformPermission('platform.settings.update'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function services(Request $request): View
    {
        return $this->page($request, 'services');
    }

    public function emergency(Request $request): View
    {
        return $this->page($request, 'emergency');
    }

    private function page(Request $request, string $section): View
    {
        $flags = $this->controls->overview();
        $ready = $this->ready();

        $requests = $ready
            ? DB::table('control_center_requests')->useWritePdo()
                ->orderByRaw("CASE WHEN status = 'pending' AND expires_at > ? THEN 0 ELSE 1 END", [now()])
                ->orderByDesc('created_at')->limit(40)->get()
            : collect();

        $events = $ready
            ? DB::table('control_center_events')
                ->orderByDesc('id')->limit(30)->get()
            : collect();

        return view('admin-views.amial.control-center.shell', [
            'section' => $section,
            'features' => $flags,
            'ready' => $ready,
            'requests' => $requests,
            'requesterNames' => $this->requesterNames($requests->pluck('requested_by')->all()),
            'owner' => $this->controls->isControlOwner($request->user()) && app(OwnerGovernanceService::class)->allowsDirect(),
            'ownerIdentity' => $this->controls->isControlOwner($request->user()),
            'governance' => app(OwnerGovernanceService::class)->state(),
            'hasAuthenticator' => (bool) ($request->user()->two_factor_enabled && $request->user()->two_factor_confirmed_at),
            'events' => $events,
            'connectedCount' => count(array_filter($flags, fn ($f) => $f['connected'])),
            'activeCount' => count(array_filter($flags, fn ($f) => $f['connected'] && $f['enabled'])),
            'pendingCount' => $requests->where('status', 'pending')
                ->filter(fn ($r) => now()->lessThan($r->expires_at))->count(),
            'canRequest' => (bool) $request->user()?->hasPlatformPermission('platform.settings.update'),
            'canApprove' => (bool) $request->user()?->hasPlatformPermission('platform.control.approve'),
        ]);
    }

    public function changeGovernance(Request $request): JsonResponse
    {
        abort_unless($this->controls->isControlOwner($request->user()),403);
        $data = $request->validate([
            'mode'=>'required|in:solo,team','revision'=>'required|integer|min:1',
            'reason'=>'required|string|min:20|max:500',
            'owner_code'=>['required','string','regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
        ]);
        try {
            $state = app(OwnerGovernanceService::class)->change($request->user(),$data['mode'],(int)$data['revision'],$data['reason'],$data['owner_code']);
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(),'تعذر تغيير وضع الإدارة. تحقق من الرمز وحدّث الحالة.',409);
        }
        return response()->json(['success'=>true,'governance'=>$state,'message'=>'حُفظ وضع الإدارة وسرى على القرارات المسجلة.']);
    }

    public function change(Request $request, string $key): JsonResponse
    {
        if (! $this->ready()) {
            return $this->error('CONTROL_NOT_READY', 'أكمل ترحيل قاعدة البيانات قبل استخدام المفاتيح.', 503);
        }

        $data = $request->validate([
            'owner_code' => ['sometimes', 'required', 'string', 'regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
            'expected_revision' => ['sometimes', 'integer', 'min:1'],
            'enabled' => ['required_without:mode', 'nullable', 'boolean'],
            'mode' => ['nullable', 'string', 'in:RUNNING,ENABLED,PAUSE_NEW,DRAIN_ONLY,MAINTENANCE,EMERGENCY_LOCK'],
            'reason' => ['required', 'string', 'min:20', 'max:1000'],
        ]);

        try {
            $explicitMode = isset($data['mode']) && $data['mode'] !== ''
                ? ServiceControlRegistry::normalizeMode((string) $data['mode'])
                : null;
            $enabledBool = $explicitMode !== null
                ? ($explicitMode === ServiceControlRegistry::MODE_RUNNING)
                : (bool) $data['enabled'];

            $result = $this->controls->request(
                $request->user(),
                $key,
                $enabledBool,
                trim($data['reason']),
                $explicitMode,
                isset($data['expected_revision']) ? (int) $data['expected_revision'] : null,
                $data['owner_code'] ?? null
            );

            return response()->json([
                'success' => true,
                'code' => strtoupper($result['state']),
                'message' => match ($result['state']) {
                    'pending' => 'أُنشئ طلب الموافقة أو ما زال بانتظار الموافقة الثانية؛ لم يتغيّر وضع الخدمة.',
                    'applied' => $enabledBool ? 'استؤنف استقبال العمليات الجديدة وسُجّل القرار.' : 'توقف استقبال العمليات الجديدة لهذه الخدمة وسُجّل القرار.',
                    default => 'الخدمة في الحالة المطلوبة بالفعل.',
                },
                'request_id' => $result['request_id'],
            ], $result['state'] === 'pending' ? 202 : 200);
        } catch (FeatureBalanceUnknownException $e) {
            return $this->error('BALANCE_UNKNOWN', $e->getMessage(), 409);
        } catch (FeatureHasFundsException $e) {
            return $this->error('FEATURE_HAS_FUNDS', $e->getMessage(), 409);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return $this->error('FEATURE_NOT_FOUND', 'لم يتم العثور على مفتاح الخدمة.', 404);
        } catch (\DomainException $e) {
            if ($e->getMessage() === 'OWNER_VERIFY_UNAVAILABLE') {
                return $this->error('OWNER_VERIFY_UNAVAILABLE', 'تعذّر التحقق من الرمز أو تجاوزت حد المحاولات. لم يطبّق القرار.', 503);
            }
            if ($e->getMessage() === 'OWNER_CODE_INVALID') {
                return $this->error('OWNER_CODE_INVALID', 'تحقق من تفعيل المصادقة الثنائية واستخدم رمزًا جديدًا من تطبيق المصادقة.', 422);
            }
            if ($e->getMessage() === 'STALE_CONTROL') {
                return $this->error('STALE_CONTROL', 'تغير وضع الخدمة. حدّث الحالة وراجعها قبل اتخاذ القرار.', 409);
            }
            return $this->error($e->getMessage(), 'لا يمكن تنفيذ القرار: ' . $e->getMessage(), 409);
        }
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason'=>['required','string','min:20','max:1000'],
            'owner_code'=>['sometimes','required','string','regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D']]);
        try {
            $this->controls->cancel($request->user(), $id, trim($data['reason']), $data['owner_code'] ?? null);
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(), $e->getMessage() === 'REASON_REQUIRED'
                ? 'اكتب سببًا من عشرين حرفًا على الأقل.' : 'انتهت المهلة أو سبق حسم هذا الطلب. حدّث الحالة.', 409);
        }
        return response()->json(['success'=>true, 'code'=>'CANCELLED', 'message'=>'أُلغي طلب التغيير وبقيت حالة الخدمة كما هي.']);
    }

    public function decide(Request $request, int $id): JsonResponse
    {
        if (! $this->ready()) {
            return $this->error('CONTROL_NOT_READY', 'قاعدة التحكم غير مهيأة.', 503);
        }

        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'reason' => ['required', 'string', 'min:20', 'max:1000'],
            'owner_code'=>['sometimes','required','string','regex:/^(?:[0-9]{6}|[A-Fa-f0-9]{4}-[A-Fa-f0-9]{4})$/D'],
        ]);

        try {
            $state = $this->controls->decide(
                $request->user(), $id, $data['decision'] === 'approve', trim($data['reason']), $data['owner_code'] ?? null
            );

            return response()->json([
                'success' => true,
                'code' => strtoupper($state),
                'message' => $state === 'approved'
                    ? (isset($data['owner_code']) ? 'اعتُمد قرار المالك الموثّق ونُفذ على الخادم.' : 'اعتمد الموظف الثاني القرار ونُفذ على الخادم.')
                    : 'رُفض الطلب دون تنفيذ التغيير.',
            ]);
        } catch (FeatureBalanceUnknownException $e) {
            return $this->error('BALANCE_UNKNOWN', $e->getMessage(), 409);
        } catch (FeatureHasFundsException $e) {
            return $this->error('FEATURE_HAS_FUNDS', $e->getMessage(), 409);
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(), 'تعذّر اعتماد القرار: ' . $e->getMessage(), 409);
        }
    }

    private function ready(): bool
    {
        return Schema::hasTable('control_center_requests')
            && Schema::hasTable('control_center_events')
            && Schema::hasTable('control_center_policies');
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'code' => $code, 'message' => $message], $status);
    }
}
