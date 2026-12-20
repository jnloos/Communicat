<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 60 min: an archive run takes minutes; a crashed run frees its lock before the next tick after one cycle.
Schedule::command('prompts:prune')->hourly()->withoutOverlapping(60);

// Study monitoring (docs/study.md): only while STUDY_MODE is on.
Schedule::command('study:watch')->everyMinute()->withoutOverlapping(5)->when(fn () => config('study.enabled'));
Schedule::command('study:feed')->everyMinute()->withoutOverlapping(5)->when(fn () => config('study.enabled'));

// Database backup (docs/backup.md): independent of study mode.
Schedule::command('backup:run')->cron(config('backup.schedule'))->withoutOverlapping(60)->when(fn () => config('backup.enabled'));
