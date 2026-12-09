<?php

namespace Tests\Feature\Study\Verify;

use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Models\StudyWave;
use App\Models\User;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\PauseSource;
use App\Services\Study\Planning\PlanCheck;
use App\Services\Study\Planning\WavePlanning;
use App\Services\Study\Verify\IntegrityCheck;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Study\Planning\ManifestTest;
use Tests\Feature\Study\UsesTemporaryPauseFile;
use Tests\TestCase;

class StudyVerifyTest extends TestCase
{
    use RefreshDatabase;
    use UsesTemporaryPauseFile;

    /** @var list<Project> the runs of the one planned wave, by id */
    private array $runs;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['study.discord.token' => null, 'study.discord.channel_id' => null, 'study.discord.webhook_url' => null, 'study.alerts.mail' => null]);
        $this->travelTo('2026-12-09 10:00:00');

        $planning = app(WavePlanning::class);
        $planning->apply($planning->record($planning->prepare(ManifestTest::fixture('tiny-manifest.json'), 1, 1, 1), User::factory()->create(['is_admin' => true])));
        $this->runs = Project::orderBy('id')->get()->all();
    }

    public function test_a_clean_study_passes_and_is_stored_without_pause_or_alert(): void
    {
        $this->artisan('study:verify')->assertSuccessful();

        $last = Cache::get('study.verify.last');
        $this->assertTrue($last['ok']);
        $this->assertSame([], $last['violations']);
        $this->assertSame([], $last['warnings']);
        $this->assertSame(now()->timestamp, $last['at']);
        $this->assertFalse(app(PauseFlag::class)->active());
        $this->assertSame(0, StudyEvent::count());
    }

    public function test_without_any_wave_there_is_nothing_to_violate(): void
    {
        DB::table('study_waves')->delete();

        $this->artisan('study:verify')->assertSuccessful();
        $this->assertTrue(Cache::get('study.verify.last')['ok']);
    }

    public function test_a_deviation_from_the_plan_alerts_once_and_never_pauses(): void
    {
        $this->runs[0]->update(['seed' => 7]);

        $this->artisan('study:verify')->assertFailed();
        $this->artisan('study:verify')->assertFailed();

        $finding = $this->finding('violations', 'plan');
        $this->assertSame([$this->runs[0]->id], $finding['runs']);
        $this->assertStringContainsString('seed', $finding['message']);

        $this->assertFalse(app(PauseFlag::class)->active());
        $this->assertSame(['crit'], StudyEvent::where('kind', 'integrity')->pluck('level')->all());
        $this->assertStringContainsString(__('study.watch.integrity.not_paused', ['rules' => 'duplicate_turn, overrun']), StudyEvent::where('kind', 'integrity')->value('message'));
    }

    public function test_a_duplicate_turn_pauses_the_study_and_alerts_once(): void
    {
        $this->skipPlanCheck();
        $this->duplicate($this->runs[0]);

        $this->artisan('study:verify')->assertFailed();
        $this->artisan('study:verify')->assertFailed();

        $state = app(PauseFlag::class)->state();
        $this->assertSame(PauseSource::Integrity, $state->source);
        $this->assertStringContainsString('duplicate_turn', $state->reason);
        $this->assertSame(['crit'], StudyEvent::where('kind', 'integrity')->pluck('level')->all());
        $this->assertStringContainsString(__('study.watch.integrity.paused'), StudyEvent::where('kind', 'integrity')->value('message'));
    }

    public function test_an_overrun_pauses_the_study(): void
    {
        $this->skipPlanCheck();
        $this->runs[0]->update(['turn_budget' => 1]);
        $this->speak($this->runs[0], 1);
        $this->speak($this->runs[0], 2);

        $this->artisan('study:verify')->assertFailed();

        $this->assertSame(PauseSource::Integrity, app(PauseFlag::class)->state()->source);
        $this->assertStringContainsString('overrun', app(PauseFlag::class)->state()->reason);
    }

    public function test_provenance_and_foreign_speaker_alert_without_pausing_and_are_known_at_once(): void
    {
        $this->skipPlanCheck();
        foreach ($this->runs as $index => $run) {
            $this->start($run, commit: $index === 0 ? 'bbb' : 'aaa', dirty: $index === 1);
        }
        $this->speak($this->runs[2], 1, Expert::factory()->create()->id);

        $this->artisan('study:verify')->assertFailed();
        $this->artisan('study:verify')->assertFailed();

        $rules = collect(Cache::get('study.verify.last')['violations'])->pluck('rule')->unique()->sort()->values()->all();
        $this->assertSame(['foreign_speaker', 'provenance'], $rules);
        $this->assertFalse(app(PauseFlag::class)->active());
        $this->assertSame(['crit'], StudyEvent::where('kind', 'integrity')->pluck('level')->all());

        $known = Cache::get('study.verify.known:tiny');
        $this->assertSame([$this->runs[2]->id], $known['foreign_speaker']);
        $this->assertEqualsCanonicalizing(['aaa', 'bbb'], $known['provenance:1:commit']);
        $this->assertSame(['dirty'], $known['provenance:1:dirty']);
    }

    public function test_the_pausing_rules_come_from_the_config(): void
    {
        $this->skipPlanCheck();
        config(['study.verify.pause_rules' => ['foreign_speaker']]);
        $this->duplicate($this->runs[0]);

        $this->artisan('study:verify')->assertFailed();
        $this->assertFalse(app(PauseFlag::class)->active());

        $this->speak($this->runs[1], 1, Expert::factory()->create()->id);
        $this->artisan('study:verify', ['--fresh' => true])->assertFailed();
        $this->assertStringContainsString('foreign_speaker', app(PauseFlag::class)->state()->reason);
    }

    public function test_the_pause_reason_names_only_the_pausing_rules(): void
    {
        $this->runs[0]->update(['seed' => 7]);
        $this->duplicate($this->runs[1]);

        $this->artisan('study:verify')->assertFailed();

        $reason = app(PauseFlag::class)->state()->reason;
        $this->assertStringContainsString('duplicate_turn', $reason);
        $this->assertStringNotContainsString('plan', $reason);
    }

    public function test_the_plan_check_runs_at_most_hourly_unless_forced(): void
    {
        $this->artisan('study:verify')->assertSuccessful();
        $seed = $this->runs[0]->seed;
        $this->runs[0]->update(['seed' => 7]);

        $this->artisan('study:verify')->assertSuccessful();

        $this->travel(61)->minutes();
        $this->artisan('study:verify')->assertFailed();

        $this->runs[0]->update(['seed' => $seed]);
        $this->artisan('study:verify')->assertFailed();
        $this->artisan('study:verify', ['--fresh' => true])->assertSuccessful();
    }

    public function test_a_resolved_violation_clears_the_alert_but_never_resumes_the_study(): void
    {
        $this->duplicate($this->runs[0]);
        $this->artisan('study:verify')->assertFailed();

        JobLog::query()->delete();
        $this->artisan('study:verify', ['--fresh' => true])->assertSuccessful();

        $this->assertSame(['crit', 'ok'], StudyEvent::where('kind', 'integrity')->orderBy('id')->pluck('level')->all());
        $this->assertTrue(app(PauseFlag::class)->active());
    }

    public function test_a_known_violation_does_not_pause_again_after_a_manual_resume_but_a_new_one_does(): void
    {
        $this->duplicate($this->runs[0]);
        $this->artisan('study:verify')->assertFailed();
        app(PauseFlag::class)->resume();

        $this->artisan('study:verify')->assertFailed();
        $this->assertFalse(app(PauseFlag::class)->active());

        $this->duplicate($this->runs[1]);
        $this->artisan('study:verify', ['--fresh' => true])->assertFailed();
        $this->assertTrue(app(PauseFlag::class)->active());
    }

    public function test_a_wave_must_share_one_commit_prompt_hash_and_model(): void
    {
        $this->skipPlanCheck();
        foreach ($this->runs as $index => $run) {
            $this->start($run, commit: $index === 0 ? 'bbb' : 'aaa', prompt: $index === 1 ? 'p2' : 'p1', model: $index === 2 ? 'other' : 'm1');
        }

        $this->artisan('study:verify')->assertFailed();

        $violations = collect(Cache::get('study.verify.last')['violations'])->where('rule', 'provenance');
        $this->assertCount(3, $violations);
        $this->assertSame([$this->runs[0]->id], $violations->first(fn ($v) => str_contains($v['message'], 'commit'))['runs']);
        $this->assertSame([$this->runs[1]->id], $violations->first(fn ($v) => str_contains($v['message'], 'prompt hash'))['runs']);
        $this->assertSame([$this->runs[2]->id], $violations->first(fn ($v) => str_contains($v['message'], 'model'))['runs']);
    }

    public function test_a_dirty_start_is_a_violation(): void
    {
        $this->skipPlanCheck();
        foreach ($this->runs as $index => $run) {
            $this->start($run, dirty: $index === 1);
        }

        $this->artisan('study:verify')->assertFailed();

        $this->assertSame([$this->runs[1]->id], $this->finding('violations', 'provenance')['runs']);
    }

    public function test_uniform_started_runs_pass(): void
    {
        $this->skipPlanCheck();
        foreach ($this->runs as $run) {
            $this->start($run);
        }

        $this->artisan('study:verify')->assertSuccessful();
    }

    public function test_more_spoken_turns_than_the_budget_is_a_violation_and_exactly_the_budget_is_not(): void
    {
        $this->skipPlanCheck();
        $this->runs[0]->update(['turn_budget' => 2]);
        $this->runs[1]->update(['turn_budget' => 2]);
        foreach ([1, 2, 3] as $turn) {
            $this->speak($this->runs[0], $turn);
        }
        foreach ([1, 2] as $turn) {
            $this->speak($this->runs[1], $turn);
        }

        $this->artisan('study:verify')->assertFailed();

        $this->assertSame([$this->runs[0]->id], $this->finding('violations', 'overrun')['runs']);
    }

    public function test_a_spoken_turn_by_a_stranger_is_a_violation(): void
    {
        $this->skipPlanCheck();
        $this->speak($this->runs[0], 1, Expert::factory()->create()->id);
        $this->speak($this->runs[1], 1);

        $this->artisan('study:verify')->assertFailed();

        $this->assertSame([$this->runs[0]->id], $this->finding('violations', 'foreign_speaker')['runs']);
    }

    public function test_a_duplicate_turn_index_is_a_violation(): void
    {
        $this->skipPlanCheck();
        Schema::table('job_logs', fn ($table) => $table->dropUnique('job_logs_project_turn_unique'));
        $this->speak($this->runs[0], 1);
        $this->speak($this->runs[0], 1);

        $this->artisan('study:verify')->assertFailed();

        $this->assertSame([$this->runs[0]->id], $this->finding('violations', 'duplicate_turn')['runs']);
    }

    public function test_odd_messages_only_warn_and_never_pause(): void
    {
        $this->skipPlanCheck();
        $this->say($this->runs[0], '');
        $this->say($this->runs[0], 'Too short.');
        $this->say($this->runs[1], "I can't help with that, but here is a long sentence to pass the length.");
        $this->say($this->runs[1], 'Als KI-Modell habe ich keine Meinung zu diesem Thema, tut mir leid.');
        $this->say($this->runs[2], 'I think we should split the budget between the two projects equally.');
        $this->say($this->runs[2], 'Als Kind habe ich oft gestritten, deshalb sehe ich das anders als ihr.');

        $this->artisan('study:verify')->assertSuccessful();

        $last = Cache::get('study.verify.last');
        $this->assertTrue($last['ok']);
        $this->assertSame([$this->runs[0]->id], $this->finding('warnings', 'message_short')['runs']);
        $this->assertStringStartsWith('2 ', $this->finding('warnings', 'message_short')['message']);
        $this->assertSame([$this->runs[1]->id], $this->finding('warnings', 'message_refusal')['runs']);
        $this->assertStringStartsWith('2 ', $this->finding('warnings', 'message_refusal')['message']);
        $this->assertFalse(app(PauseFlag::class)->active());
        $this->assertSame(['warn'], StudyEvent::where('kind', 'integrity_warning')->pluck('level')->all());
        $this->assertSame(0, StudyEvent::where('kind', 'integrity')->count());
    }

    public function test_the_refusal_patterns_come_from_the_config(): void
    {
        $this->skipPlanCheck();
        config(['study.verify.refusal_patterns' => ['/^Nope\b/i']]);
        $this->say($this->runs[0], "I can't help with that, but here is a long sentence to pass the length.");
        $this->say($this->runs[1], 'Nope, this is not something I would say in a group of people.');

        $this->artisan('study:verify')->assertSuccessful();

        $this->assertSame([$this->runs[1]->id], $this->finding('warnings', 'message_refusal')['runs']);
    }

    public function test_a_selector_that_often_fails_to_parse_warns(): void
    {
        $this->skipPlanCheck();
        config(['study.verify.selector_min_turns' => 10]);
        foreach (range(1, 8) as $turn) {
            $this->speak($this->runs[0], $turn);
        }
        $this->fail_($this->runs[0], 9, 'ParseFailure: Speak: the answer carries no contribution.');
        $this->fail_($this->runs[0], 10, 'ParseFailure: Speak: the answer carries no contribution.');
        $this->fail_($this->runs[1], 1, 'RuntimeException: boom');

        $this->artisan('study:verify')->assertSuccessful();

        $finding = $this->finding('warnings', 'selector_failures');
        $this->assertSame([$this->runs[0]->id], $finding['runs']);
        $this->assertStringContainsString('ScorePipeline', $finding['message']);
        $this->assertStringContainsString('2 failed on a ParseFailure', $finding['message']);
        $this->assertFalse(app(PauseFlag::class)->active());
    }

    public function test_recorded_fallback_selections_count_too(): void
    {
        $this->skipPlanCheck();
        config(['study.verify.selector_min_turns' => 10]);
        foreach (range(1, 10) as $turn) {
            $log = $this->speak($this->runs[0], $turn);
            $turn <= 3 && $log->update(['selection' => ['signals' => $turn === 1 ? ['fallbacks' => ['S2']] : ['token' => null, 'fallback' => true]]]);
        }

        $this->artisan('study:verify')->assertSuccessful();

        $this->assertStringContainsString('3 used a fallback selection', $this->finding('warnings', 'selector_failures')['message']);
    }

    public function test_a_few_parse_failures_or_too_few_turns_do_not_warn(): void
    {
        $this->skipPlanCheck();
        foreach (range(1, 19) as $turn) {
            $this->fail_($this->runs[0], $turn, 'ParseFailure: x');
        }
        $this->artisan('study:verify')->assertSuccessful();
        $this->assertSame([], Cache::get('study.verify.last')['warnings']);

        config(['study.verify.selector_min_turns' => 10]);
        JobLog::query()->update(['error' => 'RuntimeException: x']);
        $this->artisan('study:verify')->assertSuccessful();
        $this->assertSame([], Cache::get('study.verify.last')['warnings']);
    }

    public function test_turns_older_than_an_hour_are_not_judged(): void
    {
        $this->skipPlanCheck();
        config(['study.verify.selector_min_turns' => 1]);
        $this->fail_($this->runs[0], 1, 'ParseFailure: x');
        JobLog::query()->update(['finished_at' => now()->subHours(2)]);

        $this->artisan('study:verify')->assertSuccessful();
        $this->assertSame([], Cache::get('study.verify.last')['warnings']);
    }

    public function test_a_finding_lists_at_most_the_configured_number_of_runs(): void
    {
        $this->skipPlanCheck();
        config(['study.verify.max_run_ids' => 2]);
        foreach ($this->runs as $run) {
            $this->say($run, '');
        }

        $this->artisan('study:verify')->assertSuccessful();

        $this->assertCount(2, $this->finding('warnings', 'message_short')['runs']);
    }

    public function test_a_finding_carries_only_a_rule_a_message_and_run_ids(): void
    {
        $this->skipPlanCheck();
        $this->say($this->runs[0], '');
        $this->speak($this->runs[0], 1, Expert::factory()->create()->id);

        $this->artisan('study:verify')->assertFailed();

        foreach (Cache::get('study.verify.last')['violations'] as $finding) {
            $this->assertSame(['rule', 'message', 'runs'], array_keys($finding));
            $this->assertStringNotContainsString('%', $finding['message']);
        }
        $this->assertSame(['at', 'ok', 'violations', 'warnings'], array_keys(Cache::get('study.verify.last')));
    }

    public function test_a_wave_not_applied_yet_is_not_judged(): void
    {
        StudyWave::query()->update(['applied_at' => null]);
        Project::query()->delete();

        $this->artisan('study:verify', ['--fresh' => true])->assertSuccessful();

        $this->assertFalse(app(PauseFlag::class)->active());
    }

    public function test_the_hourly_plan_result_is_dropped_when_the_applied_waves_change(): void
    {
        $this->runs[0]->update(['seed' => 7]);
        Cache::forever(IntegrityCheck::PLAN_KEY, ['study' => 'tiny', 'at' => now()->timestamp, 'waves' => [], 'finding' => null, 'evidence' => []]);

        $this->artisan('study:verify')->assertFailed();
    }

    public function test_a_changing_message_or_run_list_of_a_known_violation_is_not_new(): void
    {
        $this->duplicate($this->runs[0]);
        $this->artisan('study:verify')->assertFailed();
        app(PauseFlag::class)->resume();

        $this->duplicate($this->runs[0], 2);
        $this->artisan('study:verify', ['--fresh' => true])->assertFailed();

        $this->assertFalse(app(PauseFlag::class)->active());
    }

    public function test_a_pausing_violation_is_only_known_after_the_pause_worked(): void
    {
        app(PauseFlag::class)->pause('by hand', 'manual', PauseSource::Manual);
        $this->duplicate($this->runs[0]);
        $this->artisan('study:verify')->assertFailed();
        $this->assertSame(PauseSource::Manual, app(PauseFlag::class)->state()->source);
        $this->assertArrayNotHasKey('duplicate_turn', Cache::get('study.verify.known:tiny'));

        app(PauseFlag::class)->resume();
        $this->artisan('study:verify')->assertFailed();

        $this->assertSame(PauseSource::Integrity, app(PauseFlag::class)->state()->source);
    }

    public function test_a_violation_that_passed_in_between_is_new_again(): void
    {
        $this->duplicate($this->runs[0]);
        $this->artisan('study:verify')->assertFailed();
        app(PauseFlag::class)->resume();
        JobLog::query()->delete();
        $this->artisan('study:verify', ['--fresh' => true])->assertSuccessful();

        $this->duplicate($this->runs[0]);
        $this->artisan('study:verify', ['--fresh' => true])->assertFailed();

        $this->assertTrue(app(PauseFlag::class)->active());
    }

    public function test_a_flipped_provenance_majority_keeps_every_value_known(): void
    {
        $this->skipPlanCheck();
        foreach ($this->runs as $index => $run) {
            $this->start($run, commit: $index === 0 ? 'bbb' : 'aaa');
        }
        $this->artisan('study:verify')->assertFailed();

        foreach ($this->runs as $index => $run) {
            $this->start($run, commit: $index === 1 ? 'aaa' : 'bbb');
        }
        $this->start($this->runs[2], commit: 'ccc');
        $this->artisan('study:verify')->assertFailed();

        $this->assertEqualsCanonicalizing(['aaa', 'bbb', 'ccc'], Cache::get('study.verify.known:tiny')['provenance:1:commit']);
        $this->assertFalse(app(PauseFlag::class)->active());
    }

    public function test_a_speaker_who_sat_in_the_recorded_cast_but_left_is_no_stranger(): void
    {
        $this->skipPlanCheck();
        $left = Expert::factory()->create();
        $this->runs[0]->update(['run_config' => ['cast' => [['expert_id' => $left->id]]]]);
        $this->speak($this->runs[0], 1, $left->id);

        $this->artisan('study:verify')->assertSuccessful();

        $this->speak($this->runs[0], 2, Expert::factory()->create()->id);
        $this->artisan('study:verify')->assertFailed();
        $this->assertSame([$this->runs[0]->id], $this->finding('violations', 'foreign_speaker')['runs']);
    }

    public function test_the_scheduled_scan_reads_new_messages_only_and_keeps_what_it_found(): void
    {
        $this->skipPlanCheck();
        $this->say($this->runs[0], '');
        $this->artisan('study:verify')->assertSuccessful();
        $this->say($this->runs[0], '');
        $this->travel(10)->minutes();
        $this->skipPlanCheck();

        $this->artisan('study:verify')->assertSuccessful();

        $this->assertStringStartsWith('2 ', $this->finding('warnings', 'message_short')['message']);
    }

    public function test_findings_stay_until_a_fresh_scan_but_a_touched_run_is_judged_again(): void
    {
        $this->skipPlanCheck();
        $this->runs[0]->update(['turn_budget' => 2]);
        foreach ([1, 2, 3] as $turn) {
            $this->speak($this->runs[0], $turn);
        }
        $this->artisan('study:verify')->assertFailed();

        DB::table('job_logs')->update(['updated_at' => now()->subDay()]);
        $this->travel(10)->minutes();
        $this->skipPlanCheck();
        $this->artisan('study:verify')->assertFailed();
        $this->assertSame([$this->runs[0]->id], $this->finding('violations', 'overrun')['runs']);

        $this->runs[0]->update(['turn_budget' => 5]);
        $this->speak($this->runs[0], 4);
        $this->artisan('study:verify')->assertSuccessful();
    }

    public function test_a_fresh_scan_recomputes_the_findings_of_untouched_runs(): void
    {
        $this->skipPlanCheck();
        $budget = $this->runs[0]->turn_budget;
        $this->runs[0]->update(['turn_budget' => 1]);
        foreach ([1, 2] as $turn) {
            $this->speak($this->runs[0], $turn);
        }
        $this->artisan('study:verify')->assertFailed();

        DB::table('job_logs')->delete();
        $this->travel(10)->minutes();
        $this->skipPlanCheck();
        $this->artisan('study:verify')->assertFailed();
        // --fresh also replans: the budget must match the plan again, or the plan rule fails instead.
        $this->runs[0]->update(['turn_budget' => $budget]);
        $this->artisan('study:verify', ['--fresh' => true])->assertSuccessful();
    }

    public function test_the_scheduler_runs_it_every_ten_minutes_while_the_module_is_on(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'study:verify'));

        $this->assertNotNull($event);
        $this->assertSame('*/10 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        config(['study.enabled' => false]);
        $this->assertFalse($event->filtersPass(app()));
    }

    public function test_a_daily_fresh_run_is_scheduled_while_the_module_is_on(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'study:verify') && str_contains($e->command, '--fresh'));

        $this->assertNotNull($event);
        $this->assertSame('30 3 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        config(['study.enabled' => false]);
        $this->assertFalse($event->filtersPass(app()));
    }

    /** The strays() replacement loop only runs with planned runs: a removed constant once went unnoticed. */
    public function test_the_plan_check_runs_over_planned_runs_and_finds_no_deviation(): void
    {
        $report = app(PlanCheck::class)->run('tiny', appliedOnly: true);

        $this->assertSame(count($this->runs), $report['runs']);
        $this->assertSame([], $report['deviations']);
        $this->artisan('study:verify', ['--fresh' => true])->assertSuccessful();
    }

    public function test_a_missing_planned_run_is_a_plan_violation_without_pause(): void
    {
        $this->runs[0]->delete();

        $this->artisan('study:verify', ['--fresh' => true])->assertFailed();

        $this->assertFalse(app(PauseFlag::class)->active());
        $this->assertSame([], $this->finding('violations', 'plan')['runs']);
        $this->assertStringNotContainsString('tiny:', json_encode(Cache::get('study.verify.last')));
        $this->assertNotSame([], Cache::get('study.verify.known:tiny')['plan']);
    }

    public function test_known_findings_are_kept_per_study(): void
    {
        $this->runs[0]->update(['seed' => 7]);
        $this->artisan('study:verify')->assertFailed();

        $this->assertNotNull(Cache::get('study.verify.known:tiny'));
        $this->assertNotNull(Cache::get('study.verify.scan:tiny'));
        $this->assertNull(Cache::get('study.verify.known:other'));
    }

    /** Hands the plan check a clean, fresh result so the other rules are judged alone (the runs below carry no real run_config). */
    private function skipPlanCheck(): void
    {
        Cache::forever(IntegrityCheck::PLAN_KEY, ['study' => 'tiny', 'at' => now()->timestamp, 'waves' => StudyWave::whereNotNull('applied_at')->orderBy('number')->pluck('id')->all(), 'finding' => null, 'evidence' => []]);
    }

    private function start(Project $run, string $commit = 'aaa', string $prompt = 'p1', string $model = 'm1', bool $dirty = false): void
    {
        $run->update(['run_config' => ['provenance' => ['commit' => $commit, 'dirty' => $dirty, 'prompt_views' => $prompt], 'model' => ['key' => $model, 'model' => $model]]]);
    }

    private function speak(Project $run, int $turn, ?int $expert = null): JobLog
    {
        return JobLog::create([
            'job_class' => 'x', 'project_id' => $run->id, 'status' => 'success', 'started_at' => now(), 'finished_at' => now(),
            'turn_index' => $turn, 'expert_id' => $expert ?? $run->contributingExperts()->first()->id, 'words' => 10,
        ]);
    }

    /** Two job_logs rows of one turn index, which only exists with the unique index dropped. */
    private function duplicate(Project $run, int $turn = 1): void
    {
        if (Schema::hasIndex('job_logs', 'job_logs_project_turn_unique')) {
            Schema::table('job_logs', fn ($table) => $table->dropUnique('job_logs_project_turn_unique'));
        }
        $this->speak($run, $turn);
        $this->speak($run, $turn);
    }

    private function fail_(Project $run, int $turn, string $error): void
    {
        JobLog::create(['job_class' => 'x', 'project_id' => $run->id, 'status' => 'failed', 'started_at' => now(), 'finished_at' => now(), 'turn_index' => $turn, 'error' => $error]);
    }

    private function say(Project $run, string $content): void
    {
        DB::table('messages')->insert(['project_id' => $run->id, 'expert_id' => $run->contributingExperts()->first()->id, 'content' => $content, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array{rule: string, message: string, runs: list<int>} */
    private function finding(string $kind, string $rule): array
    {
        $found = collect(Cache::get('study.verify.last')[$kind])->firstWhere('rule', $rule);
        $this->assertNotNull($found, "No {$kind} finding for {$rule}.");

        return $found;
    }
}
