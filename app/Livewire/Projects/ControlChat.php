<?php

namespace App\Livewire\Projects;

use App\Discussion\GenerationLoop;
use App\Events\GenerationStarted;
use App\Events\GenerationStopped;
use App\Jobs\MessageGenerator;
use App\Models\Project;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class ControlChat extends Component
{
    #[Locked]
    public int $projectId;

    public bool $keepGenerating = false;

    public bool $isDispatching = false;

    /** Why the last start was refused; shown in the bar until the next start. */
    public ?string $notice = null;

    public function mount(Project $project): void
    {
        $this->projectId = $project->id;
    }

    private function loop(): GenerationLoop
    {
        return app(GenerationLoop::class);
    }

    public function startGenerate(): void
    {
        // While the study runs, its queue writes every message (docs/study.md).
        if (config('study.lock_ui') || $this->loop()->isTurnRunning($this->projectId)) {
            return;
        }

        // TurnRunner refuses a project without a topic (MissingTopic). In the
        // queue that failure would go unseen, so the bar refuses it first.
        if (! Project::findOrFail($this->projectId)->hasTopic()) {
            $this->notice = __('chat.controls.missing_topic');

            return;
        }

        $this->notice = null;

        // Raise the shared flag FIRST so the self-perpetuating job loop knows to
        // keep going; the per-component flags below are only for this browser's
        // button state and are kept in sync via broadcasts.
        $this->loop()->start($this->projectId);
        // Seed presence so the very first continuation check sees this viewer
        // even before the heartbeat poll has fired.
        $this->loop()->markViewing($this->projectId);

        $this->keepGenerating = true;
        $this->isDispatching = true;

        GenerationStarted::dispatch($this->projectId);
        MessageGenerator::dispatch($this->projectId);
    }

    public function stopGenerate(): void
    {
        // Authoritative, shared stop: clearing the flag halts the loop after the
        // current turn for every connected user. Broadcast flips all clients'
        // buttons back to "start".
        $this->loop()->stop($this->projectId);
        $this->keepGenerating = false;
        $this->isDispatching = false;

        GenerationStopped::dispatch($this->projectId);
    }

    #[On('echo-private:projects.{projectId},.GenerationStarted')]
    public function onGenerationStarted(): void
    {
        // Sync EVERY connected user (not just the one who pressed start) to the
        // generating state, so their button shows "pause" and they can stop too.
        $this->keepGenerating = true;
        $this->isDispatching = true;
    }

    #[On('echo-private:projects.{projectId},.GenerationStopped')]
    public function onGenerationStopped(): void
    {
        $this->keepGenerating = false;
        $this->isDispatching = false;
    }

    #[On('echo-private:projects.{projectId},.MessageGenerated')]
    public function onMessageGenerated(): void
    {
        // The loop is now driven server-side: MessageGenerator re-dispatches
        // itself while the shared flag is set, so this listener only reflects
        // button state. `isDispatching` mirrors whether the loop is still live.
        $this->isDispatching = $this->keepGenerating;

        // The browser-side `message_generated` event is dispatched by
        // ProjectChat; dispatching it here too would double the pop sound.
    }

    /**
     * Viewer-presence heartbeat. Polled by open discussions while generating so
     * the server loop knows at least one user still has the chat open.
     */
    public function heartbeat(): void
    {
        $this->loop()->markViewing($this->projectId);
    }

    #[On(['contributors_modified'])]
    public function render(): mixed
    {
        // The shared cache flag is the source of truth for "is the discussion
        // generating", so even a user who opened the page mid-run shows the
        // correct (pause) button and can stop it.
        $this->keepGenerating = $this->loop()->isGenerating($this->projectId);

        $jobRunning = $this->loop()->isTurnRunning($this->projectId);

        $disabledControlsHint = null;
        if (config('study.lock_ui')) {
            $disabledControlsHint = __('chat.controls.study_hint');
        } elseif ($jobRunning) {
            $disabledControlsHint = __('chat.controls.busy_hint');
        } elseif ($this->isDispatching) {
            $disabledControlsHint = __('chat.controls.waiting_hint');
        }

        $disableGenerate = config('study.lock_ui') || $jobRunning || $this->isDispatching;

        return view('livewire.projects.control-chat', [
            // The START button is disabled while a turn is mid-flight; the STOP
            // button must ALWAYS be clickable (that was the "can't stop" bug).
            'disableGenerate' => $disableGenerate,
            'disableStop' => false,
            'showGenerate' => ! $this->keepGenerating,
            'disabledControlsHint' => $disabledControlsHint,
            // Paused while a turn still runs: that turn broadcasts its end while
            // it still counts as running, and the heartbeat poll is off once
            // paused, so nothing else would re-enable the start button.
            'awaitTurnEnd' => $disableGenerate && ! $this->keepGenerating,
        ]);
    }
}
