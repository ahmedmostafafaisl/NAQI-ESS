<?php

namespace App\Repositories\Contracts;

use App\Models\NaqiIncentiveRecord;
use Illuminate\Support\Collection;

/** Reads the LOCAL copy of Naqi incentive data, always scoped to one personnel number. */
interface IncentiveRepositoryInterface
{
    /** Months that have at least one record for this employee, newest first, with record counts. */
    public function monthsFor(string $personnelNumber): Collection;

    /**
     * @param  string[]  $months
     * @param  array{program?:?string, approval_statuses?:?array}  $filters
     */
    public function recordsFor(string $personnelNumber, array $months, array $filters = []): Collection;

    public function findFor(string $personnelNumber, string $recordId): ?NaqiIncentiveRecord;

    public function activityFor(string $personnelNumber, string $from, string $to, string $grain): Collection;

    /** The cached JSON Schema document from Naqi, or null before the first sync. */
    public function schema(): ?array;

    /** Sync bookkeeping rows for the given months ("records:YYYY-MM"). */
    public function syncStatesForMonths(array $months): Collection;

    public function allSyncStates(): Collection;
}
