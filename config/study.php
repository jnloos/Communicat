<?php

use App\Services\Study\Studies\MainStudy;
use App\Services\Study\Studies\MiniStudy;

// Thesis study, see docs/study.md.

// One job is one turn. The probe run measures P99 per pipeline; raise this if it exceeds 250 s.
$turnTimeout = 360;

return [
    // Off by default: a release can ship the folder and keep the page and the command away.
    'enabled' => (bool) env('STUDY_MODULE', false),

    // Study mode: the same switch locks the browser out of projects, personas and messages,
    // so only study:* and the queue write them. A key of its own so the test suite can keep
    // the module on and still drive the browser (tests/TestCase.php).
    'lock_ui' => (bool) env('STUDY_MODULE', false),

    // Smoke run with canned answers instead of the model (App\Services\Study\Smoke\FakeLlm).
    'fake_llm' => (bool) env('STUDY_FAKE_LLM', false),

    // The project tag categories the planner sets on every study cell (names as in Settings → Tags).
    'tags' => [
        'focus' => 'focus profile',
        'duo' => 'duo profile',
        'scenario' => 'scenario',
        'study' => 'study',
        'block' => 'block',
        'focus_seat' => 'focus seat',
        'pipeline' => 'pipeline',
        // Set by GiveUp on a run given up for good; study:queue skips it.
        'superseded' => 'superseded',
    ],

    // The persona tag categories the planner sets on every study persona.
    'persona_tags' => [
        'study' => 'study',
        'first_name' => 'first name',
        'subgroup' => 'subgroup',
        // "true" on the persona in the focus place of its runs, "false" on the duo: the thesis templates read it.
        'focus' => 'focus persona',
        // Which of the scenario's descriptions (A, B, C) the persona reads, so seat and text separate in the analysis.
        'description' => 'description',
    ],

    // No finished turn for this long while runs are open: the page warns that the workers stand still.
    // Above the longest backoff of a stuck run (15 min, RunStudyProject), or one backoff alone would alarm.
    'stale_after_minutes' => 20,

    // Monitoring (study:watch, every minute); alerts go to the dashboard and Discord.
    'watch' => [
        // Alert (disk_low) when the storage disk has less free space than this.
        'min_free_gb' => (float) env('STUDY_MIN_FREE_GB', 2),
    ],

    // study:backup (hourly): where the copies (sqlite file or mysql .sql.gz) go and how many of the newest stay.
    'backup' => [
        'path' => env('STUDY_BACKUP_PATH', storage_path('app/study/backups')),
        'keep' => (int) env('STUDY_BACKUP_KEEP', 48),
        // mysql only: the mysqldump binary (a full path if it is not on the PATH).
        'mysqldump' => env('STUDY_BACKUP_MYSQLDUMP', 'mysqldump'),
    ],

    'discord' => [
        // The channel webhook the alerts go to; unset = dashboard only. A secret: .env only.
        'webhook_url' => env('DISCORD_WEBHOOK_URL'),
    ],

    // Dead man's switch: pinged at the end of every successful study:watch.
    'healthcheck_url' => env('STUDY_HEALTHCHECK_URL'),

    'run' => [
        'turn_timeout' => $turnTimeout,
        // The per-run lock outlives the turn, so a killed worker's lock still expires before retry_after.
        'lock_seconds' => $turnTimeout + 60,
        // A failed turn retries the same job (Laravel attempts); every park_every attempts in a row the run rests
        // park_seconds, after max_attempts it is given up. The preregistration says such a run is replaced; resting
        // first is a documented deviation (docs/study.md).
        'park_every' => 10,
        'park_seconds' => 3600,
        'max_attempts' => 30,
    ],

    'breaker' => [
        // Turns in a row without a word, over all runs: with six workers practically only an outage.
        'streak_limit' => 8,
        // signal => regex over job_logs.error. "HTTP 401" is ChildFailure::describe() (parallel tasks),
        // "status code 401" a RequestException from a direct call; a 402 arrives as the SDK's
        // InsufficientCreditsException, an OpenAI quota error in a body as insufficient_quota.
        'fatal_patterns' => [
            'auth' => '/HTTP (?:request returned status code )?(?:401|402|403)\b/',
            'quota' => '/insufficient_quota|InsufficientCreditsException/',
        ],
    ],

    // The registered studies (App\Services\Study\Studies\Study): study:plan plans them by name, study:replace
    // recomputes a run from them, the dashboard offers them to start.
    'studies' => [
        MainStudy::class,
        MiniStudy::class,
    ],

    // The scenario feed's state (study:queue --by-scenario, study:feed); a file, so cache:clear does not end a feed.
    'feed_file' => storage_path('app/study/feed.json'),

    // The queue connection of RunStudyProject. retry_after stays above the per-run lock (and so
    // above the turn timeout), or a second worker takes over a live turn.
    'queue' => [
        'driver' => 'database',
        'connection' => env('DB_QUEUE_CONNECTION'),
        'table' => env('DB_QUEUE_TABLE', 'jobs'),
        'queue' => 'study',
        'retry_after' => $turnTimeout + 120,
        'after_commit' => false,
    ],
];
