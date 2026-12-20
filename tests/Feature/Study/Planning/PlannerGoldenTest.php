<?php

namespace Tests\Feature\Study\Planning;

use App\Services\Study\Studies\Main\MainRun;
use Tests\Feature\Study\FixtureStudy;
use Tests\TestCase;

/**
 * Pins the planner's output for the tiny study byte for byte, and with it
 * Randomizer and Xoshiro256StarStar: a PHP upgrade that changed a draw would
 * reseat or rename a study silently. Regenerate plan-golden.json only for a
 * deliberate change of the algorithm.
 */
class PlannerGoldenTest extends TestCase
{
    public function test_the_plan_of_the_tiny_study_is_pinned(): void
    {
        $this->assertSame(file_get_contents(__DIR__.'/../fixtures/plan-golden.json'), self::render());
    }

    public static function render(): string
    {
        $plan = FixtureStudy::fixture('tiny-manifest.json')->plan('S01');

        return json_encode(array_map(fn (MainRun $run) => $run->toArray(), $plan), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    }
}
