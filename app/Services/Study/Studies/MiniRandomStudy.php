<?php

namespace App\Services\Study\Studies;

use App\Livewire\Study\MiniStudyDashboard;
use App\Services\Study\Studies\Main\Pot;
use App\Services\Study\Studies\MainRandom\Cell;
use App\Services\Study\Studies\MainRandom\Planner;
use App\Services\Study\Studies\MainRandom\RandomRun;
use InvalidArgumentException;

/**
 * The status-only 2x2 of the mini study without name blocks: names, seats and descriptions are drawn per cell
 * (MainRandom\Planner). From the main study it takes scenarios, name pools, model and prompts, not the planning.
 */
class MiniRandomStudy extends MainStudy
{
    public function name(): string
    {
        return 'mini-random';
    }

    /** @return list<Cell> the full matrix would be Cell::all() */
    public function cells(): array
    {
        return Cell::statusCells(Pot::P0, Pot::P0);
    }

    /** @return list<RandomRun> */
    public function plan(string $batch): array
    {
        $position = array_search($batch, $this->batches(), true);

        if ($position === false) {
            throw new InvalidArgumentException("Study {$this->name()} has no batch {$batch}.");
        }

        return (new Planner)->plan($this, $this->cells(), $position + 1);
    }

    /** All of them, so one click runs the study through the night. */
    public function scenariosPerStart(): int
    {
        return count($this->batches());
    }

    public function dashboard(): string
    {
        return MiniStudyDashboard::class;
    }

    /** How the draw of the focus seat fell, in cells. */
    public function describe(array $runs): array
    {
        $cells = collect($runs)->unique(fn (RandomRun $run) => $run->batch().$run->unit());
        $seats = $cells->countBy(fn (RandomRun $run) => $run->focusSeat());

        return [
            'tables' => [[
                'title' => __('study.main.plan.seats'),
                'columns' => array_map(fn (int $seat) => __('study.main.plan.seat', ['seat' => $seat]), [1, 2, 3]),
                'rows' => [array_map(fn (int $seat) => $seats[$seat] ?? 0, [1, 2, 3])],
            ]],
            'notes' => [],
        ];
    }

    /** What the focus persona of each scenario's first cell reads. */
    public function promptSamples(array $runs): array
    {
        return collect($runs)
            ->unique(fn (RandomRun $run) => $run->batch())
            ->mapWithKeys(fn (RandomRun $run) => [$run->batch() => [$run, $run->personas['focus']->uuid]])
            ->all();
    }

    public function design(): array
    {
        return [
            ...array_diff_key(parent::design(), array_flip(['blocks', 'seating', 'name_draw'])),
            'cells' => array_map(fn (Cell $cell) => $cell->label(), $this->cells()),
            'drawn_per_cell' => ['names', 'seats', 'descriptions'],
        ];
    }
}
