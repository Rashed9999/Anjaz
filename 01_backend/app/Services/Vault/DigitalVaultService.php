<?php

namespace App\Services\Vault;

use App\Models\Vault\ArchiveDocument;
use App\Models\Vault\ArchiveRecordLink;
use App\Services\AuditService;
use App\Services\PiiAccessAuditService;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * AMIAL-VAULT-001 — الخزنة الرقمية المؤسسية (Digital Vault).
 *
 * تدير إيداع المستندات المالية والرقابية وفهرسة الملفات الموجودة مسبقاً
 * دون نسخها، مع بصمة SHA-256 إلزامية، وإصدارات متسلسلة غير قابلة للاستبدال،
 * وسياسة احتفاظ نظامي، وتسجيل كل اطلاع في `pii_access_logs`.
 */
class DigitalVaultService
{
    private const CATEGORY_POLICY_MAP = [
        'receipt' => 'RET_RECEIPTS_10Y',
        'statement' => 'RET_LEDGER_10Y',
        'registration_dossier' => 'RET_KYC_10Y',
        'closure_dossier' => 'RET_KYC_10Y',
        'kyc_artifact' => 'RET_KYC_10Y',
        'agent_contract' => 'RET_AGENT_10Y',
        'settlement_sheet' => 'RET_AGENT_10Y',
        'investigation_minutes' => 'RET_DISPUTES_7Y',
    ];

    public function __construct(
        private readonly AuditService $audit,
        private readonly PiiAccessAuditService $piiAudit,
    ) {}

    /**
     * إيداع محتوى رقمي جديد (PDF / JSON / صورة موقّعة) في قرص الخزنة مع ختمه بـ SHA-256.
     *
     * @param array<string,mixed> $metadata
     */
    public function depositContent(
        string $category,
        string $titleAr,
        string $subjectType,
        string|int $subjectId,
        string $sourceType,
        string|int $sourceId,
        string $rawBytes,
        string $mimeType = 'application/pdf',
        string $extension = 'pdf',
        string $confidentiality = 'confidential',
        ?int $issuedByUserId = null,
        array $metadata = [],
    ): ArchiveDocument {
        if ($rawBytes === '') {
            throw new DomainException('VAULT_EMPTY_DOCUMENT: لا يجوز إيداع مستند فارغ في الخزنة الرقمية.');
        }

        $diskName = (string) config('amial_vault.disk', 'private');
        $prefix = trim((string) config('amial_vault.root_prefix', 'vault'), '/');
        $ulid = (string) Str::ulid();
        $sha256 = hash('sha256', $rawBytes);
        $byteSize = strlen($rawBytes);
        $policyCode = self::CATEGORY_POLICY_MAP[$category] ?? 'RET_LEDGER_10Y';
        $retainUntil = $this->resolveRetainUntil($policyCode);

        $doc = DB::transaction(function () use (
            $category,
            $titleAr,
            $subjectType,
            $subjectId,
            $sourceType,
            $sourceId,
            $rawBytes,
            $mimeType,
            $extension,
            $confidentiality,
            $issuedByUserId,
            $metadata,
            $diskName,
            $prefix,
            $ulid,
            $sha256,
            $byteSize,
            $policyCode,
            $retainUntil,
        ): ArchiveDocument {
            $nextVersion = ((int) DB::table('archive_documents')
                ->where('document_category', $category)
                ->where('source_type', $sourceType)
                ->where('source_id', (string) $sourceId)
                ->lockForUpdate()
                ->max('version')) + 1;

            $cleanExt = preg_replace('/[^a-z0-9]/i', '', $extension) ?: 'bin';
            $now = now();
            $path = sprintf(
                '%s/%s/%s/%s/%s_v%d.%s',
                $prefix,
                $now->format('Y'),
                $now->format('m'),
                preg_replace('/[^a-z0-9_\-]/i', '_', $category),
                $ulid,
                $nextVersion,
                $cleanExt
            );

            $stored = Storage::disk($diskName)->put($path, $rawBytes);
            if (! $stored) {
                throw new DomainException('VAULT_STORAGE_WRITE_FAILED: تعذّر حفظ الوثيقة في قرص الخزنة.');
            }

            $document = ArchiveDocument::create([
                'vault_ulid' => $ulid,
                'document_category' => $category,
                'title_ar' => mb_substr(trim($titleAr), 0, 200),
                'subject_type' => $subjectType,
                'subject_id' => (string) $subjectId,
                'source_type' => $sourceType,
                'source_id' => (string) $sourceId,
                'version' => $nextVersion,
                'storage_disk' => $diskName,
                'storage_path' => $path,
                'mime_type' => $mimeType,
                'byte_size' => $byteSize,
                'sha256_hash' => $sha256,
                'confidentiality' => $confidentiality,
                'retention_policy_code' => $policyCode,
                'retain_until' => $retainUntil->toDateString(),
                'immutable_locked_at' => $now,
                'issued_by_user_id' => $issuedByUserId,
                'issued_at' => $now,
                'metadata' => $metadata,
            ]);

            $this->linkProven(
                fromType: $sourceType,
                fromId: (string) $sourceId,
                toType: 'archive_document',
                toId: (string) $document->id,
                relationType: 'archived_as_document',
            );

            return $document;
        });

        $this->audit->record([
            'actor_type' => $issuedByUserId ? 'admin' : 'system',
            'actor_user_id' => $issuedByUserId,
            'subject_type' => $subjectType,
            'subject_id' => (string) $subjectId,
            'action' => 'VAULT_DOCUMENT_DEPOSITED',
            'decision_code' => 'VAULT_SEALED',
            'severity' => 'info',
            'context' => [
                'vault_ulid' => $doc->vault_ulid,
                'category' => $category,
                'version' => $doc->version,
                'sha256' => $doc->sha256_hash,
                'retain_until' => $doc->retain_until?->toDateString(),
            ],
        ]);

        return $doc;
    }

    /**
     * فهرسة ملف مخزّن مسبقاً (مثل إيصال PDF أو وثيقة هوية) في الخزنة دون تكرار محتواه على القرص.
     *
     * @param array<string,mixed> $metadata
     */
    public function indexExistingFile(
        string $category,
        string $titleAr,
        string $subjectType,
        string|int $subjectId,
        string $sourceType,
        string|int $sourceId,
        string $storageDisk,
        string $storagePath,
        string $mimeType = 'application/pdf',
        string $confidentiality = 'confidential',
        ?int $issuedByUserId = null,
        array $metadata = [],
    ): ArchiveDocument {
        $disk = Storage::disk($storageDisk);
        if (! $disk->exists($storagePath)) {
            throw new DomainException('VAULT_SOURCE_FILE_MISSING: الملف المراد فهرسته غير موجود على القرص المحدّد.');
        }

        $rawBytes = (string) $disk->get($storagePath);
        $sha256 = hash('sha256', $rawBytes);
        $byteSize = strlen($rawBytes);

        // منع إعادة فهرسة نفس الملف بنفس البصمة لنفس المصدر
        $existing = ArchiveDocument::query()
            ->where('document_category', $category)
            ->where('source_type', $sourceType)
            ->where('source_id', (string) $sourceId)
            ->where('sha256_hash', $sha256)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $policyCode = self::CATEGORY_POLICY_MAP[$category] ?? 'RET_LEDGER_10Y';
        $retainUntil = $this->resolveRetainUntil($policyCode);

        return DB::transaction(function () use (
            $category,
            $titleAr,
            $subjectType,
            $subjectId,
            $sourceType,
            $sourceId,
            $storageDisk,
            $storagePath,
            $mimeType,
            $confidentiality,
            $issuedByUserId,
            $metadata,
            $sha256,
            $byteSize,
            $policyCode,
            $retainUntil,
        ): ArchiveDocument {
            $nextVersion = ((int) DB::table('archive_documents')
                ->where('document_category', $category)
                ->where('source_type', $sourceType)
                ->where('source_id', (string) $sourceId)
                ->lockForUpdate()
                ->max('version')) + 1;

            $now = now();
            $doc = ArchiveDocument::create([
                'vault_ulid' => (string) Str::ulid(),
                'document_category' => $category,
                'title_ar' => mb_substr(trim($titleAr), 0, 200),
                'subject_type' => $subjectType,
                'subject_id' => (string) $subjectId,
                'source_type' => $sourceType,
                'source_id' => (string) $sourceId,
                'version' => $nextVersion,
                'storage_disk' => $storageDisk,
                'storage_path' => $storagePath,
                'mime_type' => $mimeType,
                'byte_size' => $byteSize,
                'sha256_hash' => $sha256,
                'confidentiality' => $confidentiality,
                'retention_policy_code' => $policyCode,
                'retain_until' => $retainUntil->toDateString(),
                'immutable_locked_at' => $now,
                'issued_by_user_id' => $issuedByUserId,
                'issued_at' => $now,
                'metadata' => $metadata,
            ]);

            $this->linkProven(
                fromType: $sourceType,
                fromId: (string) $sourceId,
                toType: 'archive_document',
                toId: (string) $doc->id,
                relationType: 'archived_as_document',
            );

            return $doc;
        });
    }

    /**
     * التحقق من سلامة بصمة الوثيقة (SHA-256) وحجمها على القرص مقارنة بالسجل المختوم.
     *
     * @return array{valid:bool,expected_sha256:string,actual_sha256:?string,reason:?string}
     */
    public function verifyIntegrity(ArchiveDocument $document): array
    {
        $disk = Storage::disk($document->storage_disk);
        if (! $disk->exists($document->storage_path)) {
            return [
                'valid' => false,
                'expected_sha256' => $document->sha256_hash,
                'actual_sha256' => null,
                'reason' => 'MISSING_BLOB',
            ];
        }

        $bytes = (string) $disk->get($document->storage_path);
        $actualSha = hash('sha256', $bytes);

        if (! hash_equals($document->sha256_hash, $actualSha)) {
            return [
                'valid' => false,
                'expected_sha256' => $document->sha256_hash,
                'actual_sha256' => $actualSha,
                'reason' => 'SHA256_MISMATCH',
            ];
        }

        if (strlen($bytes) !== (int) $document->byte_size) {
            return [
                'valid' => false,
                'expected_sha256' => $document->sha256_hash,
                'actual_sha256' => $actualSha,
                'reason' => 'BYTE_SIZE_MISMATCH',
            ];
        }

        return [
            'valid' => true,
            'expected_sha256' => $document->sha256_hash,
            'actual_sha256' => $actualSha,
            'reason' => null,
        ];
    }

    /**
     * قراءة محتوى وثيقة من الخزنة مع التحقق من سلامة بصمتها وتسجيل الوصول في `pii_access_logs`.
     *
     * @return array{content:string,mime_type:string,vault_ulid:string,sha256_hash:string}
     */
    public function readContent(ArchiveDocument $document, int $actorUserId, string $accessReason): array
    {
        // Hash exactly the bytes returned, not a second read of a mutable path.
        $disk = Storage::disk($document->storage_disk);
        if (! $disk->exists($document->storage_path)) {
            throw new DomainException('VAULT_INTEGRITY_VIOLATION: الوثيقة غير موجودة.');
        }
        $bytes = $disk->get($document->storage_path);
        if (! is_string($bytes)
            || ! hash_equals($document->sha256_hash, hash('sha256', $bytes))
            || strlen($bytes) !== (int) $document->byte_size) {
            throw new DomainException('VAULT_INTEGRITY_VIOLATION: فشلت مطابقة البصمة الرقمية للوثيقة.');
        }

        $this->piiAudit->logAccess(
            actorUserId: $actorUserId,
            subjectType: 'archive_document',
            subjectId: (int) $document->id,
            fieldName: 'vault:' . $document->document_category . ':' . $document->confidentiality,
            accessType: 'download',
            accessReason: $accessReason,
            requireRecorded: true,
        );

        return [
            'content' => $bytes,
            'mime_type' => $document->mime_type,
            'vault_ulid' => $document->vault_ulid,
            'sha256_hash' => $document->sha256_hash,
        ];
    }

    public function linkProven(
        string $fromType,
        string $fromId,
        string $toType,
        string $toId,
        string $relationType,
        array $metadata = [],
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
                'certainty' => 'proven_accounting',
                'confidence_basis' => 'direct_system_reference',
                'metadata' => $metadata ?: null,
                'created_at' => now(),
            ]
        );
    }

    private function resolveRetainUntil(string $policyCode): Carbon
    {
        $years = (int) config('amial_vault.default_retention_years', 10);

        if (Schema::hasTable('archive_retention_policies')) {
            $configured = DB::table('archive_retention_policies')
                ->where('policy_code', $policyCode)
                ->where('is_active', true)
                ->value('min_retention_years');
            if ($configured !== null && (int) $configured > 0) {
                $years = (int) $configured;
            }
        }

        return now()->addYears($years);
    }
}
