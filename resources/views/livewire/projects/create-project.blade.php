<div class="mx-auto w-full max-w-2xl">
    <x-page-header :heading="__('projects.create.heading')" :subheading="__('projects.create.subheading')" />

    @cannot('create', App\Models\Project::class)
        <flux:callout class="mt-6" variant="warning" icon="beaker" :text="__('projects.create.study_mode')" />
    @else
    <flux:card class="mt-6 max-sm:border-0! max-sm:bg-transparent! max-sm:p-0! max-sm:shadow-none! sm:p-6!">
        <form wire:submit.prevent="save" class="space-y-6">
            <flux:input wire:model.defer="form.title" :label="__('common.fields.title')" :description="__('projects.fields.title_help')"/>

            <flux:textarea wire:model.defer="form.description" :label="__('common.fields.description')" rows="8" :description="__('projects.fields.description_help')"/>


            <flux:accordion>
                <x-projects.run-settings :pipelines="$pipelines" :providers="$providers" :models="$models" :definitions="$definitions" with-help/>
                @if ($tagCategories->isNotEmpty())
                    <x-tags.project-accordion-item :values="$chosenTags" :categories="$tagCategories" />
                @endif
            </flux:accordion>

            <div class="flex justify-end">
                <flux:button type="submit" variant="primary" icon="plus" class="w-full sm:w-auto">
                    {{ __('projects.create.submit') }}
                </flux:button>
            </div>
        </form>
    </flux:card>
    @endcannot
</div>
