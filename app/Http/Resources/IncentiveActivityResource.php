<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One measured-inputs row (day / week / month). These are INPUTS, not
 * incentives — the incentive amount only exists on records (guide, section 7).
 * Week and month totals are Naqi's own BigQuery sums; the app should not
 * add up days itself.
 */
class IncentiveActivityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $p = $this->payload ?? [];

        return [
            'activity_id' => $this->activity_id,
            'grain' => $this->grain,
            'period_start' => $this->period_start?->toDateString(),
            'period_end' => $this->period_end?->toDateString(),
            // A week can be cut at either end of the requested range.
            'covered_from' => $this->covered_from?->toDateString(),
            'covered_to' => $this->covered_to?->toDateString(),
            'work_days' => $this->work_days,
            'revenue_sar' => $this->revenue_sar,
            'completed_units' => $this->completed_units,
            // As of the last day of the period.
            'name' => $p['name'] ?? null,
            'region' => $p['region'] ?? null,
            'supervisor' => $p['supervisor'] ?? null,
            'manager' => $p['manager'] ?? null,
            'department' => $p['department'] ?? null,
            'track' => $p['track'] ?? null,
            'actor_scope' => $p['actorScope'] ?? null,
        ];
    }
}
