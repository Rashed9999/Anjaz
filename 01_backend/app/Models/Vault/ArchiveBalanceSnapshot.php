<?php

namespace App\Models\Vault;

use Illuminate\Database\Eloquent\Model;

class ArchiveBalanceSnapshot extends Model
{
    protected $table = 'archive_balance_snapshots';

    protected $guarded = ['id'];

    protected $casts = [
        'ledger_account_id' => 'integer',
        'owner_user_id' => 'integer',
        'snapshot_date' => 'date',
        'closing_balance' => 'string',
        'last_entry_line_id' => 'integer',
        'entries_count' => 'integer',
    ];
}
