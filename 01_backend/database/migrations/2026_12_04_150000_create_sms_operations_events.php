<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_operations_events', function (Blueprint $table) {
            $table->id();
            $table->ulid('attempt_id');
            $table->string('event', 24);
            $table->string('template_version', 32)->nullable();
            $table->char('provider_reference_hash', 64)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('created_at');
            $table->unique(['attempt_id', 'event']);
            $table->index(['created_at', 'event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_operations_events');
    }
};
