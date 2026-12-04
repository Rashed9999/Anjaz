<?php

namespace App\Models\Vault;

use Illuminate\Database\Eloquent\Model;

class ArchiveIntegrityRun extends Model
{
    protected $table = 'archive_integrity_runs';

    protected $guarded = ['id'];

    protected $casts = [
        'checked_count' => 'integer',
        'mismatch_count' => 'integer',
        'findings' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];
}
