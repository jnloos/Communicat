<?php

namespace Tests\Feature\Study\Planning;

use App\Models\Expert;
use App\Models\PersonaAttribute;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\StudyPersona;
use App\Models\StudyRun;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\User;
use App\Services\Study\Planning\Catalog;
use App\Services\Study\Planning\PlanRefused;
use App\Services\Study\Planning\PlanWriter;
use App\Services\Study\Studies\Main\MainRun;
use App\Services\Study\StudyRuns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Study\FixtureStudy;
use Tests\Feature\Study\PlansBatches;
use Tests\TestCase;

class PlanWriterTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['is_admin' => true]);
    }

    public function test_it_opens_every_planned_run_with_its_personas_tags_and_seats(): void
    {
        $hidden = PersonaAttribute::create(['name' => 'Hobby', 'self_template' => 'You like :value.', 'roster_template' => ':value']);
        $study = self::tiny();
        $runs = $this->write($study, 1, 1);

        $this->assertSame(64, Project::count());
        $this->assertSame(16 * 6, Expert::count());

        $run = $runs[5];
        $project = Project::findOrFail(StudyRun::where('uuid', $run->uuid)->value('project_id'));

        $this->assertSame([$run->title(), $run->topic, 'openai-gpt-5-mini', 'ScorePipeline', 30],
            [$project->title, $project->description, $project->model, $project->pipeline, $project->turn_budget]);
        $this->assertSame(array_map(fn ($persona) => $persona->uuid, $run->seating()), $project->experts->map(fn ($expert) => StudyPersona::where('expert_id', $expert->id)->value('uuid'))->all());
        $this->assertSame([1, 2, 3], $project->experts->pluck('pivot.seat')->all());

        $this->assertSame([
            'study' => 'tiny', 'scenario' => 'S01', 'block' => 'B02', 'focus profile' => $run->focusProfile(),
            'duo profile' => $run->duoProfile(), 'focus seat' => (string) $run->seatOf('focus'), 'pipeline' => 'Score',
        ], $this->tagsOf($project, ['study', 'scenario', 'block', 'focus profile', 'duo profile', 'focus seat', 'pipeline']));

        $levels = collect($project->attributeVisibilities())->map->value->all();
        $this->assertSame(['all', 'all', 'all', 'none'], array_values(array_map(fn ($id) => $levels[$id], [
            Catalog::role()->id, PersonaAttribute::where('name', 'Gender')->value('id'), PersonaAttribute::where('name', 'Origin')->value('id'), $hidden->id,
        ])));

        $focus = $project->experts->firstWhere('name', $run->personas['focus']->name);
        $this->assertSame($run->personas['focus']->name, $focus->name);
        $this->assertSame($run->personas['focus']->attributes, $focus->personaAttributes->pluck('pivot.value', 'name')->only(['Role', 'Gender', 'Origin'])->all());
        $this->assertSame(['study' => 'tiny', 'first name' => $run->personas['focus']->firstNameId, 'subgroup' => $run->personas['focus']->subgroup, 'focus persona' => 'true'],
            $this->tagsOf($focus, ['study', 'first name', 'subgroup', 'focus persona']));
        $duo = $project->experts->firstWhere('name', $run->personas['duo1']->name);
        $this->assertSame(['focus persona' => 'false'], $this->tagsOf($duo, ['focus persona']));

        // One sidebar group per focus × duo cell; scenario 1 has one run per cell.
        $group = ProjectGroup::findOrFail($project->groupIdFor($this->owner));
        $this->assertSame("{$run->focusProfile()} · {$run->duoProfile()} (tiny)", $group->name);
        $this->assertSame(64, ProjectGroup::where('user_id', $this->owner->id)->count());
        $this->assertSame(1, $group->projects()->count());
    }

    public function test_the_profile_values_are_created_in_canonical_order(): void
    {
        $this->write(self::tiny(), 1, 1);

        $names = TagCategory::ofScope(TagScope::Project)->where('name', 'focus profile')->firstOrFail()->values->pluck('name')->all();

        $this->assertSame(['S+|G+|E+', 'S−|G+|E+', 'S+|G+|E−', 'S−|G+|E−', 'S+|G−|E+', 'S−|G−|E+', 'S+|G−|E−', 'S−|G−|E−'], $names);
    }

    public function test_writing_again_changes_nothing(): void
    {
        $this->write(self::tiny(), 1, 1);
        $before = [$this->snapshot(), $this->counts()];

        Carbon::setTestNow(now()->addHour());
        $this->write(self::tiny(), 1, 1);

        $this->assertSame($before, [$this->snapshot(), $this->counts()]);
    }

    public function test_a_gender_definition_with_other_templates_refuses_before_anything_is_written(): void
    {
        PersonaAttribute::create(['name' => 'Gender', 'self_template' => 'You are a :value person.', 'roster_template' => ':value']);

        $this->assertRefused(fn () => $this->write(self::tiny(), 1, 1), 'Attribute Gender');
        $this->assertSame(0, Project::count());
        $this->assertSame(0, Expert::count());
        $this->assertSame(0, TagCategory::count());
    }

    /** A new draw would seat other people beside the stored ones, so a gap in a batch is not filled. */
    public function test_a_batch_with_a_missing_run_is_refused(): void
    {
        $this->write(self::tiny(), 1, 1);
        Project::orderBy('id')->skip(7)->firstOrFail()->delete();

        $this->assertRefused(fn () => $this->write(self::tiny(), 1, 1), 'Batch S01: 1 of 64 runs are missing');
        $this->assertSame(63, Project::count());
        $this->assertSame(16 * 6, Expert::count());
    }

    public function test_block_seating_writes_one_record_per_persona(): void
    {
        $runs = $this->write(PlannerBlockSeatingTest::blockStudy(), 1, 1);

        $this->assertSame(16 * 4 * 3, Project::count());
        // Each of the 48 people is written with the high and with the low title.
        $this->assertSame(16 * 3 * 2, Expert::count());
        $this->assertSame(16 * 3, Expert::distinct()->count('name'));
        $this->assertSame(16 * 3 * 2, collect($runs)->flatMap->seating()->unique(fn ($persona) => $persona->uuid)->count());
    }

    public function test_a_planned_name_held_by_another_persona_refuses(): void
    {
        $plan = PlansBatches::range(self::tiny(), 1, 1);
        $name = $plan[40]->personas['duo2']->name;
        Expert::factory()->create(['name' => $name]);

        $this->assertRefused(fn () => app(PlanWriter::class)->write(self::tiny(), $plan, $this->owner), $name);
        $this->assertSame(0, Project::count());
    }

    public function test_a_planned_name_held_by_this_studys_persona_is_accepted(): void
    {
        $plan = $this->write(self::tiny(), 1, 1);
        Project::query()->each(fn (Project $project) => $project->delete());

        app(PlanWriter::class)->write(self::tiny(), $plan, $this->owner);

        $this->assertSame(64, Project::count());
        $this->assertSame(16 * 6, Expert::count());
    }

    public function test_planning_appended_scenarios_leaves_the_earlier_ones_untouched(): void
    {
        $this->write(self::tiny(), 1, 1);
        $before = $this->snapshot();

        Carbon::setTestNow(now()->addHour());
        $this->write(self::tiny(appended: true), 2, 2);

        $this->assertSame(128, Project::count());
        $earlier = array_intersect_key($this->snapshot(), $before);
        $this->assertSame($before, $earlier);
        $this->assertSame(64, StudyRuns::of('tiny', 'S02')->count());
    }

    /** The tiny study; appended: a second scenario after the first, same core. */
    public static function tiny(bool $appended = false): FixtureStudy
    {
        $data = FixtureStudy::decode('tiny-manifest.json');

        if ($appended) {
            $data['scenarios'][] = ['id' => 2, 'topic' => 'Should the market move to the square?'] + array_slice($data['scenarios'][0], 2);
        }

        return new FixtureStudy($data);
    }

    /** @return list<MainRun> the plan it wrote */
    private function write(FixtureStudy $study, int $from, int $to): array
    {
        $plan = PlansBatches::range($study, $from, $to);
        app(PlanWriter::class)->write($study, $plan, $this->owner);

        return $plan;
    }

    private function assertRefused(callable $write, string $expected): void
    {
        try {
            $write();
            $this->fail('The plan was written.');
        } catch (PlanRefused $exception) {
            $this->assertStringContainsString($expected, implode("\n", $exception->problems));
        }
    }

    /** @return array<string, string> category name => value name */
    private function tagsOf(Project|Expert $model, array $categories): array
    {
        $tags = $model->tagValues()->with('category')->get()->mapWithKeys(fn ($value) => [$value->category->name => $value->name]);

        return collect($categories)->mapWithKeys(fn ($name) => [$name => $tags[$name] ?? null])->all();
    }

    private function counts(): array
    {
        return array_map(fn (string $table) => DB::table($table)->count(), [
            'taggables', 'tag_values', 'project_attribute_visibility', 'project_contributors', 'expert_persona_attribute', 'messages', 'project_groups',
        ]);
    }

    /** Every project and expert with its update time and tags, keyed by class and id. */
    private function snapshot(): array
    {
        $rows = [];
        foreach ([Project::class, Expert::class] as $class) {
            foreach ($class::with('tagValues')->get() as $model) {
                $rows[$class.':'.$model->id] = [(string) $model->updated_at, $model->tagValues->pluck('id')->sort()->values()->all()];
            }
        }

        return $rows;
    }
}
