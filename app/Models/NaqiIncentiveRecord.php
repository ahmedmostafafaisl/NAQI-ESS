<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One locally-synced Naqi incentive record. Read-only from the app's point of view. */
class NaqiIncentiveRecord extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'incentive_sar' => 'float',
            'revenue_sar' => 'float',
            'approved_sar' => 'float',
        ];
    }
}
