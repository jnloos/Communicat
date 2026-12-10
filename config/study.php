<?php

// Thesis study, see docs/study.md.

// One job is one turn. The probe run measures P99 per pipeline; raise this if it exceeds 250 s.
$turnTimeout = 360;

return [
    // Off by default: a release can ship the folder and keep the page and the command away.
    'enabled' => (bool) env('STUDY_MODULE', false),

    // Smoke run with canned answers instead of the model, SQLite only (App\Services\Study\Smoke\FakeLlm).
    'fake_llm' => (bool) env('STUDY_FAKE_LLM', false),

    // The project tag categories the planner sets on every study cell (names as in Settings → Tags).
    'tags' => [
        'focus' => 'focus profile',
        'duo' => 'duo profile',
        'scenario' => 'scenario',
        'wave' => 'wave',
        'study' => 'study',
        'block' => 'block',
        'focus_seat' => 'focus seat',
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
    // Above the longest backoff of a stuck run (15 min, RunHealth), or one backoff alone would alarm.
    'stale_after_minutes' => 20,

    // Price per 1M tokens by model id, for the cost estimate: STUDY_COST_PRICES as JSON, e.g.
    // {"gpt-5":{"input":1.25,"output":10}}. Unset = no cost shown. Runs on a model without a price count as partial.
    'cost' => json_decode((string) env('STUDY_COST_PRICES'), true) ?: null,

    // Monitoring (study:watch, every minute). Reports are Discord only; alerts also go by mail.
    'watch' => [
        'repeat_alert_minutes' => (int) env('STUDY_ALERT_REPEAT_MINUTES', 180),
        // 0 = no report
        'report_every_hours' => (float) env('STUDY_REPORT_EVERY_HOURS', 6),
        // Alert (disk_low) when the storage disk has less free space than this.
        'min_free_gb' => (float) env('STUDY_MIN_FREE_GB', 2),
        // Alert (backup_stale) when the last successful backup is older than this while runs remain; 0 turns it off.
        'backup_max_age_hours' => (float) env('STUDY_BACKUP_MAX_AGE_HOURS', 3),
    ],

    // study:backup (hourly): where the copies (sqlite file or mysql .sql.gz) go and how many of the newest stay.
    'backup' => [
        'path' => env('STUDY_BACKUP_PATH', storage_path('app/study/backups')),
        'keep' => (int) env('STUDY_BACKUP_KEEP', 48),
        // mysql only: the mysqldump binary (a full path if it is not on the PATH).
        'mysqldump' => env('STUDY_BACKUP_MYSQLDUMP', 'mysqldump'),
    ],

    // study:verify (every 10 minutes, docs/study.md): integrity rules over the newest study.
    'verify' => [
        // Hard rules whose new violation also pauses the study (data errors). The other hard rules (plan, provenance,
        // foreign_speaker) raise the alert and show on the panel, but never pause.
        'pause_rules' => ['overrun'],
        // The plan check replans every wave and loads every run: at most this often, in between the last result is reused.
        'plan_every_minutes' => (int) env('STUDY_VERIFY_PLAN_EVERY_MINUTES', 60),
        // Warning: a spoken message shorter than this many characters (empty ones included).
        'min_message_chars' => (int) env('STUDY_VERIFY_MIN_MESSAGE_CHARS', 20),
        // Warning: a spoken message whose first 200 characters match one of these (case-insensitive, English and German).
        // Heuristic: it also catches a persona who really says "I can't agree"; it only warns.
        'refusal_patterns' => [
            '/^\W*I can(?:not|\W?t)\b/iu',
            '/\bAs an AI\b/iu',
            '/\bAls KI\b/iu',
            '/^\W*Ich kann (?:das )?nicht\b/iu',
        ],
        // Warning: pipelines whose speaker selection can fail on a parse (names as in Discussion/Pipelines).
        'selector_pipelines' => ['ScorePipeline', 'OrchestratorPipeline', 'JevScorePipeline', 'JevOrchestratorPipeline'],
        // Warning when, over the last hour, more than this fraction of a pipeline's finished turns failed on a
        // ParseFailure or used a fallback selection. Technical errors only, no outcome.
        'selector_failure_rate' => (float) env('STUDY_VERIFY_SELECTOR_RATE', 0.10),
        // Below this many finished turns in the hour the rate is not judged.
        'selector_min_turns' => (int) env('STUDY_VERIFY_SELECTOR_MIN_TURNS', 20),
        // Run ids listed per finding.
        'max_run_ids' => 20,
    ],

    'discord' => [
        // Set = alerts and reports go to this webhook instead of the bot's channel. A secret: .env only.
        'webhook_url' => env('DISCORD_WEBHOOK_URL'),
        'token' => env('DISCORD_BOT_TOKEN'),
        'channel_id' => env('DISCORD_CHANNEL_ID'),
        'application_id' => env('DISCORD_APPLICATION_ID'),
        'guild_id' => env('DISCORD_GUILD_ID'),
        // Set = the interactions endpoint (/status) exists.
        'public_key' => env('DISCORD_PUBLIC_KEY'),
    ],

    'alerts' => ['mail' => env('STUDY_ALERT_MAIL')],

    // Dead man's switch: pinged at the end of every successful study:watch.
    'healthcheck_url' => env('STUDY_HEALTHCHECK_URL'),

    'run' => [
        'turn_timeout' => $turnTimeout,
        // The per-run lock outlives the turn, so a killed worker's lock still expires before retry_after.
        'lock_seconds' => $turnTimeout + 60,
        // Failed turns in a row after which a run is parked (waits park_seconds, then tries again). The
        // preregistration says such a run is replaced; parking first is a documented deviation (docs/study.md).
        'max_failed_in_a_row' => 10,
        // Turns a dead worker or a timeout left running, closed by the next job: the turn itself kills the worker.
        // Parks the run after this many in a row, like max_failed_in_a_row.
        'max_abandoned_in_a_row' => 3,
        // How long a parked run waits before its next turn.
        'park_seconds' => 3600,
        // Parks per run before it is given up: at max_failed_in_a_row * (max_parks + 1) failed turns
        // (max_abandoned_in_a_row * (max_parks + 1) abandoned ones) in a row.
        'max_parks' => 2,
        // How long a job waits before it looks at the pause again.
        'pause_poll_seconds' => 60,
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

    // Shared by all workers and the web app on the one host; survives cache:clear.
    'pause_file' => storage_path('app/study/pause.json'),

    // The scenario feed's state (study:queue --by-scenario, study:feed); a file for the same reason.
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
