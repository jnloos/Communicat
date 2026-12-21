<?php

namespace Tests\Feature;

use App\Discussion\Pipelines\PipelineRegistry;
use App\Discussion\Values\AttributeVisibility;
use App\Livewire\Projects\CreateProject;
use App\Livewire\Projects\EditProject;
use App\Models\PersonaAttribute;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ProjectFormsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_form_carries_an_info_text_for_every_pipeline_in_both_languages(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (['en', 'de'] as $locale) {
            app()->setLocale($locale);
            $component = Livewire::test(CreateProject::class);

            foreach (array_keys(app(PipelineRegistry::class)->options()) as $name) {
                $this->assertTrue(trans()->has("pipeline_info.{$name}", $locale), "{$name} has no info text in {$locale}");
                // The texts travel as JSON inside x-data, so only their plain start is compared.
                $component->assertSeeHtml('data-pipeline-info')->assertSeeHtml('aria-live="polite"')->assertSee(substr(__("pipeline_info.{$name}"), 0, 20), false);
            }
        }
    }

    public function test_creating_a_project_stores_pipeline_model_owner_and_a_welcome_message(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        Livewire::test(CreateProject::class)
            ->assertSet('form.pipeline', 'RoundRobinPipeline')
            ->set('form.title', 'KI an Schulen')
            ->set('form.description', 'Sollen Schulen KI-Werkzeuge erlauben?')
            ->set('form.provider', 'anthropic')
            ->set('form.model', 'anthropic-opus-5')
            ->set('form.summarizeThreshold', '30')
            ->set('form.summarizeOldest', '10')
            ->call('save')
            ->assertHasNoErrors();

        $project = Project::sole();

        $this->assertSame('RoundRobinPipeline', $project->pipeline);
        $this->assertSame('anthropic-opus-5', $project->model);
        $this->assertSame(30, $project->summarize_threshold);
        $this->assertSame(10, $project->summarize_oldest);
        $this->assertSame($user->id, $project->user_id);
        $this->assertTrue($project->users()->whereKey($user->id)->exists());
        $this->assertSame(1, $project->messages()->count());
    }

    public function test_unknown_pipelines_and_models_are_rejected(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateProject::class)
            ->set('form.title', 'x')
            ->set('form.description', 'y')
            ->set('form.pipeline', 'NopePipeline')
            ->set('form.model', 'nope')
            ->call('save')
            ->assertHasErrors(['form.pipeline', 'form.model']);
    }

    public function test_creating_a_project_outside_a_request_needs_no_logged_in_user(): void
    {
        $owner = User::factory()->create();

        $project = Project::create(['title' => 'Lauf 1', 'description' => 'Thema', 'user_id' => $owner->id]);

        $this->assertSame($owner->id, $project->user_id);
        $this->assertSame(0, $project->messages()->count());
    }

    /** The description is the topic; without it the prompt has none, and a run refuses to start. */
    public function test_editing_cannot_empty_the_description(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $project = Project::factory()->create(['user_id' => $owner->id, 'description' => 'Handyverbot an Schulen?']);

        Livewire::test(EditProject::class, ['project' => $project])
            ->set('form.description', '')
            ->call('save')
            ->assertHasErrors(['form.description' => 'required']);

        $this->assertSame('Handyverbot an Schulen?', $project->fresh()->description);
    }

    public function test_editing_keeps_the_long_term_memory(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);

        $project = Project::factory()->create(['user_id' => $owner->id, 'long_term_memory' => 'Bisher: X.']);
        $message = $project->addMessage('Hallo', $owner);
        $project->update(['summarized_until_message_id' => $message->id]);

        Livewire::test(EditProject::class, ['project' => $project])
            ->set('form.title', 'Neuer Titel')
            ->call('save')
            ->assertHasNoErrors();

        $project->refresh();

        $this->assertSame('Neuer Titel', $project->title);
        $this->assertSame('Bisher: X.', $project->long_term_memory);
        $this->assertSame($message->id, $project->summarized_until_message_id);
    }

    public function test_the_summarize_settings_must_leave_a_history_behind(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);

        $project = Project::factory()->create(['user_id' => $owner->id]);

        Livewire::test(EditProject::class, ['project' => $project])
            ->set('form.summarizeThreshold', '20')
            ->set('form.summarizeOldest', '20')
            ->call('save')
            ->assertHasErrors(['form.summarizeOldest' => 'lt']);

        Livewire::test(EditProject::class, ['project' => $project])
            ->set('form.summarizeThreshold', '1')
            ->set('form.summarizeOldest', '0')
            ->call('save')
            ->assertHasErrors(['form.summarizeThreshold' => 'min', 'form.summarizeOldest' => 'min']);

        Livewire::test(EditProject::class, ['project' => $project])
            ->set('form.summarizeThreshold', 'viele')
            ->call('save')
            ->assertHasErrors(['form.summarizeThreshold' => 'integer']);

        $this->assertNull($project->fresh()->summarize_threshold);
    }

    public function test_editing_stores_the_summarize_settings(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);

        $project = Project::factory()->create(['user_id' => $owner->id]);

        Livewire::test(EditProject::class, ['project' => $project])
            ->assertSet('form.summarizeThreshold', (string) config('discussion.summarize_threshold'))
            ->assertSet('form.summarizeOldest', (string) config('discussion.summarize_oldest'))
            ->set('form.summarizeThreshold', '60')
            ->set('form.summarizeOldest', '30')
            ->call('save')
            ->assertHasNoErrors();

        $project->refresh();

        $this->assertSame(60, $project->summarize_threshold);
        $this->assertSame(30, $project->summarize_oldest);
    }

    public function test_pipeline_and_model_can_change(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);

        $project = Project::factory()->create(['user_id' => $owner->id, 'model' => 'openai-gpt-5']);

        Livewire::test(EditProject::class, ['project' => $project])
            ->set('form.provider', 'gemini')
            ->set('form.model', 'gemini-3.8-flash')
            ->call('save')
            ->assertHasNoErrors();

        $project->refresh();

        $this->assertSame('gemini-3.8-flash', $project->model);
    }

    public function test_switching_the_provider_moves_the_model_to_that_providers_first_one(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);

        // The model must follow the provider. The default is read from config, so a default change
        // does not break the test.
        Livewire::test(CreateProject::class)
            ->assertSet('form.provider', 'openai')
            ->assertSet('form.model', config('ai.default_model'))
            ->set('form.provider', 'gemini')
            ->assertSet('form.model', 'gemini-3.8-flash');
    }

    public function test_a_model_that_does_not_belong_to_the_chosen_provider_is_rejected(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);

        // Only a forged request sends this pair; the model must belong to its provider.
        Livewire::test(CreateProject::class)
            ->set('form.title', 'Titel')
            ->set('form.description', 'Beschreibung')
            ->set('form.provider', 'openai')
            ->set('form.model', 'gemini-3.8-flash')
            ->call('save')
            ->assertHasErrors('form.model');
    }

    public function test_a_new_project_hides_every_attribute_by_default_and_saves_each_level(): void
    {
        $this->actingAs(User::factory()->create());
        $role = PersonaAttribute::factory()->create(['name' => 'Role']);
        $gender = PersonaAttribute::factory()->create(['name' => 'gender']);

        Livewire::test(CreateProject::class)
            ->assertSet('form.attributeVisibility', [$role->id => 'none', $gender->id => 'none'])
            ->set('form.title', 'A')
            ->set('form.description', 'B')
            ->set("form.attributeVisibility.{$gender->id}", 'own')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(
            [$role->id => AttributeVisibility::None, $gender->id => AttributeVisibility::Own],
            Project::sole()->attributeVisibilities(),
        );
    }

    public function test_an_invalid_level_or_unknown_attribute_is_a_validation_error(): void
    {
        $this->actingAs(User::factory()->create());
        $attribute = PersonaAttribute::factory()->create();

        Livewire::test(CreateProject::class)
            ->set('form.title', 'A')
            ->set('form.description', 'B')
            ->set("form.attributeVisibility.{$attribute->id}", 'nope')
            ->call('save')
            ->assertHasErrors(["form.attributeVisibility.{$attribute->id}"]);

        Livewire::test(CreateProject::class)
            ->set('form.title', 'A')
            ->set('form.description', 'B')
            ->set('form.attributeVisibility.9999', 'all')
            ->call('save')
            ->assertHasErrors(['form.attributeVisibility']);

        $this->assertSame(0, Project::count());
    }

    public function test_the_attribute_levels_can_change_before_the_first_turn(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $attribute = PersonaAttribute::factory()->create();
        $project = Project::factory()->create(['user_id' => $owner->id]);

        Livewire::test(EditProject::class, ['project' => $project])
            ->assertSet('form.attributeVisibility', [$attribute->id => 'none'])
            ->set("form.attributeVisibility.{$attribute->id}", 'own')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame([$attribute->id => AttributeVisibility::Own], $project->fresh()->attributeVisibilities());
    }

    public function test_each_attribute_gets_a_row_with_the_three_short_levels(): void
    {
        $this->actingAs(User::factory()->create());
        $one = PersonaAttribute::factory()->create(['name' => 'Origin']);
        PersonaAttribute::factory()->create(['name' => 'Age']);

        foreach (['en' => ['Not shown', 'Only itself', 'Everyone'], 'de' => ['Nicht gezeigt', 'Nur sich selbst', 'Alle']] as $locale => $texts) {
            app()->setLocale($locale);
            $component = Livewire::test(CreateProject::class)
                ->assertSeeHtml("data-attribute-row=\"{$one->id}\"")
                ->assertSee('Origin')
                ->assertSee('Age')
                ->assertDontSeeHtml('data-attributes-none')
                ->assertSeeHtml('data-attributes-intro')
                ->assertSee(__('projects.attributes.shown_to', ['name' => 'Origin']))
                ->assertSee(__('projects.attributes.intro'));
            foreach ($texts as $text) {
                $component->assertSee($text);
            }
        }
    }

    public function test_without_defined_attributes_the_accordion_shows_only_a_hint(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateProject::class)
            ->assertSeeHtml('data-attributes-none')
            ->assertSee(__('projects.attributes.settings_link'))
            ->assertDontSeeHtml('<a href="'.route('settings.attributes').'"')
            ->assertDontSeeHtml('data-attribute-row')
            ->assertSet('form.attributeVisibility', []);

        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(CreateProject::class)
            ->assertSeeHtml('<a href="'.route('settings.attributes').'"');
    }

    public function test_saving_other_fields_leaves_the_levels_alone(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $attribute = PersonaAttribute::factory()->create();
        $project = Project::factory()->create([
            'user_id' => $owner->id,
        ]);
        $project->setAttributeVisibilities([$attribute->id => 'own']);

        Livewire::test(EditProject::class, ['project' => $project])
            ->set('form.title', 'Neu')
            ->call('save')
            ->assertHasNoErrors();

        $project = $project->fresh();
        $this->assertSame('Neu', $project->title);
        $this->assertSame([$attribute->id => AttributeVisibility::Own], $project->attributeVisibilities());
    }
}
