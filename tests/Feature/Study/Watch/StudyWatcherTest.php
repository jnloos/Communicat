<?php

namespace Tests\Feature\Study\Watch;

use App\Events\BreakerTripped;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\PauseSource;
use App\Services\Study\Watch\StudyWatcher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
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
        config(['study.discord.webhook_url' => 'https://discord.com/api/webhooks/1/secret', 'study.alerts.mail' => 'me@example.test', 'study.watch.report_every_hours' => 0, 'study.watch.min_free_gb' => 0, 'study.watch.backup_max_age_hours' => 0]);
        $this->travelTo('2026-11-16 10:00:00');
    }

    public function test_a_standstill_is_sent_once_repeated_after_the_interval_and_cleared_once(): void
    {
        $project = $this->cell();

        $this->watch();
        $this->watch();
        $this->assertSame(1, $this->posts());

        $this->travel(config('study.watch.repeat_alert_minutes') + 1)->minutes();
        $this->watch();
        $this->assertSame(2, $this->posts());
        $this->assertStringContainsString('Still active', $this->lastPost());

        $this->spokenTurn($project, 1);
        $this->watch();
        $this->watch();
        $this->assertSame(3, $this->posts());
        $this->assertSame(['crit', 'crit', 'ok'], StudyEvent::orderBy('id')->pluck('level')->all());
    }

    public function test_the_standstill_text_names_the_worker_signal(): void
    {
        $this->cell();
        Cache::put('study.worker.seen', now()->subSeconds(12)->timestamp);

        $this->watch();

        $this->assertStringContainsString('workers are alive', $this->lastPost());
    }

    public function test_a_finished_wave_is_no_standstill_and_announces_itself_once(): void
    {
        $this->cell(spoken: 2);

        $this->watch();
        $this->watch();

        $this->assertSame(['wave_finished'], StudyEvent::pluck('kind')->all());
        $this->assertSame(1, $this->posts());
    }

    public function test_a_new_wave_after_a_finished_one_announces_again(): void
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

        $this->assertSame(2, StudyEvent::where('kind', 'wave_finished')->count());
    }

    public function test_a_breaker_halt_is_announced_at_once_not_twice_and_cleared_on_resume(): void
    {
        $this->cell();
        app(PauseFlag::class)->pause('HTTP 401', 'auth', PauseSource::Breaker);

        BreakerTripped::dispatch('auth', 'HTTP 401', null, CarbonImmutable::now());
        $this->watch();

        $this->assertSame(1, StudyEvent::where('kind', 'paused')->count());
        $this->assertSame(0, StudyEvent::where('kind', 'standstill')->count(), 'the pause is the cause, it has its own alert');
        $this->assertSame('crit', StudyEvent::where('kind', 'paused')->value('level'));

        app(PauseFlag::class)->resume();
        $this->watch();

        $this->assertSame(1, StudyEvent::where('kind', 'paused')->where('level', 'ok')->count());
    }

    public function test_a_manual_pause_is_only_info(): void
    {
        $this->cell(spoken: 1);
        app(PauseFlag::class)->pause('lunch', 'manual', PauseSource::Manual);

        $this->watch();

        $this->assertSame('info', StudyEvent::where('kind', 'paused')->value('level'));
    }

    public function test_a_long_pause_is_no_standstill_after_the_resume_until_the_grace_period_is_over(): void
    {
        $this->cell(spoken: 1);
        app(PauseFlag::class)->pause('lunch', 'manual', PauseSource::Manual);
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
        $this->watch();
        app(PauseFlag::class)->pause('lunch', 'manual', PauseSource::Manual);

        $this->watch();
        $this->spokenTurn($project, 1);
        $this->watch();

        $this->assertSame(['crit'], StudyEvent::where('kind', 'standstill')->pluck('level')->all());
    }

    public function test_the_report_comes_every_interval_to_discord_only(): void
    {
        config(['study.watch.report_every_hours' => 6]);
        $this->cell(spoken: 1);

        $this->watch();
        $this->assertSame(1, StudyEvent::where('kind', 'report')->count());

        $this->travel(5)->hours();
        $this->watch();
        $this->assertSame(1, StudyEvent::where('kind', 'report')->count());

        $this->travel(1)->hours();
        $this->watch();
        $this->assertSame(2, StudyEvent::where('kind', 'report')->count());
        $this->assertSame('', StudyEvent::where('kind', 'report')->value('message'));
        $this->assertCount(1, $this->sentMails(), 'the standstill of those hours, not the two reports');
    }

    public function test_no_report_for_a_finished_wave_without_pause(): void
    {
        config(['study.watch.report_every_hours' => 6]);
        $this->cell(spoken: 2);

        $this->watch();

        $this->assertSame(0, StudyEvent::where('kind', 'report')->count());
    }

    public function test_disk_low_is_raised_once_by_mail_and_cleared_when_space_returns(): void
    {
        $this->cell(spoken: 1);
        config(['study.watch.min_free_gb' => 1_000_000_000]);

        $this->watch();
        $this->watch();

        $this->assertSame(['crit'], StudyEvent::where('kind', 'disk_low')->pluck('level')->all());
        $this->assertCount(1, $this->sentMails());

        config(['study.watch.min_free_gb' => 0]);
        $this->watch();

        $this->assertSame(['crit', 'ok'], StudyEvent::where('kind', 'disk_low')->orderBy('id')->pluck('level')->all());
    }

    public function test_backup_stale_is_raised_for_an_old_backup_and_cleared_by_a_new_one(): void
    {
        config(['study.enabled' => true, 'study.watch.backup_max_age_hours' => 3]);
        $this->cell(spoken: 1);
        Cache::forever('study.backup.last', ['at' => now()->subHours(4)->timestamp, 'path' => '/x', 'bytes' => 1]);

        $this->watch();
        $this->watch();

        $this->assertSame(['warn'], StudyEvent::where('kind', 'backup_stale')->pluck('level')->all());

        Cache::forever('study.backup.last', ['at' => now()->timestamp, 'path' => '/x', 'bytes' => 1]);
        $this->watch();

        $this->assertSame(['warn', 'ok'], StudyEvent::where('kind', 'backup_stale')->orderBy('id')->pluck('level')->all());
    }

    public function test_backup_stale_without_any_recorded_backup_says_so_and_a_limit_of_zero_turns_it_off(): void
    {
        config(['study.enabled' => true, 'study.watch.backup_max_age_hours' => 0]);
        $this->cell(spoken: 1);
        $this->watch();

        $this->assertSame(0, StudyEvent::where('kind', 'backup_stale')->count());

        config(['study.watch.backup_max_age_hours' => 3]);
        $this->watch();

        $this->assertStringContainsString('No successful backup recorded yet', StudyEvent::where('kind', 'backup_stale')->sole()->message);
    }

    public function test_a_backup_within_the_age_limit_is_fine_and_so_is_a_stale_one_when_the_module_is_off_or_nothing_remains(): void
    {
        config(['study.enabled' => true, 'study.watch.backup_max_age_hours' => 3]);
        $this->cell(spoken: 1);
        Cache::forever('study.backup.last', ['at' => now()->subHours(2)->timestamp, 'path' => '/x', 'bytes' => 1]);
        $this->watch();

        Cache::forever('study.backup.last', ['at' => now()->subHours(5)->timestamp, 'path' => '/x', 'bytes' => 1]);
        config(['study.enabled' => false]);
        $this->watch();

        config(['study.enabled' => true]);
        Project::query()->update(['turn_budget' => 1]);
        $this->watch();

        $this->assertSame(0, StudyEvent::where('kind', 'backup_stale')->count());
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

    /** The `array` mailer keeps what Mail::raw sent; Mail::fake() ignores raw mails. */
    private function sentMails(): array
    {
        return Mail::mailer()->getSymfonyTransport()->messages()->all();
    }
}
