<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-VAULT-001 — نواة جداول الأرشيف المصرفي المركزي (AMIAL VAULT) بلا تكرار.
 *
 * تنشئ الجداول الستة الرشيقة فوق الدفتر المزدوج وسلسلة التدقيق القائمة، وتضيف
 * أعمدة البصمة والموافقة الثنائية إلى جدول `report_exports` بدلاً من تكراره.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('archive_retention_policies')) {
            Schema::create('archive_retention_policies', function (Blueprint $table): void {
                $table->id();
                $table->string('policy_code', 48)->unique();
                $table->string('record_domain', 48)->index();
                $table->string('label_ar', 160);
                $table->unsignedInteger('hot_days')->default(365);
                $table->unsignedInteger('warm_days')->default(1825);
                $table->unsignedSmallInteger('min_retention_years')->default(10);
                $table->boolean('allow_purge_after_expiry')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });

            $now = now();
            DB::table('archive_retention_policies')->insert([
                [
                    'policy_code' => 'RET_LEDGER_10Y',
                    'record_domain' => 'ledger',
                    'label_ar' => 'القيود المحاسبية وكشوف الحساب (10 سنوات)',
                    'hot_days' => 730,
                    'warm_days' => 2920,
                    'min_retention_years' => 10,
                    'allow_purge_after_expiry' => false,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'policy_code' => 'RET_KYC_10Y',
                    'record_domain' => 'kyc',
                    'label_ar' => 'ملفات فتح الحساب ووثائق الهوية وإغلاق الحساب (10 سنوات)',
                    'hot_days' => 730,
                    'warm_days' => 2920,
                    'min_retention_years' => 10,
                    'allow_purge_after_expiry' => false,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'policy_code' => 'RET_RECEIPTS_10Y',
                    'record_domain' => 'receipts',
                    'label_ar' => 'الإيصالات والسندات المالية (10 سنوات)',
                    'hot_days' => 365,
                    'warm_days' => 3285,
                    'min_retention_years' => 10,
                    'allow_purge_after_expiry' => false,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'policy_code' => 'RET_AGENT_10Y',
                    'record_domain' => 'agent_settlements',
                    'label_ar' => 'عقود الوكلاء والورديات والتسويات اليومية (10 سنوات)',
                    'hot_days' => 365,
                    'warm_days' => 3285,
                    'min_retention_years' => 10,
                    'allow_purge_after_expiry' => false,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'policy_code' => 'RET_AUDIT_10Y',
                    'record_domain' => 'audit_logs',
                    'label_ar' => 'سجلات التدقيق والامتثال ومكافحة غسل الأموال (10 سنوات)',
                    'hot_days' => 730,
                    'warm_days' => 2920,
                    'min_retention_years' => 10,
                    'allow_purge_after_expiry' => false,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'policy_code' => 'RET_DISPUTES_7Y',
                    'record_domain' => 'support_disputes',
                    'label_ar' => 'النزاعات المالية ومحاضر التحقيق (7 سنوات)',
                    'hot_days' => 365,
                    'warm_days' => 2190,
                    'min_retention_years' => 7,
                    'allow_purge_after_expiry' => false,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }

        if (! Schema::hasTable('archive_documents')) {
            Schema::create('archive_documents', function (Blueprint $table): void {
                $table->id();
                $table->string('vault_ulid', 26)->unique();
                $table->string('document_category', 48)->index();
                $table->string('title_ar', 200);
                $table->string('subject_type', 48);
                $table->string('subject_id', 64);
                $table->string('source_type', 48);
                $table->string('source_id', 64);
                $table->unsignedInteger('version')->default(1);
                $table->string('storage_disk', 32)->default('private');
                $table->string('storage_path', 500);
                $table->string('mime_type', 96);
                $table->unsignedBigInteger('byte_size');
                $table->char('sha256_hash', 64)->index();
                $table->string('confidentiality', 32)->default('confidential')->index();
                $table->string('retention_policy_code', 48)->default('RET_LEDGER_10Y');
                $table->date('retain_until')->index();
                $table->timestamp('immutable_locked_at')->nullable();
                $table->unsignedBigInteger('issued_by_user_id')->nullable();
                $table->timestamp('issued_at')->useCurrent();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['subject_type', 'subject_id', 'issued_at'], 'vault_docs_subject_idx');
                $table->unique(
                    ['document_category', 'source_type', 'source_id', 'version'],
                    'vault_docs_source_ver_uniq'
                );
            });
        }

        if (! Schema::hasTable('archive_record_links')) {
            Schema::create('archive_record_links', function (Blueprint $table): void {
                $table->id();
                $table->string('from_type', 48);
                $table->string('from_id', 64);
                $table->string('to_type', 48);
                $table->string('to_id', 64);
                $table->string('relation_type', 48);
                $table->enum('certainty', ['proven_accounting', 'analytical_heuristic'])
                    ->default('proven_accounting');
                $table->string('confidence_basis', 200)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['from_type', 'from_id'], 'vault_links_from_idx');
                $table->index(['to_type', 'to_id'], 'vault_links_to_idx');
                $table->unique(
                    ['from_type', 'from_id', 'to_type', 'to_id', 'relation_type'],
                    'vault_links_edge_uniq'
                );
            });
        }

        if (! Schema::hasTable('archive_balance_snapshots')) {
            Schema::create('archive_balance_snapshots', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('ledger_account_id');
                $table->unsignedBigInteger('owner_user_id')->nullable()->index();
                $table->string('currency', 8)->default('YER');
                $table->date('snapshot_date')->index();
                $table->decimal('closing_balance', 24, 4);
                $table->unsignedBigInteger('last_entry_line_id')->nullable();
                $table->unsignedInteger('entries_count')->default(0);
                $table->char('snapshot_hash', 64);
                $table->timestamps();

                $table->unique(['ledger_account_id', 'snapshot_date'], 'vault_snap_acc_date_uniq');
                $table->foreign('ledger_account_id')
                    ->references('id')->on('ledger_accounts')
                    ->onDelete('restrict');
            });
        }

        if (! Schema::hasTable('archive_legal_holds')) {
            Schema::create('archive_legal_holds', function (Blueprint $table): void {
                $table->id();
                $table->string('hold_ulid', 26)->unique();
                $table->string('subject_type', 48);
                $table->string('subject_id', 64);
                $table->enum('status', ['pending_approval', 'active', 'released', 'rejected'])
                    ->default('pending_approval')->index();
                $table->text('reason_ar');
                $table->string('case_reference', 96)->nullable();
                $table->unsignedBigInteger('place_approval_request_id')->nullable();
                $table->unsignedBigInteger('release_approval_request_id')->nullable();
                $table->unsignedBigInteger('placed_by_user_id');
                $table->unsignedBigInteger('released_by_user_id')->nullable();
                $table->timestamp('placed_at')->nullable();
                $table->timestamp('released_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();

                $table->index(['subject_type', 'subject_id', 'status'], 'vault_holds_subject_status_idx');
            });
        }

        if (! Schema::hasTable('archive_integrity_runs')) {
            Schema::create('archive_integrity_runs', function (Blueprint $table): void {
                $table->id();
                $table->string('run_ulid', 26)->unique();
                $table->string('scope', 40)->index();
                $table->enum('status', ['running', 'passed', 'diverged', 'failed'])->default('running')->index();
                $table->unsignedInteger('checked_count')->default(0);
                $table->unsignedInteger('mismatch_count')->default(0);
                $table->char('manifest_sha256', 64)->nullable();
                $table->json('findings')->nullable();
                $table->unsignedBigInteger('triggered_by_user_id')->nullable();
                $table->timestamp('started_at')->useCurrent();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('report_exports')) {
            Schema::table('report_exports', function (Blueprint $table): void {
                if (! Schema::hasColumn('report_exports', 'approval_request_id')) {
                    $table->unsignedBigInteger('approval_request_id')->nullable()->after('requested_by_user_id');
                }
                if (! Schema::hasColumn('report_exports', 'sha256_hash')) {
                    $table->char('sha256_hash', 64)->nullable()->after('file_size');
                }
                if (! Schema::hasColumn('report_exports', 'classification')) {
                    $table->string('classification', 32)->default('internal')->after('format');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('report_exports')) {
            Schema::table('report_exports', function (Blueprint $table): void {
                $cols = array_values(array_filter(
                    ['approval_request_id', 'sha256_hash', 'classification'],
                    fn (string $c) => Schema::hasColumn('report_exports', $c)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        Schema::dropIfExists('archive_integrity_runs');
        Schema::dropIfExists('archive_legal_holds');
        Schema::dropIfExists('archive_balance_snapshots');
        Schema::dropIfExists('archive_record_links');
        Schema::dropIfExists('archive_documents');
        Schema::dropIfExists('archive_retention_policies');
    }
};
