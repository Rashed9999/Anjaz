<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE pii_access_logs MODIFY access_type ENUM('view','decrypt_file','export','search','download') NOT NULL");
    }

    public function down(): void
    {
        // Do not erase or silently reclassify historical download evidence.
        if (DB::table('pii_access_logs')->where('access_type', 'download')->exists()) {
            throw new RuntimeException('Vault download audit history must be preserved.');
        }
        DB::statement("ALTER TABLE pii_access_logs MODIFY access_type ENUM('view','decrypt_file','export','search') NOT NULL");
    }
};
