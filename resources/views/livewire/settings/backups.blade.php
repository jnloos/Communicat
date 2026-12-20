<x-settings.layout :heading="__('backup.heading')" :subheading="__('backup.subheading')" wide>
    @php
        // The app's timezone in the reader's language; "UTC" shown when the app runs on it, so nobody reads it as local.
        $tz = config('app.timezone');
        $when = fn (int $at): string => \Illuminate\Support\Carbon::createFromTimestamp($at, $tz)->isoFormat('LLL').($tz === 'UTC' ? ' UTC' : '');
        $latest = $backups[0] ?? null;
    @endphp
    @if ($latest === null)
        <x-empty-state icon="circle-stack">{{ __('backup.none') }}</x-empty-state>
    @else
        <flux:card size="sm" class="mb-6" data-latest>
            <flux:text size="sm">{{ __('backup.latest') }}</flux:text>
            <flux:heading size="lg">{{ \Illuminate\Support\Carbon::createFromTimestamp($latest['at'])->diffForHumans() }}</flux:heading>
            <flux:text size="sm" class="tabular-nums">
                {{ $when($latest['at']) }}, {{ \App\Support\FileSize::human($latest['bytes']) }}
            </flux:text>
        </flux:card>

        <div class="-mx-4 overflow-x-auto px-4 sm:mx-0 sm:px-0">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('backup.columns.backup') }}</flux:table.column>
                    <flux:table.column>{{ __('backup.columns.size') }}</flux:table.column>
                    <flux:table.column></flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($backups as $backup)
                        <flux:table.row :key="$backup['name']">
                            <flux:table.cell>
                                <div class="font-medium tabular-nums text-zinc-800 dark:text-white">{{ $when($backup['at']) }}</div>
                                <div class="break-all font-mono text-xs text-zinc-500 dark:text-zinc-400">{{ $backup['name'] }}</div>
                            </flux:table.cell>
                            <flux:table.cell class="tabular-nums">{{ \App\Support\FileSize::human($backup['bytes']) }}</flux:table.cell>
                            <flux:table.cell class="text-end">
                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    icon="arrow-down-tray"
                                    :href="route('settings.backups.download', $backup['name'])"
                                    :tooltip="__('backup.download')"
                                    :aria-label="__('backup.download')"
                                />
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
    @endif
</x-settings.layout>
