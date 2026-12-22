<?php

namespace Tests\Feature\Study\Planning;

use App\Services\Study\Studies\Main\MainRun;
use App\Services\Study\Studies\MainStudy;
use App\Services\Study\Studies\MiniRandomStudy;
use App\Services\Study\Studies\MiniStudy;
use App\Services\Study\Studies\Run;
use App\Services\Study\Studies\Studies;
use InvalidArgumentException;
use Tests\Feature\Study\PlansBatches;
use Tests\TestCase;

/** The registered studies: main and its 2×2 minis. */
class StudiesTest extends TestCase
{
    public function test_the_registry_lists_main_and_both_minis(): void
    {
        $this->assertSame(['main', 'mini', 'mini-random'], Studies::names());
        $this->assertInstanceOf(MainStudy::class, Studies::find('main'));
        $this->assertInstanceOf(MiniStudy::class, Studies::find('mini'));
        $this->assertInstanceOf(MiniRandomStudy::class, Studies::find('mini-random'));
        $this->assertNull(Studies::find('x'));
    }

    public function test_main_and_mini_plan_in_24_batches_and_refuse_another(): void
    {
        $labels = array_map(fn (int $id) => sprintf('S%02d', $id), range(1, 24));

        foreach ([new MainStudy, new MiniStudy] as $study) {
            $this->assertSame($labels, $study->batches());
            $this->assertSame('S25', $this->refusedBatch($study));
            $this->assertSame(array_fill(0, count($study->plan('S02')), 'S02'), array_map(fn (Run $run) => $run->batch(), $study->plan('S02')));
        }
    }

    public function test_main_exports_its_design_names_and_24_scenarios(): void
    {
        $files = (new MainStudy)->exportFiles();

        $this->assertSame(
            ['study.json', 'names.json', ...array_map(fn (int $id) => sprintf('scenarios/s%02d.json', $id), range(1, 24))],
            array_keys($files),
        );
        $this->assertSame('main', json_decode($files['study.json'], true)['study']);
        $this->assertSame(file_get_contents(resource_path('study/main/names.json')), $files['names.json']);
    }

    public function test_main_plans_4608_runs_for_24_scenarios(): void
    {
        $plan = PlansBatches::range(new MainStudy, 1, 24);

        $this->assertCount(24 * 16 * 4 * 3, $plan);
        $this->assertCount(4608, array_unique(array_map(fn (MainRun $run) => $run->key, $plan)));
        $this->assertSame('main:s11:b07:lh:BlindQualityPipeline', $plan[2000]->key);
    }

    public function test_mini_plans_block_1_only_with_every_status_cell_and_pipeline(): void
    {
        $plan = PlansBatches::range(new MiniStudy, 1, 24);

        $this->assertCount(288, $plan);
        $this->assertSame([1], array_values(array_unique(array_map(fn (MainRun $run) => $run->block, $plan))));
        $this->assertCount(12, array_unique(array_map(fn (MainRun $run) => $run->focusStatus.$run->duoStatus.$run->pipeline, $plan)));
        $this->assertCount(4 * 3, array_unique(array_map(fn (MainRun $run) => $run->key, array_slice($plan, 0, 12))));
    }

    private function refusedBatch(MainStudy $study): string
    {
        try {
            $study->plan('S25');
        } catch (InvalidArgumentException) {
            return 'S25';
        }

        return '';
    }
}
