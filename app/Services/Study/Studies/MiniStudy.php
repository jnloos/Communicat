<?php

namespace App\Services\Study\Studies;

/**
 * Thesis study, see docs/study.md.
 *
 * The 2×2 mini study: status only (focus × duo), on the main study's scenarios and names,
 * in name block 1 alone (focus and duo both G+E+): 4 status cells × 3 pipelines per scenario.
 * Its names are those of the main study's block 1 (the name draw has no study in its key);
 * seats, seeds and uuids are its own.
 */
class MiniStudy extends MainStudy
{
    public function name(): string
    {
        return 'mini';
    }

    public function blocks(): array
    {
        return [1];
    }
}
