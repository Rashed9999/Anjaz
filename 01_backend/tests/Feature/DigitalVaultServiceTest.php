<?php

namespace Tests\Feature;

use App\Models\EMoney;
use App\Models\User;
use App\Models\Vault\ArchiveDocument;
use App\Services\AccountClosureService;
use App\Services\Vault\DigitalVaultService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * AMIAL-VAULT-001 — اختبارات الخزنة الرقمية ونواة الجداول الستة.
 */
class DigitalVaultServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_deposit_versions_sequentially_verifies_sha256_and_logs_pii_access(): void
    {
        Storage::fake('private');
        $vault = app(DigitalVaultService::class);
        $customer = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1]);
        $auditor = User::factory()->create(['type' => ADMIN_TYPE, 'is_active' => 1]);

        $v1 = $vault->depositContent(
            category: 'statement',
            titleAr: 'كشف حساب شهر نوفمبر',
            subjectType: 'user',
            subjectId: $customer->id,
            sourceType: 'statement_period',
            sourceId: $customer->id . ':2026-11',
            rawBytes: 'PDF-BINARY-V1',
            mimeType: 'application/pdf',
            extension: 'pdf',
            confidentiality: 'confidential',
            issuedByUserId: $auditor->id,
        );

        $v2 = $vault->depositContent(
            category: 'statement',
            titleAr: 'كشف حساب شهر نوفمبر — نسخة مصححة',
            subjectType: 'user',
            subjectId: $customer->id,
            sourceType: 'statement_period',
            sourceId: $customer->id . ':2026-11',
            rawBytes: 'PDF-BINARY-V2-UPDATED',
            mimeType: 'application/pdf',
            extension: 'pdf',
            confidentiality: 'confidential',
            issuedByUserId: $auditor->id,
        );

        $this->assertSame(1, $v1->version);
        $this->assertSame(2, $v2->version);
        $this->assertNotSame($v1->storage_path, $v2->storage_path);
        $this->assertSame(hash('sha256', 'PDF-BINARY-V1'), $v1->sha256_hash);
        $this->assertTrue($vault->verifyIntegrity($v1)['valid']);

        $read = $vault->readContent($v1, $auditor->id, 'مراجعة مطابقة سنوية');
        $this->assertSame('PDF-BINARY-V1', $read['content']);

        $this->assertDatabaseHas('pii_access_logs', [
            'actor_user_id' => $auditor->id,
            'subject_type' => 'archive_document',
            'subject_id' => $v1->id,
            'access_type' => 'download',
        ]);
    }

    public function test_tampering_with_blob_on_disk_is_detected_and_blocks_reading(): void
    {
        Storage::fake('private');
        $vault = app(DigitalVaultService::class);
        $auditor = User::factory()->create(['type' => ADMIN_TYPE, 'is_active' => 1]);

        $doc = $vault->depositContent(
            category: 'settlement_sheet',
            titleAr: 'محضر تسوية وكيل',
            subjectType: 'agent',
            subjectId: 99,
            sourceType: 'agent_settlement',
            sourceId: 501,
            rawBytes: 'ORIGINAL-SIGNED-SETTLEMENT',
            mimeType: 'application/pdf',
            extension: 'pdf',
        );

        // العبث بالملف المخزّن على القرص مباشرة
        Storage::disk('private')->put($doc->storage_path, 'TAMPERED-SETTLEMENT-DATA');

        $check = $vault->verifyIntegrity($doc);
        $this->assertFalse($check['valid']);
        $this->assertSame('SHA256_MISMATCH', $check['reason']);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/VAULT_INTEGRITY_VIOLATION/');
        $vault->readContent($doc, $auditor->id, 'اختبار قراءة ملف معبوث به');
    }

    public function test_archive_document_is_append_only_and_forbids_mutation_or_deletion(): void
    {
        Storage::fake('private');
        $vault = app(DigitalVaultService::class);

        $doc = $vault->depositContent(
            category: 'receipt',
            titleAr: 'إيصال تحويل',
            subjectType: 'user',
            subjectId: 12,
            sourceType: 'receipt',
            sourceId: 88,
            rawBytes: 'RECEIPT-CONTENT',
        );

        try {
            $doc->update(['sha256_hash' => str_repeat('0', 64)]);
            $this->fail('كان يجب منع تعديل بصمة وثيقة مؤرشفة');
        } catch (DomainException $e) {
            $this->assertStringContainsString('VAULT_DOCUMENT_IMMUTABLE', $e->getMessage());
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/VAULT_DOCUMENT_IMMUTABLE/');
        $doc->delete();
    }

    public function test_index_existing_file_is_idempotent_and_closure_deposits_sealed_certificate(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('receipts/rcp_777.pdf', 'EXISTING-RECEIPT-PDF');

        $vault = app(DigitalVaultService::class);
        $customer = User::factory()->create(['type' => CUSTOMER_TYPE, 'is_active' => 1]);
        $admin = User::factory()->create(['type' => ADMIN_TYPE, 'is_active' => 1]);

        $d1 = $vault->indexExistingFile(
            category: 'receipt',
            titleAr: 'إيصال رقم 777',
            subjectType: 'user',
            subjectId: $customer->id,
            sourceType: 'receipt',
            sourceId: 777,
            storageDisk: 'private',
            storagePath: 'receipts/rcp_777.pdf',
        );
        $d2 = $vault->indexExistingFile(
            category: 'receipt',
            titleAr: 'إيصال رقم 777',
            subjectType: 'user',
            subjectId: $customer->id,
            sourceType: 'receipt',
            sourceId: 777,
            storageDisk: 'private',
            storagePath: 'receipts/rcp_777.pdf',
        );

        $this->assertSame($d1->id, $d2->id, 'الفهرسة المتكررة لنفس الملف بنفس البصمة يجب ألا تنشئ نسخة مكررة');

        EMoney::where('user_id', $customer->id)->update([
            'current_balance' => '0.0000',
            'held_balance' => '0.0000',
            'pending_balance' => '0.0000',
        ]);
        \Illuminate\Support\Facades\DB::table('ledger_accounts')
            ->where('owner_user_id', $customer->id)
            ->update(['current_balance' => '0.0000']);

        app(AccountClosureService::class)->close($customer, 'إغلاق نظامي موثّق بالخزنة', $admin->id);

        $cert = ArchiveDocument::where('document_category', 'closure_dossier')
            ->where('subject_type', 'user')
            ->where('subject_id', (string) $customer->id)
            ->first();

        $this->assertNotNull($cert, 'إغلاق الحساب يجب أن يودع شهادة إغلاق مختومة في الخزنة تلقائياً');
        $this->assertTrue($vault->verifyIntegrity($cert)['valid']);
    }
    public function test_document_download_fails_closed_when_audit_cannot_be_recorded(): void
    {
        Storage::fake('private');
        $vault = app(DigitalVaultService::class);
        $doc = $vault->depositContent(
            category: 'receipt', titleAr: 'إيصال اختبار',
            subjectType: 'user', subjectId: 12,
            sourceType: 'receipt', sourceId: 'audit-fail',
            rawBytes: 'PRIVATE-CONTENT',
        );
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('VAULT_AUDIT_UNAVAILABLE');
        // Actor 0 cannot satisfy the audit foreign key.
        $vault->readContent($doc, 0, 'اختبار منع التنزيل غير المسجل');
    }

    public function test_raw_database_writes_cannot_mutate_or_delete_sealed_document(): void
    {
        Storage::fake('private');
        $doc = app(DigitalVaultService::class)->depositContent(
            category: 'receipt', titleAr: 'إيصال اختبار',
            subjectType: 'user', subjectId: 12,
            sourceType: 'receipt', sourceId: 'raw-write',
            rawBytes: 'SEALED-CONTENT',
        );
        foreach ([
            fn () => \Illuminate\Support\Facades\DB::table('archive_documents')->where('id', $doc->id)->update(['sha256_hash' => str_repeat('0', 64)]),
            fn () => \Illuminate\Support\Facades\DB::table('archive_documents')->where('id', $doc->id)->delete(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Direct DML must not bypass archive protection');
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertStringContainsString('VAULT_DOCUMENT_IMMUTABLE', $e->getMessage());
            }
        }
        $this->assertDatabaseHas('archive_documents', ['id' => $doc->id, 'sha256_hash' => $doc->sha256_hash]);
    }

}
