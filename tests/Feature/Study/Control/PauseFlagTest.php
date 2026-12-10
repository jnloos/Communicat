<?php

namespace Tests\Feature\Study\Control;

use App\Services\Study\Control\PauseFlag;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PauseFlagTest extends TestCase
{
    public function test_pause_and_resume_are_the_study_queues_laravel_pause(): void
    {
        $flag = app(PauseFlag::class);
        $this->assertFalse($flag->active());

        $this->assertTrue($flag->pause());
        $this->assertTrue(Queue::isPaused('study', 'study'));
        $this->assertFalse($flag->pause(), 'a second pause reports that it was paused already');

        $flag->resume();
        $this->assertFalse($flag->active());
    }

    /** queue:pause study:study by hand pauses the study too. */
    public function test_a_queue_paused_by_hand_counts_as_paused(): void
    {
        Queue::pause('study', 'study');

        $this->assertTrue(app(PauseFlag::class)->active());
    }
}
