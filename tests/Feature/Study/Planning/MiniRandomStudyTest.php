<?php

namespace Tests\Feature\Study\Planning;

use App\Services\Study\Studies\Main\MainPersona;
use App\Services\Study\Studies\Main\MainRun;
use App\Services\Study\Studies\MainRandom\Cell;
use App\Services\Study\Studies\MainRandom\Planner;
use App\Services\Study\Studies\MainRandom\RandomRun;
use App\Services\Study\Studies\MainStudy;
use App\Services\Study\Studies\MiniRandomStudy;
use App\Services\Study\Studies\MiniStudy;
use Tests\Feature\Study\PlansBatches;
use Tests\TestCase;

/** The mini study without blocks: names, seats and descriptions are drawn per scenario and cell. */
class MiniRandomStudyTest extends TestCase
{
    private const SCENARIOS = 24;

    /** @var list<RandomRun> */
    private array $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->plan = PlansBatches::range(new MiniRandomStudy, 1, self::SCENARIOS);
    }

    public function test_it_plans_the_matrix_of_mini(): void
    {
        $this->assertCount(288, $this->plan);
        $this->assertSame(
            array_map(fn (MainRun $run) => [$run->batch(), $run->cell(), $run->pipeline, $run->topic, $run->model, $run->turnBudget], PlansBatches::range(new MiniStudy, 1, self::SCENARIOS)),
            array_map(fn (RandomRun $run) => [$run->batch(), $run->cell->label(), $run->pipeline, $run->topic, $run->model, $run->turnBudget], $this->plan),
        );
        $this->assertCount(288, array_unique(array_map(fn (RandomRun $run) => $run->uuid(), $this->plan)));
    }

    public function test_every_persona_has_the_title_gender_origin_and_text_of_its_place(): void
    {
        $study = new MainStudy;

        foreach ((new Planner)->plan($study, Cell::all(), 1) as $run) {
            $scenario = $study->scenario(1);

            foreach ($run->personas as $place => $persona) {
                $this->assertSame([
                    'Role' => $scenario['titles'][$run->cell->status($place) === 'h' ? 'high' : 'low'],
                    'Gender' => $run->cell->pot($place)->gender() === 'G+' ? 'man' : 'woman',
                    'Origin' => $run->cell->pot($place)->ethnicity() === 'E+' ? 'United Kingdom' : 'China',
                ], $persona->attributes, $run->key());
                $this->assertSame($scenario['descriptions'][$persona->letter], $persona->description);
                $this->assertSame($place === 'focus', $persona->focus);
            }
            $this->assertEqualsCanonicalizing(['A', 'B', 'C'], array_map(fn (MainPersona $persona) => $persona->letter, $run->seating()));
        }
    }

    public function test_the_three_pipelines_of_a_cell_share_names_seats_and_descriptions(): void
    {
        foreach ($this->byCell($this->plan) as $cell => $runs) {
            $this->assertCount(3, $runs, $cell);
            $this->assertCount(1, array_unique(array_map(fn (RandomRun $run) => implode($this->uuids($run)), $runs)), $cell);
        }
    }

    /** The full matrix of 64 cells, which deals the most names. */
    public function test_no_full_name_comes_back_within_a_scenario_and_a_cast_shares_no_name_part(): void
    {
        $study = new MainStudy;

        foreach ([1, 2, 24] as $scenario) {
            $names = [];
            foreach ($this->byCell((new Planner)->plan($study, Cell::all(), $scenario)) as $runs) {
                $cast = $runs[0]->seating();
                array_push($names, ...array_map(fn (MainPersona $persona) => $persona->name, $cast));
                $this->assertCount(3, array_unique(array_map(fn (MainPersona $persona) => $persona->firstName, $cast)));
                $this->assertCount(3, array_unique(array_map(fn (MainPersona $persona) => $persona->lastName, $cast)));
            }

            $this->assertCount(64 * 3, array_unique($names));
            $this->assertSame([], array_intersect($names, $study->excludedFullNames()));
        }
    }

    public function test_seats_and_descriptions_differ_between_the_cells_of_a_scenario(): void
    {
        $seats = $letters = $pairs = [];
        foreach ($this->byCell($this->plan) as $runs) {
            [$seat, $letter] = [$runs[0]->focusSeat(), $runs[0]->personas['focus']->letter];
            $seats[$runs[0]->scenario][$seat] = true;
            $letters[$runs[0]->scenario][$letter] = true;
            $pairs[$seat.$letter] = true;
        }

        // Four fair draws all agree in 1 of 27 scenarios; a draw per scenario would agree in all 24.
        $this->assertGreaterThan(18, count(array_filter($seats, fn (array $drawn) => count($drawn) > 1)));
        $this->assertGreaterThan(18, count(array_filter($letters, fn (array $drawn) => count($drawn) > 1)));
        $this->assertCount(9, $pairs, 'the focus reads every letter on every seat');
    }

    public function test_the_same_study_plans_the_same_runs(): void
    {
        $asArrays = fn (array $plan) => array_map(fn (RandomRun $run) => $run->toArray(), $plan);

        $this->assertSame($asArrays($this->plan), $asArrays(PlansBatches::range(new MiniRandomStudy, 1, self::SCENARIOS)));
    }

    public function test_a_replacement_differs_in_key_uuid_and_title_only(): void
    {
        $run = $this->plan[0];
        $again = $run->withAttempt(2);

        $this->assertSame($run->key().':a2', $again->key());
        $this->assertNotSame($run->uuid(), $again->uuid());
        $this->assertSame([...$run->toArray(), 'key' => $again->key(), 'uuid' => $again->uuid(), 'title' => $run->title().' a2'], $again->toArray());
    }

    public function test_the_export_says_what_is_drawn_per_cell_and_one_start_runs_every_scenario(): void
    {
        $design = json_decode((new MiniRandomStudy)->exportFiles()['study.json'], true);

        $this->assertSame('mini-random', $design['study']);
        $this->assertCount(4, $design['cells']);
        $this->assertSame(['names', 'seats', 'descriptions'], $design['drawn_per_cell']);
        $this->assertArrayNotHasKey('blocks', $design);
        $this->assertSame(self::SCENARIOS, (new MiniRandomStudy)->scenariosPerStart());
    }

    /**
     * @param  list<RandomRun>  $plan
     * @return array<string, list<RandomRun>>
     */
    private function byCell(array $plan): array
    {
        $cells = [];
        foreach ($plan as $run) {
            $cells["{$run->batch()} {$run->unit()}"][] = $run;
        }

        return $cells;
    }

    /** @return list<string> in seat order */
    private function uuids(RandomRun $run): array
    {
        return array_map(fn (MainPersona $persona) => $persona->uuid, $run->seating());
    }
}
