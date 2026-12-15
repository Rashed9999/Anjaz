<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::table('operational_settings')->insertOrIgnore([
            'key'=>'governance.owner_mode','group_key'=>'governance','value_type'=>'string',
            'is_secret'=>false,'value_json'=>json_encode('solo'),'version'=>1,
            'reason'=>'Preserve configured owner direct decision policy on upgrade',
            'created_at'=>now(),'updated_at'=>now(),
        ]);
    }

    public function down(): void
    {
        // Preserve the audited choice across rollback/redeployment.
    }
};
