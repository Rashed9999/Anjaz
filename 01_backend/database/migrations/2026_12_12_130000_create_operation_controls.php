<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('operation_controls', function (Blueprint $t) {
            $t->string('scope', 120)->primary();
            $t->unsignedInteger('revision')->default(0);
            $t->text('settings')->nullable();
            $t->text('proposal')->nullable();
            $t->unsignedBigInteger('maker')->nullable();
            $t->string('reason', 255)->nullable();
            $t->timestamps();
        });
        Schema::create('operation_files', function (Blueprint $t) {
            $t->id();
            $t->string('area', 32);
            $t->string('reference', 100);
            $t->unsignedBigInteger('owner_id')->index();
            $t->string('state', 24);
            $t->date('due_on')->index();
            $t->unsignedInteger('revision');
            $t->timestamps();
            $t->unique(['area', 'reference']);
        });
        Schema::create('operation_file_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('file_id')->constrained('operation_files');
            $t->unsignedBigInteger('actor_id');
            $t->string('action', 32);
            $t->text('note');
            $t->string('path')->nullable();
            $t->string('digest', 64)->nullable();
            $t->timestamps();
        });
        Schema::create('operation_alerts', function (Blueprint $t) {
            $t->string('fingerprint', 64)->primary();
            $t->string('area', 32)->index();
            $t->string('message');
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operation_alerts');
        Schema::dropIfExists('operation_file_events');
        Schema::dropIfExists('operation_files');
        Schema::dropIfExists('operation_controls');
    }
};
