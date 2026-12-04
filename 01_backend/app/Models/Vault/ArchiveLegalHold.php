<?php

namespace App\Models\Vault;

use Illuminate\Database\Eloquent\Model;

class ArchiveLegalHold extends Model
{
    protected $table = 'archive_legal_holds';

    protected $guarded = ['id'];

    protected $casts = [
        'placed_at' => 'datetime',
        'released_at' => 'datetime',
        'expires_at' => 'datetime',
    ];
}
