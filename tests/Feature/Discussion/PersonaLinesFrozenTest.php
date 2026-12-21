<?php

namespace Tests\Feature\Discussion;

use App\Discussion\Support\PersonaLines;
use App\Discussion\Values\AttributeVisibility;
use App\Models\Expert;
use App\Services\Study\Planning\Catalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PromptFixtures;
use Tests\TestCase;

/** A run frozen now reads no attribute table. */
class PersonaLinesFrozenTest extends TestCase
{
    use PromptFixtures, RefreshDatabase;

    public function test_a_run_frozen_now_renders_prompts_without_any_attribute_query(): void
    {
        $project = $this->fixtureProject();
        $levels = array_map(fn ($level) => $level->value, PersonaLines::liveVisibilitiesOf($project));
        $cast = $project->contributingExperts()->map(fn (Expert $expert) => [
            'seat' => $expert->pivot->seat,
            'expert_id' => $expert->id,
            'name' => $expert->name,
            'attributes' => PersonaLines::snapshotFor($expert),
        ])->values()->all();
        $project->update(['run_config' => ['attribute_visibility' => $levels, 'cast' => $cast]]);
        $project = $project->fresh();
        $expert = Expert::findOrFail(11);

        DB::enableQueryLog();
        for ($call = 0; $call < 5; $call++) {
            $lines = PersonaLines::for($project, $expert);
            $lines->selfLines();
            $lines->rosterLabel();
        }

        $this->assertSame([], DB::getQueryLog());
        $this->assertSame(['You are Student.'], PersonaLines::for($project, $expert)->selfLines());
    }

    public function test_the_live_visibilities_cost_two_queries_and_the_ids_come_from_one_place(): void
    {
        $project = $this->fixtureProject(AttributeVisibility::Own);
        $project = $project->fresh();

        DB::enableQueryLog();
        $byName = PersonaLines::liveVisibilitiesOf($project);

        $this->assertLessThanOrEqual(2, count(DB::getQueryLog()));
        $this->assertSame(['Role' => AttributeVisibility::Own], $byName);
        $this->assertSame([Catalog::role()->id => AttributeVisibility::Own], $project->attributeVisibilities());
    }
}
