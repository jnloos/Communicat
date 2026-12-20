<?php

namespace App\Services\Study\Control;

use App\Jobs\RunStudyProject;
use Illuminate\Support\Facades\Queue;

/**
 * Thesis study, see docs/study.md.
 *
 * The study's pause is Laravel's pause of the study queue (`queue:pause study:study`, `queue:continue study:study`):
 * no worker takes a job from it. It lives in the cache, so cache:clear and optimize:clear lift it.
 */
class PauseFlag
{
    public function active(): bool
    {
        return Queue::isPaused(RunStudyProject::CONNECTION, RunStudyProject::CONNECTION);
    }

    /** @return bool whether this call paused it (false: it was paused already) */
    public function pause(): bool
    {
        if ($this->active()) {
            return false;
        }

        Queue::pause(RunStudyProject::CONNECTION, RunStudyProject::CONNECTION);

        return true;
    }

    public function resume(): void
    {
        Queue::resume(RunStudyProject::CONNECTION, RunStudyProject::CONNECTION);
    }

    /** A pause by a person (dashboard); the breaker uses pause() and logs its own event. @return bool whether this call paused it */
    public function pauseByHand(): bool
    {
        if (! $this->pause()) {
            return false;
        }

        ManualEvent::record('manual_paused');

        return true;
    }

    /** @return bool whether this call lifted a pause */
    public function resumeByHand(): bool
    {
        if (! $this->active()) {
            return false;
        }

        $this->resume();
        ManualEvent::record('manual_resumed');

        return true;
    }
}
