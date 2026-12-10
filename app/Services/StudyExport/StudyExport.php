<?php

namespace App\Services\StudyExport;

use App\Discussion\Metrics\SpeakingShares;
use App\Models\PersonaAttribute;
use App\Models\Project;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\User;
use App\Services\Study\Verify\IntegrityCheck;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The raw data for an outside analysis: runs, participants and turns as three
 * CSV files joined by uuid, in one ZIP with a README. Tags become one column
 * per category (TagColumns), persona attributes one per definition
 * (AttributeColumns); NULL stays empty and never becomes 0. Each file
 * is its own table class; this one gathers what they share and hands the
 * tables to StudyArchive.
 */
final class StudyExport
{
    public function __construct(
        private readonly SpeakingShares $shares,
        private readonly TurnTable $turns,
        private readonly StudyArchive $archive,
    ) {}

    /** @param  Collection<int, Project>  $runs */
    public function write(Collection $runs, User $viewer, string $path): void
    {
        $runs = (new EloquentCollection($runs->values()->all()))->loadMissing(['tagValues', 'attributeVisibilityRows']);
        $reports = $runs->mapWithKeys(fn (Project $run) => [$run->id => $this->shares->forProject($run)]);
        $definitions = PersonaAttribute::ordered()->get();
        $runTable = new RunTable($this->categoriesOf(TagScope::Project), $definitions);
        $participantTable = new ParticipantTable($this->categoriesOf(TagScope::Persona), $definitions);

        $this->archive->write($path, [
            'runs.csv' => [$runTable->columns(), $runTable->rows($runs, $reports, $viewer)],
            'participants.csv' => [$participantTable->columns(), $participantTable->rows($runs, $reports)],
            'turns.csv' => [$this->turns->columns(), $this->turns->rows($runs)],
        ], self::integrityWarning());
    }

    /**
     * The hard findings of the last study:verify, if it failed: an export taken then carries them
     * as INTEGRITY_WARNING.txt, which analysis/confirmatory.py reports and copies next to its results.
     */
    public static function integrityWarning(): ?string
    {
        $last = Cache::get(IntegrityCheck::LAST_KEY);

        if (($last['ok'] ?? true) === true) {
            return null;
        }

        $lines = array_map(fn (array $finding) => "- {$finding['rule']}: {$finding['message']} [runs ".implode(', ', $finding['runs']).']', $last['violations']);

        return 'study:verify reported hard violations at '.date('Y-m-d H:i:s', $last['at']).". Check them before relying on this export.\n".implode("\n", $lines);
    }

    public function filename(string $label): string
    {
        return 'communicat-study-'.Str::slug($label).'-'.now()->format('Y-m-d').'.zip';
    }

    /** @return Collection<int, TagCategory> in column order */
    private function categoriesOf(TagScope $scope): Collection
    {
        return TagCategory::ofScope($scope)->orderBy('position')->orderBy('id')->get();
    }
}
