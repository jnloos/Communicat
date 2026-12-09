<?php

namespace App\Services\Study\Planning;

use App\Models\StudyWave;

/**
 * Thesis study, see docs/study.md.
 *
 * Whether a manifest may plan wave N over a scenario range (spec 1.3). A later
 * wave continues where the last one stopped, on the same core and the same
 * scenarios it planned; scenarios not planned yet may
 * still change. Asking for a wave that exists continues an interrupted apply,
 * so only the very same file and range pass.
 *
 * Two checks of a later wave can be overridden explicitly (study:plan --force --reason, docs/study.md):
 * the manifest's core differs from the previous wave's, and an earlier scenario differs from what that wave
 * planned. Everything else stays hard, because it would corrupt the numbering or the planning itself: wave
 * numbering and gaps, a previous wave missing or not applied, the start scenario, the range, a wave that
 * exists with another range or manifest.
 */
final class WaveRules
{
    /** @return list<string> why the wave is refused, overridable reasons included; empty = accepted */
    public function problems(Manifest $manifest, int $number, int $from, int $to): array
    {
        $check = $this->check($manifest, $number, $from, $to);

        return [...$check['hard'], ...$check['overridable']];
    }

    /**
     * Why the wave is refused; the overridable ones may be waived, but never together with a hard one.
     *
     * @return array{hard: list<string>, overridable: list<string>}
     */
    public function check(Manifest $manifest, int $number, int $from, int $to): array
    {
        if ($number < 1 || ! self::rangeFits($manifest, $from, $to)) {
            return ['hard' => ["Wave {$number}, scenarios {$from} to {$to}: the wave is numbered from 1 and its range lies within scenarios 1 to ".count($manifest->scenarios()).'.'], 'overridable' => []];
        }

        $existing = $this->wave($manifest->study(), $number);
        if ($existing !== null) {
            return ['hard' => $this->sameWave($existing, $manifest, $from, $to), 'overridable' => []];
        }

        if ($number === 1) {
            return ['hard' => $from === 1 ? [] : ['Wave 1 must start at scenario 1.'], 'overridable' => []];
        }

        return $this->nextWave($manifest, $number, $from);
    }

    /** Whether from..to is a non-empty range of the file's scenarios; the planner needs nothing more. */
    public static function rangeFits(Manifest $manifest, int $from, int $to): bool
    {
        return $from >= 1 && $from <= $to && $to <= count($manifest->scenarios());
    }

    /** @return list<string> */
    private function sameWave(StudyWave $existing, Manifest $manifest, int $from, int $to): array
    {
        $problems = [];
        if ([$existing->first_scenario, $existing->last_scenario] !== [$from, $to]) {
            $problems[] = "Wave {$existing->number} exists with a different range ({$existing->first_scenario} to {$existing->last_scenario}).";
        }
        if ($existing->manifest_sha256 !== $manifest->sha256()) {
            $problems[] = "Wave {$existing->number} exists with a different manifest.";
        }

        return $problems;
    }

    /** @return array{hard: list<string>, overridable: list<string>} */
    private function nextWave(Manifest $manifest, int $number, int $from): array
    {
        $previous = $this->wave($manifest->study(), $number - 1);
        if ($previous === null) {
            return ['hard' => ['Wave '.($number - 1).' does not exist.'], 'overridable' => []];
        }

        $hard = [];
        $overridable = [];
        if (! $previous->isApplied()) {
            $hard[] = "Wave {$previous->number} is not applied yet.";
        }
        if ($from !== $previous->last_scenario + 1) {
            $hard[] = "Wave {$number} must start at scenario ".($previous->last_scenario + 1).'.';
        }
        if ($previous->core_sha256 !== $manifest->coreHash()) {
            $overridable[] = "The manifest's core differs from wave {$previous->number}'s.";
        }

        $planned = $previous->manifest();
        for ($scenario = 1; $scenario <= $previous->last_scenario; $scenario++) {
            if ($planned->scenarioHash($scenario) !== $manifest->scenarioHash($scenario)) {
                $overridable[] = "Scenario {$scenario} differs from the one wave {$previous->number} planned.";
            }
        }

        return ['hard' => $hard, 'overridable' => $overridable];
    }

    private function wave(string $study, int $number): ?StudyWave
    {
        return StudyWave::where('study', $study)->where('number', $number)->first();
    }
}
