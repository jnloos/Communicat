<?php

namespace App\Services\Study\Control;

use App\Models\StudyEvent;
use App\Services\Study\Watch\AlertLevel;

/**
 * Thesis study, see docs/study.md.
 *
 * The log entry of a control done by hand (pause, resume, feed start and stop) in the dashboard's
 * "Latest messages", whoever did it: the logged-in user, or `console` for a study:* command.
 */
final class ManualEvent
{
    /**
     * @param  string  $key  of study.watch.*
     * @param  array<string, scalar>  $params
     */
    public static function record(string $key, array $params = []): void
    {
        StudyEvent::create([
            'kind' => 'manual',
            'level' => AlertLevel::Info->value,
            'message' => __("study.watch.{$key}", ['user' => auth()->user()?->name ?? 'console'] + $params),
        ]);
    }
}
