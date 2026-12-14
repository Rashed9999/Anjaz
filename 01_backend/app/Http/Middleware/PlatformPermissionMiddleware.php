<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Admin\OperationsDeskController;
use App\Http\Controllers\Admin\ReviewQueueController;
use Closure;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * AMIAL-OPERATOR-RBAC-001 — يطلب صلاحية بعينها لا مجرّد كون الداخل مديراً.
 *
 * يُستعمل هكذا: `->middleware('platform:platform.customers.reset_pin')`.
 *
 * **ولماذا لا يكفي AdminMiddleware:** ذاك يجيب عن «هل هذا موظّف منصّة؟»،
 * وهذا يجيب عن «هل يحقّ له هذا الفعل؟». والسؤالان مختلفان، وخلطُهما هو ما
 * جعل موظّف الدعم قادراً على تصفير رمز عميل سرّي.
 *
 * **الرفض يُسجَّل.** محاولةٌ فاشلة لفعلٍ خارج الدور إمّا خطأٌ في إسناد
 * الأدوار — فيُصلَح — وإمّا محاولةُ تجاوز، وهي أوّل ما يُبحث عنه عند
 * التحقيق. وصمتُها يُضيّع الإشارتين معاً.
 */
class PlatformPermissionMiddleware
{
    public const AREA_READ = 'operations-area-read';
    public const AREA_WRITE = 'operations-area-write';

    public const REVIEW_READ = 'review-area-read';
    public const REVIEW_WRITE = 'review-area-write';

    private static function areasFor(string $selector): ?array
    {
        return match ($selector) {
            self::AREA_READ, self::AREA_WRITE => OperationsDeskController::AREAS,
            self::REVIEW_READ, self::REVIEW_WRITE => ReviewQueueController::AREAS,
            default => null,
        };
    }

    /** Resolve an area selector to existing RBAC codes, never to a new grant. */
    public static function requiredPermissions(string $selector, ?string $area = null): ?array
    {
        $areas = self::areasFor($selector);
        if ($areas === null) {
            return [$selector];
        }

        $definition = $areas[$area ?? ''] ?? null;
        if ($definition === null) {
            return null;
        }

        if ($selector === self::REVIEW_READ || $selector === self::REVIEW_WRITE) {
            return ReviewQueueController::permissionsFor($area, $selector === self::REVIEW_WRITE);
        }

        $required = ['platform.'.$definition[2]];
        if ($selector === self::AREA_WRITE) {
            $required[] = 'platform.'.$definition[3];
        }

        return $required;
    }

    /**
     * Enumerate the actual permission conjunction for every possible area.
     * Static route guards are included in every alternative. Security scans
     * must examine each alternative, not treat the selector as a grant.
     *
     * @return list<list<string>>
     */
    public static function routePermissionSets(iterable $middlewares): array
    {
        $selectors = [];
        foreach ($middlewares as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            foreach (['platform:', self::class.':'] as $prefix) {
                if (str_starts_with($middleware, $prefix)) {
                    $selectors[] = substr($middleware, strlen($prefix));
                    break;
                }
            }
        }
        if ($selectors === []) {
            return [];
        }

        $areas = null;
        foreach ($selectors as $selector) {
            $definitions = self::areasFor($selector);
            if ($definitions !== null) {
                $keys = array_keys($definitions);
                $areas = $areas === null ? $keys : array_intersect($areas, $keys);
            }
        }

        $sets = [];
        foreach ($areas ?? [null] as $area) {
            $required = [];
            foreach ($selectors as $selector) {
                $required = array_merge($required, self::requiredPermissions($selector, $area) ?? []);
            }
            $sets[] = array_values(array_unique($required));
        }

        return $sets;
    }

    public function handle(Request $request, Closure $next, string $permission): mixed
    {
        // Authorize the same principal selected by the route authentication
        // middleware and consumed by the controller. Never borrow permissions
        // from a second web/API identity present in the same request.
        $user = $request->user();

        if (!$user instanceof User) {
            return $request->expectsJson()
                ? response()->json([
                    'success' => false,
                    'code' => 'UNAUTHENTICATED',
                    'message' => 'الجلسة غير صالحة',
                    'errors' => (object)[],
                    'meta' => (object)[],
                ], 401)
                : redirect()->route('admin.auth.login');
        }

        $area = $request->route('area');
        $required = self::requiredPermissions($permission, is_string($area) ? $area : null);
        abort_if($required === null, 404);

        $missing = null;
        foreach ($required as $code) {
            if (! $user->hasPlatformPermission($code)) {
                $missing = $code;
                break;
            }
        }
        if ($missing === null) {
            return $next($request);
        }
        $permission = $missing;

        Log::warning('Platform permission denied', [
            'user_id' => $user->id,
            'roles' => $user->platformRoleLabels(),
            'needed' => $permission,
            'route' => $request->path(),
            'ip' => $request->ip(),
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => false,
                'code' => 'PERMISSION_DENIED',
                'message' => 'لا تملك صلاحية هذا الإجراء',
                'errors' => (object)[],
                'meta' => (object)['required' => $permission],
            ], 403);
        }

        abort(403, 'لا تملك صلاحية هذا الإجراء');
    }
}
