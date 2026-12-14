<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\CustomerActionService;
use App\Services\CustomerCenterService;
use App\Services\PiiAccessAuditService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * AMIAL-CUSTOMER-CENTER-001 — مركز العملاء (الفصل ٠٢).
 *
 * تبويبٌ لكلّ نقطة نهاية — والوثيقة تشترط فتح الملفّ في ≤ ثانية. وتجميعُ
 * العشرة في ردٍّ واحد يجعل زمن الفتح مجموعَ أبطئها.
 */
class CustomerCenterController extends Controller
{
    /** كل تبويب يكشف بيانات مستقلة، فلا تكفي صلاحية فتح المركز وحدها. */
    private const TAB_PERMISSIONS = [
        'overview' => 'platform.customers.view',
        'wallets' => 'platform.customers.wallets.view',
        'transactions' => 'platform.transactions.view',
        'devices' => 'platform.customers.devices.view',
        'authentication' => 'platform.customers.security.view',
        'kyc' => 'platform.customers.kyc.view',
        'risk' => 'platform.aml.investigate',
        'support' => 'platform.tickets.view',
        'notifications' => 'platform.customers.notifications.view',
        'audit' => 'platform.audit.view',
    ];

    public function __construct(
        private readonly CustomerCenterService $center,
        private readonly CustomerActionService $actions,
    ) {
    }

    public function page(Request $request)
    {
        $actor = $request->user();
        $tabs = collect(self::TAB_PERMISSIONS)
            ->filter(fn (string $permission) => $actor->hasPlatformPermission($permission))
            ->keys()->values()->all();
        $actions = collect(CustomerActionService::ACTIONS)
            ->filter(fn (array $action) => $actor->hasPlatformPermission($action[1]))
            ->map(fn (array $action, string $code) => ['code' => $code, 'label' => $action[0]])
            ->values()->all();

        return view('admin-views.amial.customer.index', compact('tabs', 'actions'));
    }

    /**
     * سجل بحث مركز العملاء (customer-only) بمفاتيح موجودة ومثبتة فقط:
     * هاتف، رقم حساب، معرّف محفظة، اسم، بريد، هوية (لصاحب صلاحية PII)،
     * أو مرجع عملية. أرقام التاجر/الوكيل وQR ليست مفاتيح لهذا المركز؛
     * نسبتها إليه كانت ادعاءً لا يسنده مسار أو نموذج.
     */
    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        if (mb_strlen($q) < 2) {
            return $this->ok(['items' => []]);
        }

        // البحث نفسه يُسجَّل — تشترطه الوثيقة: «يسجل النظام تلقائياً جميع
        // عمليات البحث». وبحثُ موظّفٍ عن أسماء لا علاقة لها بعمله أوّل ما
        // يظهر في مراجعة الأمن الداخليّ.
        app(PiiAccessAuditService::class)->logAccess(
            actorUserId: (int) $request->user()->id,
            subjectType: 'search',
            subjectId: 0,
            fieldName: 'customer_search',
            accessType: 'search',
            // لا يصبح سجل الحماية نسخةً أخرى من رقم الهاتف أو الهوية.
            accessReason: $this->safeSearchAuditReason($q),
        );

        $users = $this->searchCustomers($q, $request->user());

        return $this->ok([
            'items' => $users->map(fn (User $u) => [
                'id' => (int) $u->id,
                'name' => trim((string) ($u->f_name . ' ' . $u->l_name)) ?: '—',
                'phone' => $request->user()->hasPlatformPermission('platform.customers.pii.reveal')
                    ? (string) $u->phone : $this->maskPhone($u->phone),
                'type' => (int) $u->type,
                'is_frozen' => (int) ($u->is_temp_blocked ?? 0) === 1,
                // 2 = مرفوض و3 = لم يقدّم؛ كلاهما ليس توثيقاً.
                'is_kyc_verified' => $request->user()->hasPlatformPermission('platform.customers.kyc.view')
                    ? (int) ($u->is_kyc_verified ?? 0) === 1 : null,
            ])->all(),
        ]);
    }

    private function maskPhone(?string $phone): string
    {
        $value = trim((string) $phone);
        if ($value === '') return '—';
        return mb_substr($value, 0, 3) . '••••' . mb_substr($value, -2);
    }

    /** @return \Illuminate\Support\Collection<int,User> */
    private function searchCustomers(string $query, User $actor)
    {
        $columns = ['id', 'f_name', 'l_name', 'phone', 'type', 'is_temp_blocked', 'is_kyc_verified'];
        $digits = preg_replace('/\D+/', '', $query);
        $base = fn () => User::query()->where('type', CUSTOMER_TYPE);

        // المعرّفات الفريدة تُفحَص exact أولاً؛ لا نوسّعها إلى LIKE بطيء
        // أو قد يخلط حسابين متشابهين.
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'account_number')) {
            $found = $base()->where('account_number', $query)->get($columns);
            if ($found->isNotEmpty()) return $found;
        }

        if ($actor->hasPlatformPermission('platform.customers.pii.reveal')
            && \Illuminate\Support\Facades\Schema::hasColumn('users', 'national_id_blind_index')) {
            $found = $base()->whereNationalId($query)->get($columns);
            if ($found->isNotEmpty()) return $found;
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('e_money') && ctype_digit((string) $digits)) {
            $ownerId = DB::table('e_money')->where('id', (int) $digits)->value('user_id');
            if ($ownerId) {
                $found = $base()->whereKey($ownerId)->get($columns);
                if ($found->isNotEmpty()) return $found;
            }
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('transactions')) {
            $transaction = DB::table('transactions')->where('transaction_id', $query)
                ->first(['user_id', 'from_user_id', 'to_user_id']);
            if ($transaction) {
                $customerIds = collect([
                    $transaction->user_id ?? null,
                    $transaction->from_user_id ?? null,
                    $transaction->to_user_id ?? null,
                ])->filter()->unique()->values();

                if ($customerIds->isNotEmpty()) {
                    $found = $base()->whereIn('id', $customerIds)->get($columns);
                    if ($found->isNotEmpty()) return $found;
                }
            }
        }

        return $base()->where(function ($w) use ($query, $digits) {
            $w->where('f_name', 'like', "%{$query}%")
                ->orWhere('l_name', 'like', "%{$query}%")
                ->orWhere('email', 'like', "%{$query}%");

            if ($digits !== '') {
                // يحفظ البحث بالصيَغ المحلية و+967 دون أن نفترض أن كل رقم
                // هو phone كامل أو أن name search يحتاج مسح جدول كامل.
                $w->orWhere('phone', 'like', "%{$digits}%")->orWhere('id', (int) $digits);
            }
        })->limit(25)->get($columns);
    }

    /**
     * مؤشرات مجمّعة لمالك المنصة؛ لا نعيد بيانات تعريفية عن العملاء.
     * المسار محروس بصلاحية التدقيق إضافةً إلى صلاحية فتح مركز العملاء.
     */
    public function dashboard(Request $request): JsonResponse
    {
        if (!$request->user()->hasPlatformPermission('platform.audit.view')) {
            return $this->error('لا تملك صلاحية عرض مؤشرات قاعدة العملاء', 403);
        }

        return $this->ok($this->center->ownerDashboard());
    }

    public function tab(Request $request, int $id, string $tab): JsonResponse
    {
        $permission = self::TAB_PERMISSIONS[$tab] ?? null;
        if ($permission === null) {
            return $this->error('تبويب غير معروف', 404);
        }
        if (!$request->user()->hasPlatformPermission($permission)) {
            return $this->error('لا تملك صلاحية هذا التبويب', 403);
        }

        $customer = User::where('type', CUSTOMER_TYPE)->find($id);
        if (!$customer) {
            return $this->error('العميل غير موجود', 404);
        }

        $actorId = (int) $request->user()->id;
        $filters = [];

        if ($tab === 'transactions') {
            $filters = $request->validate([
                'type' => ['nullable', 'string', 'max:64'],
                'from' => ['nullable', 'date_format:Y-m-d'],
                'to' => ['nullable', 'date_format:Y-m-d'],
                'cursor' => ['nullable', 'integer', 'min:1'],
                'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            ]);

            if (!empty($filters['from']) && !empty($filters['to']) && $filters['to'] < $filters['from']) {
                return $this->error('تاريخ البداية يجب ألا يتجاوز تاريخ النهاية', 422);
            }
        }

        $data = match ($tab) {
            'overview' => $this->center->overview($customer, $actorId),
            'wallets' => $this->center->wallets($customer, $actorId),
            'transactions' => $this->center->transactions($customer, $actorId, $filters),
            'devices' => $this->center->devices($customer, $actorId),
            'authentication' => $this->center->authentication($customer, $actorId),
            'kyc' => $this->center->kyc($customer, $actorId),
            'risk' => $this->center->risk($customer, $actorId),
            'support' => $this->center->support($customer, $actorId),
            'notifications' => $this->center->notifications($customer, $actorId),
            'audit' => $this->center->audit($customer, $actorId),
            default => null,
        };

        if ($data === null) {
            return $this->error('تبويب غير معروف', 404);
        }

        return $this->ok($data);
    }

    /**
     * AMIAL-CUSTOMER-CENTER-OPS-001 — الطوابير العامة داخل مركز العملاء.
     *
     * لا ننسخ منطق KYC أو التحديثات أو مراقبة الأنظمة إلى Controller جديد؛
     * نقرأ الخدمات الأصلية نفسها ثم نعرضها في تبويبات تشغيلية داخل المركز.
     */
    public function operationsKyc(Request $request): JsonResponse
    {
        /** @var \App\Services\KycDocumentService $kyc */
        $kyc = app(\App\Services\KycDocumentService::class);
        $reveal = $request->user()->hasPlatformPermission('platform.customers.pii.reveal');

        $safe = function (array $row) use ($reveal): array {
            if (!$reveal && array_key_exists('customer_phone', $row)) {
                $row['customer_phone'] = $this->maskPhone((string) $row['customer_phone']);
            }

            return $row;
        };

        $pendingRows = $kyc->pendingQueue();
        $activationRows = $kyc->activationQueue();
        $this->auditPiiQueue($request, $pendingRows, 'customer_center_kyc_pending', 'عرض طابور وثائق الهوية');
        $this->auditPiiQueue($request, $activationRows, 'customer_center_kyc_activation', 'عرض طابور تفعيل الهوية');

        $data = [
            'pending' => array_map($safe, $pendingRows),
            'activation' => array_map($safe, $activationRows),
            'restricted_pending' => [],
            'restricted_activation' => [],
            'restricted_visible' => false,
        ];

        if ($kyc instanceof \App\Services\Kyc\GuardedKycDocumentService
            && $request->user()->hasPlatformPermission('platform.customers.kyc.restricted.view')) {
            $restrictedPendingRows = $kyc->restrictedPendingQueue($request->user());
            $restrictedActivationRows = $kyc->restrictedActivationQueue($request->user());
            $this->auditPiiQueue($request, $restrictedPendingRows, 'customer_center_kyc_restricted_pending', 'عرض طابور الهوية المقيد');
            $this->auditPiiQueue($request, $restrictedActivationRows, 'customer_center_kyc_restricted_activation', 'عرض طابور التفعيل المقيد');
            $data['restricted_pending'] = array_map($safe, $restrictedPendingRows);
            $data['restricted_activation'] = array_map($safe, $restrictedActivationRows);
            $data['restricted_visible'] = true;
        }

        return $this->ok($data);
    }

    public function operationsChanges(Request $request): JsonResponse
    {
        $reveal = $request->user()->hasPlatformPermission('platform.customers.pii.reveal');
        $rows = app(\App\Services\Kyc\ProfileChangeRequestService::class)
            ->pendingQueueForReviewer($request->user());
        $this->auditPiiQueue($request, $rows, 'customer_center_profile_changes', 'عرض طلبات تحديث بيانات العميل');

        $items = collect($rows)->map(function (array $row) use ($reveal): array {
            return [
                'id' => (int) $row['id'],
                'user_id' => (int) $row['user_id'],
                'field' => (string) $row['field'],
                'reason' => (string) ($row['reason'] ?? ''),
                'supporting_document_id' => $row['supporting_document_id']
                    ? (int) $row['supporting_document_id'] : null,
                'created_at' => (string) $row['created_at'],
                'customer_name' => trim((string) (($row['f_name'] ?? '') . ' ' . ($row['l_name'] ?? ''))) ?: '—',
                'customer_phone' => $reveal
                    ? (string) ($row['phone'] ?? '—')
                    : $this->maskPhone((string) ($row['phone'] ?? '')),
            ];
        })->all();

        return $this->ok(['items' => $items]);
    }

    public function operationsSystems(Request $request): JsonResponse
    {
        return $this->ok(
            app(\App\Services\Admin\CustomerSystemsCenterService::class)->snapshot()
        );
    }

    public function act(Request $request, int $id): JsonResponse
    {
        $customer = User::where('type', CUSTOMER_TYPE)->find($id);
        if (!$customer) {
            return $this->error('العميل غير موجود', 404);
        }

        try {
            $out = $this->actions->run(
                $customer,
                $request->user(),
                (string) $request->input('action'),
                (string) $request->input('reason', ''),
                (array) $request->input('payload', []),
            );
        } catch (DomainException $e) {
            return $this->error($e->getMessage(), 422);
        }

        return $this->ok($out, $out['message']);
    }

    private function auditPiiQueue(Request $request, array $rows, string $fieldName, string $reason): void
    {
        app(\App\Services\PiiAccessAuditService::class)->logBatchAccess(
            actorUserId: (int) $request->user()->id,
            subjectType: 'user',
            subjectIds: array_column($rows, 'user_id'),
            fieldName: $fieldName,
            accessType: 'view',
            accessReason: $reason,
            requireRecorded: true,
        );
    }

    private function ok(array $meta, string $message = 'OK'): JsonResponse
    {
        return new JsonResponse([
            'success' => true, 'code' => 'OK', 'message' => $message,
            'errors' => (object) [], 'meta' => $meta,
        ]);
    }

    private function error(string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'success' => false, 'code' => 'ERROR', 'message' => $message,
            'errors' => (object) [], 'meta' => (object) [],
        ], $status);
    }

    private function safeSearchAuditReason(string $query): string
    {
        $normalized = mb_strtolower(trim($query));
        $kind = filter_var($normalized, FILTER_VALIDATE_EMAIL)
            ? 'email'
            : (preg_match('/^[+()\\s\\-\\d]{7,}$/u', $normalized) ? 'phone_or_identifier' : 'name_or_reference');

        return sprintf(
            'بحث في مركز العملاء: %s [fingerprint:%s]',
            $kind,
            substr(hash('sha256', $normalized), 0, 16),
        );
    }
}
