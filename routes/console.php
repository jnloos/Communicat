<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 60 min: an archive run takes minutes; a crashed run frees its lock before the next tick after one cycle.
Schedule::command('prompts:prune')->hourly()->withoutOverlapping(60);

// Study monitoring (docs/study.md): only while STUDY_MODULE is on.
Schedule::command('study:watch')->everyMinute()->withoutOverlapping(5)->when(fn () => config('study.enabled'));
Schedule::command('study:feed')->everyMinute()->withoutOverlapping(5)->when(fn () => config('study.enabled'));
Schedule::command('study:backup')->hourly()->withoutOverlapping(30)->when(fn () => config('study.enabled'));
Schedule::command('study:verify')->everyTenMinutes()->withoutOverlapping(30)->when(fn () => config('study.enabled'));
// Daily full scan: stale incremental findings clear, messages the cursor missed (a lower id committed late) are counted.
Schedule::command('study:verify --fresh')->dailyAt('03:30')->withoutOverlapping(60)->when(fn () => config('study.enabled'));
