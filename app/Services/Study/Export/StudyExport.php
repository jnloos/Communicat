<?php

namespace App\Services\Study\Export;

use App\Discussion\Metrics\SpeakingShares;
use App\Models\PersonaAttribute;
use App\Models\Project;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\TagValue;
use App\Services\Study\Studies\Studies;
use App\Services\Study\StudyRuns;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Raw data for outside analysis: runs, participants and turns as CSV joined by uuid (run_uuid, expert_uuid), zipped with a README. Gathers
 * what the table classes share and hands them to StudyArchive.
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
        $ids = ExportIds::load();
        $runTable = new RunTable($this->categoriesOf(TagScope::Project), $definitions, $ids);
        $participantTable = new ParticipantTable($this->categoriesOf(TagScope::Persona), $definitions, $ids);

        $this->archive->write($path, [
            'runs.csv' => [$runTable->columns(), $runTable->rows($runs, $reports)],
            'participants.csv' => [$participantTable->columns(), $participantTable->rows($runs, $reports)],
            'turns.csv' => [$this->turns->columns(), $this->turns->rows($runs, $ids)],
        ], $this->studyFilesOf($runs));
    }

    /**
     * The design of every registered study the runs carry as their study tag, so
     * the archive explains its own design; a study not registered is skipped.
     *
     * @param  Collection<int, Project>  $runs  with tagValues.category loaded
     * @return array<string, string> name in the archive => content
     */
    private function studyFilesOf(Collection $runs): array
    {
        $studies = $runs->flatMap(fn (Project $run) => $run->tagValues)
            ->filter(fn (TagValue $value) => StudyRuns::isCategory($value->category->name, 'study'))
            ->pluck('name')
            ->unique();
        $files = [];

        foreach ($studies as $name) {
            foreach (Studies::find($name)?->exportFiles() ?? [] as $part => $content) {
                $files["study/{$name}/{$part}"] = $content;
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
