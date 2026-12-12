<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_reviews', function (Blueprint $table) {
            $table->id();
            $table->string('topic', 64);
            $table->string('reference', 80);
            $table->string('state', 24);
            $table->unsignedBigInteger('owner_id');
            $table->string('note', 500);
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->unique(['topic', 'reference']);
        });
        Schema::create('report_digests', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->primary();
            $table->string('frequency', 16);
            $table->string('local_time', 5);
            $table->timestamp('next_run')->nullable()->index();
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->text('summary')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_digests');
        Schema::dropIfExists('report_reviews');
    }
};
