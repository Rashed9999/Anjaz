<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('liquidity_watches', function (Blueprint $table) {
            $table->string('currency', 3)->primary();
            $table->unsignedInteger('warning_pct');
            $table->unsignedInteger('critical_pct');
            $table->boolean('enabled');
            $table->boolean('external');
            $table->unsignedBigInteger('updated_by');
            $table->unsignedInteger('revision');
            $table->string('level')->nullable();
            $table->decimal('coverage', 38, 2)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->boolean('delivered')->nullable();
            $table->timestamp('attempted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('liquidity_watches');
    }
};
