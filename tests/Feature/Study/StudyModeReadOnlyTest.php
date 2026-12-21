<?php

namespace Tests\Feature\Study;

use App\Livewire\Experts\ExpertEditor;
use App\Livewire\Experts\ExpertList;
use App\Livewire\Projects\ControlChat;
use App\Livewire\Projects\CreateProject;
use App\Livewire\Projects\EditProject;
use App\Livewire\Projects\ProjectChat;
use App\Livewire\Projects\ProjectNavigation;
use App\Livewire\Projects\SelectContributors;
use App\Livewire\Settings\Attributes;
use App\Livewire\Settings\Tags;
use App\Models\Expert;
use App\Models\PersonaAttribute;
use App\Models\Project;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** STUDY_MODE on: every write control stays visible but disabled, and the server refuses as well. */
class StudyModeReadOnlyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($this->admin);
    }

    /** Matches a tag carrying $marker and a real disabled attribute (not Tailwind's disabled: classes). */
    private function disabledTag(string $marker): string
    {
        $m = preg_quote($marker, '/');
        $d = '\sdisabled(?:="[^"]*")?(?=[\s>\/])';

        return sprintf('/<[^>]*(?:\b%1$s\b[^>]*%2$s|%2$s[^>]*\b%1$s\b)[^>]*>/s', $m, $d);
    }

    /** The element carrying $marker is present and has the disabled attribute. */
    private function assertDisabled(string $html, string $marker): void
    {
        $this->assertMatchesRegularExpression(
            $this->disabledTag($marker),
            $html,
            "$marker is not rendered disabled",
        );
    }

    private function assertEnabled(string $html, string $marker): void
    {
        $this->assertStringContainsString($marker, $html, "$marker is not rendered");
        $this->assertDoesNotMatchRegularExpression(
            $this->disabledTag($marker),
            $html,
            "$marker is disabled outside study mode",
        );
    }

    public function test_new_project_link_is_disabled_in_the_sidebar(): void
    {
        config(['study.lock_ui' => true]);
        $this->assertDisabled($this->get(route('experts'))->getContent(), 'data-new-project');

        config(['study.lock_ui' => false]);
        $this->assertEnabled($this->get(route('experts'))->getContent(), 'data-new-project');
    }

    public function test_create_project_shows_a_disabled_form(): void
    {
        config(['study.lock_ui' => true]);
        $html = Livewire::test(CreateProject::class)->assertSee(__('projects.create.study_mode'))->html();

        $this->assertDisabled($html, 'data-create-submit');
        $this->assertMatchesRegularExpression('/<fieldset[^>]*\sdisabled/', $html);
        $this->assertStringContainsString('form.title', $html);

        config(['study.lock_ui' => false]);
        $this->assertEnabled(Livewire::test(CreateProject::class)->html(), 'data-create-submit');
    }

    public function test_owner_sees_a_read_only_edit_flyout_and_no_leave(): void
    {
        config(['study.lock_ui' => true]);
        $project = Project::factory()->create(['user_id' => $this->admin->id]);

        $chat = Livewire::test(ProjectChat::class, ['project' => $project]);
        $this->assertStringNotContainsString('data-leave-project', $chat->html());
        $this->assertStringContainsString('edit_project', $chat->html());

        $html = Livewire::test(EditProject::class, ['project' => $project])->html();
        $this->assertDisabled($html, 'data-save-project');
        $this->assertDisabled($html, 'data-delete-project');

        Livewire::test(EditProject::class, ['project' => $project])
            ->set('form.title', 'Neu')
            ->call('save')->assertForbidden();
        Livewire::test(EditProject::class, ['project' => $project])->call('confirmDelete')->assertForbidden();
        $this->assertNotSame('Neu', $project->fresh()->title);

        config(['study.lock_ui' => false]);
        $html = Livewire::test(EditProject::class, ['project' => $project])->html();
        $this->assertEnabled($html, 'data-save-project');
    }

    public function test_a_contributor_sees_a_disabled_leave_and_the_policy_refuses(): void
    {
        $owner = User::factory()->create();
        $project = Project::factory()->create(['user_id' => $owner->id]);
        $project->addContributingUser($this->admin);

        config(['study.lock_ui' => true]);
        $this->assertDisabled(Livewire::test(ProjectChat::class, ['project' => $project])->html(), 'data-leave-project');
        Livewire::test(ProjectChat::class, ['project' => $project])->call('confirmLeave')->assertForbidden();

        config(['study.lock_ui' => false]);
        $this->assertEnabled(Livewire::test(ProjectChat::class, ['project' => $project])->html(), 'data-leave-project');
    }

    public function test_sidebar_project_menu_items_are_disabled(): void
    {
        $project = Project::factory()->create(['user_id' => $this->admin->id]);
        $project->addContributingUser($this->admin);

        config(['study.lock_ui' => true]);
        $html = Livewire::test(ProjectNavigation::class)->html();
        $this->assertDisabled($html, 'data-rename-project');
        $this->assertDisabled($html, 'data-delete-project');

        config(['study.lock_ui' => false]);
        $this->assertEnabled(Livewire::test(ProjectNavigation::class)->html(), 'data-rename-project');
    }

    public function test_invite_users_tab_is_visible_but_disabled_for_the_owner(): void
    {
        $project = Project::factory()->create(['user_id' => $this->admin->id]);
        $other = User::factory()->create();

        config(['study.lock_ui' => true]);
        $component = Livewire::test(SelectContributors::class, ['project' => $project]);
        $this->assertDisabled($component->html(), 'data-users-tab');
        $component->call('addUser', $other->id)->assertForbidden();

        config(['study.lock_ui' => false]);
        $this->assertEnabled(Livewire::test(SelectContributors::class, ['project' => $project])->html(), 'data-users-tab');
    }

    public function test_expert_controls_are_disabled_for_an_admin(): void
    {
        $expert = Expert::factory()->create();

        config(['study.lock_ui' => true]);
        $this->assertDisabled(Livewire::test(ExpertList::class)->html(), 'data-create-expert');

        $html = Livewire::test(ExpertEditor::class)->call('edit', $expert->id)->html();
        $this->assertDisabled($html, 'data-save-expert');
        $this->assertDisabled($html, 'data-avatar-upload');
        $this->assertDisabled($html, 'data-delete-expert');
        Livewire::test(ExpertEditor::class)->call('edit')->assertForbidden();

        config(['study.lock_ui' => false]);
        $this->assertEnabled(Livewire::test(ExpertList::class)->html(), 'data-create-expert');
    }

    public function test_attribute_settings_stay_visible_but_disabled(): void
    {
        PersonaAttribute::create(['name' => 'Origin', 'self_template' => 'I am from :value.', 'roster_template' => 'from :value']);

        config(['study.lock_ui' => true]);
        $html = Livewire::test(Attributes::class)->html();
        $this->assertDisabled($html, 'data-add-attribute');
        $this->assertDisabled($html, 'data-attribute-menu');
        Livewire::test(Attributes::class)->call('edit')->assertForbidden();

        config(['study.lock_ui' => false]);
        $this->assertEnabled(Livewire::test(Attributes::class)->html(), 'data-add-attribute');
    }

    public function test_tag_settings_refuse_every_write_and_disable_controls(): void
    {
        $category = TagCategory::create(['scope' => TagScope::Persona, 'name' => 'Team']);
        $value = $category->values()->create(['name' => 'A']);

        config(['study.lock_ui' => true]);
        $html = Livewire::test(Tags::class)->html();
        $this->assertDisabled($html, 'data-row-menu');
        $this->assertDisabled($html, 'data-add-button');

        Livewire::test(Tags::class)->set('newCategoryName', 'Neu')->call('createCategory')->assertForbidden();
        Livewire::test(Tags::class)->call('createValue', $category->id)->assertForbidden();
        Livewire::test(Tags::class)->call('startRenamingCategory', $category->id)->assertForbidden();
        Livewire::test(Tags::class)->call('startRenamingValue', $value->id)->assertForbidden();
        Livewire::test(Tags::class)->call('saveCategoryName')->assertForbidden();
        Livewire::test(Tags::class)->call('saveValueName')->assertForbidden();
        Livewire::test(Tags::class)->call('confirmDeleteCategory', $category->id)->assertForbidden();
        Livewire::test(Tags::class)->call('deleteCategory', $category->id)->assertForbidden();
        Livewire::test(Tags::class)->call('confirmDeleteValue', $value->id)->assertForbidden();
        Livewire::test(Tags::class)->call('deleteValue', $value->id)->assertForbidden();
        Livewire::test(Tags::class)->call('sortCategory', $category->id, 0)->assertForbidden();
        Livewire::test(Tags::class)->call('sortValue', $value->id, 0)->assertForbidden();
        Livewire::test(Tags::class)->call('moveCategory', $category->id, 1)->assertForbidden();
        Livewire::test(Tags::class)->call('moveValue', $value->id, 1)->assertForbidden();

        $this->assertSame(1, TagCategory::count());
        $this->assertSame(1, $category->values()->count());

        config(['study.lock_ui' => false]);
        $this->assertEnabled(Livewire::test(Tags::class)->html(), 'data-add-button');
    }

    public function test_stop_is_disabled_and_refused(): void
    {
        $project = Project::factory()->create(['user_id' => $this->admin->id]);

        config(['study.lock_ui' => true]);
        Livewire::test(ControlChat::class, ['project' => $project])
            ->assertViewHas('disableStop', true)
            ->call('stopGenerate')
            ->assertNoRedirect();

        config(['study.lock_ui' => false]);
        Livewire::test(ControlChat::class, ['project' => $project])->assertViewHas('disableStop', false);
    }
}
