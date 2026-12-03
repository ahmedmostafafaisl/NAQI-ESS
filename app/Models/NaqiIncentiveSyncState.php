<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** ETag / snapshot bookkeeping for each synced unit ("records:2026-11", "activity:day:2026-11", "schema"). */
class NaqiIncentiveSyncState extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'synced_at' => 'datetime',
        ];
    }
}
