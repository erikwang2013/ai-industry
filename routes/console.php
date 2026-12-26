<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('automation:scan')->everyTenMinutes()->withoutOverlapping();
Schedule::command('ops:heartbeat')->everyMinute()->withoutOverlapping();
Schedule::command('ops:health-report --fail-on=critical')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('maintenance:lifecycle-report --json')->daily()->withoutOverlapping();
Schedule::command('maintenance:partitions --ensure --months=2')->daily();
Schedule::command('maintenance:storage-report --json')->daily();
Schedule::command('notifications:dispatch')->everyMinute()->withoutOverlapping();
Schedule::command('notifications:recover-leases')->everyMinute()->withoutOverlapping();
Schedule::command('notifications:digest')->dailyAt('08:30')->withoutOverlapping();
Schedule::command('notifications:scan-escalations')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('pack:reconcile')->daily()->withoutOverlapping();
