<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('wrong_transfer_protections', function (Blueprint $t) {
            $t->unsignedBigInteger('claim_id')->primary();
            $t->string('state', 20)->default('paused');
            $t->text('objection')->nullable();
            $t->boolean('pending')->default(false);
            $t->decimal('daily_cap', 24, 4)->default(0);
            $t->decimal('protected_floor', 24, 4)->default(0);
            $t->date('collection_day')->nullable();
            $t->decimal('collected_today', 24, 4)->default(0);
            $t->timestamp('authorized_at')->nullable();
            $t->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('wrong_transfer_protections'); }
};
