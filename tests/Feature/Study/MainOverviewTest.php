<?php

namespace Tests\Feature\Study;

use App\Livewire\Study\MainStudyDashboard;
use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Project;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\User;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\Studies\Main\MainOverview;
use App\Services\Study\Studies\Main\MainPersona;
use App\Services\Study\Studies\Main\MainRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MainOverviewTest extends TestCase
{
    use BuildsStudyCells;
    use RefreshDatabase;

    private Expert $focus;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $category = TagCategory::create(['scope' => TagScope::Persona, 'name' => MainPersona::FOCUS_CATEGORY]);
        $this->focus = Expert::factory()->create();
        $this->focus->setTag($category, $category->values()->create(['name' => 'true']));
    }

    /** A run with a budget of 3 turns: the focus persona speaks $focusTurns of them, others $otherTurns. */
    private function studyRun(int $focusTurns, int $otherTurns, string $study = 'main'): Project
    {
        $run = Project::factory()->create(['description' => 'Desk sharing; yes or no?', 'pipeline' => 'BlindQualityPipeline', 'turn_budget' => 3]);

        foreach ([config('study.tags.study') => $study, config('study.tags.batch') => 'S01', MainRun::FOCUS_CATEGORY => 'S+|G+|E+', MainRun::DUO_CATEGORY => "S\u{2212}|G+|E+"] as $category => $name) {
            $value = $this->value($category, $name);
            $run->setTag($this->categories[$category], $value);
        }

        for ($turn = 1; $turn <= $focusTurns + $otherTurns; $turn++) {
            $this->spokenTurn($run, $turn);
        }

        JobLog::where('project_id', $run->id)->where('turn_index', '<=', $focusTurns)->update(['expert_id' => $this->focus->id]);

        return $run;
    }

    private function csv(): string
    {
        return app(MainOverview::class)->csv('main');
    }

    public function test_a_finished_run_is_one_row_with_profiles_and_the_focus_turn_share(): void
    {
        $run = $this->studyRun(focusTurns: 2, otherTurns: 1);

        $lines = explode("\n", trim(substr($this->csv(), 3)));

        $this->assertCount(2, $lines);
        $this->assertSame(
            ['Lauf-ID', 'Szenario', 'Szenario-Name', 'Pipeline', 'Fokus', 'Duo 1', 'Duo 2', 'Anteil Fokus (%)'],
            str_getcsv($lines[0], ';', escape: ''),
        );
        $this->assertSame(
            [(string) $run->id, 'S01', 'Desk sharing; yes or no?', 'BlindQuality', 'S+|G+|E+', "S\u{2212}|G+|E+", "S\u{2212}|G+|E+", '66,7'],
            str_getcsv($lines[1], ';', escape: ''),
        );
    }

    public function test_unfinished_given_up_and_other_studies_runs_stay_out(): void
    {
        $this->studyRun(focusTurns: 1, otherTurns: 1);
        $this->studyRun(focusTurns: 0, otherTurns: 0);
        app(GiveUp::class)->mark($this->studyRun(focusTurns: 1, otherTurns: 2));
        $this->studyRun(focusTurns: 1, otherTurns: 2, study: 'mini');

        // A failed turn without words does not finish a run.
        $silent = $this->studyRun(focusTurns: 1, otherTurns: 1);
        JobLog::create(['job_class' => 'x', 'project_id' => $silent->id, 'status' => 'failed', 'started_at' => now(), 'turn_index' => 3, 'expert_id' => $this->focus->id]);

        $this->assertCount(1, explode("\n", trim($this->csv())));
    }

    public function test_a_focus_persona_that_never_spoke_has_share_zero(): void
    {
        $this->studyRun(focusTurns: 0, otherTurns: 3);

        $this->assertStringEndsWith(";0,0\n", $this->csv());
    }

    public function test_the_dashboard_button_downloads_the_overview(): void
    {
        $this->travelTo('2026-12-22 12:00');
        $this->studyRun(focusTurns: 3, otherTurns: 0);

        Livewire::test(MainStudyDashboard::class, ['study' => 'main'])
            ->assertSeeHtml('data-overview')
            ->call('downloadOverview')
            ->assertFileDownloaded('uebersicht-main-2026-12-22.csv', $this->csv());
    }
}
