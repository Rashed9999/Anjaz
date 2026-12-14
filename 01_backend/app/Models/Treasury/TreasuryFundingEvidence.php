<?php

namespace App\Models\Treasury;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * AMIAL-OWNER-CONTROL-360 · C — دليلُ تمويلٍ مُسجَّلٌ ومُتحقَّقٌ منه.
 *
 * الحالات: `pending` سُجّل ولم يُتحقّق · `verified` تحقّق منه مشرفٌ آخر ·
 * `consumed` استُهلك في إصدارٍ منشور (لا يُستعمل ثانيةً) · `rejected` رُفض.
 */
class TreasuryFundingEvidence extends Model
{
    protected $table = 'treasury_funding_evidence';

    public const PENDING = 'pending';
    public const VERIFIED = 'verified';
    public const CONSUMED = 'consumed';
    public const REJECTED = 'rejected';

    protected $fillable = [
        'evidence_ulid', 'funding_source', 'reference', 'amount', 'currency',
        'received_at', 'document_hash', 'document_path', 'status',
        'recorded_by_admin_id', 'verified_by_admin_id', 'verified_at',
        'consumed_at', 'consumed_entry_ulid', 'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
        'received_at' => 'date',
        'verified_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_admin_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by_admin_id');
    }

    public function isConsumable(): bool
    {
        return $this->status === self::VERIFIED;
    }
}
