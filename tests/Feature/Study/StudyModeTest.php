<?php

namespace Tests\Feature\Study;

use App\Jobs\MessageGenerator;
use App\Livewire\Experts\ExpertEditor;
use App\Livewire\Projects\ControlChat;
use App\Livewire\Projects\CreateProject;
use App\Livewire\Settings\Transfer;
use App\Models\Expert;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Tests\TestCase;

/** STUDY_MODULE on: only study:* and the queue write projects, personas and messages. */
class StudyModeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['study.lock_ui' => true]);
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($this->admin);
    }

    public function test_no_discussion_starts_from_the_browser(): void
    {
        Bus::fake([MessageGenerator::class]);
        $project = Project::factory()->create(['user_id' => $this->admin->id]);

        Livewire::test(ControlChat::class, ['project' => $project])
            ->assertViewHas('disableGenerate', true)
            ->call('startGenerate');

        Bus::assertNotDispatched(MessageGenerator::class);
    }

    public function test_the_owner_can_neither_create_change_nor_delete_a_project(): void
    {
        $project = Project::factory()->create(['user_id' => $this->admin->id]);

        $this->assertFalse($this->admin->can('create', Project::class));
        foreach (['update', 'delete', 'manageContributors'] as $ability) {
            $this->assertFalse($this->admin->can($ability, $project), $ability);
        }
        $this->assertTrue($this->admin->can('view', $project));

        Livewire::test(CreateProject::class)
            ->assertSee(__('projects.create.study_mode'))
            ->set('form.title', 'KI an Schulen')
            ->set('form.description', 'Sollen Schulen KI-Werkzeuge erlauben?')
            ->call('save')
            ->assertForbidden();
        $this->assertSame(1, Project::count());
    }

    public function test_an_admin_can_neither_create_change_nor_delete_a_persona(): void
    {
        $expert = Expert::factory()->create(['name' => 'Ada']);

        foreach (['update', 'delete', 'updateTags'] as $ability) {
            $this->assertFalse($this->admin->can($ability, $expert), $ability);
        }

        Livewire::test(ExpertEditor::class)->call('edit')->assertForbidden();
        Livewire::test(ExpertEditor::class)
            ->call('edit', $expert->id)
            ->set('name', 'Neu')
            ->call('save')
            ->assertForbidden();
        $this->assertSame('Ada', $expert->fresh()->name);
    }

    public function test_the_import_is_refused(): void
    {
        Livewire::test(Transfer::class)
            ->set('bundle', UploadedFile::fake()->createWithContent('x.zip', 'nope'))
            ->assertSet('stage', 'upload')
            ->assertHasErrors('bundle')
            ->assertSee(__('transfer.import.study_mode'));
    }

    public function test_the_sidebar_shows_the_badge_and_hides_new_project(): void
    {
        $this->get(route('experts'))
            ->assertOk()
            ->assertSee(__('navigation.study_mode'))
            ->assertDontSee(route('project.new'));
    }

    public function test_without_the_lock_the_browser_writes_as_before(): void
    {
        config(['study.lock_ui' => false]);

        $this->assertTrue($this->admin->can('create', Project::class));
        $this->assertTrue($this->admin->can('create', Expert::class));
        $this->get(route('experts'))->assertDontSee(__('navigation.study_mode'));
    }
}
