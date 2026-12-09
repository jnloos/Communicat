<?php

namespace App\Livewire\Study;

use App\Console\Commands\Study\VerifyStudy;
use App\Livewire\Concerns\NeedsConfirmation;
use App\Models\Project;
use App\Models\StudyEvent;
use App\Models\StudyWave;
use App\Services\Study\Control\CircuitBreaker;
use App\Services\Study\Control\ContinueReport;
use App\Services\Study\Control\ContinueRuns;
use App\Services\Study\Control\ControlRefused;
use App\Services\Study\Control\OpenScenarios;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\PauseSource;
use App\Services\Study\Control\ReplaceRun;
use App\Services\Study\Control\ScenarioFeed;
use App\Services\Study\Control\StartFeed;
use App\Services\Study\Progress\StudyProgress;
use App\Services\Study\Progress\StudySnapshot;
use App\Services\Study\Watch\AlertLevel;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Thesis study, see docs/study.md.
 *
 * Progress of a study batch, refreshed every 30 s, with the controls of the console: pause and
 * resume of the whole study (all waves, whatever the wave filter says), start a wave scenario by
 * scenario, stop the feed, continue or replace given-up runs. Every action goes through the confirm
 * modal, runs under a short cache lock (a double click or a second tab runs it once) and reports
 * back in `$notice`. The work lives in Services/Study/Control, shared with the study:* commands.
 * Counts and run ids only, never a share. Admins only: the route checks it for the first request,
 * boot() for every update after it.
 */
class ProgressPage extends Component
{
    use NeedsConfirmation;

    /** A `wave` tag value id; null shows every wave. */
    #[Url]
    public ?int $wave = null;

    /** Why the last pause or resume did not happen: the pause file could not be written or removed. */
    public ?string $controlError = null;

    /** The wave NUMBER picked for "Start wave". */
    public ?int $waveToStart = null;

    /** What the last control action did, or why it did nothing. */
    public ?string $notice = null;

    /** Flux callout variant of the notice: success, warning or danger. */
    public string $noticeVariant = 'success';

    /** Seconds a control action holds its lock; released as soon as it is done. */
    private const LOCK_SECONDS = 60;

    /** Start wave and stop feed exclude each other. */
    private const FEED_LOCK = 'feed';

    /** Continue (one or all) and replace exclude each other: both change the same runs. One key for all, shortcut: a second run waits for the first. */
    private const RUNS_LOCK = 'runs';

    /** Seconds the poll reuses the control data (startable waves read every run of every applied wave). */
    private const CONTROL_CACHE_SECONDS = 30;

    private const CONTROL_CACHE_KEY = 'study.ui.control';

    public function boot(): void
    {
        Gate::authorize('admin');
    }

    public function askToPause(): void
    {
        $this->askToConfirm('pause', 'pauseStudy');
    }

    public function askToResume(): void
    {
        $this->askToConfirm('resume', 'resumeStudy');
    }

    /** Confirmed actions: executeConfirmed() skips Livewire's attributes and injection, so each authorizes itself. */
    public function pauseStudy(): void
    {
        Gate::authorize('admin');

        $this->controlError = null;

        try {
            if (app(PauseFlag::class)->pause('manual', 'manual', PauseSource::Manual)) {
                $this->recordManual('manual_paused');
            }
        } catch (RuntimeException $e) {
            $this->controlError = $e->getMessage();
        }
    }

    public function resumeStudy(): void
    {
        Gate::authorize('admin');

        $this->controlError = null;

        try {
            if (app(PauseFlag::class)->active()) {
                app(CircuitBreaker::class)->resume();
                $this->recordManual('manual_resumed');
            }
        } catch (RuntimeException $e) {
            $this->controlError = $e->getMessage();
        }
    }

    public function askToStartWave(): void
    {
        $wave = $this->waveToStart === null ? null : app(StartFeed::class)->startable()->firstWhere('number', $this->waveToStart);

        $next = $wave === null ? null : app(OpenScenarios::class)->next($wave);

        if ($next === null) {
            $this->notify('wave_not_startable', 'warning');

            return;
        }

        [$scenario, $ids] = $next;
        $violations = $this->violatedRules();
        $message = __('study.control.start.message', ['wave' => $wave->number, 'scenario' => $scenario, 'runs' => count($ids)]);

        $this->askControl('start', 'startWave', $violations === [] ? $message : $message.' '.__('study.control.start.integrity', ['rules' => implode(', ', $violations)]), 'primary', $wave->number);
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

    /** study:queue --wave=N --by-scenario */
    public function startWave(int $number): void
    {
        Gate::authorize('admin');

        $this->exclusive(self::FEED_LOCK, function () use ($number) {
            $wave = StudyWave::resolve((string) $number);

            if ($wave === null) {
                $this->notify('unknown_wave', 'danger', ['wave' => $number]);

                return;
            }

            try {
                $start = app(StartFeed::class)->start($wave, null, $this->collectWarning(...), replace: false);
            } catch (ControlRefused $e) {
                $this->refused($e);

                return;
            }

            $this->recordManual('manual_wave_started', ['wave' => $wave->number]);
            $this->notify('started', 'success', [
                'wave' => $wave->number,
                'scenario' => $start->scenario,
                'queued' => $start->report->queued,
                'already' => $start->report->alreadyQueued,
            ]);
            $this->waveToStart = null;
        });
    }

    /** study:feed --stop */
    public function stopFeed(): void
    {
        Gate::authorize('admin');

        $this->exclusive(self::FEED_LOCK, function () {
            $feed = app(ScenarioFeed::class);

            if ($feed->state() === null) {
                $this->notify('no_feed', 'warning');

                return;
            }

            try {
                $feed->stop();
            } catch (RuntimeException $e) {
                $this->controlError = $e->getMessage();

                return;
            }

            $this->recordManual('manual_feed_stopped');
            $this->notify('feed_stopped', 'success');
        });
    }

    /** study:continue ID */
    public function continueRun(int $id): void
    {
        Gate::authorize('admin');

        $this->exclusive(self::RUNS_LOCK, function () use ($id) {
            $projects = Project::whereKey($id)->get();

            if ($projects->isEmpty()) {
                $this->notify('unknown_run', 'danger', ['id' => $id]);

                return;
            }

            $report = app(ContinueRuns::class)->continue($projects, $this->collectWarning(...));

            if ($report->outcomes[$id] !== ContinueReport::CONTINUED) {
                $this->notify("not_continued.{$report->outcomes[$id]}", 'warning', ['id' => $id]);

                return;
            }

            $this->notify($report->alreadyQueued === [] ? 'continued' : 'continued_queued', 'success', ['id' => $id]);
        });
    }

    /** study:continue for every given-up run that is not finished */
    public function continueAll(): void
    {
        Gate::authorize('admin');

        $this->exclusive(self::RUNS_LOCK, function () {
            $projects = Project::whereKey(app(ContinueRuns::class)->givenUp()->pluck('id')->all())->get();

            if ($projects->isEmpty()) {
                $this->notify('nothing_given_up', 'warning');

                return;
            }

            $report = app(ContinueRuns::class)->continue($projects, $this->collectWarning(...));
            $continued = $report->count(ContinueReport::CONTINUED);

            $this->notify($continued === 0 ? 'nothing_given_up' : 'continued_all', $continued === 0 ? 'warning' : 'success', [
                'count' => $continued,
                'ids' => implode(', ', array_keys($report->turns)),
                'already' => count($report->alreadyQueued),
            ]);
        });
    }

    /** study:replace ID */
    public function replaceRun(int $id): void
    {
        Gate::authorize('admin');

        $this->exclusive(self::RUNS_LOCK, function () use ($id) {
            $project = Project::find($id);

            if ($project === null) {
                $this->notify('unknown_run', 'danger', ['id' => $id]);

                return;
            }

            try {
                $replacement = app(ReplaceRun::class)->replace($project, warn: $this->collectWarning(...));
            } catch (ControlRefused $e) {
                $this->refused($e);

                return;
            }

            $this->notify('replaced', 'success', ['id' => $id, 'attempt' => $replacement->attempt, 'new' => $replacement->project->id]);
        });
    }

    public function render(): mixed
    {
        $snapshot = StudySnapshot::read($this->wave);
        $feed = app(ScenarioFeed::class)->state();
        $control = [
            'feed' => $feed,
            'feedWave' => $feed === null ? null : StudyWave::find($feed['wave'])?->number,
        ] + Cache::remember(self::CONTROL_CACHE_KEY, self::CONTROL_CACHE_SECONDS, fn () => [
            'startable' => app(StartFeed::class)->startable(),
            'givenUp' => app(ContinueRuns::class)->givenUp(),
        ]);

        return view('study.progress', ['snapshot' => $snapshot, 'report' => $snapshot->progress, 'control' => $control])
            ->title(__('study.progress.heading'));
    }

    private function askToConfirm(string $action, string $method): void
    {
        $progress = app(StudyProgress::class)->read();
        $totals = $progress['totals'] ?? ['total' => 0, 'done' => 0];

        $this->confirmTitle = __("study.progress.{$action}_label");
        $this->confirmLabel = __("study.progress.{$action}");
        $this->confirmVariant = $action === 'resume' ? 'primary' : 'danger';
        $this->confirmMessage = __("study.progress.{$action}_message", ['runs' => $totals['total'] - $totals['done'], 'turns' => $progress['remaining'] ?? 0]);
        $this->needsConfirmation($method);
    }

    /** Confirm modal of a control action; `$param` is the run id or wave number the action gets. */
    private function askControl(string $action, string $method, string $message, string $variant, ?int $param = null): void
    {
        $this->notice = null;
        $this->confirmTitle = __("study.control.{$action}.label");
        $this->confirmLabel = __("study.control.{$action}.button");
        $this->confirmVariant = $variant;
        $this->confirmMessage = $message;
        $param === null ? $this->needsConfirmation($method) : $this->needsConfirmation($method, $param);
    }

    /** One action at a time per key: a double click or a second tab finds the lock taken and does nothing. */
    private function exclusive(string $key, Closure $action): void
    {
        $this->notice = null;
        $this->controlError = null;
        $lock = Cache::lock("study-ui:{$key}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            $this->notify('busy', 'warning');

            return;
        }

        try {
            $action();
        } finally {
            Cache::forget(self::CONTROL_CACHE_KEY);
            $lock->release();
        }
    }

    /** @var list<string> what RunQueue said during this action (a stale unique lock was released) */
    private array $warnings = [];

    private function collectWarning(string $message): void
    {
        $this->warnings[] = $message;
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

        if ($this->warnings !== []) {
            $this->notice .= ' '.implode(' ', $this->warnings);
            $this->noticeVariant = 'warning';
            $this->warnings = [];
        }
    }

    private function refused(ControlRefused $e): void
    {
        $this->notice = __("study.control.refused.{$e->reason}", $e->params);
        $this->noticeVariant = 'warning';
    }

    /** Rule keys of the hard violations the last study:verify found, if any: shown, never blocking. @return list<string> */
    private function violatedRules(): array
    {
        $verify = Cache::get(VerifyStudy::CACHE_KEY);

        return ($verify['ok'] ?? true) === false ? array_values(array_unique(array_column($verify['violations'] ?? [], 'rule'))) : [];
    }

    /** @param  array<string, scalar>  $params */
    private function recordManual(string $key, array $params = []): void
    {
        StudyEvent::create(['kind' => 'manual', 'level' => AlertLevel::Info->value, 'message' => __("study.watch.{$key}", ['user' => auth()->user()->name] + $params)]);
    }
}
