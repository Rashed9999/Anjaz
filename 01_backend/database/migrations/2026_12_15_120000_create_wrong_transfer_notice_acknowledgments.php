<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('wrong_transfer_notice_acknowledgments', function (Blueprint $table) {
            $table->unsignedBigInteger('notification_id')->primary();
            $table->unsignedBigInteger('claim_id')->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->timestamp('acknowledged_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wrong_transfer_notice_acknowledgments');
    }
};
