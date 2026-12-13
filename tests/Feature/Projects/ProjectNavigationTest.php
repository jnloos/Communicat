<?php

namespace Tests\Feature\Projects;

use App\Livewire\Projects\ProjectDialogs;
use App\Livewire\Projects\ProjectGroupDialogs;
use App\Livewire\Projects\ProjectNavigation;
use App\Models\Project;
use App\Models\ProjectGroup;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Livewire\Livewire;
use Tests\TestCase;

class ProjectNavigationTest extends TestCase
{
    use RefreshDatabase;

    private function projectOwnedBy(User $user, string $title = 'Projekt'): Project
    {
        $project = Project::factory()->create(['user_id' => $user->id, 'title' => $title]);
        $project->addContributingUser($user);

        return $project;
    }

    private function groupFor(User $user, string $name): ProjectGroup
    {
        return $user->projectGroups()->create(['name' => $name, 'position' => 0]);
    }

    /** The view is handed groups and their projects; this is what the sidebar renders once the drawer is unfolded. */
    private function projectsInGroup(mixed $component, ProjectGroup $group): Collection
    {
        $grouped = $component->viewData('grouped');

        if (array_key_exists($group->id, $grouped) && $grouped[$group->id] === null) {
            $component->call('expandGroup', $group->id);
        }

        return isset($component->viewData('grouped')[$group->id]) ? $component->viewData('grouped')[$group->id]->getCollection() : new Collection;
    }

    public function test_a_project_moves_into_a_group_and_shows_up_under_it(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $project = $this->projectOwnedBy($user);
        $group = $this->groupFor($user, 'Pilotläufe');

        $component = Livewire::test(ProjectNavigation::class)
            ->call('toggleGroup', $project->id, $group->id);

        $this->assertSame([$project->id], $this->projectsInGroup($component, $group)->pluck('id')->all());
        $this->assertSame([], $component->viewData('ungrouped')->pluck('id')->all());
    }

    public function test_ticking_the_same_group_again_takes_the_project_out(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $project = $this->projectOwnedBy($user);
        $group = $this->groupFor($user, 'Pilotläufe');

        $component = Livewire::test(ProjectNavigation::class)
            ->call('toggleGroup', $project->id, $group->id)
            ->call('toggleGroup', $project->id, $group->id);

        $this->assertSame([], $this->projectsInGroup($component, $group)->pluck('id')->all());
        $this->assertSame([$project->id], $component->viewData('ungrouped')->pluck('id')->all());
    }

    /**
     * The core requirement: the grouping hangs on the contributor's own pivot
     * row, so a shared project can sit in a different drawer for every person
     * who reads it.
     */
    public function test_a_shared_project_sits_in_each_users_own_group(): void
    {
        $owner = User::factory()->create();
        $reader = User::factory()->create();

        $project = $this->projectOwnedBy($owner);
        $project->addContributingUser($reader);

        $ownerGroup = $this->groupFor($owner, 'Meine Studie');
        $readerGroup = $this->groupFor($reader, 'Geteiltes');

        $this->actingAs($owner);
        $ownerView = Livewire::test(ProjectNavigation::class)
            ->call('toggleGroup', $project->id, $ownerGroup->id);

        $this->actingAs($reader);
        $readerView = Livewire::test(ProjectNavigation::class)
            ->call('toggleGroup', $project->id, $readerGroup->id);

        $this->assertSame([$project->id], $this->projectsInGroup($ownerView, $ownerGroup)->pluck('id')->all());
        $this->assertSame([$project->id], $this->projectsInGroup($readerView, $readerGroup)->pluck('id')->all());

        // And neither filing overwrote the other.
        $this->actingAs($owner);
        $ownerAgain = Livewire::test(ProjectNavigation::class);
        $this->assertSame([$project->id], $this->projectsInGroup($ownerAgain, $ownerGroup)->pluck('id')->all());
    }

    public function test_a_project_cannot_be_filed_into_a_foreign_group(): void
    {
        $user = User::factory()->create();
        $stranger = User::factory()->create();
        $this->actingAs($user);

        $project = $this->projectOwnedBy($user);
        $foreign = $this->groupFor($stranger, 'Fremde Gruppe');

        Livewire::test(ProjectNavigation::class)
            ->call('toggleGroup', $project->id, $foreign->id)
            ->assertStatus(404);

        $this->assertDatabaseHas('project_contributors', [
            'project_id' => $project->id,
            'contributor_id' => $user->id,
            'project_group_id' => null,
        ]);
    }

    public function test_a_contributor_who_is_not_the_owner_can_neither_rename_nor_delete(): void
    {
        $owner = User::factory()->create();
        $reader = User::factory()->create();

        $project = $this->projectOwnedBy($owner, 'Originaltitel');
        $project->addContributingUser($reader);

        $this->actingAs($reader);

        Livewire::test(ProjectDialogs::class)
            ->call('startRenamingProject', $project->id)
            ->assertForbidden();

        Livewire::test(ProjectDialogs::class)
            ->call('deleteProject', $project->id)
            ->assertForbidden();

        // Even with the id already sitting in the component's state — put there
        // while the owner was signed in — the save authorizes again.
        $this->actingAs($owner);
        $component = Livewire::test(ProjectDialogs::class)->call('startRenamingProject', $project->id);

        $this->actingAs($reader);
        $component->set('form.title', 'Gekapert')->call('saveProjectTitle')->assertForbidden();

        $this->assertDatabaseHas('projects', ['id' => $project->id, 'title' => 'Originaltitel']);
    }

    public function test_deleting_a_group_leaves_its_projects_standing(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $project = $this->projectOwnedBy($user);
        $group = $this->groupFor($user, 'Pilotläufe');

        Livewire::test(ProjectNavigation::class)->call('toggleGroup', $project->id, $group->id);

        Livewire::test(ProjectGroupDialogs::class)
            ->call('deleteGroup', $group->id)
            ->assertDispatched(ProjectNavigation::LIST_CHANGED);

        $this->assertDatabaseMissing('project_groups', ['id' => $group->id]);
        $this->assertDatabaseHas('projects', ['id' => $project->id]);
        $this->assertSame([$project->id], Livewire::test(ProjectNavigation::class)->viewData('ungrouped')->pluck('id')->all());
    }

    public function test_an_empty_group_stays_visible(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $group = $this->groupFor($user, 'Noch leer');

        $component = Livewire::test(ProjectNavigation::class)
            ->assertSee('Noch leer')
            ->assertSee(__('groups.empty'));

        $this->assertSame([$group->id], $component->viewData('groups')->pluck('id')->all());
        $this->assertSame([], $this->projectsInGroup($component, $group)->all());
    }

    public function test_the_project_list_dims_while_a_filter_change_is_in_flight(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ProjectNavigation::class)
            ->assertSeeHtml('wire:loading.delay.class="opacity-60"')
            ->assertSeeHtml('wire:target="tagFilter,tagFilterMode,clearTagFilter"');
    }

    /**
     * The groups are listed once, in the filing dialog, not in every row's menu:
     * the study's 64 cell groups in 640 rows would be 40,000 menu entries.
     */
    public function test_the_filing_dialog_lists_every_group_once_and_ticks_the_current_one(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $project = $this->projectOwnedBy($user);
        $other = $this->projectOwnedBy($user, 'Zweites');
        $pilot = $this->groupFor($user, 'Pilot');
        $this->groupFor($user, 'Haupt');
        $project->fileInGroupFor($user, $pilot->id);

        $component = Livewire::test(ProjectNavigation::class)
            ->assertDontSeeHtml('wire:key="file-')
            ->call('startFiling', $other->id);

        $this->assertSame(2, substr_count($component->html(), 'wire:key="file-'.$other->id.'-'));
        $this->assertNull($component->viewData('filingGroupId'));

        $component->call('startFiling', $project->id);
        $this->assertSame($pilot->id, $component->viewData('filingGroupId'));
    }

    /** A folded drawer is not read until it unfolds; an empty one is, so it can say so. */
    public function test_a_folded_drawer_is_read_only_once_it_unfolds(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $project = $this->projectOwnedBy($user, 'Eingeklappt');
        $group = $this->groupFor($user, 'Zelle');
        $empty = $this->groupFor($user, 'Leer');
        $project->fileInGroupFor($user, $group->id);

        $component = Livewire::test(ProjectNavigation::class)
            ->assertDontSee('Eingeklappt')
            ->assertSee(__('groups.loading'));

        $this->assertNull($component->viewData('grouped')[$group->id]);
        $this->assertNotNull($component->viewData('grouped')[$empty->id]);

        $component->call('expandGroup', $group->id)->assertSee('Eingeklappt');
    }

    public function test_a_new_group_is_created_and_the_project_moved_in_one_go(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $project = $this->projectOwnedBy($user);

        Livewire::test(ProjectGroupDialogs::class)
            ->call('startNewGroup', $project->id)
            ->set('form.name', 'Statuseffekt')
            ->call('createGroup')
            ->assertDispatched(ProjectNavigation::LIST_CHANGED);

        $group = $user->projectGroups()->firstOrFail();
        $this->assertSame('Statuseffekt', $group->name);
        $this->assertSame([$project->id], $this->projectsInGroup(Livewire::test(ProjectNavigation::class), $group)->pluck('id')->all());
    }

    public function test_two_groups_of_one_user_cannot_share_a_name(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $project = $this->projectOwnedBy($user);
        $this->groupFor($user, 'Statuseffekt');

        Livewire::test(ProjectGroupDialogs::class)
            ->call('startNewGroup', $project->id)
            ->set('form.name', 'Statuseffekt')
            ->call('createGroup')
            ->assertHasErrors('form.name');

        $this->assertSame(1, $user->projectGroups()->count());
    }

    /** The same name under two people is no clash — groups are private. */
    public function test_two_users_may_each_have_a_group_of_the_same_name(): void
    {
        $user = User::factory()->create();
        $stranger = User::factory()->create();
        $this->groupFor($stranger, 'Statuseffekt');

        $this->actingAs($user);
        $project = $this->projectOwnedBy($user);

        Livewire::test(ProjectGroupDialogs::class)
            ->call('startNewGroup', $project->id)
            ->set('form.name', 'Statuseffekt')
            ->call('createGroup')
            ->assertHasNoErrors();

        $this->assertSame(1, $user->projectGroups()->count());
    }

    public function test_a_group_is_renamed_and_keeps_its_projects(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $project = $this->projectOwnedBy($user);
        $group = $this->groupFor($user, 'Alt');
        $project->fileInGroupFor($user, $group->id);

        Livewire::test(ProjectGroupDialogs::class)
            ->call('startRenamingGroup', $group->id)
            ->assertSet('form.name', 'Alt')
            ->set('form.name', 'Neu')
            ->call('saveGroupName')
            ->assertHasNoErrors()
            ->assertDispatched(ProjectNavigation::LIST_CHANGED);

        $this->assertSame('Neu', $group->fresh()->name);
        $this->assertSame([$project->id], $this->projectsInGroup(Livewire::test(ProjectNavigation::class), $group)->pluck('id')->all());
    }

    /** The unique rule must ignore the group being renamed, or saving its own name would fail. */
    public function test_renaming_a_group_to_its_own_name_is_no_clash(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $group = $this->groupFor($user, 'Pilotläufe');

        Livewire::test(ProjectGroupDialogs::class)
            ->call('startRenamingGroup', $group->id)
            ->call('saveGroupName')
            ->assertHasNoErrors();

        $this->assertSame('Pilotläufe', $group->fresh()->name);
    }

    public function test_a_group_cannot_be_renamed_onto_another_of_the_same_users_groups(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $group = $this->groupFor($user, 'Pilotläufe');
        $this->groupFor($user, 'Hauptlauf');

        Livewire::test(ProjectGroupDialogs::class)
            ->call('startRenamingGroup', $group->id)
            ->set('form.name', 'Hauptlauf')
            ->call('saveGroupName')
            ->assertHasErrors('form.name');

        $this->assertSame('Pilotläufe', $group->fresh()->name);
    }

    public function test_a_foreign_group_cannot_be_renamed_or_deleted(): void
    {
        $user = User::factory()->create();
        $stranger = User::factory()->create();
        $this->actingAs($user);

        $foreign = $this->groupFor($stranger, 'Fremde Gruppe');

        Livewire::test(ProjectGroupDialogs::class)
            ->call('startRenamingGroup', $foreign->id)
            ->assertStatus(404);

        Livewire::test(ProjectGroupDialogs::class)
            ->call('deleteGroup', $foreign->id)
            ->assertStatus(404);

        $this->assertDatabaseHas('project_groups', ['id' => $foreign->id, 'name' => 'Fremde Gruppe']);
    }

    public function test_the_owner_renames_and_deletes_the_project(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $project = $this->projectOwnedBy($user, 'Alt');

        Livewire::test(ProjectDialogs::class)
            ->call('startRenamingProject', $project->id)
            ->set('form.title', 'Neu')
            ->call('saveProjectTitle');

        $this->assertDatabaseHas('projects', ['id' => $project->id, 'title' => 'Neu']);

        Livewire::test(ProjectDialogs::class, ['currentProjectId' => $project->id])
            ->call('deleteProject', $project->id)
            ->assertRedirect(route('dashboard'));

        $this->assertDatabaseMissing('projects', ['id' => $project->id]);
    }

    /**
     * Both deletions go through the shared confirm dialog (NeedsConfirmation ->
     * open-confirm -> x-confirm-modal), the same one the rest of the app uses.
     * Deleting a run takes its measurements with it, so the menu entry must ask
     * rather than act -- and asking has to be wired up, not merely intended.
     */
    public function test_deleting_a_project_asks_through_the_shared_confirm_dialog(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $project = $this->projectOwnedBy($user);

        $component = Livewire::test(ProjectDialogs::class, ['currentProjectId' => $project->id])
            ->call('confirmDeleteProject', $project->id)
            ->assertDispatched('open-confirm');

        // Nothing is gone until the dialog answers back.
        $this->assertDatabaseHas('projects', ['id' => $project->id]);

        $component->call('executeConfirmed');

        $this->assertDatabaseMissing('projects', ['id' => $project->id]);
    }

    public function test_deleting_a_group_asks_through_the_shared_confirm_dialog(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $group = $this->groupFor($user, 'Pilot');

        $component = Livewire::test(ProjectGroupDialogs::class)
            ->call('confirmDeleteGroup', $group->id)
            ->assertDispatched('open-confirm');

        $this->assertDatabaseHas('project_groups', ['id' => $group->id]);

        $component->call('executeConfirmed');

        $this->assertDatabaseMissing('project_groups', ['id' => $group->id]);
    }

    /** Deleting a project one is not looking at must not throw the user out of the one they are. */
    public function test_deleting_another_project_does_not_redirect(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $open = $this->projectOwnedBy($user, 'Offen');
        $other = $this->projectOwnedBy($user, 'Anderes');

        Livewire::test(ProjectDialogs::class, ['currentProjectId' => $open->id])
            ->call('deleteProject', $other->id)
            ->assertNoRedirect();

        $this->assertDatabaseMissing('projects', ['id' => $other->id]);
        $this->assertDatabaseHas('projects', ['id' => $open->id]);
    }

    public function test_a_project_the_user_has_no_part_in_is_invisible_to_the_navigation(): void
    {
        $user = User::factory()->create();
        $stranger = User::factory()->create();
        $this->actingAs($user);

        $foreign = $this->projectOwnedBy($stranger, 'Fremd');
        $group = $this->groupFor($user, 'Meine');

        Livewire::test(ProjectNavigation::class)
            ->call('toggleGroup', $foreign->id, $group->id)
            ->assertForbidden();
    }

    /**
     * The menus sit in the list and reach the dialogs by event; the event's
     * parameters must be bound and authorized like a wire:click's.
     */
    public function test_the_menus_reach_the_dialogs_by_event_with_the_same_checks(): void
    {
        $user = User::factory()->create();
        $stranger = User::factory()->create();
        $this->actingAs($user);

        $group = $this->groupFor($user, 'Alt');
        $foreign = $this->groupFor($stranger, 'Fremd');

        Livewire::test(ProjectGroupDialogs::class)
            ->dispatch('rename-group', group: $group->id)
            ->assertSet('form.name', 'Alt');

        Livewire::test(ProjectGroupDialogs::class)
            ->dispatch('delete-group', group: $foreign->id)
            ->assertStatus(404);

        $this->assertSame(1, substr_count(
            Livewire::test(ProjectNavigation::class)->html(),
            "\$dispatchTo('projects.project-group-dialogs', 'rename-group', { group: {$group->id} })",
        ));
    }

    /** Deleting a project one is not looking at leaves the page, so the list has to drop it itself. */
    public function test_deleting_another_project_refreshes_the_list(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $open = $this->projectOwnedBy($user, 'Offen');
        $other = $this->projectOwnedBy($user, 'Anderes');

        Livewire::test(ProjectDialogs::class, ['currentProjectId' => $open->id])
            ->call('deleteProject', $other->id)
            ->assertDispatched(ProjectNavigation::LIST_CHANGED);

        Livewire::test(ProjectNavigation::class)->dispatch(ProjectNavigation::LIST_CHANGED)->assertOk();
    }

    public function test_the_sidebar_renders_the_navigation(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $project = $this->projectOwnedBy($user, 'Sichtbares Projekt');
        $group = $this->groupFor($user, 'Pilotläufe');

        Livewire::test(ProjectNavigation::class)
            ->call('toggleGroup', $project->id, $group->id)
            ->assertSee('Pilotläufe')
            ->assertSee('Sichtbares Projekt');
    }

    /**
     * A group starts folded, so a sidebar full of pilot cells stays a list of
     * drawers. The one exception is the group holding the open project: folding
     * that would hide the very row that says where the user is.
     */
    public function test_groups_start_folded_except_the_one_holding_the_open_project(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $open = $this->projectOwnedBy($user, 'Offen');
        $other = $this->projectOwnedBy($user, 'Anderes');
        $current = $this->groupFor($user, 'Aktuell');
        $folded = $this->groupFor($user, 'Zugeklappt');
        $open->fileInGroupFor($user, $current->id);
        $other->fileInGroupFor($user, $folded->id);

        $html = Livewire::test(ProjectNavigation::class, ['currentProjectId' => $open->id])->html();

        $this->assertSame([true, false], [
            $this->groupIsExpanded($html, $current),
            $this->groupIsExpanded($html, $folded),
        ]);
    }

    /**
     * Flux marks an expanded group with a bare `open` on its ui-disclosure. The
     * tag is cut at Flux's own data attribute, not at the first ">": the class
     * list carries "[&>button]".
     */
    private function groupIsExpanded(string $html, ProjectGroup $group): bool
    {
        preg_match('/wire:key="nav-group-'.$group->id.'(?:-[a-z]+)?".*?(<ui-disclosure.*?data-flux-sidebar-group>)/s', $html, $match);

        return preg_match('/\sopen\s/', $match[1]) === 1;
    }

    /** The component replaced a block in the layout, so the real page has to render it. */
    public function test_the_project_page_renders_the_grouped_sidebar(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $project = $this->projectOwnedBy($user, 'Sichtbares Projekt');
        $group = $this->groupFor($user, 'Pilotläufe');
        $project->fileInGroupFor($user, $group->id);

        $this->get(route('project.show', $project))
            ->assertOk()
            ->assertSee('Pilotläufe')
            ->assertSee('Sichtbares Projekt');
    }

    public function test_the_tag_filter_hides_projects_and_drawers_without_a_match(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);

        $tagged = $this->projectOwnedBy($user, 'Mit Status');
        $tagged->setTag($condition, $status);
        $untagged = $this->projectOwnedBy($user, 'Ohne');
        $full = $this->groupFor($user, 'Voll');
        $empty = $this->groupFor($user, 'Leer');
        $tagged->fileInGroupFor($user, $full->id);

        $unfiltered = Livewire::test(ProjectNavigation::class);
        $this->assertSame([$full->id, $empty->id], $unfiltered->viewData('groups')->pluck('id')->sort()->values()->all());
        $this->assertSame([$untagged->id], $unfiltered->viewData('ungrouped')->pluck('id')->all());

        $filtered = Livewire::test(ProjectNavigation::class)->set('tagFilter', [(string) $status->id]);
        $this->assertSame([$full->id], $filtered->viewData('groups')->pluck('id')->all());
        $this->assertSame([$tagged->id], $this->projectsInGroup($filtered, $full)->pluck('id')->all());
        $this->assertSame([], $filtered->viewData('ungrouped')->pluck('id')->all());
        $this->assertSame(1, $filtered->viewData('activeFilterCount'));
    }

    public function test_merge_takes_any_value_and_cut_every_picked_category(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);
        $control = $condition->values()->create(['name' => 'no-status']);
        $topic = TagCategory::create(['scope' => TagScope::Project, 'name' => 'thema']);
        $school = $topic->values()->create(['name' => 'Schule']);

        $a = $this->projectOwnedBy($user, 'A');
        $a->setTag($condition, $status);
        $a->setTag($topic, $school);
        $b = $this->projectOwnedBy($user, 'B');
        $b->setTag($condition, $control);

        $across = [(string) $status->id, (string) $school->id];
        $sameCategory = [(string) $status->id, (string) $control->id];

        $merge = Livewire::test(ProjectNavigation::class)->set('tagFilterMode', 'merge');
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $merge->set('tagFilter', $sameCategory)->viewData('ungrouped')->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $merge->set('tagFilter', [(string) $control->id, (string) $school->id])->viewData('ungrouped')->pluck('id')->all());

        // Cut is faceted: OR within a category, AND across categories.
        $cut = Livewire::test(ProjectNavigation::class)->set('tagFilterMode', 'cut');
        $this->assertSame([$a->id], $cut->set('tagFilter', $across)->viewData('ungrouped')->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $cut->set('tagFilter', $sameCategory)->viewData('ungrouped')->pluck('id')->all());
        $this->assertSame([], $cut->set('tagFilter', [(string) $control->id, (string) $school->id])->viewData('ungrouped')->pluck('id')->all());
    }

    public function test_the_filter_mode_defaults_to_cut_and_falls_back_to_it_when_forged(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ProjectNavigation::class)
            ->assertSet('tagFilterMode', 'cut')
            ->set('tagFilterMode', 'xor')
            ->assertSet('tagFilterMode', 'cut')
            ->assertViewHas('tagFilterMode', 'cut');
    }

    public function test_the_menu_offers_every_value_under_its_category_bound_to_the_filter(): void
    {
        $this->actingAs(User::factory()->create());
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);
        $other = TagCategory::create(['scope' => TagScope::Project, 'name' => 'title holder']);
        $true = $other->values()->create(['name' => 'true']);

        Livewire::test(ProjectNavigation::class)
            ->assertSeeHtml('wire:model.live="tagFilter"')
            ->assertSeeInOrder([$condition->label(), $status->name, $other->label(), $true->name]);
    }

    public function test_ticking_values_sets_the_filter_and_the_mode_switch_sets_the_mode(): void
    {
        $this->actingAs(User::factory()->create());
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);

        Livewire::test(ProjectNavigation::class)
            ->set('tagFilter', [(string) $status->id])
            ->assertSet('tagFilter', [(string) $status->id])
            ->set('tagFilterMode', 'merge')
            ->assertSet('tagFilterMode', 'merge');
    }

    public function test_clearing_empties_the_values_but_keeps_the_mode(): void
    {
        $this->actingAs(User::factory()->create());
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);

        Livewire::test(ProjectNavigation::class)
            ->set('tagFilterMode', 'merge')
            ->set('tagFilter', [(string) $status->id])
            ->call('clearTagFilter')
            ->assertSet('tagFilter', [])
            ->assertSet('tagFilterMode', 'merge')
            ->assertViewHas('activeFilterCount', 0);
    }

    public function test_the_popover_counts_matching_projects_out_of_all_of_the_users(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);
        $this->projectOwnedBy($user, 'Mit Status')->setTag($condition, $status);
        $open = $this->projectOwnedBy($user, 'Offen');
        $this->projectOwnedBy($user, 'Anderes');
        Project::factory()->create();

        $unfiltered = Livewire::test(ProjectNavigation::class, ['currentProjectId' => $open->id]);
        $this->assertSame(3, $unfiltered->viewData('matchCount'));

        // The open project stays in the list, dimmed, but it is no match.
        $filtered = $unfiltered->set('tagFilter', [(string) $status->id]);
        $this->assertSame(1, $filtered->viewData('matchCount'));
    }

    public function test_merge_counts_every_project_with_any_value_but_not_the_dimmed_open_one(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);
        $control = $condition->values()->create(['name' => 'no-status']);
        $a = $this->projectOwnedBy($user, 'A');
        $a->setTag($condition, $status);
        $b = $this->projectOwnedBy($user, 'B');
        $b->setTag($condition, $control);
        $open = $this->projectOwnedBy($user, 'Offen');
        $this->projectOwnedBy($user, 'Anderes');
        $this->projectOwnedBy($user, 'Drittes');

        $component = Livewire::test(ProjectNavigation::class, ['currentProjectId' => $open->id])
            ->set('tagFilterMode', 'merge')
            ->set('tagFilter', [(string) $status->id, (string) $control->id]);

        $this->assertSame(2, $component->viewData('matchCount'));
        $this->assertSame($open->id, $component->viewData('outsideFilterProjectId'));
        $this->assertEqualsCanonicalizing([$a->id, $b->id, $open->id], $component->viewData('ungrouped')->pluck('id')->all());
    }

    public function test_an_active_filter_unfolds_every_remaining_group(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);
        $first = $this->groupFor($user, 'Eins');
        $second = $this->groupFor($user, 'Zwei');
        foreach ([$first, $second] as $group) {
            $project = $this->projectOwnedBy($user, $group->name);
            $project->setTag($condition, $status);
            $project->fileInGroupFor($user, $group->id);
        }

        $component = Livewire::test(ProjectNavigation::class);
        $this->assertSame([false, false], [$this->groupIsExpanded($component->html(), $first), $this->groupIsExpanded($component->html(), $second)]);

        $html = $component->set('tagFilter', [(string) $status->id])->html();
        $this->assertSame([true, true], [$this->groupIsExpanded($html, $first), $this->groupIsExpanded($html, $second)]);
    }

    public function test_an_active_filter_turns_the_funnel_accent_and_shows_no_summary_line(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);
        $control = $condition->values()->create(['name' => 'no-status']);
        $this->projectOwnedBy($user, 'A')->setTag($condition, $status);
        $this->projectOwnedBy($user, 'B')->setTag($condition, $control);
        $this->projectOwnedBy($user, 'C');

        $component = Livewire::test(ProjectNavigation::class)
            ->assertDontSeeHtml('data-filter-active');

        $component->set('tagFilter', [(string) $status->id, (string) $control->id])
            ->assertSeeHtml('data-filter-active="true"')
            ->assertDontSee('2 of 3')
            ->assertDontSee('Status condition: status, Status condition: no-status')
            ->assertDontSeeHtml('$refs.tagFilterTrigger');

        $component->call('clearTagFilter')->assertDontSeeHtml('data-filter-active');
    }

    public function test_cut_with_two_values_of_one_category_finds_projects_with_either(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);
        $control = $condition->values()->create(['name' => 'no-status']);
        $tagged = $this->projectOwnedBy($user);
        $tagged->setTag($condition, $status);

        $component = Livewire::test(ProjectNavigation::class)
            ->set('tagFilter', [(string) $status->id, (string) $control->id])
            ->assertSet('tagFilterMode', 'cut')
            ->assertDontSee(__('tags.filter.no_matches'));

        $this->assertSame([$tagged->id], $component->viewData('ungrouped')->pluck('id')->all());
    }

    public function test_no_match_is_reported_even_while_the_open_project_stays_dimmed(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);
        $open = $this->projectOwnedBy($user, 'Offen');

        $component = Livewire::test(ProjectNavigation::class, ['currentProjectId' => $open->id])
            ->set('tagFilter', [(string) $status->id]);

        $this->assertSame([$open->id], $component->viewData('ungrouped')->pluck('id')->all());
        $component->assertSee(__('tags.filter.no_matches'));
    }

    public function test_the_funnel_names_how_many_values_are_active(): void
    {
        $this->actingAs(User::factory()->create());
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);
        $control = $condition->values()->create(['name' => 'no-status']);

        Livewire::test(ProjectNavigation::class)
            ->assertDontSee('Filter projects (')
            ->set('tagFilter', [(string) $status->id, (string) $control->id])
            ->assertSee('Filter projects (2 active)');
    }

    public function test_the_projects_label_shows_without_categories_and_skips_the_count(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ProjectNavigation::class)
            ->assertSee(__('tags.filter.label'))
            ->assertViewHas('matchCount', null);
    }

    public function test_the_tag_filter_and_its_mode_survive_the_next_page(): void
    {
        $this->actingAs(User::factory()->create());
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);

        Livewire::test(ProjectNavigation::class)
            ->set('tagFilterMode', 'merge')
            ->set('tagFilter', [(string) $status->id]);

        Livewire::test(ProjectNavigation::class)
            ->assertSet('tagFilter', [(string) $status->id])
            ->assertSet('tagFilterMode', 'merge');
    }

    public function test_a_deleted_value_in_the_filter_is_ignored(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $project = $this->projectOwnedBy($user);
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $gone = $condition->values()->create(['name' => 'weg']);
        $goneId = $gone->id;
        $gone->delete();

        $component = Livewire::test(ProjectNavigation::class)->set('tagFilter', [(string) $goneId]);

        $this->assertSame([$project->id], $component->viewData('ungrouped')->pluck('id')->all());
        $this->assertSame(0, $component->viewData('activeFilterCount'));
    }

    public function test_a_forged_nested_tag_filter_is_ignored_without_an_error(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $project = $this->projectOwnedBy($user);

        $component = Livewire::test(ProjectNavigation::class)->set('tagFilter', [['1', '2'], 'x']);

        $this->assertSame([$project->id], $component->viewData('ungrouped')->pluck('id')->all());
        $this->assertSame(0, $component->viewData('activeFilterCount'));
    }

    public function test_the_open_project_stays_visible_dimmed_when_it_does_not_match_the_filter(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);
        $tagged = $this->projectOwnedBy($user, 'Mit Status');
        $tagged->setTag($condition, $status);
        $open = $this->projectOwnedBy($user, 'Offen');
        $other = $this->projectOwnedBy($user, 'Anderes');
        $foreign = Project::factory()->create();

        $component = Livewire::test(ProjectNavigation::class, ['currentProjectId' => $open->id])
            ->set('tagFilter', [(string) $status->id]);

        $this->assertEqualsCanonicalizing([$tagged->id, $open->id], $component->viewData('ungrouped')->pluck('id')->all());
        $this->assertSame($open->id, $component->viewData('outsideFilterProjectId'));
        // Dimmed, but the tooltip still carries the full title.
        $component->assertSeeHtml('title="'.e(__('tags.filter.outside', ['title' => 'Offen'])).'"');

        $stranger = Livewire::test(ProjectNavigation::class, ['currentProjectId' => $foreign->id])
            ->set('tagFilter', [(string) $status->id]);
        $this->assertSame([$tagged->id], $stranger->viewData('ungrouped')->pluck('id')->all());
        $this->assertNull($stranger->viewData('outsideFilterProjectId'));
    }

    public function test_the_menu_names_both_modes_with_the_descriptions_as_tooltips(): void
    {
        $this->actingAs(User::factory()->create());
        TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition'])->values()->create(['name' => 'status']);

        Livewire::test(ProjectNavigation::class)
            ->assertSee(__('tags.filter.modes.merge.label'))
            ->assertSee(__('tags.filter.modes.cut.label'))
            ->assertSeeHtml('title="'.e(__('tags.filter.modes.merge.description')).'"')
            ->assertSeeHtml('title="'.e(__('tags.filter.modes.cut.description')).'"')
            ->assertDontSee('>'.__('tags.filter.modes.cut.description').'<', false);
    }

    public function test_the_clear_item_is_disabled_without_a_selection_and_enabled_with_one(): void
    {
        $this->actingAs(User::factory()->create());
        $condition = TagCategory::create(['scope' => TagScope::Project, 'name' => 'status condition']);
        $status = $condition->values()->create(['name' => 'status']);
        $item = 'wire:click="clearTagFilter"';

        $empty = Livewire::test(ProjectNavigation::class)->assertSeeHtml($item);
        $this->assertMatchesRegularExpression('/<button[^>]*wire:click="clearTagFilter"[^>]*disabled="disabled"/', $empty->html());

        $chosen = Livewire::test(ProjectNavigation::class)->set('tagFilter', [(string) $status->id]);
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*wire:click="clearTagFilter"[^>]*disabled="disabled"/', $chosen->html());
    }
}
