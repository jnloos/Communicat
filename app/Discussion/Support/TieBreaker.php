<?php

namespace App\Discussion\Support;

use App\Models\Expert;
use InvalidArgumentException;

/** Breaks ties with a fair draw. Not seeded: a repeated turn asks the model anew, so a repeatable draw would gain nothing. */
class TieBreaker
{
    /** @param  list<Expert>  $candidates */
    public function pick(array $candidates): Expert
    {
        if ($candidates === []) {
            throw new InvalidArgumentException('TieBreaker needs at least one candidate.');
        }

        return $candidates[random_int(0, count($candidates) - 1)];
    }
}
