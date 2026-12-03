<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Naqi incentives sync (integration guide, section 10):
|  - hourly: current + previous month (If-None-Match, so unchanged months cost a 304),
|    plus current-month activity and the schema.
|  - daily: every served month, to catch late decisions on older months.
| Requires the server cron:  * * * * * cd /path/to/app && php artisan schedule:run
*/
Schedule::command('naqi-incentives:sync')
    ->hourlyAt(7)
    ->timezone('Asia/Riyadh')
    ->withoutOverlapping(60);

Schedule::command('naqi-incentives:sync --all --no-activity')
    ->dailyAt('03:17')
    ->timezone('Asia/Riyadh')
    ->withoutOverlapping(120);
