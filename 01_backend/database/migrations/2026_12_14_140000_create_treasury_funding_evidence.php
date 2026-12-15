<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-OWNER-CONTROL-360 · C — **دليلُ تمويلٍ قبل خلقِ المال.**
 *
 * كان الإصدارُ الفرديّ المحروس يقبل «مرجعًا» نصّيًّا لا يتجاوز 120 حرفًا،
 * ويقول التعليقُ نفسُه إنّ «المرجعَ ليس إثباتَ وصولِ الأموال». فيكفي أن
 * يكتب المالك `BANK-123` ليُخلق رصيدٌ في محفظة المنصّة بلا مستندٍ ولا
 * مطابقةٍ لكشف بنك.
 *
 * فهذا الجدولُ يجعل الدليلَ كائنًا له هويّة: مرجعٌ فريدٌ لكلّ مصدر، ومبلغٌ
 * وعملةٌ، وتاريخُ استلام، وبصمةُ المستند (sha256)، ومن سجّله، ومن تحقّق
 * منه (شخصٌ آخر)، وهل استُهلك في إصدارٍ بعينه.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('treasury_funding_evidence')) {
            return;
        }

        Schema::create('treasury_funding_evidence', function (Blueprint $table) {
            $table->id();
            $table->string('evidence_ulid', 26)->unique();
            $table->string('funding_source', 40);
            $table->string('reference', 120);
            $table->decimal('amount', 24, 4);
            $table->string('currency', 3)->default('YER');
            $table->date('received_at');
            $table->char('document_hash', 64);
            $table->string('document_path', 500)->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignId('recorded_by_admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('verified_by_admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->string('consumed_entry_ulid', 26)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            // مرجعٌ واحدٌ لكلّ مصدر: لا يُسجَّل مستندُ توريدٍ مرّتين.
            $table->unique(['funding_source', 'reference'], 'treasury_evidence_source_reference_unique');
            $table->index(['status', 'currency'], 'treasury_evidence_status_currency_idx');
        });
    }

    public function down(): void
    {
        // لا يُحذف جدولٌ فيه أدلّةٌ استُهلكت في إصداراتٍ منشورة: الأثرُ
        // الماليّ لا يُمحى بتراجُع هجرة.
        if (Schema::hasTable('treasury_funding_evidence')
            && \Illuminate\Support\Facades\DB::table('treasury_funding_evidence')->where('status', 'consumed')->exists()) {
            throw new RuntimeException(
                'AMIAL-OWNER-CONTROL-360: funding evidence already consumed by posted issuances; refusing to drop'
            );
        }

        Schema::dropIfExists('treasury_funding_evidence');
    }
};
