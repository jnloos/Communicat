<?php

namespace App\Livewire\Study;

use App\Livewire\Concerns\NeedsConfirmation;
use App\Models\Project;
use App\Services\Study\Control\BatchFeed;
use App\Services\Study\Control\ContinueReport;
use App\Services\Study\Control\ContinueRuns;
use App\Services\Study\Control\ControlRefused;
use App\Services\Study\Control\OpenBatches;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\ReplaceRun;
use App\Services\Study\Control\StartFeed;
use App\Services\Study\Progress\StudySnapshot;
use App\Services\Study\Studies\Studies;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;
use RuntimeException;

/**
 * Thesis study (docs/study.md). A study's dashboard: batch progress and the study:* controls via the confirm modal;
 * subclasses extend panels(), report() and view().
 */
class StandardDashboard extends Component
{
    use NeedsConfirmation;

    /** Tint of a run state's cells, as `$states` in the views. Flux's own badge colours, so text keeps AA contrast in both themes. */
    public const STATE_TINTS = [
        'done' => 'bg-green-200 text-green-900 dark:bg-green-500/40 dark:text-green-100',
        'started' => 'bg-sky-200 text-sky-900 dark:bg-sky-500/40 dark:text-sky-100',
        'open' => 'bg-zinc-100 text-zinc-700 dark:bg-zinc-700 dark:text-zinc-100',
        'given_up' => 'bg-red-200 text-red-900 dark:bg-red-500/40 dark:text-red-100',
    ];

    /** What the last control action did, or why it did nothing. */
    public ?string $notice = null;

    /** Flux callout variant of the notice: success, warning or danger. */
    public string $noticeVariant = 'success';

    /** The registered study this dashboard shows and the start button starts; locked, the shell picks it. */
    #[Locked]
    public string $study = '';

    public function boot(): void
    {
        Gate::authorize('admin');
    }

    /** @param  string|null  $study  a registered study's name; null: the same default as the shell */
    public function mount(?string $study = null): void
    {
        $this->study = $study ?? ProgressPage::defaultStudy();

        abort_if(Studies::find($this->study) === null, 404);
    }

    public function askToPause(): void
    {
        $this->askControl('pause', 'pauseStudy', $this->pauseMessage('pause'), 'danger');
    }

    public function askToResume(): void
    {
        $this->askControl('resume', 'resumeStudy', $this->pauseMessage('resume'), 'primary');
    }

    /** Confirmed actions: boot() authorizes every request, executeConfirmed() included. */
    public function pauseStudy(): void
    {
        $this->notice = null;

        app(PauseFlag::class)->pauseByHand();
    }

    public function resumeStudy(): void
    {
        $this->notice = null;

        app(PauseFlag::class)->resumeByHand();
    }

    public function askToStart(): void
    {
        $next = $this->nextBatch();

        if ($next === null) {
            $this->notify('not_startable', 'warning');

            return;
        }

        [$batch, $ids] = $next;

        $batches = $this->feedBatches($batch);
        $message = $batches === null ? 'message' : 'message_halt';

        $this->askControl('start', 'startFeed', __("study.control.start.{$message}", [
            'study' => $this->study, 'batch' => $batch, 'runs' => count($ids), 'last' => $batches === null ? '' : end($batches),
        ]), 'primary');
    }

    public function askToStopFeed(): void
    {
        $this->askControl('stop', 'stopFeed', __('study.control.stop.message'), 'danger');
    }

    public function askToContinue(int $id): void
    {
        $this->askControl('continue', 'continueRun', __('study.control.continue.message', ['id' => $id]), 'primary', $id);
    }

    public function askToContinueAll(): void
    {
        $this->askControl('continue_all', 'continueAll', __('study.control.continue_all.message', ['runs' => app(ContinueRuns::class)->givenUp()->count()]), 'primary');
    }

    public function askToReplace(int $id): void
    {
        $this->askControl('replace', 'replaceRun', __('study.control.replace.message', ['id' => $id]), 'danger', $id);
    }

    /** study:queue {study} */
    public function startFeed(): void
    {
        $this->notice = null;

        try {
            $next = $this->nextBatch();
            $start = app(StartFeed::class)->start($this->study, $next === null ? null : $this->feedBatches($next[0]));
        } catch (ControlRefused $e) {
            $this->refused($e);

            return;
        }

        $this->notify('started', 'success', [
            'study' => $start->study,
            'batch' => $start->batch,
            'queued' => $start->report->queued,
            'already' => $start->report->alreadyQueued,
        ]);
    }

    /** study:feed --stop */
    public function stopFeed(): void
    {
        $this->notice = null;

        try {
            $stopped = app(BatchFeed::class)->stopByHand();
        } catch (RuntimeException $e) {
            $this->danger($e->getMessage());

            return;
        }

        if (! $stopped) {
            $this->notify('no_feed', 'warning');

            return;
        }

        $this->notify('feed_stopped', 'success');
    }

    /** study:continue ID */
    public function continueRun(int $id): void
    {
        $this->notice = null;
        $projects = Project::whereKey($id)->get();

        if ($projects->isEmpty()) {
            $this->notify('unknown_run', 'danger', ['id' => $id]);

            return;
        }

        $report = app(ContinueRuns::class)->continue($projects);

        if ($report->outcomes[$id] !== ContinueReport::CONTINUED) {
            $this->notify("not_continued.{$report->outcomes[$id]}", 'warning', ['id' => $id]);

            return;
        }

        $this->notify($report->alreadyQueued === [] ? 'continued' : 'continued_queued', 'success', ['id' => $id]);
    }

    /** study:continue for every given-up run that is not finished */
    public function continueAll(): void
    {
        $this->notice = null;
        $projects = Project::whereKey(app(ContinueRuns::class)->givenUp()->pluck('id')->all())->get();

        if ($projects->isEmpty()) {
            $this->notify('nothing_given_up', 'warning');

            return;
        }

        $report = app(ContinueRuns::class)->continue($projects);
        $continued = $report->count(ContinueReport::CONTINUED);

        $this->notify($continued === 0 ? 'nothing_given_up' : 'continued_all', $continued === 0 ? 'warning' : 'success', [
            'count' => $continued,
            'ids' => implode(', ', $report->ids(ContinueReport::CONTINUED)),
            'already' => count($report->alreadyQueued),
        ]);
    }

    /** study:replace ID */
    public function replaceRun(int $id): void
    {
        $this->notice = null;
        $project = Project::find($id);

        if ($project === null) {
            $this->notify('unknown_run', 'danger', ['id' => $id]);

            return;
        }

        try {
            $replacement = app(ReplaceRun::class)->replace($project);
        } catch (ControlRefused $e) {
            $this->refused($e);

            return;
        }

        $this->notify('replaced', 'success', ['id' => $id, 'attempt' => $replacement->attempt, 'new' => $replacement->project->id]);
    }

    public function render(): mixed
    {
        $snapshot = StudySnapshot::read($this->study);
        $feed = app(BatchFeed::class)->state();
        $control = [
            'feed' => $feed,
            'next' => $feed === null ? $this->nextBatch() : null,
            'givenUp' => app(ContinueRuns::class)->givenUp(),
        ];

        return view($this->view(), [
            'snapshot' => $snapshot,
            'report' => $this->report($snapshot),
            'control' => $control,
            'panels' => $this->panels(),
            'study' => $this->study,
            'states' => self::STATE_TINTS,
            'banner' => $this->banner($snapshot),
        ])->title(__('study.progress.heading'));
    }

    /**
     * The one status banner. Green only with a worker heartbeat and open runs; no heartbeat with open runs is amber, a
     * standstill red, nothing open or halted between batches grey. A pause has its own callout.
     *
     * @return array{state: string, variant: string|null, icon: string, heading: string, text: string}
     */
    private function banner(StudySnapshot $snapshot): array
    {
        $turns = $snapshot->remaining();

        return match (true) {
            $snapshot->standstill() => ['state' => 'stale', 'variant' => 'danger', 'icon' => 'exclamation-triangle',
                'heading' => __('study.progress.stale_heading'), 'text' => __('study.progress.stale', ['minutes' => config('study.stale_after_minutes')]).' '.__('study.progress.stale_hint')],
            $turns === 0 => ['state' => 'idle', 'variant' => null, 'icon' => 'moon',
                'heading' => __('study.progress.idle_heading'), 'text' => __('study.progress.running_idle')],
            $snapshot->progress['halted'] ?? false => ['state' => 'halted', 'variant' => null, 'icon' => 'pause-circle',
                'heading' => __('study.progress.halted_heading'), 'text' => __('study.progress.halted', ['turns' => $turns])],
            $snapshot->workerSeenAt === null || $snapshot->workerSilent() => ['state' => 'nosignal', 'variant' => 'warning', 'icon' => 'signal-slash',
                'heading' => __('study.progress.nosignal_heading'), 'text' => __('study.progress.nosignal', ['turns' => $turns])],
            default => ['state' => 'ok', 'variant' => 'success', 'icon' => 'play-circle',
                'heading' => __('study.progress.running_heading'), 'text' => __('study.progress.running', ['turns' => $turns])],
        };
    }

    /** @return array{0: string, 1: list<int>}|null the batch a start begins with and its open runs */
    protected function nextBatch(): ?array
    {
        return app(OpenBatches::class)->next($this->study);
    }

    /**
     * The batches one start feeds, from the first open one on; null feeds every batch without a halt.
     *
     * @return list<string>|null
     */
    protected function feedBatches(string $first): ?array
    {
        return null;
    }

    /** The Blade view of the dashboard; a custom one `@include`s the partials it wants. */
    protected function view(): string
    {
        return 'study.dashboard';
    }

    /** The Blade view with the study's own cards, rendered between totals and issues; null for none. It gets `$report`, `$snapshot`, `$study` and `$states`. */
    protected function panels(): ?string
    {
        return null;
    }

    /**
     * What the views read as `$report`: the generic progress of the study; a subclass merges its own keys.
     *
     * @return array<string, mixed>
     */
    protected function report(StudySnapshot $snapshot): array
    {
        return $snapshot->progress;
    }

    private function pauseMessage(string $action): string
    {
        $snapshot = StudySnapshot::read();
        $totals = $snapshot->progress['totals'] ?? ['total' => 0, 'done' => 0];

        return __("study.control.{$action}.message", ['runs' => $totals['total'] - $totals['done'], 'turns' => $snapshot->remaining()]);
    }

    /** Confirm modal of a control action; `$param` is the run id the action gets. */
    private function askControl(string $action, string $method, string $message, string $variant, ?int $param = null): void
    {
        $this->notice = null;
        $this->confirmTitle = __("study.control.{$action}.label");
        $this->confirmLabel = __("study.control.{$action}.button");
        $this->confirmVariant = $variant;
        $this->confirmMessage = $message;
        $param === null ? $this->needsConfirmation($method) : $this->needsConfirmation($method, $param);
    }

    private function notify(string $key, string $variant, array $params = []): void
    {
        $this->notice = __("study.control.notice.{$key}", $params);
        $this->noticeVariant = $variant;

        // Runs were queued but no worker takes them while the study is paused.
        if (in_array($key, ['started', 'continued', 'continued_queued', 'continued_all', 'replaced'], true) && app(PauseFlag::class)->active()) {
            $this->notice .= ' '.__('study.control.notice.paused');
            $this->noticeVariant = 'warning';
        }
    }

    /** A control action failed outright: the pause or feed file could not be written or removed. */
    private function danger(string $message): void
    {
        $this->notice = $message;
        $this->noticeVariant = 'danger';
    }

    private function refused(ControlRefused $e): void
    {
        $this->notice = __("study.control.refused.{$e->reason}", $e->params);
        $this->noticeVariant = 'warning';
    }
}
