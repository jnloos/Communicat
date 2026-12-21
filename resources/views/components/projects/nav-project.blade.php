@props([
    'project',
    'current' => false,
    'outsideFilter' => false, {{-- the open project, kept in the list although the tag filter hides it --}}
])

{{-- Menu button lies over the item's edge: a button inside Flux's link would be invalid. pe-9 keeps the title clear. --}}
<div class="group/navitem relative" wire:key="nav-project-{{ $project->id }}">
    <flux:sidebar.item
        :href="route('project.show', $project)"
        :current="$current"
        :title="$outsideFilter ? __('tags.filter.outside', ['title' => $project->title]) : $project->title"
        @class(['pe-9', 'opacity-60' => $outsideFilter])
        wire:navigate
    >{{ $project->title }}</flux:sidebar.item>

    <div class="absolute end-1 top-0 flex h-8 items-center opacity-0 transition-opacity has-[:focus-visible]:opacity-100 group-hover/navitem:opacity-100 has-[[data-open]]:opacity-100">
        <flux:dropdown position="bottom" align="start">
            <x-more-button :label="__('groups.menus.project')" />

            <flux:menu>
                {{-- Zone 1: everyone files the project for themselves; groups are listed in the filing dialog. --}}
                <flux:menu.item icon="folder" wire:click="startFiling({{ $project->id }})">
                    {{ __('groups.actions.file') }}
                </flux:menu.item>

                <flux:menu.item icon="folder-plus" wire:click="$dispatchTo('projects.project-group-dialogs', 'new-group', { project: {{ $project->id }} })">
                    {{ __('groups.actions.create_group') }}
                </flux:menu.item>

                {{-- Zone 2: the owner's alone. Someone who only reads the project
                     never sees it — and the gate is checked again server-side. --}}
                @if ($project->isOwner(auth()->user()))
                    <flux:menu.separator />

                    <flux:menu.item icon="pencil-square" :disabled="config('study.lock_ui')" data-rename-project wire:click="$dispatchTo('projects.project-dialogs', 'rename-project', { project: {{ $project->id }} })">
                        {{ __('groups.actions.rename') }}
                    </flux:menu.item>

                    <flux:menu.item variant="danger" icon="trash" :disabled="config('study.lock_ui')" data-delete-project wire:click="$dispatchTo('projects.project-dialogs', 'delete-project', { project: {{ $project->id }} })">
                        {{ __('groups.actions.delete_project') }}
                    </flux:menu.item>
                @endif
            </flux:menu>
        </flux:dropdown>
    </div>
</div>
