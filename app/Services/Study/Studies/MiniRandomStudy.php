<?php

namespace App\Services\Study\Studies;

/**
 * The mini study with nothing held constant but the matrix: every status cell of a scenario draws its own names, seats
 * and descriptions. Its three pipelines still share the cast.
 */
class MiniRandomStudy extends MiniStudy
{
    public function name(): string
    {
        return 'mini-random';
    }

    public function drawUnit(int $block, string $statuses): array
    {
        return [$block, $statuses];
    }

    /** All of them, so one click runs the study through the night. */
    public function scenariosPerStart(): int
    {
        return count($this->batches());
    }

    public function design(): array
    {
        return ['seating' => 'cell', 'names_per' => 'cell'] + parent::design();
    }
}
