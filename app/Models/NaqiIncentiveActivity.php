<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One locally-synced Naqi activity row (day/week/month measured inputs). */
class NaqiIncentiveActivity extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'period_start' => 'date:Y-m-d',
            'period_end' => 'date:Y-m-d',
            'covered_from' => 'date:Y-m-d',
            'covered_to' => 'date:Y-m-d',
            'work_days' => 'float',
            'revenue_sar' => 'float',
            'completed_units' => 'float',
        ];
    }
}
