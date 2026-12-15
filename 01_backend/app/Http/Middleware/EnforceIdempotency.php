<?php

namespace App\Http\Middleware;

use App\Exceptions\DuplicateTransactionException;
use App\Models\Agent\AgentStaff;
use App\Services\IdempotencyService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * AMIAL-REFACTOR-CORE-001
 *
 * EnforceIdempotency — middleware يطبق idempotency على endpoint المالي.
 *
 * كيف يُستخدم في routes/api.php:
 *
 *   Route::middleware(['auth:api', 'amial.idempotency'])->group(function () {
 *       Route::post('/send-money', ...);
 *       Route::post('/cash-out', ...);
 *       // ...
 *   });
 *
 * البروتوكول:
 *   - العميل يجب أن يرسل header: Idempotency-Key: <uuid-or-ulid>
 *   - بدونه: 400 IDEMPOTENCY_KEY_REQUIRED (مع رسالة شارحة)
 *   - مع key جديد: نسجل processing، نمرر للـ controller، نسجل نتيجة
 *   - مع key مكرر same body: نُعيد الـ response المحفوظ (لا نُعيد التنفيذ)
 *   - مع key مكرر different body: 409 CONFLICT
 *   - مع key في progress: 409 IN_PROGRESS (يطلب من العميل الانتظار)
 */
class EnforceIdempotency
{
    public function __construct(
        private readonly IdempotencyService $idempotency,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // GET requests لا تحتاج idempotency (idempotent بطبيعتها)
        if (!$request->isMethod('POST') && !$request->isMethod('PUT') && !$request->isMethod('PATCH')) {
            return $next($request);
        }

        $key = $request->header('Idempotency-Key');

        // AMIAL-PILOT-E2E-001 — **وحقلُ الجسد يُقرأ قبل التوليد.**
        //
        // `MerchantPaymentController::pay` يقبل `idempotency_key` في
        // قواعد التحقّق، وهذا الوسيطُ كان يقرأ الترويسةَ وحدها. فمن أرسله
        // في الجسد — والمتحكّمُ **يقبله صراحةً** — يُولَّد له مفتاحٌ
        // عشوائيٌّ بدله، فتصير كلُّ إعادةٍ مفتاحاً جديداً و**الحمايةُ صفر**.
        //
        // وحقلٌ يُقبل في التحقّق ثمّ يُهمَل في التنفيذ أسوأ من حقلٍ
        // مرفوض: المرفوضُ يُرى، والمُهمَلُ يُطمئن. فيُقرأ من حيث أُرسل.
        if (empty($key)) {
            $body = $request->input('idempotency_key');
            $key = (is_string($body) && $body !== '') ? $body : null;
        }

        // الإجراءات الإدارية الحساسة لا تقبل مفتاحاً مولّداً على الخادم؛
        // يجب أن يصل المفتاح من العميل كي تبقى إعادة المحاولة هي العملية نفسها.
        $keyRequiredRoutes = [
            'admin.amial.customer.action',
            'admin.amial.kyc.approve',
            'admin.amial.kyc.reject',
            'admin.amial.kyc.fields',
            'admin.amial.kyc.reread',
            'admin.amial.kyc.activate',
            'admin.amial.kyc.center.decision',
            'admin.amial.kyc.center.merchant-decision',
            'admin.amial.kyc.center.agent-decision',
        ];
        if (empty($key) && $request->routeIs(...$keyRequiredRoutes)) {
            return $this->errorResponse(
                'IDEMPOTENCY_KEY_REQUIRED',
                'مفتاح عدم تكرار الإجراء مطلوب',
                400,
            );
        }

        $sendMoney = $request->is('api/v1/customer/send-money');
        $withdrawRequest = $request->routeIs('amial.withdraw.request');
        $wrongTransferSettlement = $request->routeIs('amial.wrong-transfer-claims.settle');
        if (($sendMoney || $withdrawRequest || $wrongTransferSettlement || $request->routeIs('agent.counter.deposit')) && empty($key)) {
            return $this->errorResponse('IDEMPOTENCY_KEY_REQUIRED', 'مفتاح عدم تكرار العملية مطلوب', 400);
        }

        if (empty($key)) {
            // ولا يُرفض الطلبُ بـ٤٠٠ حين يغيب المفتاحُ من الاثنين: ذاك
            // يكسر عملاءَ قدامى. يُولَّد مفتاحٌ — والحمايةُ حينها منعدمةٌ
            // بحقّ، ولا تُدَّعى.
            $key = (string) \Illuminate\Support\Str::ulid();
        }
        $request->attributes->set('amial.idempotency_key', $key);

        $actor = $request->user() ?? $request->attributes->get('agent_staff');
        $isAgentStaff = $actor instanceof AgentStaff
            || ($request->attributes->get('agent_staff') instanceof AgentStaff);
        $userId = $actor?->id;
        // عزل نطاق agent_staff عن users لمنع تصادم المعرّفات في idempotency_keys.
        $endpoint = ($isAgentStaff ? 'agent_staff:' : '') . $request->method() . ' ' . $request->path();

        if ($sendMoney || $withdrawRequest || $wrongTransferSettlement || $request->routeIs('agent.counter.deposit')) {
            // Commit the response, financial movement and key together.
            try {
                return DB::transaction(function () use ($request, $next, $key, $userId, $endpoint) {
                    $response = $this->process($request, $next, $key, $userId, $endpoint);
                    if ($response->getStatusCode() >= 500) {
                        throw new HttpResponseException($response);
                    }
                    return $response;
                });
            } catch (HttpResponseException $error) {
                return $error->getResponse();
            }
        }

        return $this->process($request, $next, $key, $userId, $endpoint);
    }

    private function process(Request $request, Closure $next, string $key, ?int $userId, string $endpoint): Response
    {
        try {
            $body = $request->all();
            if ($request->routeIs('amial.wrong-transfer-claims.settle') && is_string($body['pin'] ?? null)) {
                $body['pin'] = hash_hmac('sha256', $body['pin'], (string) config('app.key'));
            }
            $check = $this->idempotency->begin(
                key: $key,
                userId: $userId,
                endpoint: $endpoint,
                requestBody: $body,
            );
        } catch (DuplicateTransactionException $e) {
            return new JsonResponse($e->toApiArray(), 409);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse(
                code: 'IDEMPOTENCY_KEY_INVALID',
                message: $e->getMessage(),
                status: 400,
            );
        }

        // حالات الـ replay
        if ($check['status'] === 'replay') {
            $body = $check['response'] ?? ['success' => true];
            return new JsonResponse($body, $check['http_status'] ?? 200, [
                'X-Idempotent-Replay' => '1',
                'X-Original-Transaction-Id' => $check['transaction_id'] ?? '',
            ]);
        }

        if ($check['status'] === 'in_progress') {
            return $this->errorResponse(
                code: 'IDEMPOTENCY_IN_PROGRESS',
                message: 'A request with this Idempotency-Key is still being processed. Try again shortly.',
                status: 409,
            );
        }

        if ($check['status'] === 'failed_previously') {
            return $this->errorResponse(
                code: 'IDEMPOTENCY_FAILED_PREVIOUSLY',
                message: 'This Idempotency-Key was used for a request that failed. Use a new key.',
                status: 409,
            );
        }

        // status === 'new' → نُكمل
        $response = $next($request);

        // بعد ما عاد الـ response، نسجل النتيجة لـ replay مستقبلي
        $status = $response->getStatusCode();
        $responseBody = $this->extractJsonBody($response);

        if ($status >= 200 && $status < 300) {
            // نجاح — نخزن للـ replay
            $transactionId = $responseBody['data']['transaction_id']
                ?? $responseBody['data']['order']['order_ulid']
                ?? $responseBody['result']['transaction_id']
                ?? $responseBody['result']['reference']
                ?? $responseBody['transaction_id']
                ?? null;
            $this->idempotency->complete(
                key: $key,
                userId: $userId,
                endpoint: $endpoint,
                httpStatus: $status,
                responseBody: $responseBody,
                transactionId: $transactionId,
            );
        } elseif ($status === 409 && ($responseBody['meta']['reason'] ?? null) === 'already_posted') {
            $this->idempotency->complete(
                $key, $userId, $endpoint, $status, $responseBody, $responseBody['meta']['original_transaction_id']
            );
        } else {
            // فشل (4xx/5xx) — نسجل failed، نطلب key جديد للمحاولة التالية
            $this->idempotency->fail(
                key: $key,
                userId: $userId,
                endpoint: $endpoint,
                httpStatus: $status,
                responseBody: $responseBody,
            );
        }

        return $response;
    }

    private function extractJsonBody(Response $response): array
    {
        if (!$response instanceof JsonResponse) {
            return ['raw' => $response->getContent()];
        }
        $data = $response->getData(true);
        return is_array($data) ? $data : ['data' => $data];
    }

    private function errorResponse(string $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'message' => $message,
            'code' => $code,
            'errors' => (object)[],
            'meta' => (object)[],
        ], $status);
    }
}
