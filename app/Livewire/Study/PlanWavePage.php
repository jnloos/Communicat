<?php

namespace App\Livewire\Study;

use App\Jobs\ApplyWave;
use App\Livewire\Concerns\NeedsConfirmation;
use App\Models\StudyWave;
use App\Services\Study\Planning\InvalidManifest;
use App\Services\Study\Planning\ManifestFolder;
use App\Services\Study\Planning\PreparedWave;
use App\Services\Study\Planning\WavePlanning;
use App\Services\Transfer\UploadLimit;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Thesis study, see docs/study.md.
 *
 * Pick a study folder (resources/study/manifests) or upload a manifest, preview a wave exactly as study:plan --dry-run shows it,
 * then apply it: the wave row is recorded here and ApplyWave writes the runs in
 * the background, because thousands of runs outlast a web request. Admins only:
 * the route checks it for the first request, boot() for every update after it.
 */
class PlanWavePage extends Component
{
    use NeedsConfirmation, WithFileUploads;

    private const REASON_RULES = 'required|string|min:3|max:2000';

    /** Where the manifest comes from: a study folder in the repository, or an uploaded file. */
    public string $source = 'folder';

    public ?string $folder = null;

    public ?TemporaryUploadedFile $manifest = null;

    public ?int $wave = 1;

    public ?int $from = 1;

    public ?int $to = null;

    /** Override the wave rules a changed core or earlier scenario breaks (only offered when the preview says it can). */
    public bool $override = false;

    public string $reason = '';

    /** PlanPreview::of() of the last preview; empty before one. */
    #[Locked]
    public array $overview = [];

    /** PreparedWave::fingerprint() of the last preview: apply() writes only what was shown. */
    #[Locked]
    public string $fingerprint = '';

    /** The wave being applied, kept in the URL so a reload still shows its progress. */
    #[Url]
    public ?int $applying = null;

    public function boot(): void
    {
        Gate::authorize('admin');
    }

    public function mount(): void
    {
        $this->folder = ManifestFolder::names()[0] ?? null;
        $this->source = $this->folder === null ? 'upload' : 'folder';
    }

    public function preview(): void
    {
        $prepared = $this->prepare();
        $this->overview = app(WavePlanning::class)->preview($prepared, auth()->user());
        $this->fingerprint = $prepared->fingerprint();
    }

    public function confirmApply(): void
    {
        $forced = $this->overview !== [] && $this->overview['problems'] !== [] && $this->overview['can_override'] && $this->override;

        if ($this->overview === [] || ($this->overview['problems'] !== [] && ! $forced)) {
            return;
        }

        if ($forced) {
            $this->validate(['reason' => self::REASON_RULES]);
        }

        $this->confirmTitle = __('study.plan.confirm_title');
        $this->confirmMessage = __('study.plan.confirm_message', ['runs' => $this->overview['runs']['total']]).($forced ? ' '.__('study.plan.confirm_override') : '');
        $this->confirmLabel = __('study.plan.apply');
        $this->needsConfirmation('apply');
    }

    /** Confirm target: prepares again from the uploaded file, and only what the preview showed is written. */
    public function apply(): void
    {
        $prepared = $this->prepare();

        if (! hash_equals($this->fingerprint, $prepared->fingerprint())) {
            $this->overview = [];
            $this->fingerprint = '';
            $this->addError('manifest', __('study.plan.changed'));

            return;
        }

        $force = ! $prepared->isAcceptable() && $prepared->canOverride() && $this->override;

        if (! $prepared->isAcceptable() && ! $force) {
            $this->overview = app(WavePlanning::class)->preview($prepared, auth()->user(), withPrompts: false);

            return;
        }

        if ($force) {
            $this->validate(['reason' => self::REASON_RULES]);
        }

        $wave = app(WavePlanning::class)->record($prepared, auth()->user(), $force ? $this->reason : null);
        ApplyWave::dispatch($wave->id);
        $this->applying = $wave->id;
        $this->overview = [];
        $this->override = false;
        $this->reason = '';
    }

    private function prepare(): PreparedWave
    {
        $fromFolder = $this->source === 'folder';

        $this->validate([
            'source' => ['required', Rule::in(['folder', 'upload'])],
            'folder' => $fromFolder ? ['required', Rule::in(ManifestFolder::names())] : ['nullable'],
            'manifest' => $fromFolder ? ['nullable'] : ['required', 'file', 'max:'.UploadLimit::kilobytes()],
            'wave' => 'required|integer|min:1',
            'from' => 'required|integer|min:1',
            'to' => 'required|integer|min:1',
        ]);

        try {
            $json = $fromFolder ? ManifestFolder::assemble(ManifestFolder::path($this->folder)) : $this->manifest->get();
        } catch (InvalidManifest $exception) {
            return new PreparedWave(null, $this->wave, $this->from, $this->to, [], $exception->problems);
        }

        return app(WavePlanning::class)->prepare($json, $this->wave, $this->from, $this->to);
    }

    public function render(): mixed
    {
        $wave = $this->applying === null ? null : StudyWave::find($this->applying);

        return view('study.plan', [
            'applyingWave' => $wave,
            'written' => $wave?->writtenRuns(),
            'maxMegabytes' => UploadLimit::megabytes(),
            'folders' => ManifestFolder::names(),
        ])->title(__('study.plan.heading'));
    }
}
