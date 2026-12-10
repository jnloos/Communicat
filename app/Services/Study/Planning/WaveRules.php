<?php

namespace App\Services\Study\Planning;

use App\Models\StudyWave;

/**
 * Thesis study, see docs/study.md.
 *
 * Whether a manifest can plan wave N over a scenario range: the range lies in the file, and a wave that
 * exists already is only continued (an interrupted apply) with the very same file and range. Which waves
 * follow which, and whether a later wave changes the core, is the planner's decision, not a lock.
 */
final class WaveRules
{
    /** @return list<string> why the wave is refused */
    public function check(Manifest $manifest, int $number, int $from, int $to): array
    {
        if ($number < 1 || ! self::rangeFits($manifest, $from, $to)) {
            return ["Wave {$number}, scenarios {$from} to {$to}: the wave is numbered from 1 and its range lies within scenarios 1 to ".count($manifest->scenarios()).'.'];
        }

        $existing = StudyWave::where('study', $manifest->study())->where('number', $number)->first();
        $problems = [];

        if ($existing !== null && [$existing->first_scenario, $existing->last_scenario] !== [$from, $to]) {
            $problems[] = "Wave {$existing->number} exists with a different range ({$existing->first_scenario} to {$existing->last_scenario}).";
        }
        if ($existing !== null && $existing->manifest_sha256 !== $manifest->sha256()) {
            $problems[] = "Wave {$existing->number} exists with a different manifest.";
        }

        return $problems;
    }

    /** Whether from..to is a non-empty range of the file's scenarios; the planner needs nothing more. */
    public static function rangeFits(Manifest $manifest, int $from, int $to): bool
    {
        return $from >= 1 && $from <= $to && $to <= count($manifest->scenarios());
    }
}
