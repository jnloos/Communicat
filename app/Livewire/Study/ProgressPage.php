<?php

namespace App\Livewire\Study;

use App\Services\Study\Studies\Studies;
use App\Services\Study\StudyRuns;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Thesis study (docs/study.md). The /study shell: picks a registered study (?study=) and renders the dashboard it names;
 * boot() checks admin on every update.
 */
class ProgressPage extends Component
{
    /** The registered study whose dashboard shows; a name that is not registered falls back to defaultStudy(). */
    #[Url(as: 'study')]
    public string $study = '';

    /** The newest planned study when it is registered, else the first registered one; '' without any. */
    public static function defaultStudy(): string
    {
        $newest = StudyRuns::newest();

        return in_array($newest, Studies::names(), true) ? $newest : (Studies::names()[0] ?? '');
    }

    public function boot(): void
    {
        Gate::authorize('admin');
    }

    public function mount(): void
    {
        $this->normalise();
    }

    public function updatedStudy(): void
    {
        $this->normalise();
    }

    public function render(): mixed
    {
        return view('study.page', [
            'studies' => Studies::names(),
            'dashboard' => Studies::find($this->study)?->dashboard(),
        ])->title(__('study.progress.heading'));
    }

    private function normalise(): void
    {
        $this->study = Studies::find($this->study)?->name() ?? self::defaultStudy();
    }
}
