<?php

namespace Tests\Feature\Study\Control;

use App\Discussion\ModelDrifted;
use App\Discussion\Values\JobStatus;
use App\Models\JobLog;
use App\Models\StudyEvent;
use App\Services\Study\Control\BreakerStreak;
use App\Services\Study\Control\BreakerTripped;
use App\Services\Study\Control\CircuitBreaker;
use App\Services\Study\Control\PauseFlag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Study\UsesTemporaryPauseFile;
use Tests\TestCase;

class CircuitBreakerTest extends TestCase
{
    use RefreshDatabase;
    use UsesTemporaryPauseFile;

    private CircuitBreaker $breaker;

    private PauseFlag $pause;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([BreakerTripped::class]);
        $this->breaker = app(CircuitBreaker::class);
        $this->pause = app(PauseFlag::class);
    }

    public function test_the_streak_trips_at_its_limit(): void
    {
        $this->failTurns(7);
        $this->assertFalse($this->pause->active());

        $this->failTurns(1);

        $this->assertTrue($this->pause->active());
        $this->assertTripped('streak');
        $this->assertSame(0, app(BreakerStreak::class)->count(), 'a trip starts a fresh count for after the resume');
    }

    public function test_a_spoken_turn_resets_the_streak(): void
    {
        $this->failTurns(7);
        $this->breaker->turnSpoken();
        $this->failTurns(7);

        $this->assertFalse($this->pause->active());
    }

    /** The counting rule: a turn that spoke and then failed in a later stage is spoken. */
    public function test_a_turn_that_spoke_and_then_failed_resets_the_streak(): void
    {
        $this->failTurns(7);
        $this->breaker->turnFailed(1, new JobLog(['status' => JobStatus::Failed, 'words' => 12, 'error' => 'Summarize: unreadable']));
        $this->failTurns(7);

        $this->assertFalse($this->pause->active());
    }

    public function test_an_unexpected_exception_counts_towards_the_streak(): void
    {
        foreach (range(1, 8) as $ignored) {
            $this->breaker->unexpected(1);
        }

        $this->assertTripped('streak');
    }

    public function test_a_trip_is_no_manual_pause(): void
    {
        $this->failTurns(8);

        $this->assertTrue($this->pause->active());
        $this->assertSame(0, StudyEvent::where('kind', 'manual')->count());
    }

    public function test_a_rejected_key_trips_at_once(): void
    {
        $this->breaker->turnFailed(1, new JobLog(['error' => 'PromptTaskFailed: RequestException (HTTP 401): Incorrect API key [at Gateway.php:12]']));

        $this->assertTrue($this->pause->active());
        Event::assertDispatched(BreakerTripped::class, fn (BreakerTripped $event) => $event->signal === 'auth' && $event->projectId === 1);
    }

    public function test_exhausted_credit_trips_at_once(): void
    {
        $this->breaker->turnFailed(1, new JobLog(['error' => 'InsufficientCreditsException: AI provider [openai] has insufficient credits or quota.']));

        $this->assertTripped('quota');
    }

    public function test_an_aborted_run_trips_at_once(): void
    {
        $this->breaker->aborted(5, new ModelDrifted('gpt-5-mini', 'gpt-5'));

        Event::assertDispatched(BreakerTripped::class, fn (BreakerTripped $event) => $event->signal === 'abort' && str_contains($event->reason, 'ModelDrifted'));
    }

    /** Six workers hit the same dead key one after another; the alarm must go out once. */
    public function test_a_second_trip_is_not_reported(): void
    {
        foreach (range(1, 6) as $project) {
            $this->breaker->aborted($project, new ModelDrifted('a', 'b'));
        }

        Event::assertDispatchedTimes(BreakerTripped::class, 1);
    }

    public function test_a_trip_during_a_manual_pause_is_not_reported(): void
    {
        $this->pause->pause();

        $this->breaker->aborted(1, new ModelDrifted('a', 'b'));

        Event::assertNotDispatched(BreakerTripped::class);
    }

    private function assertTripped(string $signal): void
    {
        Event::assertDispatched(BreakerTripped::class, fn (BreakerTripped $event) => $event->signal === $signal);
    }

    private function failTurns(int $count): void
    {
        foreach (range(1, $count) as $ignored) {
            $this->breaker->turnFailed(1, null);
        }
    }
}
