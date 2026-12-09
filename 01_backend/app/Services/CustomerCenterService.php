<?php

namespace App\Services;

use App\Models\Aml\AmlFlaggedTransaction;
use App\Models\Aml\AmlInvestigation;
use App\Models\Aml\AmlUserRiskProfile;
use App\Models\AmialNotification;
use App\Models\EMoney;
use App\Models\KycDocument;
use App\Models\PaymentRequest;
use App\Models\RegistrationDossier;
use App\Models\User;
use App\Services\Kyc\KycAccountStatusService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-CUSTOMER-CENTER-001 — مركز العملاء (الفصل ٠٢).
 *
 * **ما تشترطه الوثيقة حرفياً:** «يجب أن يستطيع موظف خدمة العملاء إدارة
 * العميل **بالكامل من شاشة واحدة** دون الحاجة للانتقال بين أكثر من لوحة».
 *
 * وكان العميل موزَّعاً على ثلاث شاشات: «مركز العملاء» (قائمة وإنشاء)،
 * و«مركز الدعم» (ملفّ ٣٦٠)، و«كشف المعاملات». فموظّفٌ على الهاتف مع عميل
 * يقفز بينها ويفقد سياقه في كلّ قفزة.
 *
 * ══════════════════════════════════════════════════════════════
 * **ولماذا كلّ تبويبٍ نقطةُ نهايةٍ مستقلّة:**
 *
 * الوثيقة تشترط فتح الملفّ في **≤ ثانية واحدة**. وتجميعُ التبويبات العشرة
 * في ردٍّ واحد يجعل زمن الفتح مجموعَ أبطئها — وأبطؤها «العمليات» و«التدقيق»
 * وهما ما يُفتح أقلّ.
 *
 * فتُحمَّل «النظرة العامة» وحدها عند الفتح، ويُحمَّل كلّ تبويبٍ عند الضغط
 * عليه. والنتيجة أنّ الشرط يتحقّق لا بتحسينِ استعلامٍ بل بعدم تنفيذه أصلاً
 * حتى يُطلب.
 * ══════════════════════════════════════════════════════════════
 */
class CustomerCenterService
{
    public function __construct(
        private readonly CustomerStatusResolver $status,
        private readonly PiiAccessAuditService $pii,
        private readonly LedgerReportService $ledgerReports,
        private readonly KycDocumentService $kycDocuments,
        private readonly KycAccountStatusService $kycStatus,
    ) {
    }

    /**
     * ملخص قاعدة العملاء لمالك المنصة.
     *
     * لا يعيد أسماءً أو هواتف أو معرّفات شخصية؛ مؤشرات مجمّعة فقط.
     * نتحقق من الأعمدة الاختيارية قبل استعمالها حتى لا تسقط الصفحة في
     * بيئات الترحيل المرحلية أو قواعد البيانات القديمة.
     */
    public function ownerDashboard(): array
    {
        $customers = User::query()->where('type', CUSTOMER_TYPE);
        $hasFrozenColumn = Schema::hasColumn('users', 'is_temp_blocked');
        $hasKycColumn = Schema::hasColumn('users', 'is_kyc_verified');
        $aggregate = (clone $customers)->selectRaw('COUNT(*) as total_customers');

        if ($hasFrozenColumn) {
            $aggregate->selectRaw('SUM(CASE WHEN is_temp_blocked = 1 THEN 1 ELSE 0 END) as frozen_customers');
        }

        if ($hasKycColumn) {
            $aggregate->selectRaw('SUM(CASE WHEN is_kyc_verified = 1 THEN 1 ELSE 0 END) as kyc_verified_customers');
        }

        $counts = $aggregate->first();
        $newSince = now()->subDays(30);
        $newCustomers = (clone $customers)->where('created_at', '>=', $newSince)->count();

        $trendStart = now()->startOfDay()->subDays(6);
        $trendRows = (clone $customers)
            ->where('created_at', '>=', $trendStart)
            ->selectRaw('DATE(created_at) as registration_day, COUNT(*) as total')
            ->groupBy(DB::raw('DATE(created_at)'))
            ->get()
            ->keyBy('registration_day');

        $trend = collect(range(6, 0))->map(function (int $daysAgo) use ($trendRows): array {
            $date = now()->startOfDay()->subDays($daysAgo);
            $key = $date->toDateString();

            return [
                'date' => $key,
                'label' => $date->format('d/m'),
                'registrations' => (int) ($trendRows->get($key)->total ?? 0),
            ];
        })->values()->all();

        $zones = [];
        if (Schema::hasColumn('users', 'zone_code')) {
            $zones = (clone $customers)
                ->select('zone_code')
                ->selectRaw('COUNT(*) as total')
                ->groupBy('zone_code')
                ->orderByDesc('total')
                ->limit(8)
                ->get()
                ->map(fn ($row): array => [
                    'zone_code' => trim((string) $row->zone_code) !== ''
                        ? (string) $row->zone_code : 'غير محدد',
                    'total' => (int) $row->total,
                ])->all();
        }

        return [
            'total_customers' => (int) ($counts->total_customers ?? 0),
            'frozen_customers' => $hasFrozenColumn
                ? (int) ($counts->frozen_customers ?? 0) : null,
            'kyc_verified_customers' => $hasKycColumn
                ? (int) ($counts->kyc_verified_customers ?? 0) : null,
            'new_customers_30_days' => (int) $newCustomers,
            'registration_trend' => $trend,
            'zones' => $zones,
            'as_of' => now()->toIso8601String(),
        ];
    }

    /**
     * كلّ فتحٍ لتبويبٍ يُسجَّل — والوثيقة تشترط ذلك صراحةً:
     * «يسجل النظام تلقائياً: جميع عمليات البحث، فتح صفحة العميل، تنفيذ أي
     * إجراء».
     *
     * ويُسجَّل **لكلّ تبويب** لا لفتح الصفحة وحده: من يفتح «المخاطر» أو
     * «الهوية» يطّلع على بياناتٍ أشدّ حساسيةً ممّن يقرأ الرصيد، وتسجيلٌ
     * واحد عند الدخول يُسوّي بينهما.
     */
    private function logAccess(int $actorId, int $customerId, string $tab, ?string $reason = null): void
    {
        $this->pii->logAccess(
            actorUserId: $actorId,
            subjectType: 'user',
            subjectId: $customerId,
            fieldName: 'customer_center:' . $tab,
            accessType: 'view',
            accessReason: $reason ?: 'فتح تبويب ' . $tab . ' في مركز العملاء',
        );
    }

    /** صلاحية كشف مستقلة: فتح الملف لا يعني تلقائياً كشف كل PII فيه. */
    private function canRevealPii(int $actorId): bool
    {
        return User::find($actorId)?->hasPlatformPermission('platform.customers.pii.reveal') ?? false;
    }

    private function maskPhone(?string $phone): string
    {
        $value = trim((string) $phone);
        if ($value === '') return '—';
        return mb_substr($value, 0, 3) . '••••' . mb_substr($value, -2);
    }

    private function maskEmail(?string $email): string
    {
        $value = trim((string) $email);
        if ($value === '' || !str_contains($value, '@')) return $value ?: '—';
        [$local, $domain] = explode('@', $value, 2);
        return mb_substr($local, 0, 1) . '•••@' . $domain;
    }

    private function maskIp(?string $ip): string
    {
        $value = trim((string) $ip);
        if ($value === '' || $value === '—') return '—';
        if (str_contains($value, ':')) return '••••:••••';
        $parts = explode('.', $value);
        return count($parts) === 4 ? $parts[0] . '.' . $parts[1] . '.••.••' : '••••';
    }

    // ── التبويب ١: نظرة عامة ────────────────────────────────────────────

    public function overview(User $customer, int $actorId): array
    {
        $this->logAccess($actorId, $customer->id, 'overview');

        $actor = User::find($actorId);
        $revealPii = $actor?->hasPlatformPermission('platform.customers.pii.reveal') ?? false;
        $canViewWallets = $actor?->hasPlatformPermission('platform.customers.wallets.view') ?? false;
        $canViewKyc = $actor?->hasPlatformPermission('platform.customers.kyc.view') ?? false;
        $canViewRisk = $actor?->hasPlatformPermission('platform.aml.investigate') ?? false;
        $canViewDevices = $actor?->hasPlatformPermission('platform.customers.devices.view') ?? false;
        $canViewSecurity = $actor?->hasPlatformPermission('platform.customers.security.view') ?? false;
        $canViewSupport = $actor?->hasPlatformPermission('platform.tickets.view') ?? false;

        $wallet = $canViewWallets ? EMoney::where('user_id', $customer->id)->first() : null;
        $financialTruth = $canViewWallets
            ? $this->ledgerReports->walletTruth((int) $customer->id)
            : ['state' => 'restricted', 'reason' => 'يتطلب عرض البيانات المالية صلاحية المحافظ'];
        $status = $this->status->resolve($customer);
        $internalStatus = (string) ($status['status'] ?? 'ACTIVE');
        $visibleReasons = [];
        $hiddenReason = false;

        foreach (($status['reasons'] ?? []) as $reason) {
            $reason = (string) $reason;
            $riskReason = str_contains($reason, 'عقوبات')
                || str_contains($reason, 'القائمة السوداء')
                || str_contains($reason, 'مكافحة غسل الأموال');
            $kycReason = str_contains($reason, 'هوي')
                || str_contains($reason, 'مستند');

            if ((!$canViewRisk && $riskReason) || (!$canViewKyc && $kycReason)) {
                $hiddenReason = true;
                continue;
            }

            $visibleReasons[] = $reason;
        }

        // لا نرسل رموز BLACKLISTED/UNDER_REVIEW أو KYC_PENDING/REJECTED
        // إلى موظف لا يملك صلاحية المجال؛ لكن نُبقي حالة دورة الحساب منفصلة
        // حتى لا تختفي قيود الإغلاق أو الوفاة أو الإيقاف من واجهة الإجراءات.
        $hiddenPrimaryRisk = !$canViewRisk
            && in_array($internalStatus, ['BLACKLISTED', 'UNDER_REVIEW'], true);
        $hiddenPrimaryKyc = !$canViewKyc
            && in_array($internalStatus, ['KYC_PENDING', 'KYC_REJECTED'], true);
        if ($hiddenPrimaryRisk || $hiddenPrimaryKyc) {
            $status['status'] = 'REQUIRES_REVIEW';
            $status['label'] = 'يتطلب مراجعة إدارية';
            $status['severity'] = 'warning';
        }

        if ($hiddenReason) {
            $visibleReasons[] = 'توجد قيود إضافية لا تتيح صلاحيتك عرض تفاصيلها';
        }
        $status['reasons'] = $visibleReasons;
        $status['lifecycle_state'] = strtoupper((string) ($customer->lifecycle_state ?? 'active'));
        $status['is_frozen'] = (int) ($customer->is_temp_blocked ?? 0) === 1;

        $risk = $canViewRisk ? AmlUserRiskProfile::find($customer->id) : null;

        $kyc = $canViewKyc
            ? array_merge($this->kycReconciliation($customer), [
                'status' => 'available',
                'sanction_status' => $this->sanctionStatus($customer),
            ])
            : [
                'status' => 'restricted',
                'reconciliation' => [
                    'state' => 'restricted',
                    'severity' => 'secondary',
                    'label' => 'بيانات الهوية محجوبة',
                    'description' => 'تتطلب تفاصيل التوثيق صلاحية الامتثال.',
                ],
            ];

        $notesVisible = $actor?->hasPlatformPermission('platform.customers.notes.create') ?? false;

        $operationalBalance = $canViewWallets
            ? ($financialTruth['operational_balance'] ?? $wallet?->current_balance)
            : null;
        $heldBalance = $canViewWallets && $wallet
            ? (string) ($wallet->held_balance ?? '0')
            : null;
        $pendingBalance = $canViewWallets && $wallet
            ? (string) ($wallet->pending_balance ?? '0')
            : null;
        // FinancialGuardService::hold() ينقل المبلغ من current_balance
        // إلى held_balance، ومسار السحب ينقله إلى pending_balance؛ لذلك
        // current_balance هو المتاح فعلاً. طرح held/pending هنا يخصم الحجز مرتين.
        $availableBalance = $operationalBalance !== null
            ? (string) $operationalBalance
            : null;

        $countIfAvailable = static function (bool $allowed, string $table, callable $query): ?int {
            if (!$allowed || !Schema::hasTable($table)) {
                return null;
            }

            return (int) $query();
        };

        return [
            'profile' => [
                'id' => (int) $customer->id,
                'name' => $canViewKyc
                    ? (trim((string) ($customer->verified_legal_name
                        ?: $customer->declared_legal_name
                        ?: trim((string) ($customer->f_name . ' ' . $customer->l_name)))) ?: '—')
                    : (trim((string) ($customer->f_name . ' ' . $customer->l_name)) ?: '—'),
                'declared_legal_name' => $canViewKyc ? (string) ($customer->declared_legal_name ?? '') : '',
                'verified_legal_name' => $canViewKyc ? (string) ($customer->verified_legal_name ?? '') : '',
                'legal_name_status' => $canViewKyc ? (string) ($customer->legal_name_status ?? 'legacy') : 'restricted',
                'legal_name_status_label' => $canViewKyc
                    ? match ((string) ($customer->legal_name_status ?? 'legacy')) {
                        'declared' => 'مصرّح به — غير موثق',
                        'legacy_declared' => 'اسم تاريخي — يحتاج تحقق',
                        'residence_matched' => 'مطابق لإثبات السكن',
                        'identity_verified' => 'موثق بالهوية',
                        'declared_changed' => 'تغيّر — يحتاج مطابقة جديدة',
                        'change_pending_reverification' => 'تغيّر — إعادة التوثيق مطلوبة',
                        default => 'حالة الاسم غير محسومة',
                    }
                    : 'حالة الاسم القانوني محجوبة بصلاحية الامتثال',
                'phone' => $revealPii ? (string) $customer->phone : $this->maskPhone($customer->phone),
                'email' => $revealPii ? (string) ($customer->email ?? '—') : $this->maskEmail($customer->email),
                'type' => $this->typeLabel((int) $customer->type),
                'zone_code' => in_array(strtoupper((string) ($customer->zone_code ?? '')), ['', 'UNKNOWN', 'NULL'], true)
                    ? 'غير مسند' : (string) $customer->zone_code,
                'registered_at' => $customer->created_at?->toIso8601String(),
                'last_active_at' => $customer->last_active_at?->toIso8601String(),
            ],
            'status' => $status,
            'wallet' => $canViewWallets ? [
                'status' => 'available',
                'current_balance' => $operationalBalance === null ? null : (string) $operationalBalance,
                'held_balance' => $heldBalance,
                'pending_balance' => $pendingBalance,
                'available_balance' => $availableBalance,
            ] : ['status' => 'restricted'],
            'kyc' => $kyc,
            'risk' => $canViewRisk
                ? $this->riskSummary($risk)
                : ['state' => 'restricted', 'score' => null, 'level' => 'restricted'],
            'limits' => $canViewWallets
                ? $this->limits($customer)
                : ['state' => 'restricted', 'source' => 'صلاحية مالية مطلوبة', 'has_override' => false],
            'financial_truth' => $financialTruth,
            'notes' => $notesVisible ? $this->notes($customer) : [],
            'notes_status' => $notesVisible ? 'available' : 'restricted',
            'counters' => [
                'open_tickets' => $countIfAvailable($canViewSupport, 'support_tickets', fn () => DB::table('support_tickets')
                    ->where('user_id', $customer->id)
                    ->whereIn('status', ['open', 'investigating', 'waiting_customer'])->count()),
                'open_investigations' => $countIfAvailable($canViewRisk, 'aml_investigations', fn () => AmlInvestigation::where('subject_user_id', $customer->id)->open()->count()),
                'pending_kyc_docs' => $countIfAvailable($canViewKyc, 'kyc_documents', fn () => KycDocument::where('user_id', $customer->id)
                    ->where('status', KycDocument::STATUS_PENDING)->count()),
                'blocked_devices' => $countIfAvailable($canViewDevices, 'user_log_histories', fn () => DB::table('user_log_histories')
                    ->where('user_id', $customer->id)->where('is_blocked', 1)->count()),
            ],
        ];
    }

    private function typeLabel(int $type): string
    {
        return match ($type) {
            ADMIN_TYPE => 'موظّف منصّة',
            AGENT_TYPE => 'وكيل',
            MERCHANT_TYPE => 'تاجر',
            default => 'عميل',
        };
    }

    private function isKycVerified(User $customer): bool
    {
        return (int) ($customer->is_kyc_verified ?? 0) === 1;
    }

    private function accountKycState(User $customer): string
    {
        return match ((int) ($customer->is_kyc_verified ?? 0)) {
            1 => 'verified',
            2 => 'rejected',
            3 => 'not_submitted',
            default => 'pending',
        };
    }

    /**
     * حالة قرار الحساب وحالة سجلّ المستندات حقيقتان مختلفتان.
     *
     * لا يجعل غيابُ مستندات KYC الحديثة حساباً قديماً غير موثّق من تلقاء
     * نفسه؛ ذلك قرارٌ يغيّر قدرة العميل على المال. لكن إخفاء الغياب خلف
     * شارة «موثّق» يضلّل الموظف ويمنع تنظيف بيانات الترحيل. لذلك نعرض
     * مصدرَي الحقيقة مع نتيجة مصالحة صريحة، من دون أي تعديل على الحساب.
     *
     * @return array<string,mixed>
     */
    private function kycReconciliation(User $customer): array
    {
        $accountStatus = $this->kycStatus->for($customer);
        $tier = $accountStatus['tier'];
        // الفئة 0/1 لا تتطلب ملفّات في KycDocumentService. عند غيابها نعرض
        // جاهزية ترقية الفئة 2، لا ندّعي أن الحساب الحالي ناقص المستندات.
        $documentTier = $tier >= 2 ? $tier : 2;
        $completeness = $this->kycDocuments->completenessFor($customer, $documentTier);
        $documents = KycDocument::query()->where('user_id', $customer->id)
            ->get(['id', 'status']);
        $hasDocuments = $documents->isNotEmpty();
        $hasPending = $documents->contains('status', KycDocument::STATUS_PENDING);
        $hasRejected = $documents->contains('status', KycDocument::STATUS_REJECTED);
        $accountState = $accountStatus['state'];
        $updateRequired = $accountStatus['update_required'];

        [$state, $severity, $label, $description] = match (true) {
            $accountState === 'rejected' => [
                'account_rejected', 'danger', 'قرار الحساب: مرفوض',
                'رُفض توثيق الحساب؛ راجع سبب الرفض وسجلّ المستندات قبل أي إعادة تقديم.',
            ],
            $updateRequired => [
                'update_required', 'danger', 'تحديث الهوية مطلوب',
                'العمليات الحساسة مقيّدة حتى تُرفع الوثائق وتُعتمد بقرار منفصل.',
            ],
            $accountState === 'verified' && $completeness['complete'] => [
                'verified_with_current_documents', 'success', 'موثّق والمستندات مكتملة',
                'قرار الحساب وسجلّ مستندات الفئة الحالية متوافقان.',
            ],
            $accountState === 'verified' && !$hasDocuments => [
                'verified_without_document_record', 'warning', 'موثّق في الحساب — لا سجل مستندات',
                'قرار الحساب نافذ، لكن لا توجد مستندات حديثة في السجل؛ هذه فجوة ترحيل/أرشفة وليست دليلاً على إلغاء التوثيق.',
            ],
            $accountState === 'verified' => [
                'verified_documents_incomplete', 'warning', 'موثّق في الحساب — سجل المستندات غير مكتمل',
                'قرار الحساب نافذ، لكن ملفّ مستندات الفئة المستهدفة يحتاج مراجعة أو استكمالاً.',
            ],
            $completeness['complete'] => [
                'documents_complete_pending_account_decision', 'warning', 'المستندات مكتملة — قرار الحساب معلّق',
                'اكتمال المستندات لا يساوي اعتماد الحساب؛ يلزم قرار مستقل من مراجع مخوّل.',
            ],
            $hasPending => [
                'documents_under_review', 'warning', 'مستندات قيد المراجعة',
                'الحساب غير موثّق بعد؛ توجد مستندات تنتظر مراجعة أو استكمالاً.',
            ],
            $hasRejected => [
                'documents_require_resubmission', 'danger', 'مستندات تحتاج إعادة تقديم',
                'الحساب غير موثّق؛ يوجد مستند مرفوض ولا توجد حزمة مكتملة معتمدة.',
            ],
            $accountState === 'not_submitted' => [
                'not_submitted', 'secondary', 'لم تُقدَّم هوية',
                'لا يوجد قرار اعتماد ولا ملف مستندات للفئة المستهدفة.',
            ],
            default => [
                'account_pending', 'warning', 'قرار الحساب معلّق',
                'الحساب غير موثّق ولم تكتمل مستندات الفئة المستهدفة.',
            ],
        };

        return [
            'is_verified' => $accountStatus['is_verified'],
            'account_state' => $accountState,
            'tier' => $tier,
            'document_target_tier' => $documentTier,
            'update_required' => $updateRequired,
            'update_requested_at' => $updateRequired
                ? $customer->kyc_update_requested_at?->toIso8601String() : null,
            'completeness' => $completeness,
            'reconciliation' => [
                'state' => $state,
                'severity' => $severity,
                'label' => $label,
                'description' => $description,
            ],
        ];
    }

    private function sanctionStatus(User $customer): string
    {
        // وجود قيمة clear في users لا يثبت وقوع فحص؛ عند وجود جدول السجل
        // يصبح أحدث screening log هو الدليل الإلزامي على النتيجة.
        if (!Schema::hasColumn('users', 'sanction_status')
            || !Schema::hasColumn('users', 'sanction_checked')
            || !(bool) $customer->sanction_checked) {
            return 'not_screened';
        }

        if (Schema::hasTable('sanction_screening_logs')) {
            $latest = DB::table('sanction_screening_logs')->where('user_id', $customer->id)
                ->orderByDesc('screened_at')->value('result');

            return match ($latest) {
                'confirmed_match' => 'blocked',
                'potential_match' => 'flagged',
                'clear' => 'clear',
                default => 'not_screened',
            };
        }

        // توافقٌ مع قواعد قديمة لا تحتوي جدول سجل الفحص؛ لا نستخدم
        // هذا المسار إذا كان جدول الأدلة موجوداً لكنه بلا سجل لهذا العميل.
        return in_array($customer->sanction_status, ['clear', 'flagged', 'blocked'], true)
            ? (string) $customer->sanction_status : 'not_screened';
    }

    private function transactionLabel(?string $type): string
    {
        return match ((string) $type) {
            'send_money' => 'تحويل صادر', 'received_money' => 'تحويل وارد',
            'cash_in' => 'إيداع نقدي', 'cash_out' => 'سحب نقدي',
            'payment_request' => 'طلب أموال', 'safe_payment' => 'دفع آمن',
            default => 'عملية مالية',
        };
    }

    private function securityEventLabel(?string $type): string
    {
        return match ((string) $type) {
            'PHONE_CHANGED', 'PHONE_CHANGE_APPLIED' => 'تم تغيير رقم الهاتف',
            'PHONE_CHANGE_REQUESTED' => 'طُلب تغيير رقم الهاتف',
            'PIN_CHANGED' => 'تم تغيير الرمز السرّي',
            'PIN_RESET' => 'أُعيد تعيين الرمز السرّي',
            'PIN_FAILED' => 'محاولة رمز سرّي فاشلة',
            'PIN_LOCKED' => 'قُفل الرمز السرّي',
            'PIN_UNLOCKED' => 'فُتح قفل الرمز السرّي',
            'LOGIN_FAILED' => 'محاولة دخول فاشلة',
            'LOGIN_SUCCESS' => 'تسجيل دخول ناجح',
            'LOGIN_NEW_DEVICE' => 'دخول من جهاز جديد',
            'OTP_FAILED', 'OTP_VERIFICATION_FAILED' => 'فشل التحقق برمز لمرة واحدة',
            'PASSWORD_CHANGED' => 'تم تغيير كلمة المرور',
            'TOKEN_REVOKED_ALL' => 'أُبطلت رموز الدخول',
            'SECURITY_HOLD_APPLIED' => 'فُرض تعليق أمني',
            'SECURITY_HOLD_LIFTED' => 'رُفع التعليق الأمني',
            'KYC_RESUBMITTED' => 'أُعيد تقديم مستندات الهوية',
            default => 'حدث أمني',
        };
    }

    private function notificationTypeLabel(?string $type): string
    {
        return match ((string) $type) {
            'transaction', 'transaction_success', 'transfer_received', 'transfer_sent' => 'عملية مالية',
            'payment_request', 'payment_request_received', 'payment_request_paid' => 'طلب أموال',
            'kyc', 'kyc_verification', 'kyc_approved', 'kyc_rejected' => 'الهوية والتحقق',
            'security', 'security_alert', 'login_alert' => 'أمان الحساب',
            'support', 'support_ticket' => 'الدعم',
            'bill_payment', 'bill_pay' => 'سداد الفواتير',
            default => 'إشعار',
        };
    }

    private function deliveryStatusLabel(?string $status, bool $available): string
    {
        if (!$available) return 'بيانات التسليم غير متاحة';
        if ($status === null || $status === '') return 'لا يوجد سجل تسليم';

        return match ($status) {
            'queued', 'pending' => 'بانتظار الإرسال',
            'sending', 'processing' => 'جارٍ الإرسال',
            'provider_accepted' => 'قبله مزود الخدمة',
            'delivered' => 'تم التسليم',
            'read' => 'تمت القراءة',
            'provider_failed' => 'فشل لدى مزود الخدمة',
            'permanent_failure' => 'فشل نهائي',
            default => 'حالة التسليم غير معروفة',
        };
    }

    private function auditAccessLabel(string $field): string
    {
        return match ($field) {
            'customer_center:overview' => 'فتح النظرة العامة',
            'customer_center:wallets' => 'فتح المحافظ',
            'customer_center:transactions' => 'فتح العمليات',
            'customer_center:devices' => 'فتح الأجهزة',
            'customer_center:authentication' => 'فتح المصادقة',
            'customer_center:kyc' => 'فتح الهوية',
            'customer_center:risk' => 'فتح المخاطر',
            'customer_center:support' => 'فتح الدعم',
            'customer_center:notifications' => 'فتح الإشعارات',
            'customer_center:audit' => 'فتح سجل التدقيق',
            'customer_search' => 'البحث عن عميل',
            default => 'اطلاع على بيانات العميل',
        };
    }

    private function auditActionLabel(string $action): string
    {
        return match ($action) {
            'CUSTOMER_FREEZE' => 'تجميد الحساب',
            'CUSTOMER_UNFREEZE' => 'طلب إلغاء التجميد',
            'CUSTOMER_SUSPEND' => 'إيقاف الحساب مؤقتاً',
            'CUSTOMER_ACTIVATE' => 'تفعيل الحساب',
            'CUSTOMER_CLOSE' => 'طلب إغلاق الحساب',
            'CUSTOMER_MARK_DECEASED' => 'فتح معاملة وفاة',
            'CUSTOMER_RESET_PIN' => 'طلب إعادة تعيين PIN',
            'CUSTOMER_REVOKE_SESSIONS' => 'إلغاء الجلسات المسجلة',
            'CUSTOMER_REQUIRE_KYC' => 'طلب تحديث الهوية',
            'CUSTOMER_UPDATE_LIMITS' => 'تعديل حدود العميل',
            'CUSTOMER_ADD_NOTE' => 'إضافة ملاحظة',
            'CUSTOMER_ESCALATE_RISK' => 'تصعيد إلى المخاطر',
            'KYC_TIER_LIMITS_UPDATED' => 'تعديل سياسة حدود التوثيق',
            default => 'قرار إداري',
        };
    }

    /**
     * الصفر نتيجة فحص، لا بديل عن غياب الفحص. وجود Profile فارغ أو قديم لا
     * يكفي لتقديم «0» على أنّه درجة مخاطر محسوبة.
     */
    private function riskSummary(?AmlUserRiskProfile $profile): array
    {
        $assessedAt = $profile?->last_evaluation_at;
        $measured = $profile !== null && $assessedAt !== null;

        return [
            'state' => $measured ? 'measured' : 'unassessed',
            'score' => $measured ? (string) $profile->current_risk_score : null,
            'level' => $measured ? (string) ($profile->risk_level ?: 'unknown') : 'unassessed',
            'assessed_at' => $assessedAt?->toIso8601String(),
            'source' => $measured ? 'aml_risk_profile' : null,
            // قد تكون القائمة السوداء اليدوية موجودة قبل دورة التقييم؛ لا
            // نخفيها لمجرد أن الدرجة لم تُحسب.
            'override' => $profile === null ? null : (string) ($profile->manual_override ?? 'none'),
            'override_reason' => $profile?->override_reason,
        ];
    }

    /** الحدّ النافذ من نفس محرك التنفيذ المالي، لا قراءة DB موازية. */
    private function limits(User $customer): array
    {
        $override = is_array($customer->limit_override)
            ? $customer->limit_override
            : (json_decode((string) $customer->limit_override, true) ?: []);

        $tierService = app(KycTierService::class);
        $tier = $tierService->effectiveTier($customer);
        $limits = $tierService->getLimitsForUser($customer);
        $hasDatabasePolicy = Schema::hasTable('kyc_tier_limits')
            && DB::table('kyc_tier_limits')->where('tier', $tier)->where('is_active', true)->exists();
        $limitStates = [];
        foreach (['max_balance', 'max_single_transaction', 'max_daily_total', 'max_monthly_total', 'max_annual_total'] as $field) {
            $value = (string) ($limits[$field] ?? '0');
            if (bccomp($value, '0', 4) !== 0) {
                $limitStates[$field] = 'configured';
            } elseif ($field === 'max_annual_total' && in_array($tier, [1, 2], true)) {
                // الصفر السنوي في المستويين 1 و2 يعني عدم وجود سقف سنوي إضافي.
                $limitStates[$field] = 'unlimited';
            } else {
                // الصفر في بقية الحدود، وكذلك جميع حدود Tier 0، يعني التعطيل.
                $limitStates[$field] = 'disabled';
            }
        }

        return [
            'tier' => $tier,
            'limit_states' => $limitStates,
            'source' => $override !== []
                ? 'استثناء خاصّ بالعميل ضمن سقف المستوى'
                : ($hasDatabasePolicy ? 'سياسة مستوى التوثيق' : 'سياسة افتراضية مضمّنة في النظام'),
            'policy_source' => $hasDatabasePolicy ? 'database' : 'built_in_default',
            'max_balance' => (string) ($limits['max_balance'] ?? '0'),
            'max_single_transaction' => (string) ($limits['max_single_transaction'] ?? '0'),
            'max_daily_total' => (string) ($limits['max_daily_total'] ?? '0'),
            'max_monthly_total' => (string) ($limits['max_monthly_total'] ?? '0'),
            'max_annual_total' => (string) ($limits['max_annual_total'] ?? '0'),
            'has_override' => $override !== [],
            'state' => $hasDatabasePolicy ? 'configured' : 'default_policy',
        ];
    }

    public function notes(User $customer): array
    {
        if (!Schema::hasTable('customer_notes')) {
            return [];
        }

        return DB::table('customer_notes as n')
            ->leftJoin('users as u', 'u.id', '=', 'n.author_id')
            ->where('n.user_id', $customer->id)
            // المثبّتة أوّلاً: «اتّصل ثلاث مرّات بخصوص المشكلة نفسها» يجب أن
            // تُرى قبل أن يبدأ الموظّف من الصفر.
            ->orderByDesc('n.is_pinned')->orderByDesc('n.created_at')
            ->limit(50)
            ->selectRaw('n.id, n.body, n.is_pinned, n.created_at, u.f_name, u.l_name')
            ->get()
            ->map(fn ($n) => [
                'id' => (int) $n->id,
                'body' => (string) $n->body,
                'is_pinned' => (bool) $n->is_pinned,
                'author' => trim((string) ($n->f_name . ' ' . $n->l_name)) ?: '—',
                'created_at' => (string) $n->created_at,
            ])->all();
    }

    // ── التبويب ٢: المحافظ ──────────────────────────────────────────────

    public function wallets(User $customer, int $actorId): array
    {
        $this->logAccess($actorId, $customer->id, 'wallets');

        $main = EMoney::where('user_id', $customer->id)->first();
        $financialTruth = $this->ledgerReports->walletTruth((int) $customer->id);

        $rows = [[
            'name' => 'المحفظة الشخصية',
            'kind' => 'personal',
            'ownership_label' => 'شخصية',
            'balance' => $financialTruth['operational_balance'] ?? $main?->current_balance,
            'ledger_balance' => $financialTruth['ledger_balance'] ?? null,
            'reserved' => $main ? (string) ($main->held_balance ?? '0') : null,
            'pending' => $main ? (string) ($main->pending_balance ?? '0') : null,
            'currency' => 'YER',
            'status' => (int) ($customer->is_temp_blocked ?? 0) === 1 ? 'مجمَّدة' : 'نشطة',
            'reconciliation_state' => (string) ($financialTruth['state'] ?? 'unavailable'),
            'reconciliation_reason' => (string) ($financialTruth['reason'] ?? ''),
            'total_contributed' => null,
            'total_disbursed' => null,
        ]];

        // رصيد الصندوق الجماعي ليس رصيداً شخصياً للعضو. نعرضه منفصلاً
        // مع دور العضو ومساهماته وصرفه، ولا نضمّه إلى المتاح في محفظته.
        if (Schema::hasTable('family_funds') && Schema::hasTable('family_fund_members')) {
            DB::table('family_funds as f')
                ->leftJoin('family_fund_members as m', function ($join) use ($customer): void {
                    $join->on('m.fund_id', '=', 'f.id')
                        ->where('m.user_id', '=', $customer->id)
                        ->where('m.status', '=', 'active');
                })
                ->where(function ($query) use ($customer): void {
                    $query->where('m.user_id', $customer->id)
                        ->orWhere('f.owner_user_id', $customer->id);
                })
                ->selectRaw("f.id, f.name, f.balance, f.held_balance, f.status as fund_status,
                    COALESCE(m.role, 'owner') as member_role,
                    COALESCE(m.total_contributed, 0) as total_contributed,
                    COALESCE(m.total_disbursed, 0) as total_disbursed")
                ->orderBy('f.id')
                ->get()
                ->each(function ($f) use (&$rows) {
                    $rows[] = [
                        'name' => 'صندوق مشترك: ' . ($f->name ?? '#' . $f->id),
                        'kind' => 'shared',
                        'ownership_label' => 'رصيد جماعي — ليس رصيداً شخصياً',
                        'member_role' => match ((string) $f->member_role) {
                            'owner' => 'مالك الصندوق',
                            'admin' => 'مشرف',
                            'member' => 'عضو',
                            'viewer' => 'مشاهد',
                            default => 'عضوية',
                        },
                        'balance' => (string) ($f->balance ?? '0'),
                        'reserved' => (string) ($f->held_balance ?? '0'),
                        'pending' => '0',
                        'currency' => 'YER',
                        'status' => match ((string) $f->fund_status) {
                            'active' => 'نشط',
                            'frozen' => 'مجمّد',
                            'archived' => 'مؤرشف',
                            default => 'غير معروف',
                        },
                        'reconciliation_state' => 'not_applicable',
                        'reconciliation_reason' => 'رصيد الصندوق المشترك لا يمثل حصة فردية للعضو',
                        'total_contributed' => (string) ($f->total_contributed ?? '0'),
                        'total_disbursed' => (string) ($f->total_disbursed ?? '0'),
                    ];
                });
        }

        return ['wallets' => $rows, 'personal_financial_truth' => $financialTruth];
    }

    // ── التبويب ٣: العمليات ─────────────────────────────────────────────

    public function transactions(User $customer, int $actorId, array $filters = []): array
    {
        $this->logAccess($actorId, $customer->id, 'transactions');

        if (!Schema::hasTable('transactions')) {
            return ['status' => 'unavailable', 'coverage_state' => 'unavailable', 'coverage_note' => null, 'items' => [], 'has_more' => false, 'next_cursor' => null, 'types' => []];
        }

        $limit = max(1, min(100, (int) ($filters['limit'] ?? 100)));
        $q = DB::table('transactions')
            ->where(fn ($w) => $w->where('user_id', $customer->id)
                ->orWhere('from_user_id', $customer->id)
                ->orWhere('to_user_id', $customer->id));

        if (!empty($filters['type'])) {
            $q->where('transaction_type', $filters['type']);
        }
        if (!empty($filters['from'])) {
            $q->where('created_at', '>=', $filters['from']);
        }
        if (!empty($filters['to'])) {
            $q->where('created_at', '<=', $filters['to'] . ' 23:59:59');
        }
        if (!empty($filters['cursor'])) {
            $q->where('id', '<', (int) $filters['cursor']);
        }

        $rows = $q->orderByDesc('id')->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        if ($hasMore) {
            $rows = $rows->take($limit);
        }
        $nextCursor = $hasMore ? (int) $rows->last()->id : null;

        $items = $rows->map(fn ($t) => [
            'row_id' => (int) $t->id,
            'transaction_id' => (string) ($t->transaction_id ?? $t->id),
            'type' => $this->transactionLabel($t->transaction_type ?? null),
            'technical_type' => (string) ($t->transaction_type ?? ''),
            'debit' => (string) ($t->debit ?? '0'),
            'credit' => (string) ($t->credit ?? '0'),
            'balance' => (string) ($t->balance ?? '0'),
            'created_at' => (string) $t->created_at,
        ])->all();

        return [
            'status' => 'available',
            'coverage_state' => 'partial',
            'coverage_note' => 'هذا السجل يعرض صفوف جدول transactions فقط؛ لا يشمل بالضرورة القيود أو التسويات أو التعديلات التي لم تُنشأ كسجل معاملة هنا. استخدم مركز الدفتر والتقارير للتحقق المالي الكامل.',
            'items' => $items,
            'types' => DB::table('transactions')->distinct()
                ->orderBy('transaction_type')->pluck('transaction_type')->filter()->values()->all(),
            'has_more' => $hasMore,
            'next_cursor' => $nextCursor,
            'limit' => $limit,
        ];
    }

    // ── التبويب ٤: الأجهزة ──────────────────────────────────────────────

    public function devices(User $customer, int $actorId): array
    {
        $this->logAccess($actorId, $customer->id, 'devices');
        if (!Schema::hasTable('user_log_histories')) {
            return ['status' => 'unavailable', 'devices' => []];
        }

        $revealPii = $this->canRevealPii($actorId);
        $deviceQuery = DB::table('user_log_histories')
            ->where('user_id', $customer->id)
            ->orderByDesc('is_active');
        if (Schema::hasColumn('user_log_histories', 'last_seen_at')) {
            $deviceQuery->orderByDesc('last_seen_at');
        }
        $devices = $deviceQuery->orderByDesc('created_at')->limit(50)->get()
            ->map(fn ($d) => [
                'id' => (int) $d->id,
                'device_id' => $revealPii ? (string) $d->device_id : '••••' . mb_substr((string) $d->device_id, -6),
                'device_model' => (string) ($d->device_model ?: '—'),
                'os' => (string) ($d->os ?: '—'),
                'app_version' => $d->app_version ?? null,
                'ip_address' => $revealPii ? (string) ($d->ip_address ?? '') : $this->maskIp((string) ($d->ip_address ?? '')),
                'is_active' => (bool) ($d->is_active ?? false),
                'is_trusted' => (bool) ($d->is_trusted ?? false),
                'is_blocked' => (bool) ($d->is_blocked ?? false),
                // لا نكشف هوية الموظف الذي اتخذ القرار؛ نرسل فقط إشارة
                // تمنع صاحب الحظر من رفعه بنفسه (مبدأ الشخصين).
                'blocked_by_current_actor' => (int) ($d->blocked_by_user_id ?? 0) === $actorId,
                'block_reason' => $d->block_reason ?? null,
                'last_seen_at' => $d->last_seen_at ?? null,
            ])->all();

        return ['status' => 'available', 'devices' => $devices];
    }


    public function authentication(User $customer, int $actorId): array
    {
        $this->logAccess($actorId, $customer->id, 'authentication');
        $available = Schema::hasTable('account_security_events');
        $events = $available
            ? DB::table('account_security_events')
                ->where('user_id', $customer->id)
                ->orderByDesc('id')->limit(100)->get()
            : collect();

        $groups = [
            'phone_changes' => [],
            'pin_changes' => [],
            'failed_attempts' => [],
            'other' => [],
        ];
        $revealPii = $this->canRevealPii($actorId);

        foreach ($events as $event) {
            $category = $this->securityEventCategory((string) $event->event_type);
            $groups[$category][] = $this->securityEvent($event, $revealPii);
        }

        return [
            'status' => $available ? 'available' : 'unavailable',
            'event_count' => $available ? $events->count() : null,
            'pin' => [
                'is_set' => !empty($customer->transaction_pin),
                'requires_setup' => (bool) ($customer->requires_pin_setup ?? false),
                'failed_attempts' => (int) ($customer->pin_failed_attempts ?? 0),
                'locked_until' => $customer->pin_locked_until ?? null,
            ],
        ] + $groups;
    }

    private function securityEventCategory(string $type): string
    {
        return match ($type) {
            'PHONE_CHANGED', 'PHONE_CHANGE_REQUESTED', 'PHONE_CHANGE_APPLIED' => 'phone_changes',
            'PIN_CHANGED', 'PIN_RESET', 'PIN_LOCKED', 'PIN_UNLOCKED' => 'pin_changes',
            'PIN_FAILED', 'LOGIN_FAILED', 'OTP_FAILED', 'OTP_VERIFICATION_FAILED' => 'failed_attempts',
            default => 'other',
        };
    }

    private function securityEvent($e, bool $revealPii = false): array
    {
        return [
            'type' => $this->securityEventLabel($e->event_type),
            'technical_type' => (string) $e->event_type,
            'severity' => (string) ($e->severity ?? 'info'),
            'ip' => $revealPii ? (string) ($e->ip_address ?? '—') : $this->maskIp($e->ip_address ?? null),
            'note' => (string) ($e->note ?? ''),
            'at' => (string) $e->created_at,
        ];
    }

    // ── التبويب ٦: الهوية ───────────────────────────────────────────────

    public function kyc(User $customer, int $actorId): array
    {
        $this->logAccess($actorId, $customer->id, 'kyc');

        $actor = User::find($actorId);
        $privacy = app(\App\Services\Kyc\KycPrivacyService::class);
        $privacyState = $privacy->forUser($customer);
        $restricted = (bool) ($privacyState['restricted_review'] ?? false);
        $canRestricted = !$restricted
            || ($actor?->hasPlatformPermission('platform.customers.kyc.restricted.view') ?? false);
        $canBiometric = $actor?->hasPlatformPermission('platform.customers.kyc.biometric.view') ?? false;

        // AMIAL-CUSTOMER-KYC-HUB-001
        //
        // «مركز العملاء» هو الباب الموحد. لذلك لا يكفي عرض مستندات الهوية
        // وحدها بينما تبقى بقية KYC في خدمات لا تراها الشاشة: الإقامة،
        // الملكية، الخصوصية، انتهاء الوثيقة، إعادة استخدام المستند، والحقول
        // الرقابية. لكن دمجها لا يجوز أن يتجاوز باب الخصوصية المقيدة.
        $documents = $canRestricted
            ? KycDocument::with('reviewer:id,f_name,l_name')
                ->where('user_id', $customer->id)
                ->orderByDesc('created_at')->get()
                ->map(fn (KycDocument $d) => [
                    'id' => (int) $d->id,
                    'doc_type' => $d->doc_type,
                    'doc_label' => KycDocument::TYPE_LABELS[$d->doc_type] ?? $d->doc_type,
                    'status' => $d->status,
                    'status_label' => match ((string) $d->status) {
                        KycDocument::STATUS_APPROVED => $d->isUsable() ? 'معتمد وصالح' : 'معتمد لكن منتهي',
                        KycDocument::STATUS_REJECTED => 'مرفوض',
                        KycDocument::STATUS_SUPERSEDED => 'استُبدل بمستند أحدث',
                        default => 'بانتظار المراجعة',
                    },
                    'is_usable' => $d->isUsable(),
                    'rejection_reason' => $d->rejection_reason,
                    'ocr_status' => $d->ocr_status ?? 'not_run',
                    'expires_at' => $d->document_expires_at?->format('Y-m-d'),
                    'reviewer' => $d->reviewer
                        ? trim((string) ($d->reviewer->f_name . ' ' . $d->reviewer->l_name)) : null,
                    'reviewed_at' => $d->reviewed_at?->toIso8601String(),
                    'uploaded_at' => $d->created_at?->toIso8601String(),
                ])->all()
            : [];

        $residence = $canRestricted
            ? array_merge(
                app(\App\Services\Kyc\ResidenceVerificationService::class)->forUser($customer),
                ['hidden' => false],
            )
            : ['hidden' => true, 'state' => 'restricted'];
        $expiry = $canRestricted
            ? array_merge(
                app(\App\Services\Kyc\IdentityExpiryService::class)->stateOf($customer),
                ['hidden' => false],
            )
            : ['hidden' => true, 'state' => 'restricted'];

        $ownership = $canRestricted
            ? [
                'hidden' => false,
                'tier_2' => app(\App\Services\Kyc\KycOwnershipGuardService::class)
                    ->assess($customer, 2),
                'tier_3' => app(\App\Services\Kyc\KycOwnershipGuardService::class)
                    ->assess($customer, 3),
            ]
            : [
                'hidden' => true,
                'reason' => 'حالة مراجعة مقيدة — تفاصيل إثبات الملكية محجوبة عن هذه الصلاحية.',
            ];

        $reuse = $canRestricted
            ? array_merge(
                app(\App\Services\Kyc\DocumentReuseService::class)->findingsFor($customer),
                ['hidden' => false],
            )
            : [
                'hidden' => true,
                'blockers' => [],
                'warnings' => [],
                'matches' => [],
            ];

        $privacySummary = [
            'review_mode' => $privacyState['review_mode'] ?? 'standard',
            'review_mode_label' => $privacyState['review_mode_label'] ?? 'مراجعة عادية',
            'ownership_method' => $canRestricted ? ($privacyState['ownership_method'] ?? null) : null,
            'ownership_method_label' => $canRestricted ? ($privacyState['ownership_method_label'] ?? null) : 'محجوب بصلاحية المراجعة المقيدة',
            'status' => $canRestricted ? ($privacyState['status'] ?? 'collecting') : 'restricted_review',
            'restricted_review' => $restricted,
            'hidden' => !$canRestricted,
            'biometric_available' => (bool) ($privacyState['biometric_available'] ?? false),
        ];

        if ($canRestricted) {
            $privacySummary['requested_at'] = $privacyState['requested_at'] ?? null;
            $privacySummary['reviewed_at'] = $privacyState['reviewed_at'] ?? null;
            $privacySummary['decision_reason'] = $privacyState['decision_reason'] ?? null;

            if ($canBiometric) {
                $privacySummary['biometric_provider'] = $privacyState['biometric_provider'] ?? null;
                $privacySummary['provider_reference'] = $privacyState['provider_reference'] ?? null;
                $privacySummary['liveness'] = $privacyState['liveness'] ?? ['status' => 'not_configured', 'score' => null];
                $privacySummary['face_match'] = $privacyState['face_match'] ?? ['status' => 'not_configured', 'score' => null];
            } else {
                $privacySummary['liveness'] = [
                    'status' => $privacyState['liveness']['status'] ?? 'not_configured',
                    'score' => null,
                ];
                $privacySummary['face_match'] = [
                    'status' => $privacyState['face_match']['status'] ?? 'not_configured',
                    'score' => null,
                ];
            }
        }

        $regulatory = [];
        $regulatoryLabels = [
            'name_en' => 'الاسم بالإنجليزية',
            'father_name' => 'اسم الأب',
            'grandfather_name' => 'اسم الجد',
            'country_of_birth' => 'بلد الميلاد',
            'dual_nationality' => 'الجنسية المزدوجة',
            'id_place_of_issue' => 'مكان إصدار الهوية',
            'marital_status' => 'الحالة الاجتماعية',
            'housing_type' => 'نوع السكن',
            'employer_name' => 'جهة العمل',
            'job_title' => 'المسمى الوظيفي',
            'work_address' => 'عنوان العمل',
            'income_source' => 'مصدر الدخل',
            'account_purpose' => 'الغرض من فتح الحساب',
            'monthly_income' => 'الدخل الشهري',
            'monthly_income_currency' => 'عملة الدخل',
            'is_pep' => 'الإفصاح عن الشخص المعرض سياسياً',
            'pep_position' => 'المنصب السياسي المصرح به',
        ];

        if ($canRestricted) {
            foreach ($regulatoryLabels as $field => $label) {
                if (!Schema::hasColumn('users', $field)) continue;

                $value = $customer->{$field};
                if ($field === 'is_pep') {
                    $value = $value === null ? 'لم يُسأل بعد' : ((bool) $value ? 'نعم' : 'لا');
                }

                $regulatory[] = [
                    'field' => $field,
                    'label' => $label,
                    'value' => $value === null || $value === '' ? null : (string) $value,
                ];
            }
        }

        $changes = $canRestricted && Schema::hasTable('profile_change_requests')
            ? DB::table('profile_change_requests')
                ->where('user_id', $customer->id)
                ->orderByDesc('id')
                ->limit(20)
                ->get([
                    'id', 'field', 'reason', 'status',
                    'supporting_document_id', 'created_at', 'decided_at',
                ])->map(fn ($row) => [
                    'id' => (int) $row->id,
                    'field' => (string) $row->field,
                    'reason' => (string) ($row->reason ?? ''),
                    'status' => (string) $row->status,
                    'supporting_document_id' => $row->supporting_document_id
                        ? (int) $row->supporting_document_id : null,
                    'created_at' => (string) $row->created_at,
                    'decided_at' => $row->decided_at ? (string) $row->decided_at : null,
                ])->all()
            : [];

        $tierService = app(KycTierService::class);
        $tierPolicies = collect(range(0, 3))->map(
            fn (int $tier) => $tierService->getLimits($tier)
        )->all();

        $registrationDossiers = $canRestricted
            ? RegistrationDossier::query()
                ->where('subject_user_id', $customer->id)->latest()->limit(10)->get()
                ->map(fn (RegistrationDossier $d) => [
                    'reference' => $d->reference, 'source' => $d->source,
                    'state' => $d->state, 'has_paper_form' => (bool) $d->paper_form_encrypted_path,
                    'created_at' => $d->created_at?->toIso8601String(),
                ])->all()
            : [];

        $reconciliation = $canRestricted
            ? $this->kycReconciliation($customer)
            : [
                'is_verified' => null,
                'account_state' => 'restricted_review',
                'tier' => null,
                'document_target_tier' => null,
                'update_required' => null,
                'update_requested_at' => null,
                'completeness' => ['complete' => null, 'missing' => [], 'required' => []],
                'reconciliation' => [
                    'state' => 'restricted_review',
                    'severity' => 'warning',
                    'label' => 'مراجعة مقيدة',
                    'description' => 'تفاصيل حالة الهوية محجوبة عن صلاحيتك.',
                ],
            ];

        return array_merge($reconciliation, [
            'documents' => $documents,
            'documents_hidden' => !$canRestricted,
            'contact_verification' => $canRestricted ? [
                'hidden' => false,
                'phone_verified' => (bool) ($customer->is_phone_verified ?? false),
                'email_verified' => (bool) ($customer->is_email_verified ?? false),
                'email_verified_at' => Schema::hasColumn('users', 'email_verified_at')
                    ? $this->isoDate($customer->email_verified_at)
                    : null,
            ] : ['hidden' => true],
            'regulatory_profile' => $canRestricted ? [
                'hidden' => false,
                'fields' => $regulatory,
                'missing' => \App\Support\Kyc\KycProfileFields::missingFor($customer),
                'updated_at' => Schema::hasColumn('users', 'kyc_fields_updated_at')
                    ? $this->isoDate($customer->kyc_fields_updated_at)
                    : null,
            ] : ['hidden' => true, 'fields' => [], 'missing' => [], 'updated_at' => null],
            'residence' => $residence,
            'identity_expiry' => $expiry,
            'ownership' => $ownership,
            'privacy' => $privacySummary,
            'reuse_findings' => $reuse,
            'profile_change_requests' => $changes,
            'profile_change_requests_hidden' => !$canRestricted,
            'tier_policies' => $tierPolicies,
            // لا نكشف payload هنا؛ التبويب يثبت وجود ملفه ويقود إلى شاشة
            // الأرشيف المحروسة التي تسجّل فتح البيانات الحساسة.
            'registration_dossiers' => $registrationDossiers,
            'registration_dossiers_hidden' => !$canRestricted,
        ]);
    }

    // ── التبويب ٧: المخاطر ──────────────────────────────────────────────

    public function risk(User $customer, int $actorId): array
    {
        // فتحُ ملفّ المخاطر اطّلاعٌ أشدّ حساسيةً — يُسجَّل بسببٍ مميَّز.
        $this->logAccess($actorId, $customer->id, 'risk', 'مراجعة ملفّ مخاطر العميل');

        $profile = AmlUserRiskProfile::find($customer->id);

        return [
            'profile' => $this->riskSummary($profile),
            'sanction_status' => $this->sanctionStatus($customer),
            'flagged' => Schema::hasTable('aml_flagged_transactions')
                ? AmlFlaggedTransaction::where(fn ($q) => $q
                    ->where('actor_user_id', $customer->id)
                    ->orWhere('counterparty_user_id', $customer->id))
                    ->orderByDesc('id')->limit(30)->get()
                    ->map(fn ($f) => [
                        'flag_ulid' => $f->flag_ulid,
                        'customer_role' => (int) $f->actor_user_id === (int) $customer->id
                            ? 'initiator' : 'counterparty',
                        'customer_role_label' => (int) $f->actor_user_id === (int) $customer->id
                            ? 'صاحب العملية' : 'الطرف المقابل',
                        'transaction_type' => (string) $f->transaction_type,
                        'amount' => (string) $f->amount,
                        'risk_score' => (string) $f->total_risk_score,
                        'status' => $f->current_status,
                        'at' => $f->created_at?->toIso8601String(),
                    ])->all()
                : [],
            'investigations' => Schema::hasTable('aml_investigations')
                ? AmlInvestigation::where('subject_user_id', $customer->id)
                    ->orderByDesc('id')->limit(20)->get()
                    ->map(fn (AmlInvestigation $i) => [
                        'id' => (int) $i->id,
                        'case_number' => $i->case_number,
                        'status' => $i->status,
                        'priority' => $i->priority,
                        'decision' => $i->decision,
                        'age_hours' => $i->ageHours(),
                    ])->all()
                : [],
            'evaluations' => Schema::hasTable('aml_rule_evaluations')
                ? DB::table('aml_rule_evaluations')
                    ->where('actor_user_id', $customer->id)->where('matched', true)
                    ->orderByDesc('id')->limit(30)
                    ->get(['rule_code', 'amount', 'contributed_risk_score', 'created_at'])
                    ->map(fn ($e) => (array) $e)->all()
                : [],
        ];
    }

    // ── التبويب ٨: الدعم ────────────────────────────────────────────────

    public function support(User $customer, int $actorId): array
    {
        $this->logAccess($actorId, $customer->id, 'support');
        $actor = User::find($actorId);
        $revealPii = $this->canRevealPii($actorId);
        $canViewTickets = $actor?->hasPlatformPermission('platform.tickets.view') ?? false;
        $canViewTransactions = $actor?->hasPlatformPermission('platform.transactions.view') ?? false;

        $tickets = $canViewTickets && Schema::hasTable('support_tickets')
            ? DB::table('support_tickets')
                ->where('user_id', $customer->id)
                ->orderByDesc('id')->limit(50)->get()
                ->map(fn ($t) => [
                    'id' => (int) $t->id,
                    'ticket_number' => (string) ($t->ticket_number ?? $t->id),
                    'subject' => (string) ($t->subject ?? '—'),
                    'status' => (string) ($t->status ?? '—'),
                    'priority' => (string) ($t->priority ?? '—'),
                    'created_at' => (string) $t->created_at,
                    'updated_at' => (string) $t->updated_at,
                ])->all()
            : [];

        // طلبات الأموال ليست جزءاً من صلاحية قراءة التذاكر؛ نعرضها فقط
        // لمن يملك صلاحية قراءة المعاملات المالية.
        $requests = $canViewTransactions && Schema::hasTable('payment_requests')
            ? PaymentRequest::with([
                'requester:id,f_name,l_name,phone',
                'recipient:id,f_name,l_name,phone',
            ])->where(function ($q) use ($customer): void {
                $q->where('requester_user_id', $customer->id)
                    ->orWhere('recipient_user_id', $customer->id);
            })->orderByDesc('id')->limit(100)->get()
                // `$revealPii` يُقرأ داخل الإغلاق — وبلا `use` هنا ترتفع
                // `Undefined variable` فتردّ الشاشةُ ٥٠٠ **بعد** أن تمرّ من
                // كلّ حارس صلاحيّة. والأسوأ أنّ الافتراض الصامت في PHP هو
                // `null` أي «لا تكشف»، فلو لم تُرفَع لكان الحجبُ يقع بالصدفة
                // لا بالقرار — وحجبٌ بالصدفة يُرفَع بالصدفة.
                ->map(function (PaymentRequest $request) use ($customer, $revealPii): array {
                    $outgoing = (int) $request->requester_user_id === (int) $customer->id;
                    $other = $outgoing ? $request->recipient : $request->requester;
                    $fallback = $outgoing ? $request->recipient_name : null;
                    $name = trim(($other?->f_name ?? '') . ' ' . ($other?->l_name ?? ''));

                    return [
                        'request_ulid' => (string) $request->request_ulid,
                        'short_code' => (string) $request->short_code,
                        'direction' => $outgoing ? 'outgoing' : 'incoming',
                        'counterparty' => $name !== '' ? $name : (string) ($fallback ?: '—'),
                        'counterparty_phone' => $revealPii ? (string) ($other?->phone
                            ?? ($outgoing ? $request->recipient_phone : $request->requester?->phone)
                            ?? '—') : $this->maskPhone((string) ($other?->phone
                                ?? ($outgoing ? $request->recipient_phone : $request->requester?->phone)
                                ?? '')),
                        'amount' => (string) $request->amount,
                        'status' => (string) $request->status,
                        'share_method' => (string) $request->share_method,
                        'paid_transaction_id' => $request->paid_transaction_id,
                        'note' => $request->note,
                        'created_at' => $request->created_at?->toIso8601String(),
                        'paid_at' => $request->paid_at?->toIso8601String(),
                    ];
                })->all()
            : [];

        return [
            'tickets' => $tickets,
            'tickets_status' => !$canViewTickets ? 'restricted'
                : (Schema::hasTable('support_tickets') ? 'available' : 'unavailable'),
            'payment_requests' => $requests,
            'payment_requests_status' => !$canViewTransactions ? 'restricted'
                : (Schema::hasTable('payment_requests') ? 'available' : 'unavailable'),
        ];
    }

    // ── التبويب ٩: الإشعارات ────────────────────────────────────────────

    public function notifications(User $customer, int $actorId): array
    {
        $this->logAccess($actorId, $customer->id, 'notifications');

        if (!Schema::hasTable('amial_notifications')) {
            return ['status' => 'unavailable', 'items' => []];
        }

        $notifications = AmialNotification::where('user_id', $customer->id)
            ->orderByDesc('id')->limit(100)->get();
        $deliveryAvailable = Schema::hasTable('notification_delivery_logs');
        $deliveries = $deliveryAvailable && $notifications->isNotEmpty()
            ? DB::table('notification_delivery_logs')
                ->where('user_id', $customer->id)
                ->whereIn('notification_id', $notifications->pluck('id')->all())
                ->orderByDesc('id')->get()->groupBy('notification_id')
            : collect();

        return [
            'status' => 'available',
            'delivery_status' => $deliveryAvailable ? 'available' : 'unavailable',
            'items' => $notifications->map(function ($n) use ($deliveries, $deliveryAvailable): array {
                $latest = $deliveries->get($n->id)?->first();

                return [
                    'type' => $this->notificationTypeLabel($n->type),
                    'technical_type' => (string) $n->type,
                    'title' => (string) $n->title,
                    'body' => (string) $n->body,
                    'created_at' => $n->created_at?->toIso8601String(),
                    'delivery_status' => $latest?->status,
                    'delivery_label' => $this->deliveryStatusLabel($latest?->status, $deliveryAvailable),
                    'delivery_channel' => $latest?->channel,
                    'delivery_attempt' => $latest?->attempt,
                    'delivery_http_status' => $latest?->http_status,
                    'delivery_accepted_at' => $latest?->accepted_at,
                    'delivery_failed_at' => $latest?->failed_at,
                    'delivery_error' => $latest?->error_message ?: $latest?->error_code,
                    'read_at' => $n->read_at?->toIso8601String(),
                    'is_read' => $n->read_at !== null,
                ];
            })->all(),
        ];
    }

    // ── التبويب ١٠: التدقيق ─────────────────────────────────────────────

    public function audit(User $customer, int $actorId): array
    {
        $this->logAccess($actorId, $customer->id, 'audit');

        $eventRows = [];
        $accessRows = [];

        // قرارات الموظفين على العميل، لا كل قرار اتخذه العميل بصفته فاعلاً
        // في عملية أخرى؛ هذا يمنع خلط أحداث غير مرتبطة بملف العميل.
        if (Schema::hasTable('audit_decisions')) {
            DB::table('audit_decisions as a')
                ->leftJoin('users as u', 'u.id', '=', 'a.actor_user_id')
                ->where('a.subject_id', (string) $customer->id)
                ->when(Schema::hasColumn('audit_decisions', 'subject_type'), fn ($q) => $q->where('a.subject_type', 'user'))
                ->orderByDesc('a.id')->limit(100)
                ->selectRaw('a.action, a.decision_code, a.severity, a.reason, a.created_at,
                    a.actor_type, u.f_name, u.l_name')
                ->get()->each(function ($a) use (&$eventRows) {
                    $action = (string) $a->action;
                    $eventRows[] = [
                        'source' => 'قرار',
                        'action' => $action,
                        'action_label' => $this->auditActionLabel($action),
                        'code' => (string) ($a->decision_code ?? ''),
                        'severity' => (string) ($a->severity ?? 'info'),
                        'note' => (string) ($a->reason ?? ''),
                        'actor' => trim((string) ($a->f_name . ' ' . $a->l_name)) ?: (string) $a->actor_type,
                        'at' => (string) $a->created_at,
                    ];
                });
        }

        if (Schema::hasTable('account_security_events')) {
            DB::table('account_security_events')
                ->where('user_id', $customer->id)
                ->orderByDesc('id')->limit(100)->get()
                ->each(function ($e) use (&$eventRows) {
                    $action = (string) $e->event_type;
                    $eventRows[] = [
                        'source' => 'أمان',
                        'action' => $action,
                        'action_label' => $this->securityEventLabel($action),
                        'code' => '',
                        'severity' => (string) ($e->severity ?? 'info'),
                        'note' => (string) ($e->note ?? ''),
                        'actor' => '—',
                        'at' => (string) $e->created_at,
                    ];
                });
        }

        // سجل الاطلاع منفصل عن قرارات التغيير، ويُقيّد بنوع الكيان حتى لا
        // تختلط سجلات كيانات أخرى تشترك مصادفةً في المعرّف الرقمي نفسه.
        if (Schema::hasTable('pii_access_logs')) {
            DB::table('pii_access_logs as p')
                ->leftJoin('users as u', 'u.id', '=', 'p.actor_user_id')
                ->where('p.subject_type', 'user')
                ->where('p.subject_id', $customer->id)
                ->orderByDesc('p.id')->limit(100)
                ->selectRaw('p.field_name, p.access_reason, p.created_at, u.f_name, u.l_name')
                ->get()->each(function ($p) use (&$accessRows) {
                    $field = (string) $p->field_name;
                    $accessRows[] = [
                        'source' => 'اطّلاع',
                        'action' => $field,
                        'action_label' => $this->auditAccessLabel($field),
                        'code' => $field,
                        'severity' => 'info',
                        'note' => (string) ($p->access_reason ?? ''),
                        'actor' => trim((string) ($p->f_name . ' ' . $p->l_name)) ?: '—',
                        'at' => (string) $p->created_at,
                    ];
                });
        }

        $sort = fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']);
        usort($eventRows, $sort);
        usort($accessRows, $sort);
        $items = array_merge($eventRows, $accessRows);
        usort($items, $sort);

        return [
            'items' => array_slice($items, 0, 150),
            'event_items' => array_slice($eventRows, 0, 100),
            'access_items' => array_slice($accessRows, 0, 100),
        ];
    }

    /** يقبل الأعمدة القديمة النصية والـcasts الحديثة بلا أن يكسر ملف KYC. */
    private function isoDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        return \Illuminate\Support\Carbon::parse((string) $value)->toIso8601String();
    }
}
