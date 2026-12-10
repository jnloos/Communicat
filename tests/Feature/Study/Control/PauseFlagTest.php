<?php

namespace Tests\Feature\Study\Control;

use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\PauseSource;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PauseFlagTest extends TestCase
{
    private PauseFlag $flag;

    protected function setUp(): void
    {
        parent::setUp();

        $this->flag = app(PauseFlag::class);
    }

    public function test_the_study_is_not_paused_by_default(): void
    {
        $this->assertFalse($this->flag->active());
        $this->assertNull($this->flag->state());
    }

    public function test_pause_writes_reason_signal_source_and_time(): void
    {
        $this->travelTo('2026-11-15 10:00:00');

        $this->assertTrue($this->flag->pause('Key revoked', 'auth', PauseSource::Breaker));

        $state = $this->flag->state();
        $this->assertTrue($this->flag->active());
        $this->assertSame('Key revoked', $state->reason);
        $this->assertSame('auth', $state->signal);
        $this->assertSame(PauseSource::Breaker, $state->source);
        $this->assertSame('2026-11-15 10:00:00', $state->since->format('Y-m-d H:i:s'));
    }

    public function test_a_second_pause_keeps_the_first_reason(): void
    {
        $this->flag->pause('first', 'auth', PauseSource::Breaker);

        $this->assertFalse($this->flag->pause('second', 'streak', PauseSource::Breaker));
        $this->assertSame('first', $this->flag->state()->reason);
    }

    public function test_resume_lifts_the_queue_pause_and_forgets_the_reason(): void
    {
        $this->flag->pause('manual', 'manual', PauseSource::Manual);

        $this->flag->resume();

        $this->assertFalse($this->flag->active());
        $this->assertFalse(Queue::isPaused('study', 'study'));
        $this->assertTrue($this->flag->pause('again', 'manual', PauseSource::Manual));
        $this->assertSame('again', $this->flag->state()->reason);
    }

    /** queue:pause study:study by hand pauses the study too, without a reason. */
    public function test_a_queue_paused_by_hand_counts_as_paused(): void
    {
        Queue::pause('study', 'study');

        $this->assertTrue($this->flag->active());
        $this->assertSame('unreadable', $this->flag->state()->reason);
        $this->assertNull($this->flag->state()->source);
    }

    /** queue:continue by hand leaves the reason behind; the next pause writes its own. */
    public function test_a_reason_left_after_queue_continue_is_replaced_by_the_next_pause(): void
    {
        $this->flag->pause('first', 'auth', PauseSource::Breaker);
        Queue::resume('study', 'study');

        $this->assertNull($this->flag->state());
        $this->assertTrue($this->flag->pause('second', 'manual', PauseSource::Manual));
        $this->assertSame('second', $this->flag->state()->reason);
    }


}
