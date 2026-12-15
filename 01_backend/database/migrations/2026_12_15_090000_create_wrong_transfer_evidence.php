<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('wrong_transfer_evidence', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('claim_id')->index();
            $table->unsignedBigInteger('actor_id');
            $table->string('reference', 160);
            $table->string('finding', 1000);
            $table->timestamp('created_at');
        });
    }
    public function down(): void { Schema::dropIfExists('wrong_transfer_evidence'); }
};
