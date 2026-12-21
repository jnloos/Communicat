<ul class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-zinc-600 sm:gap-x-4 sm:text-sm dark:text-zinc-300" aria-label="{{ __('study.progress.legend_label') }}">
    @foreach ($states as $state => $classes)
        <li class="flex items-center gap-1.5"><span class="size-3 rounded-sm ring-1 ring-inset ring-black/10 dark:ring-white/20 {{ $classes }}"></span>{{ __("study.progress.legend.{$state}") }}</li>
    @endforeach
</ul>
