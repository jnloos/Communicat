<?php

namespace Tests\Feature\Study\Watch;

use App\Models\Project;
use App\Models\StudyEvent;
use App\Services\Study\Control\BreakerTripped;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Watch\StudyWatcher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Study\BuildsStudyCells;
use Tests\Feature\Study\UsesTemporaryPauseFile;
use Tests\TestCase;

class StudyWatcherTest extends TestCase
{
    use BuildsStudyCells;
    use RefreshDatabase;
    use UsesTemporaryPauseFile;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake(['discord.com/*' => Http::response([], 200)]);
        config(['services.discord.webhook_url' => 'https://discord.com/api/webhooks/1/secret', 'study.watch.min_free_gb' => 0]);
        $this->travelTo('2026-11-16 10:00:00');
    }

    public function test_a_standstill_is_sent_once_and_cleared_once(): void
    {
        $project = $this->cell();
        $this->queueRun($project);

        $this->watch();
        $this->travel(5)->hours();
        $this->watch();
        $this->assertSame(1, $this->posts());

        $this->spokenTurn($project, 1);
        $this->watch();
        $this->watch();
        $this->assertSame(2, $this->posts());
        $this->assertSame(['crit', 'ok'], StudyEvent::orderBy('id')->pluck('level')->all());
    }

    public function test_the_standstill_text_names_the_worker_signal(): void
    {
        $this->queueRun($this->cell());
        Cache::put('study.worker.seen', now()->subSeconds(12)->timestamp);

        $this->watch();

        $this->assertStringContainsString('workers are alive', $this->lastPost());
    }

    public function test_all_runs_done_is_no_standstill_and_announces_itself_once(): void
    {
        $this->cell(spoken: 2);

        $this->watch();
        $this->watch();

        $this->assertSame(['all_done'], StudyEvent::pluck('kind')->all());
        $this->assertSame(1, $this->posts());
    }

    public function test_new_runs_after_all_were_done_announce_again(): void
    {
        $this->cell(spoken: 2);
        $this->watch();
        $open = $this->cell();
        $this->spokenTurn($open, 1);
        $this->watch();

        $this->cell(spoken: 2);
        Project::query()->update(['turn_budget' => 2]);
        $this->spokenTurn($open, 2);
        $this->watch();

        $this->assertSame(2, StudyEvent::where('kind', 'all_done')->count());
    }

    public function test_a_breaker_halt_is_announced_at_once_not_twice_and_cleared_on_resume(): void
    {
        $this->cell();
        app(PauseFlag::class)->pause();

        BreakerTripped::dispatch('auth', 'HTTP 401', null, CarbonImmutable::now());
        $this->watch();

        $this->assertSame(1, StudyEvent::where('kind', 'paused')->count());
        $this->assertStringContainsString('HTTP 401', StudyEvent::where('kind', 'paused')->value('message'));
        $this->assertSame(0, StudyEvent::where('kind', 'standstill')->count(), 'the pause is the cause, it has its own alert');
        $this->assertSame('crit', StudyEvent::where('kind', 'paused')->value('level'));

        app(PauseFlag::class)->resume();
        $this->watch();

        $this->assertSame(1, StudyEvent::where('kind', 'paused')->where('level', 'ok')->count());
    }

    public function test_a_long_pause_is_no_standstill_after_the_resume_until_the_grace_period_is_over(): void
    {
        $this->cell(spoken: 1);
        app(PauseFlag::class)->pause();
        $this->watch();

        $this->travel(config('study.stale_after_minutes') + 5)->minutes();
        $this->watch();
        app(PauseFlag::class)->resume();
        $this->watch();

        $this->assertSame(0, StudyEvent::where('kind', 'standstill')->count(), 'no turn can be newer than the pause');

        $this->travel(config('study.stale_after_minutes') + 1)->minutes();
        $this->watch();

        $this->assertSame(1, StudyEvent::where('kind', 'standstill')->where('level', 'crit')->count());
    }

    public function test_pausing_during_a_standstill_sends_no_recovery(): void
    {
        $project = $this->cell();
        $this->queueRun($project);
        $this->watch();
        app(PauseFlag::class)->pause();

        $this->watch();
        $this->spokenTurn($project, 1);
        $this->watch();

        $this->assertSame(['crit'], StudyEvent::where('kind', 'standstill')->pluck('level')->all());
    }

    public function test_disk_low_is_raised_once_and_cleared_when_space_returns(): void
    {
        $this->cell(spoken: 1);
        config(['study.watch.min_free_gb' => 1_000_000_000]);

        $this->watch();
        $this->watch();

        $this->assertSame(['crit'], StudyEvent::where('kind', 'disk_low')->pluck('level')->all());

        config(['study.watch.min_free_gb' => 0]);
        $this->watch();

        $this->assertSame(['crit', 'ok'], StudyEvent::where('kind', 'disk_low')->orderBy('id')->pluck('level')->all());
    }

    public function test_all_runs_parked_raise_no_standstill(): void
    {
        $project = $this->cell();
        DB::table('jobs')->insert([
            'queue' => 'study', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->addHour()->timestamp, 'created_at' => now()->timestamp,
            'payload' => '{"data":{"command":"O:28:\"App\\\\Jobs\\\\RunStudyProject\":1:{s:9:\"projectId\";i:'.$project->id.';}"}}',
        ]);

        $this->watch();

        $this->assertSame(0, StudyEvent::where('kind', 'standstill')->count());
    }

    public function test_a_standstill_needs_twenty_minutes_without_a_turn(): void
    {
        $project = $this->cell();
        $this->spokenTurn($project, 1);
        $this->travel(19)->minutes();
        $this->watch();
        $this->assertSame(0, StudyEvent::where('kind', 'standstill')->count());

        $this->travel(2)->minutes();
        $this->watch();
        $this->assertSame(1, StudyEvent::where('kind', 'standstill')->count());
    }

    /** A waiting job of the run on the study queue, available for longer than the standstill threshold. */
    private function queueRun(Project $project): void
    {
        DB::table('jobs')->insert([
            'queue' => 'study', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->subHour()->timestamp, 'created_at' => now()->timestamp,
            'payload' => '{"data":{"command":"O:28:\"App\\\\Jobs\\\\RunStudyProject\":1:{s:9:\"projectId\";i:'.$project->id.';}"}}',
        ]);
    }

    private function watch(): void
    {
        app(StudyWatcher::class)->run();
    }

    private function posts(): int
    {
        return Http::recorded()->filter(fn (array $pair) => str_contains($pair[0]->url(), '/webhooks/'))->count();
    }

    private function lastPost(): string
    {
        /** @var Request $request */
        $request = Http::recorded()->last()[0];

        return $request['content'];
    }
}
