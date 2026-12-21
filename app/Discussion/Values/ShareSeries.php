<?php

namespace App\Discussion\Values;

/**
 * The four trajectory curves: both units, cumulative and rolling. Values are `{mode}_{unit}`,
 * as in the CLI columns and the panel toggles.
 */
enum ShareSeries: string
{
    case CumulativeTurns = 'cumulative_turns';
    case CumulativeWords = 'cumulative_words';
    case RollingTurns = 'rolling_turns';
    case RollingWords = 'rolling_words';

    /** The curve for one aggregation of one unit; every pairing has a case. */
    public static function of(CurveMode $mode, ShareUnit $unit): self
    {
        return self::from("{$mode->value}_{$unit->value}");
    }
}
