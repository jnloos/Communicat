@props([
    'title' => 'Laravel'
])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        <flux:sidebar sticky stashable class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.header>
                <a href="{{ route('dashboard') }}" class="ms-1 flex min-w-0 items-center space-x-2 rtl:space-x-reverse" wire:navigate>
                    <x-app-logo />
                </a>
                {{-- STUDY_MODE on: the study writes projects, personas and messages, the browser only reads. --}}
                @if (config('study.lock_ui'))
                    <flux:badge class="shrink-0" size="sm" color="amber" icon="beaker" data-study-mode>{{ __('navigation.study_mode') }}</flux:badge>
                @endif
                <flux:sidebar.toggle class="lg:hidden" icon="x-mark" />
            </flux:sidebar.header>

            <flux:sidebar.nav>
                {{-- Visible but disabled while the study locks the UI. --}}
                @if (config('study.lock_ui'))
                    <flux:sidebar.item icon="squares-plus" disabled data-new-project>{{ __('navigation.new_project') }}</flux:sidebar.item>
                @else
                    <flux:sidebar.item icon="squares-plus" :href="route('project.new')" :current="request()->routeIs('project.new')" wire:navigate data-new-project>{{ __('navigation.new_project') }}</flux:sidebar.item>
                @endif
                <flux:sidebar.item icon="user-circle" :href="route('experts')" :current="request()->routeIs('experts')" wire:navigate>{{ __('navigation.edit_experts') }}</flux:sidebar.item>
            </flux:sidebar.nav>

            {{-- Which project the page shows is read here and handed over: inside
                 the component a Livewire update request no longer matches the
                 project route, so the current item would lose its mark. --}}
            @php($currentProjectId = request()->routeIs('project.show') ? request()->route('project')?->id : null)

            <livewire:projects.project-navigation :current-project-id="$currentProjectId" />

            <flux:sidebar.nav>
                <flux:sidebar.item icon="folder-git-2" href="https://github.com/jnloos/Communicat" target="_blank">
                    {{ __('navigation.repository') }}
                </flux:sidebar.item>

                {{-- The study's link, only while STUDY_MODE is on (docs/study.md). --}}
                @includeWhen(config('study.enabled'), 'study.nav-item')

                <flux:sidebar.item icon="cog" :href="route('settings.profile')" :current="request()->routeIs('settings.*')" wire:navigate>
                    {{ __('navigation.settings') }}
                </flux:sidebar.item>

                <form method="POST" action="{{ route('logout') }}" class="w-full">
                    @csrf
                    <flux:sidebar.item as="button" type="submit" icon="arrow-right-start-on-rectangle">
                        {{ __('navigation.log_out') }}
                    </flux:sidebar.item>
                </form>
            </flux:sidebar.nav>

            <x-sidebar-resize-handle />
        </flux:sidebar>

        {{-- Mobile Header --}}
        <flux:header class="border-b border-zinc-200 bg-zinc-50 lg:hidden dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <a href="{{ route('dashboard') }}" class="ms-2 flex min-w-0 items-center" wire:navigate>
                <x-app-logo />
            </a>

            <flux:spacer />


            <flux:dropdown position="top" align="end">
                <flux:profile :initials="auth()->user()->initials()" icon-trailing="chevron-down"/>
                <flux:menu>
                    <flux:menu.group>
                        <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                            <flux:avatar :initials="auth()->user()->initials()" size="sm" />
                            <div class="grid flex-1 text-start text-sm leading-tight">
                                <span class="truncate font-semibold">{{ auth()->user()->name }}</span>
                                <span class="truncate text-xs">{{ auth()->user()->email }}</span>
                            </div>
                        </div>
                    </flux:menu.group>

                    {{-- A menu group draws its own separators, so none are set by hand. --}}
                    <flux:menu.group>
                        <flux:menu.item :href="route('settings.profile')" icon="cog" wire:navigate>{{ __('navigation.settings') }}</flux:menu.item>
                    </flux:menu.group>

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item as="button" type="submit" icon="arrow-right-start-on-rectangle" class="w-full">
                            {{ __('navigation.log_out') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        <x-confirm-modal />
        <x-discard-modal />
        <x-app-version />
        @fluxScripts
    </body>
</html>
