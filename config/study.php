<?php

use App\Services\Study\Studies\MainStudy;
use App\Services\Study\Studies\MiniRandomStudy;
use App\Services\Study\Studies\MiniStudy;

// Thesis study, see docs/study.md.

// One job is one turn. The probe run measures P99 per pipeline; raise this if it exceeds 250 s.
$turnTimeout = 360;

return [
    // Off by default; on, it enables the study pages, routes and scheduled commands.
    'enabled' => (bool) env('STUDY_MODE', false),

    // Locks the browser out of projects, personas and messages while the study writes them.
    // Separate key so tests can unlock it (tests/TestCase.php).
    'lock_ui' => (bool) env('STUDY_MODE', false),

    // Smoke run with canned answers instead of the model (App\Services\Study\Smoke\FakeLlm).
    'fake_llm' => (bool) env('STUDY_FAKE_LLM', false),

    // The project tag categories every study's runs share (names as in Settings → Tags); a study declares its own
    // on top (Run::tagCategories()).
    'tags' => [
        'study' => 'study',
        // The batch of a run. The name `scenario` is kept so data planned before batches existed keeps working.
        'batch' => 'scenario',
        'pipeline' => 'pipeline',
        // Set by GiveUp on a run given up for good; study:queue skips it.
        'superseded' => 'superseded',
    ],

    // No finished turn for this long while runs are open: the page warns that the workers stand still.
    // Above the longest backoff of a stuck run (15 min, RunStudyProject), or one backoff alone would alarm.
    'stale_after_minutes' => 20,

    // Monitoring (study:watch, every minute); alerts go to the dashboard and Discord.
    'watch' => [
        // Alert (disk_low) when the storage disk has less free space than this.
        'min_free_gb' => (float) env('STUDY_MIN_FREE_GB', 2),
    ],

    // Dead man's switch: pinged at the end of every successful study:watch.
    'healthcheck_url' => env('STUDY_HEALTHCHECK_URL'),

    'run' => [
        'turn_timeout' => $turnTimeout,
        // The per-run lock outlives the turn, so a killed worker's lock still expires before retry_after.
        'lock_seconds' => $turnTimeout + 60,
        // Every `park_every` failed attempts the run rests `park_seconds`; after `max_attempts` it is given up.
        // Resting is a documented deviation from the preregistration.
        'park_every' => 10,
        'park_seconds' => 3600,
        'max_attempts' => 30,
    ],

    'breaker' => [
        // Turns in a row without a word, over all runs: with six workers practically only an outage.
        'streak_limit' => 8,
        // signal => regex over `job_logs.error`: auth errors (401-403) and exhausted quota or credit.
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
        MiniRandomStudy::class,
    ],

    // The batch feed's state (study:queue {study}, study:feed); a file, so cache:clear does not end a feed.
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
