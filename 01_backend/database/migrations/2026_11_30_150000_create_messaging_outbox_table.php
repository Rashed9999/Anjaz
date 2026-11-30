<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AMIAL-MSG-OUTBOX-001 — **لا رسالةَ تخرج قبل أن تلتزم المعاملة.**
 *
 * إرسالُ رسالةٍ داخل معاملةٍ لم تلتزم بعد يعني: قد يصل «تم التحويل»
 * لعمليةٍ تراجعت. والـOutbox يقلب الاتجاه: تُكتب النيّة في القاعدة داخل
 * المعاملة نفسها، ويقرأها عاملٌ مستقل بعد الالتزام فقط.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('messaging_outbox')) {
            return;
        }

        Schema::create('messaging_outbox', function (Blueprint $table): void {
            $table->id();
            $table->char('message_id', 26)->unique();
            $table->string('channel', 16);
            $table->unsignedTinyInteger('priority')->default(3); // 0=حرج … 3=عام
            $table->string('template', 64)->nullable();
            $table->string('recipient', 191)->nullable();
            $table->json('payload')->nullable();
            $table->string('status', 16)->default('pending'); // pending|dispatched|failed|dead
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('last_error', 255)->nullable();
            $table->timestamp('available_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'priority', 'available_at'], 'msg_outbox_ready_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messaging_outbox');
    }
};
