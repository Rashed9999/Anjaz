<?php

namespace App\Http\Middleware;

use App\Services\FeatureFlagService;
use App\Services\ServiceControlRegistry;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * AMIAL-CONTROL-CENTER-001 / V2
 *
 * WRITE intake operations have fail-closed, uncached admission gating on the
 * primary DB, including administrator writes. Existing held-fund settlement,
 * refund, dispute, and cancellation lifecycles remain reachable during
 * PAUSE_NEW so customer funds are never stranded.
 */
class RequireFeatureEnabled
{
    public function __construct(
        private readonly FeatureFlagService $features,
        private readonly ServiceControlRegistry $registry,
    ) {}

    public function handle(Request $request, Closure $next, string $featureKey): Response
    {
        $write = in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true);

        // Customers must still inspect existing funded Safe Payments, see
        // evidence and follow resolution while new payments are suspended.
        if ($featureKey === ServiceControlRegistry::SAFE_PAYMENT && ! $write) {
            return $next($request);
        }

        if ($write) {
            $name = (string) $request->route()?->getName();

            // Group-attached safe_payment middleware governs NEW intake ONLY;
            // settlement, refund, delivery confirmation, and dispute routes
            // must remain open for already-held funds.
            if ($featureKey === ServiceControlRegistry::SAFE_PAYMENT && ! $this->isSafePaymentIntakeRoute($name)) {
                return $next($request);
            }

            try {
                if ($this->registry->isConnectedKey($featureKey)) {
                    $denial = $this->registry->admissionDenial($featureKey);
                    if ($denial !== null) {
                        return $this->unavailable($featureKey, $denial);
                    }
                } elseif (! $this->features->isEnabledFreshStrict($featureKey)) {
                    return $this->unavailable($featureKey);
                }
            } catch (\Throwable $e) {
                Log::error('Feature guard DB check failed for write route', [
                    'feature' => $featureKey,
                    'method' => $request->method(),
                    'route' => $request->route()?->getName(),
                    'exception' => get_class($e),
                ]);

                return $this->unavailable($featureKey, 'FEATURE_GUARD_UNAVAILABLE');
            }
        } else {
            try {
                $user = $request->user('api') ?? $request->user();
                $isAdmin = $user && ((int) ($user->type ?? -1) === 0
                    || in_array($user->role ?? null, ['admin', 'super_admin'], true));

                if (! $isAdmin && ! $this->features->isEnabled($featureKey)) {
                    return $this->unavailable($featureKey);
                }
            } catch (\Throwable $e) {
                // A read-only inspection is never a financial write.
                Log::warning('Feature read gate unavailable', ['feature' => $featureKey]);
            }
        }

        return $next($request);
    }

    private function isSafePaymentIntakeRoute(string $name): bool
    {
        return str_ends_with($name, 'amial.safe-pay.create');
    }

    private function unavailable(string $key, string $code = 'FEATURE_UNDER_MAINTENANCE'): JsonResponse
    {
        $message = match ($code) {
            'FEATURE_INTAKE_PAUSED' => 'تم تعليق استقبال العمليات الجديدة لهذه الخدمة مؤقتاً؛ العمليات القائمة مستمرة.',
            'FEATURE_EMERGENCY_LOCKED' => 'هذه الخدمة مقفلة مؤقتاً بقرار تشغيلي طارئ؛ لم تُقبل العملية.',
            default => 'هذه الخدمة غير متاحة حالياً؛ لم تُقبل العملية.',
        };

        return new JsonResponse([
            'success' => false,
            'code' => $code,
            'message' => $message,
            'errors' => (object) [],
            'meta' => ['feature' => $key],
        ], 503);
    }
}
