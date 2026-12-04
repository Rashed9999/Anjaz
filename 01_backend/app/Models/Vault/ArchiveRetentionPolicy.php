<?php

namespace App\Models\Vault;

use Illuminate\Database\Eloquent\Model;

class ArchiveRetentionPolicy extends Model
{
    protected $table = 'archive_retention_policies';

    protected $guarded = ['id'];

    protected $casts = [
        'hot_days' => 'integer',
        'warm_days' => 'integer',
        'min_retention_years' => 'integer',
        'allow_purge_after_expiry' => 'boolean',
        'is_active' => 'boolean',
    ];
}
