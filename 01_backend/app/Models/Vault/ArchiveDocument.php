<?php

namespace App\Models\Vault;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class ArchiveDocument extends Model
{
    protected $table = 'archive_documents';

    protected $guarded = ['id'];

    protected $casts = [
        'version' => 'integer',
        'byte_size' => 'integer',
        'retain_until' => 'date',
        'immutable_locked_at' => 'datetime',
        'issued_at' => 'datetime',
        'metadata' => 'array',
    ];

    private const IMMUTABLE_COLUMNS = [
        'id',
        'vault_ulid',
        'document_category',
        'title_ar',
        'subject_type',
        'subject_id',
        'source_type',
        'source_id',
        'version',
        'storage_disk',
        'storage_path',
        'mime_type',
        'byte_size',
        'sha256_hash',
        'confidentiality',
        'retention_policy_code',
        'immutable_locked_at',
        'issued_by_user_id',
        'issued_at',
        'metadata',
        'created_at',
    ];

    protected static function booted(): void
    {
        static::updating(function (ArchiveDocument $doc): void {
            foreach (self::IMMUTABLE_COLUMNS as $col) {
                if ($doc->isDirty($col)) {
                    throw new DomainException(
                        "VAULT_DOCUMENT_IMMUTABLE: لا يجوز تعديل الحقل المختوم ({$col}) في وثيقة مؤرشفة؛ أصدر نسخة جديدة."
                    );
                }
            }

            if ($doc->isDirty('retain_until')) {
                $old = $doc->getOriginal('retain_until');
                $new = $doc->retain_until;
                if ($old && (! $new || Carbon::parse($new)->lt(Carbon::parse($old)))) {
                    throw new DomainException(
                        'VAULT_RETENTION_SHORTENING_FORBIDDEN: لا يجوز تقليص مدة الاحتفاظ النظامي لوثيقة مؤرشفة.'
                    );
                }
            }
        });

        static::deleting(function (): void {
            throw new DomainException(
                'VAULT_DOCUMENT_IMMUTABLE: لا يجوز حذف الوثائق المؤرشفة من الخزنة الرقمية.'
            );
        });
    }
}
