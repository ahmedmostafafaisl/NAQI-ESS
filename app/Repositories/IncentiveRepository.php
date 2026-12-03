<?php

namespace App\Repositories;

use App\Models\NaqiIncentiveActivity;
use App\Models\NaqiIncentiveRecord;
use App\Models\NaqiIncentiveSyncState;
use App\Repositories\Contracts\IncentiveRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class IncentiveRepository implements IncentiveRepositoryInterface
{
    public function monthsFor(string $personnelNumber): Collection
    {
        return $this->ownedBy($personnelNumber)
            ->select('month', DB::raw('COUNT(*) as records_count'))
            ->groupBy('month')
            ->orderByDesc('month')
            ->get();
    }

    public function recordsFor(string $personnelNumber, array $months, array $filters = []): Collection
    {
        return $this->ownedBy($personnelNumber)
            ->whereIn('month', $months)
            ->when($filters['program'] ?? null, fn (Builder $q, $program) => $q->where('program', $program))
            ->when($filters['approval_statuses'] ?? null, fn (Builder $q, $statuses) => $q->whereIn('approval_status', $statuses))
            // Same order as Naqi: month, then report, then identity.
            ->orderByDesc('month')
            ->orderBy('report_key')
            ->orderBy('record_id')
            ->get();
    }

    public function findFor(string $personnelNumber, string $recordId): ?NaqiIncentiveRecord
    {
        return $this->ownedBy($personnelNumber)->where('record_id', $recordId)->first();
    }

    public function activityFor(string $personnelNumber, string $from, string $to, string $grain): Collection
    {
        return NaqiIncentiveActivity::query()
            ->where('personnel_number', mb_strtoupper($personnelNumber))
            ->where('grain', $grain)
            ->where('covered_to', '>=', $from)
            ->where('covered_from', '<=', $to)
            ->orderBy('covered_from')
            ->get();
    }

    public function schema(): ?array
    {
        return NaqiIncentiveSyncState::where('key', 'schema')->value('payload');
    }

    public function syncStatesForMonths(array $months): Collection
    {
        return NaqiIncentiveSyncState::whereIn('key', array_map(fn ($m) => "records:{$m}", $months))->get();
    }

    public function allSyncStates(): Collection
    {
        return NaqiIncentiveSyncState::orderBy('key')->get();
    }

    /** Only records whose subject carries this personnel number (guide section 11). */
    protected function ownedBy(string $personnelNumber): Builder
    {
        return NaqiIncentiveRecord::query()->whereIn('record_id', function ($q) use ($personnelNumber) {
            $q->select('record_id')
                ->from('naqi_incentive_record_personnel')
                ->where('personnel_number', mb_strtoupper($personnelNumber));
        });
    }
}
