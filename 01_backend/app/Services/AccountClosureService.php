<?php

namespace App\Services;

use App\Models\Aml\AmlInvestigation;
use App\Models\EMoney;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-VAULT-P0-002 — فحص إغلاق الحساب وتنفيذه عبر جميع العملات والحجوزات.
 *
 * الإغلاق ليس تغيير لونٍ في ملف المستخدم: لا يجوز إغلاق حساب لديه رصيد في أيّ
 * عملة، مال محجوز، رصيد دفتري غير مصفّى، صفقة ضمان (دفع آمن) نشطة، طلب سحب معلّق،
 * طلب أموال حي، تحقيق AML مفتوح، أو تجميد قانوني/أمني.
 */
class AccountClosureService
{
    /** @return array{allowed: bool, blockers: list<array{code:string,message:string,currency?:string}>} */
    public function preflight(User $customer): array
    {
        $blockers = [];

        // 1) فحص جميع محافظ العملات في e_money (وليس أول صف فقط عبر first()).
        $wallets = EMoney::anyCurrency()->where('user_id', $customer->id)->get();
        foreach ($wallets as $wallet) {
            $currency = strtoupper(trim((string) ($wallet->currency ?? 'YER'))) ?: 'YER';
            foreach ([
                'current_balance' => 'الرصيد الحالي ليس صفراً',
                'held_balance' => 'يوجد رصيد محجوز',
                'pending_balance' => 'يوجد رصيد معلّق',
            ] as $field => $message) {
                if (bccomp((string) ($wallet->{$field} ?? '0'), '0', 4) !== 0) {
                    $blockers[] = [
                        'code' => 'WALLET_' . strtoupper($field),
                        'currency' => $currency,
                        'message' => "{$message} ({$currency})",
                    ];
                }
            }
        }

        // 2) فحص جميع حسابات الدفتر المحاسبي المزدوج العائدة للمستخدم.
        if (Schema::hasTable('ledger_accounts')) {
            $ledgerAccounts = DB::table('ledger_accounts')
                ->where('owner_user_id', $customer->id)
                ->get(['account_code', 'currency', 'current_balance']);

            foreach ($ledgerAccounts as $acc) {
                if (bccomp((string) ($acc->current_balance ?? '0'), '0', 4) !== 0) {
                    $ccy = strtoupper(trim((string) ($acc->currency ?? 'YER'))) ?: 'YER';
                    $blockers[] = [
                        'code' => 'LEDGER_NONZERO_BALANCE',
                        'currency' => $ccy,
                        'message' => "يوجد رصيد دفتري غير مصفّى ({$ccy})",
                    ];
                }
            }
        }

        // 3) طلبات الأموال غير المحسومة.
        if (Schema::hasTable('payment_requests') && DB::table('payment_requests')
            ->where(fn ($q) => $q->where('requester_user_id', $customer->id)
                ->orWhere('recipient_user_id', $customer->id))
            ->whereIn('status', ['pending', 'accepted', 'processing'])->exists()) {
            $blockers[] = ['code' => 'PENDING_PAYMENT_REQUEST', 'message' => 'توجد طلبات أموال غير محسومة'];
        }

        // 4) صفقات الدفع الآمن (الضمان) النشطة أو المتنازع عليها.
        if (Schema::hasTable('safe_payments') && DB::table('safe_payments')
            ->where(fn ($q) => $q->where('buyer_user_id', $customer->id)
                ->orWhere('seller_user_id', $customer->id))
            ->whereIn('status', [
                'pending_seller_acceptance',
                'funded',
                'in_delivery',
                'delivered',
                'buyer_confirmed',
                'disputed',
            ])->exists()) {
            $blockers[] = ['code' => 'ACTIVE_SAFE_PAYMENT', 'message' => 'توجد معاملة دفع آمن غير محسومة'];
        }

        // 5) طلبات السحب النقدي المعلّقة.
        $hasPendingWithdraw = false;
        if (Schema::hasTable('withdrawal_requests') && DB::table('withdrawal_requests')
            ->where('customer_user_id', $customer->id)
            ->whereIn('status', ['pending', 'approved', 'locked'])->exists()) {
            $hasPendingWithdraw = true;
        }
        if (! $hasPendingWithdraw && Schema::hasTable('withdraw_requests') && DB::table('withdraw_requests')
            ->where('user_id', $customer->id)
            ->where('request_status', 'pending')->exists()) {
            $hasPendingWithdraw = true;
        }
        if ($hasPendingWithdraw) {
            $blockers[] = ['code' => 'PENDING_WITHDRAWAL', 'message' => 'يوجد طلب سحب نقدي غير محسوم'];
        }

        // 6) تحقيقات الامتثال ومكافحة غسل الأموال المفتوحة.
        if (Schema::hasTable('aml_investigations')
            && AmlInvestigation::where('subject_user_id', $customer->id)->open()->exists()) {
            $blockers[] = ['code' => 'OPEN_AML_CASE', 'message' => 'يوجد تحقيق مخاطر مفتوح'];
        }

        // 7) القيود الأمنية أو التجميد القانوني في الأرشيف.
        $hasLegalHold = Schema::hasColumn('users', 'security_hold_until')
            && $customer->security_hold_until?->isFuture();

        if (! $hasLegalHold && Schema::hasTable('archive_legal_holds') && DB::table('archive_legal_holds')
            ->where('subject_type', 'user')
            ->where('subject_id', (string) $customer->id)
            ->where('status', 'active')->exists()) {
            $hasLegalHold = true;
        }

        if ($hasLegalHold) {
            $blockers[] = ['code' => 'LEGAL_OR_SECURITY_HOLD', 'message' => 'يوجد قيد أمني أو تجميد قانوني فعّال'];
        }

        return ['allowed' => $blockers === [], 'blockers' => $blockers];
    }

    public function close(User $customer, string $reason, ?int $actorUserId = null): array
    {
        $trimmedReason = mb_substr(trim($reason), 0, 1000);

        DB::transaction(function () use ($customer, $trimmedReason, $actorUserId): void {
            $lockedCustomer = User::query()->lockForUpdate()->findOrFail($customer->id);
            EMoney::anyCurrency()->where('user_id', $lockedCustomer->id)->lockForUpdate()->get();

            $check = $this->preflight($lockedCustomer);
            if (! $check['allowed']) {
                throw new DomainException(
                    'CLOSURE_PREFLIGHT_FAILED: ' . implode('؛ ', array_column($check['blockers'], 'message'))
                );
            }

            $lockedCustomer->forceFill([
                'lifecycle_state' => 'closed',
                'lifecycle_changed_at' => now(),
                'lifecycle_reason' => $trimmedReason,
                'is_temp_blocked' => 1,
            ])->save();

            // إبطال جميع الجلسات النشطة عند إغلاق الحساب نهائياً.
            if (Schema::hasTable('oauth_access_tokens')) {
                $tokenIds = DB::table('oauth_access_tokens')
                    ->where('user_id', $lockedCustomer->id)
                    ->pluck('id');
                if ($tokenIds->isNotEmpty() && Schema::hasTable('oauth_refresh_tokens')) {
                    DB::table('oauth_refresh_tokens')
                        ->whereIn('access_token_id', $tokenIds)
                        ->update(['revoked' => true]);
                }
                $lockedCustomer->tokens()->delete();
            }

            if (Schema::hasTable('audit_decisions')) {
                app(AuditService::class)->record([
                    'actor_type' => $actorUserId ? 'admin' : 'system',
                    'actor_user_id' => $actorUserId,
                    'subject_type' => 'user',
                    'subject_id' => (string) $lockedCustomer->id,
                    'action' => 'ACCOUNT_CLOSED_SYSTEMATICALLY',
                    'decision_code' => 'ACCOUNT_CLOSED',
                    'reason' => $trimmedReason,
                    'severity' => 'critical',
                    'zone_code' => (string) ($lockedCustomer->zone_code ?? 'SOUTH'),
                    'context' => [
                        'preflight' => 'passed_all_currencies_and_holds',
                    ],
                ]);
            }

            // أرشفة شهادة إغلاق مختومة ببصمة SHA-256 في الخزنة الرقمية عند توفرها.
            if (Schema::hasTable('archive_documents')) {
                $certificate = json_encode([
                    'schema' => 'amial.vault.closure_certificate.v1',
                    'user_id' => (int) $lockedCustomer->id,
                    'account_number' => $lockedCustomer->account_number ?? null,
                    'closed_at' => now()->toIso8601String(),
                    'closed_by_user_id' => $actorUserId,
                    'reason' => $trimmedReason,
                    'settled_zero_verified' => true,
                ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

                app(\App\Services\Vault\DigitalVaultService::class)->depositContent(
                    category: 'closure_dossier',
                    titleAr: 'شهادة إغلاق حساب وتسوية شاملة #' . $lockedCustomer->id,
                    subjectType: 'user',
                    subjectId: (int) $lockedCustomer->id,
                    sourceType: 'account_closure',
                    sourceId: (int) $lockedCustomer->id,
                    rawBytes: $certificate,
                    mimeType: 'application/json',
                    extension: 'json',
                    confidentiality: 'confidential',
                    issuedByUserId: $actorUserId,
                );
            }
        });

        return ['message' => 'أُغلق الحساب بعد اجتياز فحص التسوية', 'context' => ['preflight' => 'passed']];
    }
}
