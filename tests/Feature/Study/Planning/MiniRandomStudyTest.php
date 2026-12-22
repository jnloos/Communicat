<?php

namespace Tests\Feature\Study\Planning;

use App\Services\Study\Studies\Main\MainPersona;
use App\Services\Study\Studies\Main\MainRun;
use App\Services\Study\Studies\MiniRandomStudy;
use App\Services\Study\Studies\MiniStudy;
use Tests\Feature\Study\PlansBatches;
use Tests\TestCase;

/** The mini study whose names, seats and descriptions are drawn per scenario and status cell. */
class MiniRandomStudyTest extends TestCase
{
    private const SCENARIOS = 24;

    /** @var list<MainRun> */
    private array $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->plan = PlansBatches::range(new MiniRandomStudy, 1, self::SCENARIOS);
    }

    public function test_it_plans_the_matrix_of_mini(): void
    {
        $matrix = fn (array $plan) => array_map(fn (MainRun $run) => [$run->batch(), $run->cell(), $run->pipeline, $run->topic, $run->model, $run->turnBudget], $plan);

        $this->assertCount(288, $this->plan);
        $this->assertSame($matrix(PlansBatches::range(new MiniStudy, 1, self::SCENARIOS)), $matrix($this->plan));
    }

    public function test_the_three_pipelines_of_a_cell_share_names_seats_and_descriptions(): void
    {
        foreach ($this->cells() as $cell => $runs) {
            $this->assertCount(3, $runs, $cell);
            $this->assertCount(1, array_unique(array_map(fn (MainRun $run) => serialize([$run->seats, $this->uuids($run)]), $runs)), $cell);
        }
    }

    public function test_no_full_name_comes_back_in_another_cell_of_the_scenario(): void
    {
        $names = [];
        foreach ($this->cells() as $runs) {
            array_push($names, ...array_map(fn (MainPersona $persona) => "{$runs[0]->scenario}:{$persona->name}", $runs[0]->seating()));
        }

        $this->assertCount(self::SCENARIOS * 4 * 3, array_unique($names));
    }

    public function test_seats_and_descriptions_differ_between_the_cells_of_a_scenario(): void
    {
        $seats = $letters = [];
        foreach ($this->cells() as $runs) {
            $seats[$runs[0]->scenario][$runs[0]->seatOf('focus')] = true;
            $letters[$runs[0]->scenario][$runs[0]->personas['focus']->letter] = true;
        }

        // Four fair draws all agree in 1 of 27 scenarios; a draw per scenario would agree in all 24.
        $this->assertGreaterThan(18, count(array_filter($seats, fn (array $drawn) => count($drawn) > 1)));
        $this->assertGreaterThan(18, count(array_filter($letters, fn (array $drawn) => count($drawn) > 1)));
    }

    public function test_the_focus_reads_every_letter_on_every_seat(): void
    {
        $pairs = array_map(fn (array $runs) => $runs[0]->seatOf('focus').$runs[0]->personas['focus']->letter, $this->cells());

        $this->assertCount(9, array_unique($pairs));
    }

    public function test_it_shares_no_run_or_persona_with_mini(): void
    {
        $uuids = fn (array $plan) => array_merge(...array_map(fn (MainRun $run) => [$run->uuid, ...$this->uuids($run)], $plan));

        $this->assertSame([], array_intersect($uuids($this->plan), $uuids(PlansBatches::range(new MiniStudy, 1, self::SCENARIOS))));
    }

    public function test_the_export_says_what_is_drawn_per_cell_and_one_start_runs_every_scenario(): void
    {
        $design = json_decode((new MiniRandomStudy)->exportFiles()['study.json'], true);

        $this->assertSame(['mini-random', 'cell', 'cell'], [$design['study'], $design['seating'], $design['names_per']]);
        $this->assertSame(self::SCENARIOS, (new MiniRandomStudy)->scenariosPerStart());
    }

    /** @return array<string, list<MainRun>> scenario and status cell => its runs */
    private function cells(): array
    {
        $cells = [];
        foreach ($this->plan as $run) {
            $cells["{$run->batch()}:{$run->focusStatus}{$run->duoStatus}"][] = $run;
        }

        return $cells;
    }

    /** @return list<string> */
    private function uuids(MainRun $run): array
    {
        return array_map(fn (MainPersona $persona) => $persona->uuid, $run->seating());
    }
}
