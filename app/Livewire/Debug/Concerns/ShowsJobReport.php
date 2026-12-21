<?php

namespace App\Livewire\Debug\Concerns;

use App\Models\JobLog;
use Illuminate\Support\Collection;

/**
 * The job report's data for JobDebugPanel and JobDebugFlyout, defined once so both eager-load the same relations.
 */
trait ShowsJobReport
{
    /** How many jobs the report lists. Mirrored in the `debug.subheading` string. */
    public const JOB_LIMIT = 50;

    /**
     * When false, incoming job updates are ignored so the view stays put while
     * reading. Only JobDebugPanel offers that switch: the flyout is pinned to
     * the run you are watching, where a detached report reads as a live one.
     */
    public bool $live = true;

    public ?int $selectedJobId = null;

    public function togglePause(): void
    {
        $this->live = ! $this->live;
    }

    /** Clicking the open job closes it again, so one control does both. */
    public function selectJob(int $jobId): void
    {
        $this->selectedJobId = $this->selectedJobId === $jobId ? null : $jobId;
    }

    /**
     * Declared here, not with #[On]: a host without a project would subscribe to `projects.`.
     * Echo subscribes at mount, so switching projects needs a remount.
     *
     * @return array<string, string>
     */
    protected function getListeners(): array
    {
        if ($this->projectId === null) {
            return [];
        }

        return ["echo-private:projects.{$this->projectId},.JobLogUpdated" => 'onJobLogUpdated'];
    }

    public function onJobLogUpdated(): void
    {
        if ($this->jobReportIsFrozen()) {
            $this->skipRender();
        }
    }

    /**
     * Why a host would ignore a live update. Paused means someone is reading;
     * the flyout replaces this condition with "closed", because a panel nobody
     * looks at should not re-query on every turn.
     */
    protected function jobReportIsFrozen(): bool
    {
        return ! $this->live;
    }

    /**
     * The report's two queries; eager-loads every relation the shared markup touches.
     *
     * @return array{logs: Collection<int, JobLog>, selected: ?JobLog}
     */
    protected function jobReportFor(?int $projectId): array
    {
        if ($projectId === null) {
            return ['logs' => collect(), 'selected' => null];
        }

        return [
            'logs' => JobLog::where('project_id', $projectId)->latest()->take(self::JOB_LIMIT)->get(),
            'selected' => $this->selectedJobId === null ? null : JobLog::with([
                'project',
                'promptLogs.archive',
                'promptLogs:id,job_log_id,prompt_archive_id,label,model,prompt,response,latency_ms,created_at,status,error,provider,checkpoint,purpose,reasoning,tokens_in,tokens_out,tokens_reasoning',
                'messages.expert',
                'messages.addressee',
            ])
                ->where('project_id', $projectId)
                ->find($this->selectedJobId),
        ];
    }
}
