<?php

namespace App\Console\Commands;

use App\Services\NaqiIncentivesSyncService;
use Illuminate\Console\Command;

/**
 * php artisan naqi-incentives:sync                 # recent: current + previous month, current-month activity, schema
 * php artisan naqi-incentives:sync --all           # every served month (initial load / daily)
 * php artisan naqi-incentives:sync --month=2026-11 --month=2026-10
 * php artisan naqi-incentives:sync --all --force   # ignore stored ETags, full re-pull
 * php artisan naqi-incentives:sync --activity-from=2026-01-01   # one-off activity backfill
 */
class SyncNaqiIncentives extends Command
{
    protected $signature = 'naqi-incentives:sync
        {--month=* : Specific month(s) YYYY-MM}
        {--all : Sync every month Naqi serves}
        {--force : Ignore stored ETags}
        {--no-activity : Skip current-month activity}
        {--activity-from= : Backfill day/month activity from this date (YYYY-MM-DD)}';

    protected $description = 'Pull incentives from the Naqi Reporting Platform into the local database';

    public function handle(NaqiIncentivesSyncService $sync): int
    {
        $result = $sync->withLock(function () use ($sync) {
            if ($from = $this->option('activity-from')) {
                return ['activity_backfill' => $sync->backfillActivity($from)];
            }

            $months = $this->option('month') ?: ($this->option('all') ? $sync->servedMonths() : $sync->recentMonths());

            $out = [
                'records' => $sync->syncMonths($months, (bool) $this->option('force')),
                'schema' => $sync->syncSchema(),
            ];

            if (! $this->option('no-activity')) {
                $out['activity'] = $sync->syncCurrentMonthActivity();
            }

            return $out;
        });

        if (! empty($result['locked'])) {
            $this->warn($result['message']);

            return self::SUCCESS;
        }

        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $failed = str_contains(json_encode($result), '"status":"failed"');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
