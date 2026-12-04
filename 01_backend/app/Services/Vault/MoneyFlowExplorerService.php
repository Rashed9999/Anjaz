<?php

namespace App\Services\Vault;

use App\Models\Vault\ArchiveRecordLink;
use App\Services\PiiAccessAuditService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-VAULT-FLOW-001 — مستكشف حركة الأموال والعلاقات المالية (Money Flow Explorer).
 *
 * يفصل برمجياً وبصرياً بين:
 * 1) العلاقات المحاسبية المثبتة (`proven_accounting`): القيد المزدوج، سطور المدين/الدائن،
 *    رسوم المنصة، عمولة الوكيل، الإيصال، والقيد العكسي.
 * 2) الاستنتاجات التحليلية المحتملة (`analytical_heuristic`): الحركات الخارجة اللاحقة
 *    من محفظة المستلم ضمن نافذة زمنية، لأن الرصيد أموال مثليّة (Fungible) لا وحدات منفردة.
 */
class MoneyFlowExplorerService
{
    public function __construct(
        private readonly PiiAccessAuditService $piiAudit,
    ) {}

    /**
     * تتبع معاملة أو قيد محاسبي أو رقم إيصال وإرجاع خريطة التدفق الكاملة.
     *
     * @return array<string,mixed>
     */
    public function trace(
        string $reference,
        bool $includeDownstreamHeuristics = true,
        int $windowHours = 24,
        ?int $actorUserId = null,
    ): array {
        $ref = trim($reference);

        if ($actorUserId !== null) {
            $this->piiAudit->logAccess(
                actorUserId: $actorUserId,
                subjectType: 'transaction_trace',
                subjectId: 0,
                fieldName: 'vault:money_flow:' . mb_substr($ref, 0, 48),
                accessType: 'view',
                accessReason: 'تتبع حركة الأموال في مستكشف الأرشيف',
            );
        }

        $txId = $this->resolveTransactionId($ref);
        $transactions = [];
        if ($txId !== null && Schema::hasTable('transactions')) {
            $transactions = DB::table('transactions')
                ->where('transaction_id', $txId)
                ->orderBy('id')
                ->get()
                ->map(fn ($t) => [
                    'id' => (int) $t->id,
                    'transaction_id' => (string) $t->transaction_id,
                    'transaction_type' => (string) ($t->transaction_type ?? ''),
                    'user_id' => $t->user_id !== null ? (int) $t->user_id : null,
                    'from_user_id' => $t->from_user_id !== null ? (int) $t->from_user_id : null,
                    'to_user_id' => $t->to_user_id !== null ? (int) $t->to_user_id : null,
                    'debit' => bcadd((string) ($t->debit ?? '0'), '0', 4),
                    'credit' => bcadd((string) ($t->credit ?? '0'), '0', 4),
                    'amount' => isset($t->amount) ? bcadd((string) $t->amount, '0', 4) : '0.0000',
                    'charge' => isset($t->charge) ? bcadd((string) $t->charge, '0', 4) : '0.0000',
                    'created_at' => (string) ($t->created_at ?? ''),
                ])
                ->all();
        }

        // القيود المحاسبية المرتبطة بالمعاملة أو بمعرّف القيد المباشر
        $journalEntries = [];
        if (Schema::hasTable('ledger_journal_entries') && Schema::hasTable('ledger_entry_lines')) {
            $jq = DB::table('ledger_journal_entries')
                ->where('entry_ulid', $ref);
            if ($txId !== null) {
                $jq->orWhere('source_id', $txId);
            }

            $entries = $jq->orderBy('id')->get();
            foreach ($entries as $e) {
                $lines = DB::table('ledger_entry_lines as l')
                    ->join('ledger_accounts as a', 'a.id', '=', 'l.account_id')
                    ->where('l.journal_entry_id', $e->id)
                    ->orderBy('l.id')
                    ->get([
                        'l.id',
                        'l.account_id',
                        'a.account_code',
                        'a.name_ar as account_name_ar',
                        'a.owner_user_id',
                        'a.currency',
                        'l.direction',
                        'l.amount',
                        'l.balance_before',
                        'l.balance_after',
                    ]);

                $debitSum = '0.0000';
                $creditSum = '0.0000';
                $mappedLines = [];
                foreach ($lines as $line) {
                    $amt = bcadd((string) $line->amount, '0', 4);
                    if ($line->direction === 'debit') {
                        $debitSum = bcadd($debitSum, $amt, 4);
                    } else {
                        $creditSum = bcadd($creditSum, $amt, 4);
                    }
                    $mappedLines[] = [
                        'line_id' => (int) $line->id,
                        'account_id' => (int) $line->account_id,
                        'account_code' => (string) $line->account_code,
                        'account_name_ar' => (string) $line->account_name_ar,
                        'owner_user_id' => $line->owner_user_id !== null ? (int) $line->owner_user_id : null,
                        'currency' => (string) ($line->currency ?: 'YER'),
                        'direction' => (string) $line->direction,
                        'amount' => $amt,
                        'balance_before' => bcadd((string) $line->balance_before, '0', 4),
                        'balance_after' => bcadd((string) $line->balance_after, '0', 4),
                    ];
                }

                $journalEntries[] = [
                    'id' => (int) $e->id,
                    'entry_ulid' => (string) $e->entry_ulid,
                    'source_type' => (string) $e->source_type,
                    'source_id' => $e->source_id ? (string) $e->source_id : null,
                    'status' => (string) $e->status,
                    'is_reversal' => (bool) $e->is_reversal,
                    'reverses_entry_id' => $e->reverses_entry_id !== null ? (int) $e->reverses_entry_id : null,
                    'reversed_by_entry_id' => $e->reversed_by_entry_id !== null ? (int) $e->reversed_by_entry_id : null,
                    'posted_at' => (string) $e->posted_at,
                    'total_debit' => $debitSum,
                    'total_credit' => $creditSum,
                    'balanced' => bccomp($debitSum, $creditSum, 4) === 0,
                    'lines' => $mappedLines,
                ];

                if ($txId !== null) {
                    $this->recordEdge('transaction', $txId, 'journal_entry', (string) $e->entry_ulid, 'journal_of_tx', 'proven_accounting', 'source_id_match');
                }
                if ($e->reverses_entry_id !== null) {
                    $this->recordEdge('journal_entry_id', (string) $e->reverses_entry_id, 'journal_entry_id', (string) $e->id, 'reversed_by', 'proven_accounting', 'reverses_entry_id');
                }
            }
        }

        // رسوم المنصة المثبتة
        $platformFees = [];
        if ($txId !== null && Schema::hasTable('platform_fee_entries')) {
            $platformFees = DB::table('platform_fee_entries')
                ->where('transaction_id', $txId)
                ->get()
                ->map(fn ($f) => [
                    'id' => (int) $f->id,
                    'amount' => bcadd((string) $f->amount, '0', 4),
                    'source_type' => (string) ($f->source_type ?? ''),
                    'reconciled' => (bool) $f->reconciled,
                ])
                ->all();
        }

        // الإيصالات المثبتة
        $receipts = [];
        if ($txId !== null && Schema::hasTable('receipts')) {
            $receipts = DB::table('receipts')
                ->where('reference_transaction_id', $txId)
                ->get(['id', 'receipt_number', 'receipt_type', 'user_id', 'amount', 'fee', 'net_amount', 'direction', 'status'])
                ->map(function ($r) use ($txId): array {
                    $this->recordEdge('transaction', $txId, 'receipt', (string) $r->receipt_number, 'receipt_of_tx', 'proven_accounting', 'reference_transaction_id');

                    return [
                        'id' => (int) $r->id,
                        'receipt_number' => (string) $r->receipt_number,
                        'receipt_type' => (string) $r->receipt_type,
                        'user_id' => (int) $r->user_id,
                        'amount' => bcadd((string) $r->amount, '0', 4),
                        'fee' => bcadd((string) $r->fee, '0', 4),
                        'net_amount' => bcadd((string) $r->net_amount, '0', 4),
                        'direction' => (string) $r->direction,
                        'status' => (string) $r->status,
                    ];
                })
                ->all();
        }

        // الاستنتاجات التحليلية اللاحقة (مفصولة صراحةً عن الحقائق المحاسبية المثبتة)
        $heuristics = [];
        if ($includeDownstreamHeuristics && $transactions !== []) {
            $heuristics = $this->findDownstreamHeuristicOutflows($transactions, $windowHours);
        }

        return [
            'query_reference' => $ref,
            'resolved_transaction_id' => $txId,
            'proven_accounting' => [
                'certainty' => 'proven_accounting',
                'transactions' => $transactions,
                'journal_entries' => $journalEntries,
                'platform_fees' => $platformFees,
                'receipts' => $receipts,
            ],
            'analytical_heuristics' => [
                'certainty' => 'analytical_heuristic',
                'disclaimer_ar' => 'استنتاجات زمنية تحليلية محتملة فقط — الأرصدة أموال مثلية مختلطة وليست وحدات نقدية منفردة مثبتة التتبع.',
                'window_hours' => $windowHours,
                'candidate_outflows' => $heuristics,
            ],
        ];
    }

    private function resolveTransactionId(string $ref): ?string
    {
        if (Schema::hasTable('transactions')
            && DB::table('transactions')->where('transaction_id', $ref)->exists()) {
            return $ref;
        }

        if (Schema::hasTable('receipts')) {
            $fromReceipt = DB::table('receipts')
                ->where('receipt_number', $ref)
                ->value('reference_transaction_id');
            if ($fromReceipt) {
                return (string) $fromReceipt;
            }
        }

        if (Schema::hasTable('ledger_journal_entries')) {
            $fromEntry = DB::table('ledger_journal_entries')
                ->where('entry_ulid', $ref)
                ->value('source_id');
            if ($fromEntry) {
                return (string) $fromEntry;
            }
        }

        return null;
    }

    /**
     * @param list<array<string,mixed>> $transactions
     * @return list<array<string,mixed>>
     */
    private function findDownstreamHeuristicOutflows(array $transactions, int $windowHours): array
    {
        $recipientIds = [];
        $earliestCreatedAt = null;

        foreach ($transactions as $t) {
            if (! empty($t['to_user_id'])) {
                $recipientIds[] = (int) $t['to_user_id'];
            }
            if (! empty($t['created_at']) && ($earliestCreatedAt === null || $t['created_at'] < $earliestCreatedAt)) {
                $earliestCreatedAt = (string) $t['created_at'];
            }
        }

        $recipientIds = array_values(array_unique($recipientIds));
        if ($recipientIds === [] || $earliestCreatedAt === null || ! Schema::hasTable('transactions')) {
            return [];
        }

        $start = Carbon::parse($earliestCreatedAt);
        $end = $start->copy()->addHours(max(1, $windowHours));
        $currentTxId = $transactions[0]['transaction_id'] ?? '';

        return DB::table('transactions')
            ->whereIn('from_user_id', $recipientIds)
            ->where('transaction_id', '!=', $currentTxId)
            ->where('debit', '>', 0)
            ->where('created_at', '>=', $start->format('Y-m-d H:i:s'))
            ->where('created_at', '<=', $end->format('Y-m-d H:i:s'))
            ->orderBy('created_at')
            ->limit(25)
            ->get()
            ->map(fn ($row) => [
                'transaction_id' => (string) $row->transaction_id,
                'transaction_type' => (string) ($row->transaction_type ?? ''),
                'from_user_id' => (int) $row->from_user_id,
                'to_user_id' => $row->to_user_id !== null ? (int) $row->to_user_id : null,
                'debit' => bcadd((string) ($row->debit ?? '0'), '0', 4),
                'created_at' => (string) $row->created_at,
                'certainty' => 'analytical_heuristic',
                'confidence_basis' => 'temporal_wallet_outflow_fungible_pool_not_proven_unit',
            ])
            ->all();
    }

    private function recordEdge(
        string $fromType,
        string $fromId,
        string $toType,
        string $toId,
        string $relationType,
        string $certainty,
        string $basis,
    ): void {
        if (! Schema::hasTable('archive_record_links')) {
            return;
        }

        ArchiveRecordLink::firstOrCreate(
            [
                'from_type' => $fromType,
                'from_id' => $fromId,
                'to_type' => $toType,
                'to_id' => $toId,
                'relation_type' => $relationType,
            ],
            [
                'certainty' => $certainty,
                'confidence_basis' => $basis,
                'created_at' => now(),
            ]
        );
    }
}
