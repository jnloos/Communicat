{{-- Deployed version, bottom right. Build_Prod writes storage/app/version.txt ("branch tag-or-sha"); without it, fall back to the branch in .git/HEAD. --}}
@php
    $versionFile = storage_path('app/version.txt');
    $gitHead = base_path('.git/HEAD');
    $version = is_file($versionFile) ? trim(file_get_contents($versionFile)) : null;
    if (! $version && is_file($gitHead)) {
        $head = trim(file_get_contents($gitHead));
        $version = str_starts_with($head, 'ref: refs/heads/') ? substr($head, 16) : substr($head, 0, 7);
    }
@endphp
@if ($version)
    <div class="pointer-events-none fixed bottom-1 end-2 z-50 font-mono text-[10px] text-zinc-400 dark:text-zinc-500" data-app-version>{{ $version }}</div>
@endif
