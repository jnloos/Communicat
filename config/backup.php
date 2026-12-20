<?php

use Cron\CronExpression;

// Database backup, see docs/backup.md.

$schedule = env('BACKUP_SCHEDULE') ?: '0 * * * *';
// An invalid expression would make schedule:run throw for every task: fall back to the default.
CronExpression::isValidExpression($schedule) || $schedule = '0 * * * *';

$path = env('BACKUP_PATH') ?: storage_path('app/backups');

return [
    // The scheduled backup:run (hourly by default).
    'enabled' => (bool) env('BACKUP_ENABLED', true),

    // Cron expression of the scheduled run.
    'schedule' => $schedule,

    // Only the newest copies stay.
    'keep' => (int) (env('BACKUP_KEEP') ?: 48),

    // Where the copies (sqlite file or mysql .sql.gz) go. A relative path is relative to the project root:
    // the CLI and the web server run in different working directories.
    'path' => str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) ? $path : base_path($path),

    // mysql only: the mysqldump binary (a full path if it is not on the PATH).
    'mysqldump' => env('BACKUP_MYSQLDUMP', 'mysqldump'),
];
