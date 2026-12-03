<?php

namespace App\Http\Controllers\Api\V1\Amial;

use App\Http\Controllers\Controller;
use App\Models\AgentProfile;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\CustomerWithdrawService;
use App\Services\TransactionPinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * AMIAL-CUSTOMER-WITHDRAW-001 — السحب المبدوء من العميل.
 *
 *   POST /api/v1/amial/withdraw/request        (العميل ينشئ)
 *   GET  /api/v1/amial/withdraw/mine           (العميل يرى عملياته المعلّقة)
 *   POST /api/v1/amial/withdraw/{id}/cancel    (العميل يلغي)
 *   POST /api/v1/amial/agent/withdraw/lookup   (الوكيل يستعلم برقم العملية)
 *   POST /api/v1/amial/agent/withdraw/execute  (الوكيل ينفّذ)
 */
class CustomerWithdrawController extends Controller
{
    public function __construct(
        private readonly CustomerWithdrawService $service,
        private readonly TransactionPinService $pinService,
    ) {}

    // ---- جهة العميل ----

    public function request(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'amount' => 'required|numeric|min:0.01',
            'pin' => 'sometimes|nullable|string|digits_between:4,6',
        ]);
        if ($v->fails()) return $this->validationError($v);

        $user = $request->user();
        if ((int) $user->type === MERCHANT_TYPE) {
            return $this->error('WITHDRAW_REQUEST_FAILED', 'حساب التاجر يسحب من «سحب نقدي عبر وكيل» في لوحة التاجر.', 422);
        }

        // AMIAL-WITHDRAW-PIN-BOUND-001: كل حساب عميل مفعَّل يملك transaction_pin
        // يجب أن يثبت رمزه داخل طلب السحب نفسه، فلا يُنشأ op_code قابل للصرف بجلسة مسروقة.
        if (!empty($user->transaction_pin) || $request->filled('pin')) {
            if ($user->pin_locked_until !== null && $user->pin_locked_until->isFuture()) {
                $mins = max(1, (int) ceil(now()->diffInMinutes($user->pin_locked_until, false)));
                return new JsonResponse([
                    'success' => false,
                    'code' => 'PIN_LOCKED',
                    'message' => "رمز المعاملات مقفل مؤقتاً بعد محاولات خاطئة — حاول بعد {$mins} دقيقة",
                    'errors' => (object) [],
                    'meta' => ['retry_after_minutes' => $mins],
                ], 429);
            }
            $pin = (string) $request->input('pin', '');
            if ($pin === '') {
                return $this->error('PIN_REQUIRED', 'أدخل رمز المعاملات (PIN) لتأكيد طلب السحب', 422);
            }
            if (!$this->pinService->verify($user, $pin)) {
                $fresh = $user->fresh();
                if ($fresh && $fresh->pin_locked_until !== null && $fresh->pin_locked_until->isFuture()) {
                    $mins = max(1, (int) ceil(now()->diffInMinutes($fresh->pin_locked_until, false)));
                    return new JsonResponse([
                        'success' => false,
                        'code' => 'PIN_LOCKED',
                        'message' => "تم قفل رمز المعاملات مؤقتاً لحماية حسابك — حاول بعد {$mins} دقيقة",
                        'errors' => (object) [],
                        'meta' => ['retry_after_minutes' => $mins],
                    ], 429);
                }
                return $this->error('PIN_INVALID', 'رمز PIN غير صحيح', 403);
            }
        }

        try {
            $req = $this->service->request($user, (string)$request->input('amount'));
        } catch (\App\Exceptions\InsufficientBalanceException $e) {
            return new JsonResponse($e->toApiArray(), 402);
        } catch (\App\Exceptions\AmlBlockedException $e) {
            return new JsonResponse($e->toApiArray(), 403);
        } catch (\App\Exceptions\AmlHeldException $e) {
            return new JsonResponse($e->toApiArray(), 202);
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            if ($e instanceof \PDOException) {
                // Database exceptions can include SQL bindings containing private data.
                return $this->error('WITHDRAW_UNAVAILABLE', 'تعذرت معالجة العملية الآن', 503);
            }
            return $this->error('WITHDRAW_REQUEST_FAILED', $e->getMessage(), 422);
        }

        return $this->ok([
            'op_code' => $req->op_code,
            'amount' => (string)$req->amount,
            'fee' => (string)$req->fee,
            'total_debit' => (string)$req->total_debit,
            'status' => $req->status,
            'expires_at' => $req->expires_at->toIso8601String(),
            'request_id' => $req->id,
        ], 'WITHDRAW_PENDING', 'تم إنشاء طلب السحب. أعطِ الوكيل رقم العملية.');
    }

    public function mine(Request $request): JsonResponse
    {
        // AMIAL-WD-HISTORY-001: ?status=all|pending|completed|cancelled|expired
        // (الافتراضي pending — كما تتوقّع شاشة الطلب المعلّق)
        $status = (string) $request->query('status', 'pending');
        $allowed = ['pending', 'completed', 'cancelled', 'expired'];

        $q = WithdrawalRequest::where('customer_user_id', $request->user()->id)
            ->orderByDesc('id');
        if ($status !== 'all') {
            $q->whereIn('status', in_array($status, $allowed, true) ? [$status] : ['pending']);
        }

        $list = $q->limit(100)->get([
            'id', 'op_code', 'amount', 'fee', 'total_debit', 'status',
            'expires_at', 'created_at', 'updated_at',
        ]);

        return $this->ok(['requests' => $list]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        try {
            $req = $this->service->cancel($request->user(), $id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return $this->error('NOT_FOUND', 'العملية غير موجودة', 404);
        } catch (\RuntimeException $e) {
            if ($e instanceof \PDOException) {
                // Database exceptions can include SQL bindings containing private data.
                return $this->error('WITHDRAW_UNAVAILABLE', 'تعذرت معالجة العملية الآن', 503);
            }
            return $this->error('CANCEL_FAILED', $e->getMessage(), 422);
        }
        return $this->ok(['status' => $req->status], 'WITHDRAW_CANCELLED', 'تم إلغاء العملية وفكّ الحجز');
    }

    // ---- جهة الوكيل ----

    /** استعلام برقم العملية + معرّف العميل → يعرض بطاقة العميل للتأكيد (بلا الرصيد). */
    public function lookup(Request $request): JsonResponse
    {
        if (!$this->isAgent($request->user())) {
            return $this->error('NOT_AN_AGENT', 'متاح للوكلاء فقط', 403);
        }
        $v = Validator::make($request->all(), [
            'op_code' => 'required|string|max:16',
        ]);
        if ($v->fails()) return $this->validationError($v);

        $req = WithdrawalRequest::where('op_code', $request->input('op_code'))->first();
        if (!$req || $req->status !== 'pending') {
            return $this->error('OP_NOT_FOUND', 'رقم العملية غير صحيح أو غير معلّق', 404);
        }
        if ($req->expires_at->isPast()) {
            return $this->error('OP_EXPIRED', 'انتهت صلاحية العملية', 422);
        }

        $customer = User::find($req->customer_user_id);
        $isMerchant = $req->requester_type === 'merchant';
        return $this->ok([
            'amount' => (string)$req->amount,            // المبلغ المطلوب فقط (لا الرصيد)
            // AMIAL-MERCHANT-CASHOUT-001 — الوكيل يعرف أنه يصرف لتاجر، وأن التحقق إلزامي.
            'requester_type' => $req->requester_type,
            'identity_required' => $isMerchant,
            'customer' => [
                'store_name' => $isMerchant ? \App\Models\Merchant::where('user_id', $customer->id)->value('store_name') : null,
                'name' => trim(($customer->f_name ?? '') . ' ' . ($customer->l_name ?? '')),
                'phone' => $customer->phone,
                'account_number' => $customer->account_number,
            ],
            'expires_at' => $req->expires_at->toIso8601String(),
        ], 'OP_OK', 'بيانات العملية');
    }

    public function execute(Request $request): JsonResponse
    {
        if (!$this->isAgent($request->user())) {
            return $this->error('NOT_AN_AGENT', 'متاح للوكلاء فقط', 403);
        }
        $v = Validator::make($request->all(), [
            'op_code' => 'required|string|max:16',
            // AMIAL-WITHDRAW-FIX: المُصرّح الفعلي هو رقم العملية (أنشأه العميل على
            // جهازه، صالح ٤٥ دقيقة، والمبلغ محجوز سلفاً). تأكيد الهوية اختياري —
            // إن أُدخل يُطابَق بعد توحيد صيغة الهاتف، وإلا يُنفَّذ بالرمز وحده.
            'identifier' => 'nullable|string|max:32',
        ]);
        if ($v->fails()) return $this->validationError($v);

        try {
            $result = $this->service->execute(
                $request->user(),
                $request->input('op_code'),
                (string) $request->input('identifier', ''),
            );
        } catch (\RuntimeException $e) {
            if ($e instanceof \PDOException) {
                // Database exceptions can include SQL bindings containing private data.
                return $this->error('WITHDRAW_UNAVAILABLE', 'تعذرت معالجة العملية الآن', 503);
            }
            return $this->error('WITHDRAW_EXECUTE_FAILED', $e->getMessage(), 422);
        }

        $req = $result['request'];
        return $this->ok([
            'transaction_id' => $result['transaction_id'],
            'amount' => (string)$req->amount,
            'status' => $req->status,
        ], 'WITHDRAW_COMPLETED', 'تم السحب بنجاح');
    }

    // ---- helpers ----

    private function isAgent(?User $user): bool
    {
        return $user !== null
            && ((int)$user->type === 1 || AgentProfile::where('user_id', $user->id)->exists());
    }

    private function ok(array $meta, string $code = 'OK', string $message = 'OK', int $status = 200): JsonResponse
    {
        return new JsonResponse(['success' => true, 'code' => $code, 'message' => $message, 'errors' => (object)[], 'meta' => $meta], $status);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse(['success' => false, 'code' => $code, 'message' => $message, 'errors' => (object)[], 'meta' => (object)[]], $status);
    }

    private function validationError($v): JsonResponse
    {
        return new JsonResponse(['success' => false, 'code' => 'VALIDATION_FAILED', 'message' => 'بيانات غير صحيحة', 'errors' => $v->errors(), 'meta' => (object)[]], 422);
    }
}
