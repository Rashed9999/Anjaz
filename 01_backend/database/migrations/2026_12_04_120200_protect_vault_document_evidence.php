<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER vault_documents_protect_update
                BEFORE UPDATE ON archive_documents FOR EACH ROW
                WHEN (OLD.id IS NOT NEW.id)
                  OR (OLD.vault_ulid IS NOT NEW.vault_ulid)
                  OR (OLD.document_category IS NOT NEW.document_category)
                  OR (OLD.title_ar IS NOT NEW.title_ar)
                  OR (OLD.subject_type IS NOT NEW.subject_type)
                  OR (OLD.subject_id IS NOT NEW.subject_id)
                  OR (OLD.source_type IS NOT NEW.source_type)
                  OR (OLD.source_id IS NOT NEW.source_id)
                  OR (OLD.version IS NOT NEW.version)
                  OR (OLD.storage_disk IS NOT NEW.storage_disk)
                  OR (OLD.storage_path IS NOT NEW.storage_path)
                  OR (OLD.mime_type IS NOT NEW.mime_type)
                  OR (OLD.byte_size IS NOT NEW.byte_size)
                  OR (OLD.sha256_hash IS NOT NEW.sha256_hash)
                  OR (OLD.confidentiality IS NOT NEW.confidentiality)
                  OR (OLD.retention_policy_code IS NOT NEW.retention_policy_code)
                  OR (OLD.immutable_locked_at IS NOT NEW.immutable_locked_at)
                  OR (OLD.issued_by_user_id IS NOT NEW.issued_by_user_id)
                  OR (OLD.issued_at IS NOT NEW.issued_at)
                  OR (OLD.metadata IS NOT NEW.metadata)
                  OR (OLD.created_at IS NOT NEW.created_at)
                  OR NEW.retain_until IS NULL OR NEW.retain_until < OLD.retain_until
                BEGIN
                  SELECT RAISE(ABORT, 'VAULT_DOCUMENT_IMMUTABLE');
                END");
            DB::unprepared("CREATE TRIGGER vault_documents_protect_delete
                BEFORE DELETE ON archive_documents FOR EACH ROW
                BEGIN
                  SELECT RAISE(ABORT, 'VAULT_DOCUMENT_IMMUTABLE');
                END");

            return;
        }

        // Enforce evidence preservation even for query-builder writes.
        DB::unprepared("CREATE TRIGGER vault_documents_protect_update
            BEFORE UPDATE ON archive_documents FOR EACH ROW
            BEGIN
              IF NOT (BINARY OLD.`id` <=> BINARY NEW.`id`)
                OR NOT (BINARY OLD.`vault_ulid` <=> BINARY NEW.`vault_ulid`)
                OR NOT (BINARY OLD.`document_category` <=> BINARY NEW.`document_category`)
                OR NOT (BINARY OLD.`title_ar` <=> BINARY NEW.`title_ar`)
                OR NOT (BINARY OLD.`subject_type` <=> BINARY NEW.`subject_type`)
                OR NOT (BINARY OLD.`subject_id` <=> BINARY NEW.`subject_id`)
                OR NOT (BINARY OLD.`source_type` <=> BINARY NEW.`source_type`)
                OR NOT (BINARY OLD.`source_id` <=> BINARY NEW.`source_id`)
                OR NOT (BINARY OLD.`version` <=> BINARY NEW.`version`)
                OR NOT (BINARY OLD.`storage_disk` <=> BINARY NEW.`storage_disk`)
                OR NOT (BINARY OLD.`storage_path` <=> BINARY NEW.`storage_path`)
                OR NOT (BINARY OLD.`mime_type` <=> BINARY NEW.`mime_type`)
                OR NOT (BINARY OLD.`byte_size` <=> BINARY NEW.`byte_size`)
                OR NOT (BINARY OLD.`sha256_hash` <=> BINARY NEW.`sha256_hash`)
                OR NOT (BINARY OLD.`confidentiality` <=> BINARY NEW.`confidentiality`)
                OR NOT (BINARY OLD.`retention_policy_code` <=> BINARY NEW.`retention_policy_code`)
                OR NOT (BINARY OLD.`immutable_locked_at` <=> BINARY NEW.`immutable_locked_at`)
                OR NOT (BINARY OLD.`issued_by_user_id` <=> BINARY NEW.`issued_by_user_id`)
                OR NOT (BINARY OLD.`issued_at` <=> BINARY NEW.`issued_at`)
                OR NOT (BINARY OLD.`metadata` <=> BINARY NEW.`metadata`)
                OR NOT (BINARY OLD.`created_at` <=> BINARY NEW.`created_at`)
                OR NEW.retain_until IS NULL OR NEW.retain_until < OLD.retain_until
              THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'VAULT_DOCUMENT_IMMUTABLE';
              END IF;
            END");
        DB::unprepared("CREATE TRIGGER vault_documents_protect_delete
            BEFORE DELETE ON archive_documents FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'VAULT_DOCUMENT_IMMUTABLE'");
    }

    public function down(): void
    {
        if (DB::table('archive_documents')->exists()) {
            throw new RuntimeException('Do not remove evidence protection from a populated vault.');
        }
        DB::unprepared('DROP TRIGGER IF EXISTS vault_documents_protect_delete');
        DB::unprepared('DROP TRIGGER IF EXISTS vault_documents_protect_update');
    }
};
