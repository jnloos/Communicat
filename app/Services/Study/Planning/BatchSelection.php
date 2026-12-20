<?php

namespace App\Services\Study\Planning;

use App\Services\Study\Studies\Study;
use InvalidArgumentException;

/**
 * Thesis study, see docs/study.md.
 *
 * Which batches a command works on: `all`, one label, a range `S01-S03` (by position in Study::batches()) or a
 * comma list `S01,S04`; the two forms mix.
 */
final class BatchSelection
{
    /**
     * @return list<string> in the study's order, without duplicates
     *
     * @throws InvalidArgumentException with the reason
     */
    public static function parse(Study $study, string $spec): array
    {
        $batches = $study->batches();
        $spec = trim($spec);

        if ($spec === 'all') {
            return $batches;
        }

        $positions = [];
        foreach (explode(',', $spec) as $item) {
            $item = trim($item);
            // A label may contain a hyphen itself, so the item as a whole is tried first.
            if (($at = array_search($item, $batches, true)) !== false) {
                $positions[$at] = true;

                continue;
            }

            [$from, $to] = array_pad(explode('-', $item, 2), 2, '');
            $first = array_search($from, $batches, true);
            $last = array_search($to, $batches, true);

            if ($first === false || $last === false) {
                throw new InvalidArgumentException("Batch {$item} is not one of the batches of study {$study->name()} (".implode(', ', $batches).').');
            }

            if ($first > $last) {
                throw new InvalidArgumentException("Range {$item} runs backwards.");
            }

            foreach (range($first, $last) as $at) {
                $positions[$at] = true;
            }
        }

        ksort($positions);

        return array_map(fn (int $at) => $batches[$at], array_keys($positions));
    }
}
