<?php

namespace Tests\Feature\Study\Planning;

use App\Models\Expert;
use App\Models\PersonaAttribute;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\StudyWave;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\User;
use App\Services\Study\Planning\Manifest;
use App\Services\Study\Planning\Planner;
use App\Services\Study\Planning\WaveRefused;
use App\Services\Study\Planning\WaveWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WaveWriterTest extends TestCase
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
        $manifest = self::tiny();
        $this->write($manifest, 1, 1, 1);

        $this->assertSame(64, Project::count());
        $this->assertSame(16 * 6, Expert::count());

        $run = (new Planner)->plan($manifest, 1, 1)[5];
        $project = Project::where('uuid', $run->uuid)->firstOrFail();

        $this->assertSame([$run->title(), $run->topic, 'openai-gpt-5-mini', 'ScorePipeline', 30, $run->seed],
            [$project->title, $project->description, $project->model, $project->pipeline, $project->turn_budget, $project->seed]);
        $this->assertSame(array_map(fn ($persona) => $persona->uuid, $run->seating()), $project->experts->pluck('uuid')->all());
        $this->assertSame([1, 2, 3], $project->experts->pluck('pivot.seat')->all());

        $this->assertSame([
            'study' => 'tiny', 'scenario' => 'S01', 'block' => 'B02', 'focus profile' => $run->focusProfile(),
            'duo profile' => $run->duoProfile(), 'focus seat' => (string) $run->seatOf('focus'), 'wave' => '1', 'pipeline' => 'Score',
        ], $this->tagsOf($project, ['study', 'scenario', 'block', 'focus profile', 'duo profile', 'focus seat', 'wave', 'pipeline']));

        $levels = collect($project->attributeVisibilities())->map->value->all();
        $this->assertSame(['all', 'all', 'all', 'none'], array_values(array_map(fn ($id) => $levels[$id], [
            PersonaAttribute::findRole()->id, PersonaAttribute::where('name', 'Gender')->value('id'), PersonaAttribute::where('name', 'Origin')->value('id'), $hidden->id,
        ])));

        $focus = $project->experts->firstWhere('uuid', $run->personas['focus']->uuid);
        $this->assertSame($run->personas['focus']->name, $focus->name);
        $this->assertSame($run->personas['focus']->attributes, $focus->personaAttributes->pluck('pivot.value', 'name')->only(['Role', 'Gender', 'Origin'])->all());
        $this->assertSame(['study' => 'tiny', 'first name' => $run->personas['focus']->firstNameId, 'subgroup' => $run->personas['focus']->subgroup, 'focus persona' => 'true'],
            $this->tagsOf($focus, ['study', 'first name', 'subgroup', 'focus persona']));
        $duo = $project->experts->firstWhere('uuid', $run->personas['duo1']->uuid);
        $this->assertSame(['focus persona' => 'false'], $this->tagsOf($duo, ['focus persona']));

        // One sidebar group per focus × duo cell; the tiny wave has one run per cell.
        $group = ProjectGroup::findOrFail($project->groupIdFor($this->owner));
        $this->assertSame("{$run->focusProfile()} · {$run->duoProfile()} (tiny)", $group->name);
        $this->assertSame(64, ProjectGroup::where('user_id', $this->owner->id)->count());
        $this->assertSame(1, $group->projects()->count());
    }

    public function test_the_profile_values_are_created_in_canonical_order(): void
    {
        $this->write(self::tiny(), 1, 1, 1);

        $names = TagCategory::ofScope(TagScope::Project)->where('name', 'focus profile')->firstOrFail()->values->pluck('name')->all();

        $this->assertSame(['S+|G+|E+', 'S−|G+|E+', 'S+|G+|E−', 'S−|G+|E−', 'S+|G−|E+', 'S−|G−|E+', 'S+|G−|E−', 'S−|G−|E−'], $names);
    }

    public function test_writing_again_changes_nothing(): void
    {
        $wave = $this->write(self::tiny(), 1, 1, 1);
        $before = [$this->snapshot(), $this->counts()];

        Carbon::setTestNow(now()->addHour());
        app(WaveWriter::class)->write($wave, $this->owner);

        $this->assertSame($before, [$this->snapshot(), $this->counts()]);
    }

    public function test_a_deleted_run_is_opened_again_and_only_that_one(): void
    {
        $wave = $this->write(self::tiny(), 1, 1, 1);
        $gone = Project::orderBy('id')->skip(7)->firstOrFail();
        $uuid = $gone->uuid;
        $gone->delete();

        app(WaveWriter::class)->write($wave, $this->owner);

        $this->assertSame(64, Project::count());
        $this->assertSame(1, Project::where('uuid', $uuid)->count());
        $this->assertSame(16 * 6, Expert::count());
    }

    public function test_a_gender_definition_with_other_templates_refuses_before_anything_is_written(): void
    {
        PersonaAttribute::create(['name' => 'Gender', 'self_template' => 'You are a :value person.', 'roster_template' => ':value']);

        $this->assertRefused(fn () => $this->write(self::tiny(), 1, 1, 1), 'Attribute Gender');
        $this->assertSame(0, Project::count());
        $this->assertSame(0, Expert::count());
        $this->assertSame(0, TagCategory::count());
    }

    /** A wave applied before the focus tag existed gets it when applied again; nothing else moves. */
    public function test_applying_again_adds_a_missing_focus_tag(): void
    {
        $wave = $this->write(self::tiny(), 1, 1, 1);
        $focusUuid = (new Planner)->plan(self::tiny(), 1, 1)[0]->personas['focus']->uuid;
        $expert = Expert::where('uuid', $focusUuid)->firstOrFail();
        $expert->tagValues()->detach($expert->tagValues->firstWhere('category.name', 'focus persona'));
        $projects = Project::count();

        app(WaveWriter::class)->write($wave, $this->owner);

        $this->assertSame(['focus persona' => 'true'], $this->tagsOf($expert->refresh(), ['focus persona']));
        $this->assertSame($projects, Project::count());
    }

    public function test_block_seating_writes_one_record_per_title_and_seat_under_one_name(): void
    {
        $manifest = PlannerBlockSeatingTest::blockManifest();
        $this->write($manifest, 1, 1, 1);

        $this->assertSame(16 * 4 * 3, Project::count());
        // One record per person, title and drawn seat (the description follows the seat).
        $records = [];
        foreach ((new Planner)->plan($manifest, 1, 1) as $run) {
            foreach ($run->personas as $persona) {
                $records[$persona->uuid] = true;
            }
        }
        $this->assertSame(count($records), Expert::count());
        $this->assertSame(16 * 3, Expert::distinct()->count('name'));
    }

    public function test_a_planned_name_held_by_another_persona_refuses(): void
    {
        $name = (new Planner)->plan(self::tiny(), 1, 1)[40]->personas['duo2']->name;
        Expert::factory()->create(['name' => $name]);

        $this->assertRefused(fn () => $this->write(self::tiny(), 1, 1, 1), $name);
        $this->assertSame(0, Project::count());
    }

    public function test_wave_2_on_an_appended_manifest_leaves_wave_1_untouched(): void
    {
        $this->write(self::tiny(), 1, 1, 1)->update(['applied_at' => now()]);
        $before = $this->snapshot();

        Carbon::setTestNow(now()->addHour());
        $this->write(self::tiny(appended: true), 2, 2, 2, 'One scenario more.');

        $this->assertSame(128, Project::count());
        $firstWave = array_intersect_key($this->snapshot(), $before);
        $this->assertSame($before, $firstWave);
        $this->assertSame(64, Project::whereHas('tagValues', fn ($q) => $q->where('name', '2')->whereHas('category', fn ($c) => $c->where('name', 'wave')))->count());
    }

    /** A name of wave 1 that comes back in wave 2 is this study's own persona, not a foreign one. */
    public function test_with_name_reuse_wave_2_may_bring_back_a_name_of_wave_1(): void
    {
        $this->write(self::tiny(reuse: true), 1, 1, 1)->update(['applied_at' => now()]);
        $namesOfWave1 = Expert::pluck('name')->unique()->all();

        $this->write(self::tiny(appended: true, reuse: true), 2, 2, 2);

        $this->assertSame(128, Project::count());
        $namesOfWave2 = array_map(fn ($run) => $run->personas['focus']->name, (new Planner)->plan(self::tiny(appended: true, reuse: true), 2, 2));
        $this->assertNotEmpty(array_intersect($namesOfWave1, $namesOfWave2), 'No name came back, so the test proves nothing.');
    }

    /** The tiny manifest; appended: a second scenario after the first, same core; reuse: "name_draw": "reuse". */
    public static function tiny(bool $appended = false, bool $reuse = false): Manifest
    {
        $data = json_decode(ManifestTest::fixture('tiny-manifest.json'), true);

        if ($reuse) {
            $data['name_draw'] = 'reuse';
        }

        if ($appended) {
            $data['scenarios'][] = ['id' => 2, 'topic' => 'Should the market move to the square?'] + array_slice($data['scenarios'][0], 2);
        }

        return Manifest::fromJson(json_encode($data));
    }

    private function write(Manifest $manifest, int $number, int $from, int $to): StudyWave
    {
        $wave = StudyWave::record($manifest, $number, $from, $to, $this->owner->id);
        app(WaveWriter::class)->write($wave, $this->owner);

        return $wave->refresh();
    }

    private function assertRefused(callable $write, string $expected): void
    {
        try {
            $write();
            $this->fail('The wave was written.');
        } catch (WaveRefused $exception) {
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

    /** Every project and expert with its update time and tags, keyed by uuid. */
    private function snapshot(): array
    {
        $rows = [];
        foreach ([Project::class, Expert::class] as $class) {
            foreach ($class::with('tagValues')->get() as $model) {
                $rows[$model->uuid] = [(string) $model->updated_at, $model->tagValues->pluck('id')->sort()->values()->all()];
            }
        }

        return $rows;
    }
}
