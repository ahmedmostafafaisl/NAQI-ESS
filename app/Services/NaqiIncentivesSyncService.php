<?php

namespace App\Services;

use App\Exceptions\NaqiIncentivesException;
use App\Models\NaqiIncentiveActivity;
use App\Models\NaqiIncentiveRecord;
use App\Models\NaqiIncentiveSyncState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pulls Naqi incentive data into our own database, following the
 * integration guide's recommended sync recipes (section 10):
 *
 *  - Records, per month: GET /incentives/records?month=M&limit=5000 with
 *    If-None-Match. 304 -> nothing changed. 200 -> the full pull is the
 *    truth: upsert what changed (by contentHash), insert new, DELETE what
 *    disappeared from that month. 410 SNAPSHOT_EXPIRED -> restart.
 *  - Recent (hourly): current + previous month.  All (daily): every served month.
 *  - Activity: current month, day/week/month grains, upserted by activityId.
 *  - Schema: cached so the app can label `values` keys in Arabic.
 *
 * All writes for one unit happen in a single transaction AFTER every page
 * has been fetched, so a failure part-way never leaves half a month behind
 * (fail-closed, matching the guide's own principle).
 */
class NaqiIncentivesSyncService
{
    protected const LOCK_KEY = 'naqi-incentives-sync';
    protected const MAX_SNAPSHOT_RESTARTS = 3;

    public function __construct(protected NaqiIncentivesClient $client) {}

    /** Runs $callback under a cache lock so the scheduler and the admin trigger never overlap. */
    public function withLock(callable $callback): array
    {
        $lock = Cache::lock(self::LOCK_KEY, 1800);

        if (! $lock->get()) {
            return ['locked' => true, 'message' => 'Another incentives sync is already running.'];
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /** @return string[] served months, newest first ("YYYY-MM"). */
    public function servedMonths(): array
    {
        $response = $this->client->months();
        $data = $response['data'] ?? [];

        // Accept either ["2026-11", ...] or [{"month":"2026-11"}, ...].
        $months = array_map(fn ($m) => is_array($m) ? ($m['month'] ?? null) : $m, is_array($data) ? $data : []);

        return array_values(array_filter($months, fn ($m) => is_string($m) && preg_match('/^\d{4}-\d{2}$/', $m)));
    }

    /** Current + previous month (Riyadh time), limited to what Naqi actually serves. */
    public function recentMonths(): array
    {
        $now = CarbonImmutable::now(config('services.naqi_incentives.timezone', 'Asia/Riyadh'));
        $wanted = [$now->format('Y-m'), $now->subMonthNoOverflow()->format('Y-m')];

        return array_values(array_intersect($wanted, $this->servedMonths()));
    }

    /**
     * @param  string[]  $months
     * @return array<string, array> per-month result
     */
    public function syncMonths(array $months, bool $force = false): array
    {
        $results = [];
        foreach ($months as $month) {
            $results[$month] = $this->syncMonth($month, $force);
        }

        return $results;
    }

    /** @return array{status:string, upserted?:int, deleted?:int, rows?:int, error?:string} */
    public function syncMonth(string $month, bool $force = false): array
    {
        $key = "records:{$month}";
        $state = NaqiIncentiveSyncState::firstOrNew(['key' => $key]);

        try {
            $pull = $this->pullAllPages(
                fn (?string $etag) => $this->client->records(
                    ['month' => $month, 'limit' => config('services.naqi_incentives.page_limit', 5000)],
                    $etag,
                ),
                $force ? null : $state->etag,
            );

            if ($pull['status'] === 304) {
                $this->markState($state, 'unchanged', $pull);

                return ['status' => 'unchanged'];
            }

            [$upserted, $deleted] = DB::transaction(fn () => $this->applyMonth($month, $pull['rows']));

            $this->markState($state, 'updated', $pull, count($pull['rows']));

            return ['status' => 'updated', 'rows' => count($pull['rows']), 'upserted' => $upserted, 'deleted' => $deleted];
        } catch (NaqiIncentivesException $e) {
            $this->markFailed($state, $e);

            return ['status' => 'failed', 'error' => $e->getMessage(), 'code' => $e->problemCode, 'request_id' => $e->requestId];
        }
    }

    /**
     * @param  string[]  $grains
     * @return array<string, array> per-grain result
     */
    public function syncActivity(string $from, string $to, array $grains = ['day', 'week', 'month']): array
    {
        $results = [];

        foreach ($grains as $grain) {
            $state = NaqiIncentiveSyncState::firstOrNew(['key' => "activity:{$grain}:{$from}:{$to}"]);

            try {
                $query = [
                    'from' => $from,
                    'to' => $to,
                    'grain' => $grain,
                    'actorScopes' => $this->actorScopes(),
                ];
                if ($grain === 'week') {
                    $query['weekStart'] = config('services.naqi_incentives.week_start', 'sunday');
                }

                $pull = $this->pullAllPages(fn (?string $etag) => $this->client->activity($query, $etag), $state->etag);

                if ($pull['status'] === 304) {
                    $this->markState($state, 'unchanged', $pull);
                    $results[$grain] = ['status' => 'unchanged'];

                    continue;
                }

                [$upserted, $deleted] = DB::transaction(fn () => $this->applyActivity($grain, $from, $to, $pull['rows']));
                $this->markState($state, 'updated', $pull, count($pull['rows']));

                $results[$grain] = ['status' => 'updated', 'rows' => count($pull['rows']), 'upserted' => $upserted, 'deleted' => $deleted];
            } catch (NaqiIncentivesException $e) {
                $this->markFailed($state, $e);
                $results[$grain] = ['status' => 'failed', 'error' => $e->getMessage(), 'code' => $e->problemCode, 'request_id' => $e->requestId];
            }
        }

        return $results;
    }

    /** Current month (Riyadh) from day 1 to today — the guide's "daily technician progress" recipe. */
    public function syncCurrentMonthActivity(): array
    {
        $today = CarbonImmutable::now(config('services.naqi_incentives.timezone', 'Asia/Riyadh'));

        return $this->syncActivity($today->startOfMonth()->toDateString(), $today->toDateString());
    }

    /** Backfill day-grain activity month by month (each call stays well under the 366-day limit). */
    public function backfillActivity(string $from): array
    {
        $tz = config('services.naqi_incentives.timezone', 'Asia/Riyadh');
        $cursor = CarbonImmutable::parse($from, $tz)->startOfMonth();
        $today = CarbonImmutable::now($tz);
        $results = [];

        while ($cursor->lessThanOrEqualTo($today)) {
            $end = $cursor->endOfMonth()->min($today);
            $results[$cursor->format('Y-m')] = $this->syncActivity($cursor->toDateString(), $end->toDateString(), ['day', 'month']);
            $cursor = $cursor->addMonthNoOverflow();
        }

        return $results;
    }

    /** Caches the JSON Schema document so the app can label `values` keys without calling Naqi. */
    public function syncSchema(): array
    {
        $state = NaqiIncentiveSyncState::firstOrNew(['key' => 'schema']);

        try {
            $response = $this->client->schema(null, $state->etag);

            if ($response['status'] === 304) {
                $state->fill(['last_status' => 'unchanged', 'last_error' => null, 'synced_at' => now()])->save();

                return ['status' => 'unchanged'];
            }

            // The schema endpoint returns the document itself (not a {data,meta} envelope).
            $state->fill([
                'etag' => $response['etag'],
                'payload' => $response['data'],
                'last_status' => 'updated',
                'last_error' => null,
                'last_request_id' => $response['request_id'],
                'synced_at' => now(),
            ])->save();

            return ['status' => 'updated'];
        } catch (NaqiIncentivesException $e) {
            $this->markFailed($state, $e);

            return ['status' => 'failed', 'error' => $e->getMessage(), 'code' => $e->problemCode];
        }
    }

    // ---------------------------------------------------------------------

    /**
     * Fetches page 1 (with If-None-Match), then follows meta.next until done.
     * Restarts from page 1 on 410 SNAPSHOT_EXPIRED (a new data version was
     * published mid-export) — never mixes two snapshots.
     *
     * @return array{status:int, rows:array, meta:array, etag:?string, headers:array, request_id:?string}
     */
    protected function pullAllPages(callable $firstPage, ?string $etag): array
    {
        for ($restart = 0; ; $restart++) {
            try {
                $response = $firstPage($etag);

                if ($response['status'] === 304) {
                    return ['status' => 304, 'rows' => [], 'meta' => [], 'etag' => $etag, 'headers' => [], 'request_id' => $response['request_id']];
                }

                $rows = is_array($response['data']) ? $response['data'] : [];
                $meta = $response['meta'];
                $singlePage = empty($meta['next']);
                $last = $response;

                while (! empty($last['meta']['next'])) {
                    $last = $this->client->next($last['meta']['next']);
                    $rows = array_merge($rows, is_array($last['data']) ? $last['data'] : []);
                }

                return [
                    'status' => 200,
                    'rows' => $rows,
                    'meta' => $meta,
                    // ETag is only meaningful for a complete single response;
                    // storing a last-page ETag against page 1 would be wrong.
                    'etag' => $singlePage ? $response['etag'] : null,
                    'headers' => $response['headers'],
                    'request_id' => $response['request_id'],
                ];
            } catch (NaqiIncentivesException $e) {
                if ($e->status === 410 && $restart < self::MAX_SNAPSHOT_RESTARTS) {
                    Log::info('NaqiIncentives: snapshot expired mid-export, restarting', ['request_id' => $e->requestId]);
                    $etag = null;

                    continue;
                }

                throw $e;
            }
        }
    }

    /** @return array{0:int,1:int} [upserted, deleted] */
    protected function applyMonth(string $month, array $rows): array
    {
        $existing = NaqiIncentiveRecord::where('month', $month)->pluck('content_hash', 'record_id')->all();
        $seen = [];
        $upserted = 0;

        foreach ($rows as $row) {
            $recordId = $row['recordId'] ?? null;
            if (! $recordId) {
                continue;
            }

            $seen[] = $recordId;
            $hash = $row['contentHash'] ?? null;

            if (array_key_exists($recordId, $existing) && $hash !== null && $existing[$recordId] === $hash) {
                continue; // unchanged
            }

            $subject = $row['subject'] ?? [];
            $approval = $row['approval'] ?? [];

            NaqiIncentiveRecord::updateOrCreate(['record_id' => $recordId], [
                'month' => $row['month'] ?? $month,
                'program' => $row['program'] ?? null,
                'section' => $row['section'] ?? null,
                'report_key' => $row['reportKey'] ?? null,
                'report_title' => $row['reportTitle'] ?? null,
                'track' => $row['track'] ?? null,
                'subject_kind' => $subject['kind'] ?? null,
                'subject_name' => $subject['name'] ?? null,
                'incentive_sar' => $row['incentiveSar'] ?? null,
                'revenue_sar' => $row['revenueSar'] ?? null,
                'approval_status' => $approval['status'] ?? null,
                'waiting_for' => $approval['waitingFor'] ?? null,
                'approved_sar' => $approval['approvedSar'] ?? null,
                'content_hash' => $hash,
                'payload' => $row,
            ]);

            DB::table('naqi_incentive_record_personnel')->where('record_id', $recordId)->delete();
            $personnel = array_unique(array_map(
                fn ($pn) => mb_strtoupper(trim((string) $pn)),
                array_filter((array) ($subject['personnelNumbers'] ?? []))
            ));
            if ($personnel) {
                DB::table('naqi_incentive_record_personnel')->insert(array_map(
                    fn ($pn) => ['record_id' => $recordId, 'personnel_number' => $pn],
                    array_values($personnel)
                ));
            }

            $upserted++;
        }

        // The full pull is the truth: anything no longer in the month goes.
        $staleIds = array_values(array_diff(array_keys($existing), $seen));
        foreach (array_chunk($staleIds, 500) as $chunk) {
            DB::table('naqi_incentive_record_personnel')->whereIn('record_id', $chunk)->delete();
            NaqiIncentiveRecord::whereIn('record_id', $chunk)->delete();
        }

        return [$upserted, count($staleIds)];
    }

    /** @return array{0:int,1:int} [upserted, deleted] */
    protected function applyActivity(string $grain, string $from, string $to, array $rows): array
    {
        $seen = [];

        foreach ($rows as $row) {
            $activityId = $row['activityId'] ?? null;
            if (! $activityId) {
                continue;
            }
            $seen[] = $activityId;

            NaqiIncentiveActivity::updateOrCreate(['activity_id' => $activityId], [
                'grain' => $grain,
                'personnel_number' => $this->activityPersonnelNumber($row),
                'period_start' => $row['periodStart'] ?? null,
                'period_end' => $row['periodEnd'] ?? null,
                'covered_from' => $row['coveredFrom'] ?? $row['periodStart'] ?? null,
                'covered_to' => $row['coveredTo'] ?? $row['periodEnd'] ?? null,
                'work_days' => $this->metric($row, 'workDays'),
                'revenue_sar' => $this->metric($row, 'revenueSar'),
                'completed_units' => $this->metric($row, 'completedUnits'),
                'payload' => $row,
            ]);
        }

        // Within this window and grain, rows Naqi no longer returns are stale
        // (e.g. a cut-off week whose coveredTo moved forward a day).
        $deleted = NaqiIncentiveActivity::where('grain', $grain)
            ->where('covered_from', '>=', $from)
            ->where('covered_to', '<=', $to)
            ->whereNotIn('activity_id', $seen ?: ['__none__'])
            ->delete();

        return [count($seen), $deleted];
    }

    /**
     * The guide names the activity identity fields but doesn't print an
     * example row, so the personnel number is read defensively from the
     * likely locations. The full row is always kept in `payload`.
     */
    protected function activityPersonnelNumber(array $row): ?string
    {
        $value = $row['personnelNumber']
            ?? Arr::first((array) ($row['personnelNumbers'] ?? []))
            ?? Arr::first((array) data_get($row, 'subject.personnelNumbers', []))
            ?? data_get($row, 'employee.personnelNumber');

        return $value ? mb_strtoupper(trim((string) $value)) : null;
    }

    protected function metric(array $row, string $key): ?float
    {
        $value = $row[$key] ?? data_get($row, "metrics.{$key}");

        return $value === null ? null : (float) $value;
    }

    protected function actorScopes(): array
    {
        return array_filter(array_map('trim', explode(',', (string) config('services.naqi_incentives.actor_scopes', 'field,customer_service'))));
    }

    protected function markState(NaqiIncentiveSyncState $state, string $status, array $pull, ?int $rows = null): void
    {
        $meta = $pull['meta'] ?? [];
        $headers = $pull['headers'] ?? [];
        $header = fn (string $name) => Arr::first((array) ($headers[$name] ?? [])) ?: null;

        $attributes = [
            'last_status' => $status,
            'last_error' => null,
            'last_request_id' => $pull['request_id'] ?? null,
            'synced_at' => now(),
        ];

        if ($status === 'updated') {
            $attributes += [
                'etag' => $pull['etag'],
                'data_version' => $meta['dataVersion'] ?? $header('X-Naqi-Data-Version'),
                'data_as_of' => $meta['dataAsOf'] ?? $header('X-Naqi-Data-As-Of'),
                'approvals_as_of' => $meta['approvalsAsOf'] ?? $header('X-Naqi-Approvals-As-Of'),
                'row_count' => $rows ?? 0,
            ];
        }

        $state->fill($attributes)->save();
    }

    protected function markFailed(NaqiIncentiveSyncState $state, NaqiIncentivesException $e): void
    {
        // Existing local data is left untouched — the app keeps showing the
        // last good snapshot; the error is visible via the admin status endpoint.
        $state->fill([
            'last_status' => 'failed',
            'last_error' => trim(($e->problemCode ? "[{$e->problemCode}] " : '').$e->getMessage()),
            'last_request_id' => $e->requestId,
            'synced_at' => now(),
        ])->save();
    }
}
