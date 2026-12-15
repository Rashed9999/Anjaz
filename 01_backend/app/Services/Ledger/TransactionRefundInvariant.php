<?php

namespace App\Services\Ledger;

use App\Models\Ledger\LedgerJournalEntry;
use App\Models\WrongTransferClaim;
use Illuminate\Support\Facades\DB;

/**
 * AMIAL-OWNER-CONTROL-360 · P0-B — **حارسٌ واحدٌ للاسترداد على العمليّة.**
 *
 * المسألة المقيسة: للعمليّة الواحدة مسارَان يردّان المال إلى المُرسِل:
 *
 *   ١) النزاع (`DisputeController`): يخصم من رصيد المستلِم ويعيد للمُرسِل،
 *      ويقيد في الدفتر بـ`source_type='dispute_resolution'` و`source_id=trx`.
 *   ٢) التحويل الخاطئ (`WrongTransferRecoveryService`): يحجز من المستلِم
 *      ثم يصرف المحجوز للمدّعي، ويقيد بـ`source_type='wrong_transfer_recovery'`
 *      و`source_id=claim_ulid` — **أي بمفتاحٍ آخر**.
 *
 *   فحارسُ كلّ مسارٍ ينظر إلى مفتاحه وحده: النزاعُ يسأل «أقيُودُ نزاعٍ لهذه
 *   العمليّة؟» ولا يرى قيود دعوى التحويل الخاطئ؛ والدعوى تسأل «أدعوى حيّةٌ
 *   لهذه العمليّة؟» ولا ترى قيود النزاع. فإذا وقع المسارَان على عمليّةٍ
 *   واحدةٍ **دُفع المبلغُ مرّتين**: مرّةً بإعادة الرصيد، ومرّةً بحجزٍ وصرفٍ
 *   من المستلِم نفسه.
 *
 * وهذا الحارسُ يجعل المرجعَ **العمليّةَ الأصليّةَ وعملتَها**، لا مفتاحَ
 * المسار: مجموعُ ما استُرِدّ لها من كلّ المسارات لا يتجاوز ما أُرسِل فيها.
 * وهو لا يستبدل حرّاس المسارَين — بل يُضاف إليهم، فمن أُغلق عليه بابُه
 * يبقى مغلقًا، ومن فُتح له بابٌ ثانٍ يُغلق هنا.
 */
final class TransactionRefundInvariant
{
    /** ما يردّ قيمةً إلى المُرسِل الأصليّ — لا ما يحجز فقط. */
    public const RECOVERY_SOURCES = [
        'dispute_resolution',
        'wrong_transfer_recovery',
        'wrong_transfer_receivable',
    ];

    /**
     * مجموعُ ما استُرِدّ لهذه العمليّة من كلّ المسارات، بالعملة نفسِها.
     *
     * `wrong_transfer_recovery` مفتاحُه `claim_ulid` لا رقمُ العمليّة،
     * فتُقرأ الدعاوى التي تشير إلى العمليّة أوّلًا ثم تُطابَق قيودُها.
     */
    public function recoveredTotal(string $transactionId, ?string $currency = null): string
    {
        $claimUlids = WrongTransferClaim::query()
            ->where('transaction_id', $transactionId)
            ->pluck('claim_ulid')
            ->all();

        $query = LedgerJournalEntry::query()
            ->whereIn('source_type', self::RECOVERY_SOURCES)
            ->where(function ($q) use ($transactionId, $claimUlids) {
                $q->where(function ($inner) use ($transactionId) {
                    // قيودُ النزاع مربوطةٌ برقم العمليّة نفسه.
                    $inner->where('source_type', 'dispute_resolution')
                        ->where('source_id', $transactionId);
                });

                if ($claimUlids !== []) {
                    $q->orWhere(function ($inner) use ($claimUlids) {
                        $inner->whereIn('source_type', ['wrong_transfer_recovery', 'wrong_transfer_receivable'])
                            ->whereIn('source_id', $claimUlids);
                    });
                }
            })
            ->where('status', 'posted');

        if ($currency !== null) {
            $query->where('currency', $currency);
        }

        $sum = $query->sum('total_amount');

        return \App\Services\MoneyService::normalize((string) $sum);
    }

    /** المبلغُ الأصليّ المُرسَل في العمليّة — مصدرُ السقف. */
    public function originalAmount(string $transactionId): string
    {
        $row = DB::table('transactions')
            ->where('transaction_id', $transactionId)
            ->first(['debit', 'credit', 'amount']);

        if ($row === null) {
            return '0.0000';
        }

        $amount = (string) ($row->debit ?? '0');
        if (bccomp($amount, '0', 4) <= 0) {
            $amount = (string) ($row->amount ?? '0');
        }

        return \App\Services\MoneyService::normalize($amount);
    }

    /**
     * هل يبقى مجالٌ لاستردادِ هذا المبلغ؟
     *
     * @throws \DomainException حين يتجاوز المجموعُ المبلغَ الأصليّ
     */
    public function assertRoomFor(string $transactionId, string $amount, ?string $currency = null): void
    {
        $original = $this->originalAmount($transactionId);
        if (bccomp($original, '0', 4) <= 0) {
            throw new \DomainException('العمليّة الأصلية غير موجودة أو مبلغها صفر — لا استرداد.');
        }

        $already = $this->recoveredTotal($transactionId, $currency);
        $total = bcadd($already, \App\Services\MoneyService::normalize($amount), 4);

        if (bccomp($total, $original, 4) > 0) {
            throw new \DomainException(
                'سقفُ الاسترداد على هذه العمليّة مستهلك: استُرِدّ '
                .$already.' من '.$original
                .'، والمطلوب الآن '.\App\Services\MoneyService::normalize($amount)
                .'. لا يُدفع المالُ مرّتين من مسارين مختلفين.'
            );
        }
    }

    /**
     * هل استُرِدّ لهذه العمليّة شيءٌ من مسارٍ آخر؟ يُستعمل لمنع فتح دعوى
     * تحويلٍ خاطئٍ على عمليّةٍ سبق ردُّها بنزاعٍ (والعكس).
     */
    public function hasRecoveryFromOtherPath(string $transactionId, string $ownSource): bool
    {
        $claimUlids = WrongTransferClaim::query()
            ->where('transaction_id', $transactionId)
            ->pluck('claim_ulid')
            ->all();

        $ownSources = $ownSource === 'wrong_transfer_recovery' ? ['wrong_transfer_recovery', 'wrong_transfer_receivable'] : [$ownSource];
        $types = array_values(array_diff(self::RECOVERY_SOURCES, $ownSources));

        return LedgerJournalEntry::query()
            ->whereIn('source_type', $types)
            ->where('status', 'posted')
            ->where(function ($q) use ($transactionId, $claimUlids) {
                $q->where('source_id', $transactionId);
                if ($claimUlids !== []) {
                    $q->orWhereIn('source_id', $claimUlids);
                }
            })
            ->exists();
    }
}
