<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// outside edits to managed files (docs/CONFIGURATION_ENGINE.md "External change detection")
Schedule::command('config:detect-drift')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('certificates:renew')->twiceDaily(3, 15)->withoutOverlapping();
// does nothing unless a scheduled backup is due (Settings: backups.schedule / schedule_hour)
Schedule::command('backups:scheduled')->everyTenMinutes()->withoutOverlapping();
// one monitoring sample a minute; the retention is applied in the same run
Schedule::command('metrics:collect')->everyMinute()->withoutOverlapping();
