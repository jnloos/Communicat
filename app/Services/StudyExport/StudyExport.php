<?php

namespace App\Services\StudyExport;

use App\Discussion\Metrics\SpeakingShares;
use App\Models\PersonaAttribute;
use App\Models\Project;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\TagValue;
use App\Services\Study\Planning\ManifestFolder;
use App\Services\Tags\TagNames;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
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
    public function write(Collection $runs, string $path): void
    {
        $runs = (new EloquentCollection($runs->values()->all()))->loadMissing(['tagValues.category', 'attributeVisibilityRows']);
        $reports = $runs->mapWithKeys(fn (Project $run) => [$run->id => $this->shares->forProject($run)]);
        $definitions = PersonaAttribute::ordered()->get();
        $runTable = new RunTable($this->categoriesOf(TagScope::Project), $definitions);
        $participantTable = new ParticipantTable($this->categoriesOf(TagScope::Persona), $definitions);

        $this->archive->write($path, [
            'runs.csv' => [$runTable->columns(), $runTable->rows($runs, $reports)],
            'participants.csv' => [$participantTable->columns(), $participantTable->rows($runs, $reports)],
            'turns.csv' => [$this->turns->columns(), $this->turns->rows($runs)],
        ], $this->manifestsOf($runs));
    }

    /**
     * The manifest folder of every study the runs carry as their study tag, so
     * the archive explains its own design; a study without a folder is skipped.
     *
     * @param  Collection<int, Project>  $runs  with tagValues.category loaded
     * @return array<string, string> name in the archive => file on disk
     */
    private function manifestsOf(Collection $runs): array
    {
        $studies = $runs->flatMap(fn (Project $run) => $run->tagValues)
            ->filter(fn (TagValue $value) => TagNames::same($value->category->name, config('study.tags.study')))
            ->pluck('name')
            ->unique();
        $files = [];

        foreach ($studies as $study) {
            $name = ManifestFolder::nameOfStudy($study);

            foreach ($name === null ? [] : ManifestFolder::parts(ManifestFolder::path($name)) as $part => $file) {
                $files["manifest/{$name}/{$part}"] = $file;
            }
        }

        return $files;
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
