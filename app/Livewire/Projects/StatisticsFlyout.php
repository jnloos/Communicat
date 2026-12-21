<?php

namespace App\Livewire\Projects;

use App\Discussion\Metrics\ShareTrajectory;
use App\Discussion\Metrics\SpeakingShares;
use App\Discussion\Values\CurveMode;
use App\Discussion\Values\ShareChartData;
use App\Discussion\Values\ShareReport;
use App\Discussion\Values\ShareSeries;
use App\Discussion\Values\ShareUnit;
use App\Discussion\Values\Trajectory;
use App\Models\Project;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Turn share and word share of this discussion as pies and per-turn lines, one colour per participant.
 * Reads SpeakingShares and ShareTrajectory only, so it matches the CLI and the evaluation.
 */
class StatisticsFlyout extends Component
{
    public const MODAL = 'statistics-flyout';

    #[Locked]
    public int $projectId;

    /** Computed on first open, not on mount: an unopened flyout should cost no queries. */
    public bool $opened = false;

    /** Which unit the line chart shows. */
    public ShareUnit $trajectoryUnit = ShareUnit::Turns;

    /** How the line chart aggregates. */
    public CurveMode $trajectoryMode = CurveMode::Cumulative;

    public function mount(Project $project): void
    {
        $this->projectId = $project->id;
    }

    /** The trigger opens the modal on the client (`$flux.modal(MODAL).show()`); this only loads the numbers. */
    #[On('open-statistics')]
    public function open(): void
    {
        $this->opened = true;
    }

    #[On('echo-private:projects.{projectId},.MessageGenerated')]
    public function onMessageGenerated(): void
    {
        // A closed panel has nothing to redraw, and every turn broadcasts here.
        if (! $this->opened) {
            $this->skipRender();
        }
    }

    public function render(): mixed
    {
        $project = $this->opened ? Project::findOrFail($this->projectId) : null;

        $report = $project
            ? app(SpeakingShares::class)->forProject($project)
            : ShareReport::empty();

        $trajectory = $project
            ? app(ShareTrajectory::class)->forProject($project)
            : new Trajectory(participants: [], window: (int) config('discussion.share_window'), points: []);

        $charts = new ShareChartData($report, $trajectory, ShareSeries::of($this->trajectoryMode, $this->trajectoryUnit));

        return view('livewire.projects.statistics-flyout', [
            'report' => $report,
            'charts' => $charts,
            'trajectoryWindow' => $trajectory->window,
            'trajectoryRows' => $charts->trajectoryRows(),
            'trajectoryLines' => $charts->trajectoryLines(),
        ]);
    }
}
