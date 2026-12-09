<?php

namespace Tests\Feature\Study\Verify;

use App\Livewire\Study\ProgressPage;
use App\Models\User;
use App\Services\Study\Control\PauseFlag;
use App\Services\Study\Control\PauseSource;
use App\Services\Study\Progress\StatusText;
use App\Services\Study\Progress\StudySnapshot;
use App\Services\Study\Watch\AlertLevel;
use App\Services\Study\Watch\Alerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\Feature\Study\BuildsStudyCells;
use Tests\Feature\Study\UsesTemporaryPauseFile;
use Tests\TestCase;

/** What /study, the status text and the alert texts say about study:verify's last result. */
class IntegrityPanelTest extends TestCase
{
    use BuildsStudyCells;
    use RefreshDatabase;
    use UsesTemporaryPauseFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-09 10:00:00');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    public function test_the_panel_says_never_checked_without_a_result(): void
    {
        Livewire::test(ProgressPage::class)
            ->assertSee(__('study.progress.integrity.heading'))
            ->assertSee(__('study.progress.integrity.never'))
            ->assertDontSeeHtml('data-integrity-state');
    }

    public function test_the_panel_is_green_with_the_time_of_the_last_check(): void
    {
        $this->store(['at' => now()->subMinutes(5)->timestamp]);

        Livewire::test(ProgressPage::class)
            ->assertSeeHtml('data-integrity-state="ok"')
            ->assertSee('09:55')
            ->assertDontSee(__('study.progress.integrity.never'));
    }

    public function test_the_panel_lists_violations_with_rule_message_and_run_ids(): void
    {
        $this->store(['ok' => false, 'violations' => [['rule' => 'overrun', 'message' => '2 run(s) have more spoken turns than their turn budget', 'runs' => [4, 9]]]]);

        Livewire::test(ProgressPage::class)
            ->assertSeeHtml('data-integrity-state="violations"')
            ->assertSee('overrun')
            ->assertSee('2 run(s) have more spoken turns than their turn budget')
            ->assertSee('4, 9');
    }

    public function test_warnings_alone_show_amber_not_red(): void
    {
        $this->store(['warnings' => [['rule' => 'message_short', 'message' => '1 spoken message(s) empty', 'runs' => [3]]]]);

        Livewire::test(ProgressPage::class)
            ->assertSeeHtml('data-integrity-state="warnings"')
            ->assertSee('message_short');
    }

    public function test_the_status_text_has_a_blind_integrity_line(): void
    {
        $this->cell(spoken: 1);

        $never = app(StatusText::class)->summary(StudySnapshot::read());
        $this->assertStringContainsString(__('study.watch.status.integrity_never'), $never);

        $this->store(['ok' => false, 'violations' => [['rule' => 'overrun', 'message' => 'm', 'runs' => [1]]], 'warnings' => [['rule' => 'message_short', 'message' => 'm', 'runs' => [1]]]]);
        $text = app(StatusText::class)->summary(StudySnapshot::read());

        $this->assertStringContainsString('1 violation(s), 1 warning(s)', $text);
        $this->assertStringContainsString('overrun, message_short', $text);
        $this->assertStringNotContainsString('%', $text);
        $this->assertStringNotContainsStringIgnoringCase('share', $text);
    }

    public function test_the_alerts_are_crit_and_warn_and_name_the_runs(): void
    {
        $alerts = app(Alerts::class);
        $finding = [['rule' => 'duplicate_turn', 'message' => '1 duplicate pair', 'runs' => [7, 8]]];

        $crit = $alerts->integrity($finding);
        $warn = $alerts->integrityWarning($finding);

        $this->assertSame(['integrity', AlertLevel::Crit], [$crit->kind, $crit->level]);
        $this->assertSame(['integrity_warning', AlertLevel::Warn], [$warn->kind, $warn->level]);
        $this->assertStringContainsString('duplicate_turn: 1 duplicate pair (runs 7, 8)', $crit->body);
        $this->assertStringContainsString(__('study.watch.integrity.not_paused', ['rules' => 'duplicate_turn, overrun']), $crit->body);

        app(PauseFlag::class)->pause('integrity: duplicate_turn', 'integrity', PauseSource::Integrity);
        $this->assertStringContainsString(__('study.watch.integrity.paused'), $alerts->integrity($finding)->body);
    }

    public function test_a_pause_by_the_integrity_check_has_a_name(): void
    {
        app(PauseFlag::class)->pause('integrity: plan', 'integrity', PauseSource::Integrity);

        $state = app(PauseFlag::class)->state();

        $this->assertSame(PauseSource::Integrity, $state->source);
        $this->assertSame(__('study.watch.source.integrity'), app(StatusText::class)->source($state));
        $this->assertSame(AlertLevel::Crit, app(Alerts::class)->paused($state)->level);
        Livewire::test(ProgressPage::class)->assertSee('integrity: plan');
    }

    private function store(array $overrides): void
    {
        Cache::forever('study.verify.last', $overrides + ['at' => now()->timestamp, 'ok' => true, 'violations' => [], 'warnings' => []]);
    }
}
