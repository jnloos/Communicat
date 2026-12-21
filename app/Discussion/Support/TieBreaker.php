<?php

namespace App\Discussion\Support;

use App\Models\Expert;
use App\Models\Project;
use InvalidArgumentException;

/**
 * Breaks ties with a reproducible draw from projects.seed and the turn index. Touches no global
 * RNG state.
 */
class TieBreaker
{
    /** @param  list<Expert>  $candidates */
    public function pick(array $candidates, Project $project, int $turnIndex): Expert
    {
        if ($candidates === []) {
            throw new InvalidArgumentException('TieBreaker needs at least one candidate.');
        }

        if (count($candidates) === 1) {
            return $candidates[0];
        }

        // Sorted by id so the caller's array order cannot influence the outcome.
        usort($candidates, fn (Expert $a, Expert $b) => $a->id <=> $b->id);

        $draw = crc32($project->seed.':'.$turnIndex);

        return $candidates[$draw % count($candidates)];
    }
}
