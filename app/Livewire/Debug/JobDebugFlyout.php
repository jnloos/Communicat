<?php

namespace App\Livewire\Debug;

use App\Livewire\Debug\Concerns\ShowsJobReport;
use App\Models\Project;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The job report pinned to the open discussion; JobDebugPanel is the standalone page with a project picker.
 */
class JobDebugFlyout extends Component
{
    use ShowsJobReport;

    public const MODAL = 'job-debug-flyout';

    #[Locked]
    public int $projectId;

    /** Loaded on first open, not on mount: an unopened flyout should cost no queries. */
    public bool $opened = false;

    public function mount(Project $project): void
    {
        // The two views that render this component check the same flag, but the
        // guard belongs here as well: a third view that forgets it would expose
        // the report in production without anything failing.
        abort_unless(config('app.debug'), 404);

        $this->projectId = $project->id;
    }

    /** The trigger opens the modal on the client (`$flux.modal(MODAL).show()`); this only loads the jobs. */
    #[On('open-job-debug')]
    public function open(): void
    {
        $this->opened = true;
    }

    /**
     * Frozen while closed; the flyout has no pause switch.
     */
    protected function jobReportIsFrozen(): bool
    {
        return ! $this->opened;
    }

    public function render(): mixed
    {
        return view(
            'livewire.debug.job-debug-flyout',
            $this->jobReportFor($this->opened ? $this->projectId : null),
        );
    }
}
