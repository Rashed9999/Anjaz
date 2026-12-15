<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('wrong_transfer_abuse_accounts', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id')->primary();
            $t->string('state', 24)->index();
            $t->string('last_claim_ulid', 26)->nullable();
            $t->text('reason');
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('wrong_transfer_abuse_findings', function (Blueprint $t) {
            $t->unsignedBigInteger('claim_id')->primary();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedBigInteger('actor_id');
            $t->text('note');
            $t->json('evidence_ids');
            $t->timestamp('created_at');
        });
    }
    public function down(): void {
        Schema::dropIfExists('wrong_transfer_abuse_findings');
        Schema::dropIfExists('wrong_transfer_abuse_accounts');
    }
};
