<?php

namespace App\Livewire\Projects;

use App\Actions\Projects\DeleteProject;
use App\Discussion\Pipelines\PipelineRegistry;
use App\Discussion\Values\ModelConfig;
use App\Livewire\Concerns\NeedsConfirmation;
use App\Livewire\Forms\ProjectForm;
use App\Models\PersonaAttribute;
use App\Models\Project;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\TagValue;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class EditProject extends Component
{
    use NeedsConfirmation;

    #[Locked]
    public int $forProjectId;

    public ProjectForm $form;

    /** @var array<int|string, int|string|null> bound by x-tags.fields; category id => value id */
    public array $tagSelection = [];

    /** Whether run_config exists: edits are logged in run_config.changes. */
    public bool $runStarted = false;

    public function mount(Project $project): void
    {
        $this->forProjectId = $project->id;
        $this->form->fillFrom($project);
        $this->runStarted = $project->run_config !== null;
        $this->tagSelection = $project->tagSelection();
    }

    #[On('edit_project')]
    public function select(): void
    {
        // Every opening starts from what is saved: edits dropped with "Discard" must not come back.
        $project = Project::findOrFail($this->forProjectId);
        $this->form->fillFrom($project);
        $this->tagSelection = $project->tagSelection();
        $this->resetValidation();

        Flux::modal('edit-project')->show();
    }

    public function save(): void
    {
        $project = Project::findOrFail($this->forProjectId);
        Gate::authorize('update', $project);
        $this->form->validate();
        $attributes = $this->form->attributes();

        $project->fill($attributes);

        // One transaction, so a forged tag value leaves the project as it was.
        DB::transaction(function () use ($project) {
            $project->save();
            $project->setAttributeVisibilities($this->form->attributeLevels());
            $project->syncTags($this->tagSelection);
        });

        $this->dispatch('project_edited');
        Flux::modal('edit-project')->close();
    }

    /** The same texts as the sidebar's delete (groups.confirm.delete_project). */
    public function confirmDelete(): void
    {
        $project = Project::findOrFail($this->forProjectId);
        Gate::authorize('delete', $project);

        $this->confirmTitle = __('groups.confirm.delete_project.title');
        $this->confirmLabel = __('groups.confirm.delete_project.action');
        $this->confirmMessage = __('groups.confirm.delete_project.message', ['name' => $project->title]);
        $this->needsConfirmation('delete');
    }

    public function delete(): void
    {
        $project = Project::findOrFail($this->forProjectId);
        Gate::authorize('delete', $project);
        app(DeleteProject::class)->handle($project);
        Flux::modal('edit-project')->close();
        $this->redirectRoute('dashboard');
    }

    public function render(): mixed
    {
        return view('livewire.projects.edit-project', [
            'pipelines' => app(PipelineRegistry::class)->options(),
            'providers' => ModelConfig::providers(),
            'models' => ModelConfig::optionsFor($this->form->provider),
            'definitions' => PersonaAttribute::ordered()->pluck('name', 'id')->all(),
            'tagCategories' => TagCategory::ofScope(TagScope::Project)->with('values')->get(),
            'chosenTags' => TagValue::chosenIn(TagScope::Project, $this->tagSelection),
            'savedTags' => Project::findOrFail($this->forProjectId)->tagValues()->with('category')->get(),
        ]);
    }
}
