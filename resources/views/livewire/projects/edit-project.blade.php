@php($readOnly = (bool) config('study.lock_ui'))
<x-flyout name="edit-project" width="32rem" guard>
    <x-unsaved-guard modal="edit-project" :fields="['form', 'tagSelection']" />
    <div class="flex flex-1 flex-col gap-6">
        <x-modal-header :heading="__('projects.edit.heading')" :subheading="$readOnly ? __('projects.edit.study_mode') : __('projects.edit.subheading')">
            {{-- What this modal does to the project, as opposed to what the form
                 does: keeps the footer to cancel and save, like every other modal. --}}
            <x-slot:actions>
                <flux:dropdown position="bottom" align="end">
                    <x-more-button size="sm" />
                    <flux:menu>
                        <flux:menu.item variant="danger" icon="trash" wire:click="confirmDelete" :disabled="$readOnly" data-delete-project>
                            {{ __('projects.edit.delete') }}
                        </flux:menu.item>
                    </flux:menu>
                </flux:dropdown>
            </x-slot:actions>
        </x-modal-header>

        <x-tags.badges :values="$savedTags" class="-mt-3" />

        <form wire:submit.prevent="save" class="flex flex-1 flex-col gap-6">
            <flux:input wire:model.defer="form.title" :label="__('common.fields.title')" :disabled="$readOnly"/>
            <flux:textarea wire:model.defer="form.description" :label="__('common.fields.description')" rows="10" :disabled="$readOnly"/>

            <flux:accordion>
                <x-projects.run-settings :pipelines="$pipelines" :providers="$providers" :models="$models" :definitions="$definitions" :disabled="$readOnly"/>
                @if ($tagCategories->isNotEmpty())
                    <x-tags.project-accordion-item :values="$chosenTags" :categories="$tagCategories" :disabled="$readOnly" />
                @endif
            </flux:accordion>

            <x-modal-footer>
                <flux:button variant="filled" x-on:click="$store.unsaved.request('edit-project')">{{ __('common.actions.cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" :disabled="$readOnly" data-save-project>
                    {{ __('projects.edit.submit') }}
                </flux:button>
            </x-modal-footer>
        </form>
    </div>
</x-flyout>
