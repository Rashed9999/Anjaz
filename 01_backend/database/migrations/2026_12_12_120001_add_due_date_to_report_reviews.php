<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('report_reviews', function (Blueprint $table) {
            $table->date('due_on')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('report_reviews', function (Blueprint $table) {
            $table->dropIndex(['due_on']);
            $table->dropColumn('due_on');
        });
    }
};
