{{--
    The sidebar's project list. flex-1 makes it both the scrolling area when
    there are projects and the spacer that pushes the footer down when there
    are none, so no flux:sidebar.spacer is needed here.
--}}
<div data-project-list class="-mx-2 flex min-h-0 flex-1 flex-col overflow-y-auto overflow-x-hidden px-2">
    {{-- Sticky label row with the tag filter; never conditional, so Livewire morphs the open menu instead of replacing it. --}}
    <div class="sticky top-0 z-10 mb-1 flex flex-col bg-zinc-50 dark:bg-zinc-900" x-data>
        <div class="flex h-8 items-center justify-between ps-3 pe-1 text-zinc-500 dark:text-zinc-400">
            <span class="truncate text-xs font-medium uppercase leading-none tracking-wide">{{ __('tags.filter.label') }}</span>

            @if ($tagCategories->isNotEmpty())
                <div class="relative flex h-8 items-center">
                    <x-tags.filter-dropdown
                        icon-only
                        align="start"
                        wire:key="tag-filter-dropdown"
                        :categories="$tagCategories"
                        :active-count="$activeFilterCount"
                        :label="__('tags.filter.button')"
                        :active-label="__('tags.filter.button_active', ['count' => $activeFilterCount])"
                        :merge-description="__('tags.filter.modes.merge.description')"
                        :cut-description="__('tags.filter.modes.cut.description')"
                    />
                </div>
            @endif
        </div>
    </div>

    {{-- Groups stack without a gap; only the ungrouped block is set apart. --}}
    {{-- Dims the list (not the dropdown) while a filter change is in flight; delay
         keeps fast answers from flickering, opacity keeps the layout still. --}}
    <div class="flex flex-col transition-opacity" wire:loading.delay.class="opacity-60" wire:target="tagFilter,tagFilterMode,clearTagFilter">
        {{-- Groups sort by dragging their header, only while no filter is on (see ProjectNavigation::sortGroup()). The key rebuilds the container when that switches. --}}
        <div class="flex flex-col" wire:key="nav-groups-{{ $sortable ? 'sortable' : 'fixed' }}"
            @if ($sortable) wire:sort="sortGroup" wire:sort:config="{ handle: 'ui-disclosure > button', delay: 200, delayOnTouchOnly: true }" @endif>
        @foreach ($groups as $group)
            {{-- Menu lies over the header (no Flux slot); pe-8 on the button only. Folded except the open project's group, unfolded while filtering; filter state in the key. --}}
            <div class="group/navgroup relative" wire:key="nav-group-{{ $group->id }}-{{ $activeFilterCount > 0 ? 'filtered' : 'all' }}"
                @if ($sortable) wire:sort:item="{{ $group->id }}" @endif
                @if ($grouped[$group->id] === null) x-on:click="$event.target.closest('ui-disclosure > button') && $wire.expandGroup({{ $group->id }})" @endif>
                <flux:sidebar.group
                    expandable
                    :expanded="$activeFilterCount > 0 || ($grouped[$group->id]?->contains('id', $currentProjectId) ?? false)"
                    :heading="$group->name"
                    class="[&>button]:pe-8 [&>button]:text-zinc-500! dark:[&>button]:text-zinc-400!"
                >
                    {{-- A folded drawer is read only once it unfolds (ProjectNavigation::$openedGroups). --}}
                    @if ($grouped[$group->id] === null)
                        <div class="px-3 py-1 text-sm text-zinc-400">{{ __('groups.loading') }}</div>
                    @else
                    @forelse ($grouped[$group->id] as $project)
                        <x-projects.nav-project
                            :project="$project"
                                :current="$currentProjectId === $project->id"
                            :outside-filter="$outsideFilterProjectId === $project->id"
                        />

                        @if ($loop->first && $pinnedIn === $group->id)
                            <flux:separator variant="subtle" class="my-1" data-pinned-separator />
                        @endif
                    @empty
                        <div class="px-3 py-1 text-sm text-zinc-400">{{ __('groups.empty') }}</div>
                    @endforelse

                    {{-- Ten rows per drawer (ProjectNavigation::PER_PAGE). The open
                         project is pinned on top when it sits on another page, set
                         off from the page by a hairline. --}}
                    @if ($grouped[$group->id]->hasPages())
                        <x-projects.nav-pager :paginator="$grouped[$group->id]" :pages="$pages[$group->id]" :list="$group->name" />
                    @endif
                    @endif
                </flux:sidebar.group>

                {{-- Lights up on the group header only, not on hover over its projects. --}}
                <div wire:sort:ignore class="absolute end-1 top-0 flex h-8 items-center opacity-0 transition-opacity hover:opacity-100 has-[:focus-visible]:opacity-100 group-has-[>ui-disclosure>button:hover]/navgroup:opacity-100 has-[[data-open]]:opacity-100">
                    <flux:dropdown position="bottom" align="start">
                        <x-more-button :label="__('groups.menus.group')" />

                        <flux:menu>
                            @if ($sortable)
                                <x-move-items :action="'moveGroup('.$group->id.', %d)'" :first="$loop->first" :last="$loop->last" />

                                <flux:menu.separator />
                            @endif

                            <flux:menu.item icon="pencil-square" wire:click="$dispatchTo('projects.project-group-dialogs', 'rename-group', { group: {{ $group->id }} })">
                                {{ __('groups.actions.rename') }}
                            </flux:menu.item>

                            <flux:menu.item variant="danger" icon="trash" wire:click="$dispatchTo('projects.project-group-dialogs', 'delete-group', { group: {{ $group->id }} })">
                                {{ __('groups.actions.delete_group') }}
                            </flux:menu.item>
                        </flux:menu>
                    </flux:dropdown>
                </div>
            </div>
        @endforeach
        </div>

        @if ($ungrouped->isNotEmpty() || ! $ungrouped->onFirstPage())
            <flux:sidebar.group :heading="__('groups.ungrouped')" @class(['mt-4' => $groups->isNotEmpty()])>
                @foreach ($ungrouped as $project)
                    <x-projects.nav-project
                        :project="$project"
                        :current="$currentProjectId === $project->id"
                        :outside-filter="$outsideFilterProjectId === $project->id"
                    />

                    @if ($loop->first && $pinnedIn === 'ungrouped')
                        <flux:separator variant="subtle" class="my-1" data-pinned-separator />
                    @endif
                @endforeach

                @if ($ungrouped->hasPages())
                    <x-projects.nav-pager :paginator="$ungrouped" :pages="$ungroupedPages" :list="__('groups.ungrouped')" />
                @endif
            </flux:sidebar.group>
        @endif

        {{-- Counted on matches, not on rows: the open project stays in the list
             dimmed even when nothing matches. --}}
        @if ($activeFilterCount > 0 && $matchCount === 0)
            <div class="px-3 py-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('tags.filter.no_matches') }}</div>
        @endif
    </div>

    {{-- The dialogs behind the menus above are components of their own; the
         menus reach them by event (wire:click="$dispatchTo(...)"). --}}
    {{-- Filing: every group once, ticked where the project sits; picking the ticked one takes it out (toggleGroup()). --}}
    <flux:modal name="project-file" class="w-full max-w-sm">
        <div class="space-y-4">
            <flux:heading size="lg">{{ __('groups.file.heading') }}</flux:heading>

            @if ($filingProjectId !== null)
                <div class="flex max-h-96 flex-col gap-1 overflow-y-auto">
                    @forelse ($groups as $group)
                        <flux:button
                            wire:key="file-{{ $filingProjectId }}-{{ $group->id }}"
                            :variant="$filingGroupId === $group->id ? 'primary' : 'ghost'"
                            :icon="$filingGroupId === $group->id ? 'check' : null"
                            class="justify-start"
                            wire:click="toggleGroup({{ $filingProjectId }}, {{ $group->id }})"
                        >{{ $group->name }}</flux:button>
                    @empty
                        <flux:text>{{ __('groups.file.none') }}</flux:text>
                    @endforelse
                </div>
            @endif

            <flux:button class="w-full" icon="folder-plus" wire:click="$dispatchTo('projects.project-group-dialogs', 'new-group', { project: {{ (int) $filingProjectId }} })" x-on:click="$flux.modal('project-file').close()">
                {{ __('groups.actions.create_group') }}
            </flux:button>
        </div>
    </flux:modal>

    <livewire:projects.project-group-dialogs />
    <livewire:projects.project-dialogs :current-project-id="$currentProjectId" />
</div>
