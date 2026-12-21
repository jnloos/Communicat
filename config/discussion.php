<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Reading pause between auto-generated turns
    |--------------------------------------------------------------------------
    | After a persona message is shown, the next turn is queued with a delay
    | derived from the visible content length so users can read before the loop
    | continues. The message appears immediately; only the follow-up is delayed.
    */
    'reading_chars_per_second' => (int) env('DISCUSSION_READING_CHARS_PER_SECOND', 18),
    'reading_delay_min_seconds' => (int) env('DISCUSSION_READING_DELAY_MIN', 2),
    'reading_delay_max_seconds' => (int) env('DISCUSSION_READING_DELAY_MAX', 15),

    /*
    |--------------------------------------------------------------------------
    | Pipeline and memory
    |--------------------------------------------------------------------------
    | Defaults a project may override (Project::summarizeThreshold()/summarizeOldest()).
    | Summarize folds the `summarize_oldest` oldest messages once `summarize_threshold`
    | are unsummarized; oldest must be smaller than threshold.
    */
    'default_pipeline' => env('DISCUSSION_DEFAULT_PIPELINE', 'RoundRobinPipeline'),
    'summarize_threshold' => (int) env('DISCUSSION_SUMMARIZE_THRESHOLD', 40),
    'summarize_oldest' => (int) env('DISCUSSION_SUMMARIZE_OLDEST', 20),

    /*
    |--------------------------------------------------------------------------
    | Share trajectory
    |--------------------------------------------------------------------------
    | Window (spoken turns) of the rolling share in ShareTrajectory. Smaller = more sensitive, noisier.
    */
    'share_window' => (int) env('DISCUSSION_SHARE_WINDOW', 20),

    /*
    |--------------------------------------------------------------------------
    | Prompt text retention
    |--------------------------------------------------------------------------
    | Hours a prompt text stays in `prompt_logs`; then `prompts:prune` archives it (zstd, needs ext-zstd).
    | 0 = keep forever.
    */
    'prompt_retention_hours' => (int) env('PROMPT_RETENTION_HOURS', 24),

];
