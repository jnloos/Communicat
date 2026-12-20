<?php

namespace Tests\Feature\Study\Planning;

use App\Services\Study\Planning\BatchSelection;
use InvalidArgumentException;
use Tests\Feature\Study\FixtureStudy;
use Tests\TestCase;

class BatchSelectionTest extends TestCase
{
    private function study(): FixtureStudy
    {
        $data = FixtureStudy::decode('tiny-manifest.json');
        $data['scenarios'] = array_map(fn (int $id) => ['id' => $id] + $data['scenarios'][0], range(1, 5));

        return new FixtureStudy($data);
    }

    public function test_it_parses_all_one_batch_ranges_and_lists_in_the_studys_order(): void
    {
        $study = $this->study();

        $this->assertSame(['S01', 'S02', 'S03', 'S04', 'S05'], BatchSelection::parse($study, 'all'));
        $this->assertSame(['S02'], BatchSelection::parse($study, 'S02'));
        $this->assertSame(['S02', 'S03', 'S04'], BatchSelection::parse($study, 'S02-S04'));
        $this->assertSame(['S01', 'S04', 'S05'], BatchSelection::parse($study, 'S04,S01,S05,S04'));
        $this->assertSame(['S01', 'S02', 'S05'], BatchSelection::parse($study, 'S01-S02,S05'));
    }

    public function test_it_refuses_what_is_not_a_batch_or_runs_backwards(): void
    {
        $study = $this->study();

        foreach (['', 'S06', 'S01-S09', 'x', 'S04-S02'] as $spec) {
            try {
                BatchSelection::parse($study, $spec);
                $this->fail("{$spec} was accepted.");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}
