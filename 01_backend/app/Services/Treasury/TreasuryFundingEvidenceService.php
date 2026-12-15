<?php

namespace App\Services\Treasury;

use App\Models\Treasury\TreasuryFundingEvidence;
use App\Models\User;
use App\Services\AuditService;
use App\Services\MoneyService;
use App\Services\PlatformTreasuryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * AMIAL-OWNER-CONTROL-360 · C — **الدليلُ قبل المال.**
 *
 * القاعدة: لا يُخلق رصيدٌ في محفظة المنصّة من إصدارٍ فرديّ محروس إلّا إذا
 * كان لهذا الإصدار مستندُ توريدٍ:
 *
 *   ١) مسجَّلٌ مرجعُه ومصدرُه ومبلغُه وعملتُه وبصمةُ مستندِه،
 *   ٢) مُتحقَّقٌ منه **بيد مشرفٍ آخر** (لا من سجّله)،
 *   ٣) غيرُ مستهلكٍ في إصدارٍ سابق، ولا يتجاوز المبلغَ المطلوب.
 *
 * ويُستهلك **داخل معاملة الإصدار نفسها**؛ فإن وقع الإصدار وقع الاستهلاك،
 * وإن تراجعت المعاملة عاد الدليلُ متاحًا — فلا دليلَ يضيع ولا يُستعمل مرّتين.
 */
final class TreasuryFundingEvidenceService
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    /**
     * تسجيل دليل توريد. لا يُتحقَّق منه في هذه الخطوة.
     *
     * @param array{funding_source:string, reference:string, amount:string, received_at:string, document_hash:string, document_path?:?string, notes?:?string} $data
     */
    public function record(array $data, User $admin): TreasuryFundingEvidence
    {
        $source = trim((string) ($data['funding_source'] ?? ''));
        $reference = trim((string) ($data['reference'] ?? ''));
        // لا float في المال: التطبيع يجري على النصّ بخاناتٍ ثابتة.
        $amount = MoneyService::normalize((string) ($data['amount'] ?? '0'));
        $hash = strtolower(trim((string) ($data['document_hash'] ?? '')));

        if (! isset(PlatformTreasuryService::FUNDING_SOURCES[$source])) {
            throw new \RuntimeException('مصدر تمويل غير معتمد في سجلّ مصادر المنصّة.');
        }
        if ($reference === '' || mb_strlen($reference) > 120) {
            throw new \RuntimeException('مرجع الدليل إلزاميّ ولا يتجاوز 120 حرفًا.');
        }
        if (bccomp($amount, '0', 4) <= 0) {
            throw new \RuntimeException('مبلغ الدليل يجب أن يكون موجبًا.');
        }
        if (! preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            throw new \RuntimeException('بصمة المستند يجب أن تكون sha256 سداسيّةً (64 حرفًا).');
        }
        if (empty($data['received_at']) || strtotime((string) $data['received_at']) === false) {
            throw new \RuntimeException('تاريخ استلام التمويل إلزاميّ.');
        }

        return DB::transaction(function () use ($source, $reference, $amount, $hash, $data, $admin): TreasuryFundingEvidence {
            $exists = TreasuryFundingEvidence::where('funding_source', $source)
                ->where('reference', $reference)
                ->lockForUpdate()
                ->exists();
            if ($exists) {
                throw new \RuntimeException('يوجد دليلٌ مسجَّلٌ بهذا المرجع لنفس المصدر — لا يُسجَّل مرّتين.');
            }

            try {
                $evidence = TreasuryFundingEvidence::create([
                    'evidence_ulid' => (string) Str::ulid(),
                    'funding_source' => $source,
                    'reference' => $reference,
                    'amount' => $amount,
                    'currency' => 'YER',
                    'received_at' => (string) $data['received_at'],
                    'document_hash' => $hash,
                    'document_path' => $data['document_path'] ?? null,
                    'status' => TreasuryFundingEvidence::PENDING,
                    'recorded_by_admin_id' => $admin->id,
                    'notes' => isset($data['notes']) ? mb_substr((string) $data['notes'], 0, 500) : null,
                ]);
            } catch (\Illuminate\Database\QueryException $e) {
                // سباقٌ بين تسجيلين متزامنين: القيدُ الفريد هو الحارس الأخير.
                throw new \RuntimeException('يوجد دليلٌ مسجَّلٌ بهذا المرجع لنفس المصدر — لا يُسجَّل مرّتين.', 0, $e);
            }

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'treasury_issuance',
                'subject_id' => $evidence->evidence_ulid,
                'action' => 'TREASURY_FUNDING_EVIDENCE_RECORDED',
                'decision_code' => 'PENDING',
                'severity' => 'warning',
                'context' => [
                    'funding_source' => $source,
                    'reference' => $reference,
                    'amount' => $amount,
                    'currency' => 'YER',
                    'document_hash' => $hash,
                ],
            ]);

            return $evidence;
        });
    }

    /** تحقّقُ مشرفٍ آخر من الدليل — لا يتحقّق المسجِّل من دليله. */
    public function verify(TreasuryFundingEvidence $evidence, User $admin, string $reason): TreasuryFundingEvidence
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \RuntimeException('سبب الاعتماد مطلوب.');
        }

        return DB::transaction(function () use ($evidence, $admin, $reason): TreasuryFundingEvidence {
            $locked = TreasuryFundingEvidence::whereKey($evidence->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== TreasuryFundingEvidence::PENDING) {
                throw new \RuntimeException('الدليل ليس بانتظار التحقّق ('.$locked->status.').');
            }
            if ((int) $locked->recorded_by_admin_id === (int) $admin->id) {
                throw new \RuntimeException('لا يتحقّق المسجِّل من دليله — يحتاج ذلك مشرفًا آخر.');
            }

            $locked->update([
                'status' => TreasuryFundingEvidence::VERIFIED,
                'verified_by_admin_id' => $admin->id,
                'verified_at' => now(),
            ]);

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'treasury_issuance',
                'subject_id' => $locked->evidence_ulid,
                'action' => 'TREASURY_FUNDING_EVIDENCE_VERIFIED',
                'decision_code' => 'VERIFIED',
                'reason' => mb_substr($reason, 0, 255),
                'severity' => 'warning',
                'context' => [
                    'reference' => $locked->reference,
                    'funding_source' => $locked->funding_source,
                    'amount' => (string) $locked->amount,
                    'recorded_by_admin_id' => (int) $locked->recorded_by_admin_id,
                ],
            ]);

            return $locked;
        }, 3);
    }

    public function reject(TreasuryFundingEvidence $evidence, User $admin, string $reason): TreasuryFundingEvidence
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new \RuntimeException('سبب الرفض مطلوب (5 أحرف على الأقل).');
        }

        return DB::transaction(function () use ($evidence, $admin, $reason): TreasuryFundingEvidence {
            $locked = TreasuryFundingEvidence::whereKey($evidence->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [TreasuryFundingEvidence::PENDING, TreasuryFundingEvidence::VERIFIED], true)) {
                throw new \RuntimeException('لا يُرفض دليلٌ استُهلك في إصدار.');
            }

            $locked->update(['status' => TreasuryFundingEvidence::REJECTED]);

            $this->audit->recordCritical([
                'actor_type' => 'admin',
                'actor_user_id' => $admin->id,
                'subject_type' => 'treasury_issuance',
                'subject_id' => $locked->evidence_ulid,
                'action' => 'TREASURY_FUNDING_EVIDENCE_REJECTED',
                'decision_code' => 'REJECTED',
                'reason' => mb_substr($reason, 0, 255),
                'severity' => 'warning',
            ]);

            return $locked;
        }, 3);
    }

    /**
     * يُرجع الدليلَ الصالح لهذا الإصدار أو يرمي بسببه.
     *
     * @throws \RuntimeException
     */
    public function assertConsumable(string $source, string $reference, string $amount, string $currency = 'YER'): TreasuryFundingEvidence
    {
        $evidence = TreasuryFundingEvidence::where('funding_source', $source)
            ->where('reference', $reference)
            ->lockForUpdate()
            ->first();

        if ($evidence === null) {
            throw new \RuntimeException(
                'لا دليلَ تمويلٍ مسجَّلًا بهذا المرجع والمصدر. سجّل مستند التوريد وتحقّق منه قبل الإصدار.'
            );
        }
        if ($evidence->status !== TreasuryFundingEvidence::VERIFIED) {
            throw new \RuntimeException(
                'دليل التمويل بهذا المرجع حالته «'.$evidence->status.'» — لا يُصدر مالٌ بدليلٍ غير متحقَّق أو مستهلك.'
            );
        }
        if (strtoupper((string) $evidence->currency) !== strtoupper($currency)) {
            throw new \RuntimeException('عملة الدليل لا تطابق عملة الإصدار.');
        }
        if (bccomp((string) $evidence->amount, $amount, 4) < 0) {
            throw new \RuntimeException(
                'مبلغ الإصدار يتجاوز مبلغ الدليل: الدليل '.$evidence->amount.' والمطلوب '.$amount.'.'
            );
        }

        return $evidence;
    }

    /** استهلاك الدليل داخل معاملة الإصدار — لا خارجه. */
    public function consume(TreasuryFundingEvidence $evidence, string $entryUlid): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \RuntimeException('استهلاك الدليل لا يقع خارج معاملة الإصدار.');
        }

        $locked = TreasuryFundingEvidence::whereKey($evidence->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== TreasuryFundingEvidence::VERIFIED) {
            throw new \RuntimeException('الدليل استُهلك في هذه اللحظة من مسارٍ آخر.');
        }

        $locked->update([
            'status' => TreasuryFundingEvidence::CONSUMED,
            'consumed_at' => now(),
            'consumed_entry_ulid' => $entryUlid,
        ]);

        $this->audit->recordCritical([
            'actor_type' => 'system',
            'subject_type' => 'treasury_issuance',
            'subject_id' => $locked->evidence_ulid,
            'action' => 'TREASURY_FUNDING_EVIDENCE_CONSUMED',
            'decision_code' => 'CONSUMED',
            'severity' => 'critical',
            'context' => [
                'entry_ulid' => $entryUlid,
                'reference' => $locked->reference,
                'funding_source' => $locked->funding_source,
                'amount' => (string) $locked->amount,
            ],
        ]);
    }
}
