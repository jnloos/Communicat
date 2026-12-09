<?php

namespace Tests\Feature\Study\Planning;

use App\Models\Project;
use App\Models\StudyEvent;
use App\Models\StudyWave;
use App\Models\User;
use App\Services\Study\Planning\PlanCheck;
use App\Services\Study\Planning\WavePlanning;
use App\Services\Study\Planning\WaveRefused;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** study:plan --force --reason: the overridable WaveRules, what is stored, and that PlanCheck follows (docs/study.md). */
class ForcedWaveTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['is_admin' => true]);
        $planning = app(WavePlanning::class);
        $planning->apply($planning->record($planning->prepare(ManifestTest::fixture('tiny-manifest.json'), 1, 1, 1), $this->owner));
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->files);

        parent::tearDown();
    }

    /** The tiny manifest with a second scenario and another turn budget: wave 2 (scenario 2) over a changed core. */
    public static function changedCore(): string
    {
        $data = json_decode(ManifestTest::fixture('tiny-manifest.json'), true);
        $data['turn_budget'] = 40;
        $data['scenarios'][] = ['id' => 2, 'topic' => 'Should the market move to the square?'] + array_slice($data['scenarios'][0], 2);

        return json_encode($data);
    }

    /** The tiny manifest with a second scenario and a changed first one: wave 2 over an earlier scenario that differs. */
    public static function changedScenario(): string
    {
        $data = json_decode(ManifestTest::fixture('tiny-manifest.json'), true);
        $data['scenarios'][] = ['id' => 2, 'topic' => 'Should the market move to the square?'] + array_slice($data['scenarios'][0], 2);
        $data['scenarios'][0]['topic'] = 'Something else?';

        return json_encode($data);
    }

    public function test_without_force_a_changed_core_is_refused_and_the_hint_names_the_override(): void
    {
        $this->artisan('study:plan', $this->arguments(self::changedCore()) + ['--apply' => true])
            ->expectsOutputToContain('core differs')
            ->expectsOutputToContain('--force')
            ->assertFailed();

        $this->assertSame(1, StudyWave::count());
        $this->assertSame(0, StudyEvent::where('kind', 'wave_forced')->count());
    }

    public function test_force_needs_a_reason_and_apply(): void
    {
        $arguments = $this->arguments(self::changedCore());

        $this->artisan('study:plan', $arguments + ['--apply' => true, '--force' => true])->expectsOutputToContain('--reason')->assertFailed();
        $this->artisan('study:plan', $arguments + ['--apply' => true, '--force' => true, '--reason' => '   '])->assertFailed();
        $this->artisan('study:plan', $arguments + ['--dry-run' => true, '--force' => true, '--reason' => 'why'])->assertFailed();
        $this->artisan('study:plan', $arguments + ['--apply' => true, '--reason' => 'why'])->assertFailed();

        $this->assertSame(1, StudyWave::count());
        $this->assertSame(64, Project::count());
    }

    public function test_force_with_a_reason_writes_the_wave_and_stores_what_was_overridden(): void
    {
        $this->artisan('study:plan', $this->arguments(self::changedCore()) + ['--apply' => true, '--force' => true, '--reason' => '  Budget raised for the main run.  '])
            ->expectsOutputToContain('Wave 2 applied')
            ->assertSuccessful();

        $wave = StudyWave::where('number', 2)->sole();
        $this->assertNotNull($wave->applied_at);
        $this->assertTrue($wave->isForced());
        $this->assertSame('Budget raised for the main run.', $wave->override_reason);
        $this->assertCount(1, $wave->overridden);
        $this->assertStringContainsString("core differs from wave 1's", $wave->overridden[0]);
        $this->assertSame(128, Project::count());

        $event = StudyEvent::where('kind', 'wave_forced')->sole();
        $this->assertSame('warn', $event->level);
        $this->assertStringContainsString('Wave 2', $event->message);
        $this->assertStringContainsString('Budget raised for the main run.', $event->message);
        $this->assertStringContainsString('core differs', $event->message);
        $this->assertNull(StudyWave::where('number', 1)->sole()->override_reason);
    }

    public function test_a_changed_earlier_scenario_is_overridable_too(): void
    {
        $this->artisan('study:plan', $this->arguments(self::changedScenario()) + ['--apply' => true])->expectsOutputToContain('Scenario 1 differs')->assertFailed();

        $this->artisan('study:plan', $this->arguments(self::changedScenario()) + ['--apply' => true, '--force' => true, '--reason' => 'Typo in the topic.'])->assertSuccessful();

        $this->assertStringContainsString('Scenario 1 differs', StudyWave::where('number', 2)->sole()->overridden[0]);
    }

    public function test_force_never_waives_a_hard_problem(): void
    {
        $force = ['--apply' => true, '--force' => true, '--reason' => 'why'];

        // A gap: wave 3 without a wave 2.
        $this->artisan('study:plan', ['--wave' => 3, '--scenarios' => '2-2'] + ['manifest' => $this->file(self::changedCore())] + $force)->expectsOutputToContain('Wave 2 does not exist')->assertFailed();
        // Overridable core change together with a wrong start scenario.
        $this->artisan('study:plan', ['--wave' => 2, '--scenarios' => '1-2'] + ['manifest' => $this->file(self::changedCore())] + $force)->expectsOutputToContain('must start at scenario 2')->assertFailed();
        // A range beyond the file.
        $this->artisan('study:plan', ['--wave' => 2, '--scenarios' => '2-3'] + ['manifest' => $this->file(self::changedCore())] + $force)->assertFailed();
        // Wave 1 again with another file: the wave exists with a different manifest.
        $this->artisan('study:plan', ['--wave' => 1, '--scenarios' => '1-1'] + ['manifest' => $this->file(self::changedCore())] + $force)->expectsOutputToContain('different manifest')->assertFailed();

        $this->assertSame(1, StudyWave::count());
        $this->assertSame(0, StudyEvent::where('kind', 'wave_forced')->count());
    }

    public function test_a_wave_that_is_not_applied_yet_cannot_be_followed_even_with_force(): void
    {
        StudyWave::query()->update(['applied_at' => null]);

        $this->artisan('study:plan', $this->arguments(self::changedCore()) + ['--apply' => true, '--force' => true, '--reason' => 'why'])
            ->expectsOutputToContain('not applied yet')
            ->assertFailed();

        $this->assertSame(1, StudyWave::count());
    }

    public function test_the_service_refuses_a_blank_reason_and_a_forced_hard_problem(): void
    {
        $planning = app(WavePlanning::class);
        $core = $planning->prepare(self::changedCore(), 2, 2, 2);

        $this->assertTrue($core->canOverride());
        $this->assertFalse($core->isAcceptable());

        try {
            $planning->record($core, $this->owner);
            $this->fail('A wave over a changed core needs an override.');
        } catch (WaveRefused) {
        }

        try {
            $planning->record($core, $this->owner, " \n");
            $this->fail('A blank reason is no reason.');
        } catch (WaveRefused $e) {
            $this->assertStringContainsString('needs a reason', $e->getMessage());
        }

        $gap = $planning->prepare(self::changedCore(), 3, 2, 2);
        $this->assertFalse($gap->canOverride());
        $this->expectException(WaveRefused::class);
        $planning->record($gap, $this->owner, 'why');
    }

    public function test_a_forced_wave_is_not_held_against_its_older_waves_by_the_plan_check(): void
    {
        $this->artisan('study:plan', $this->arguments(self::changedCore()) + ['--apply' => true, '--force' => true, '--reason' => 'Budget raised.'])->assertSuccessful();

        $report = app(PlanCheck::class)->run('tiny');
        $this->assertSame([], $report['deviations']);
        $this->assertSame(128, $report['runs']);
        $this->artisan('study:check', ['--study' => 'tiny'])->expectsOutputToContain('No deviations')->assertSuccessful();

        // The same data without the override mark: wave 1's runs differ from the newest manifest, as before.
        StudyWave::where('number', 2)->update(['override_reason' => null]);
        $deviations = app(PlanCheck::class)->run('tiny')['deviations'];
        $this->assertNotSame([], $deviations);
        $this->assertContains("plan of wave 2's manifest", array_column($deviations, 1));
    }

    public function test_each_wave_is_still_checked_against_its_own_manifest(): void
    {
        $this->artisan('study:plan', $this->arguments(self::changedCore()) + ['--apply' => true, '--force' => true, '--reason' => 'Budget raised.'])->assertSuccessful();
        Project::orderBy('id')->firstOrFail()->update(['turn_budget' => 99]);
        Project::orderByDesc('id')->firstOrFail()->update(['turn_budget' => 99]);

        $deviations = app(PlanCheck::class)->run('tiny')['deviations'];

        $this->assertCount(2, array_filter($deviations, fn (array $deviation) => $deviation[1] === 'turn_budget'));
    }

    /** @return array{manifest: string, --wave: int, --scenarios: string} wave 2, scenario 2 */
    private function arguments(string $json): array
    {
        return ['manifest' => $this->file($json), '--wave' => 2, '--scenarios' => '2-2'];
    }

    private function file(string $json): string
    {
        $path = tempnam(sys_get_temp_dir(), 'manifest');
        file_put_contents($path, $json);

        return $this->files[] = $path;
    }
}
