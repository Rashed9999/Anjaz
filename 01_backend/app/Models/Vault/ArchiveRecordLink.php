<?php

namespace App\Models\Vault;

use Illuminate\Database\Eloquent\Model;

class ArchiveRecordLink extends Model
{
    protected $table = 'archive_record_links';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'metadata' => 'array',
        'created_at' => 'datetime',
    ];
}
