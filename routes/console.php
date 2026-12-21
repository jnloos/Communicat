<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Lock expires after 60 min, so a crashed run blocks at most one tick.
Schedule::command('prompts:prune')->hourly()->withoutOverlapping(60);

// Database backup (docs/backup.md): independent of study mode.
Schedule::command('backup:run')->cron(config('backup.schedule'))->withoutOverlapping(60)->when(fn () => config('backup.enabled'));
