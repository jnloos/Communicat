<?php

namespace App\Services\Study\Studies\Main;

use App\Discussion\Metrics\SpokenTurns;
use App\Models\Project;
use App\Models\TagValue;
use App\Services\Study\Control\GiveUp;
use App\Services\Study\StudyRuns;
use App\Services\Tags\TagNames;
use Illuminate\Support\Collection;

/** Interim overview as CSV: one row per finished run with its profiles and the focus persona's turn share. */
class MainOverview
{
    private const COLUMNS = ['Lauf-ID', 'Szenario', 'Szenario-Name', 'Pipeline', 'Fokus', 'Duo 1', 'Duo 2', 'Anteil Fokus (%)'];

    public function __construct(
        private readonly SpokenTurns $spokenTurns,
        private readonly GiveUp $giveUp,
        private readonly FocusShares $focusShares,
    ) {}

    /** BOM, semicolons and decimal commas, so a German Excel opens the file with a double click. */
    public function csv(string $study): string
    {
        $runs = $this->finishedRuns($study);
        $shares = $this->focusShares->of($runs);
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, "\u{FEFF}");
        fputcsv($stream, self::COLUMNS, ';', escape: '');

        foreach ($runs as $run) {
            fputcsv($stream, $this->row($run, $shares[$run->id]), ';', escape: '');
        }

        rewind($stream);

        return stream_get_contents($stream);
    }

    /** @return Collection<int, Project> budget spoken and not given up, the inclusion rule of eval/confirmatory.py */
    private function finishedRuns(string $study): Collection
    {
        $runs = StudyRuns::of($study)->whereNotNull('turn_budget')->with('tagValues.category')->orderBy('id')->get();
        $spoken = $this->spokenTurns->counts($runs);
        $givenUp = array_flip($this->giveUp->marked($runs->modelKeys()));

        return $runs->filter(fn (Project $run) => ($spoken[$run->id] ?? 0) >= $run->turn_budget && ! isset($givenUp[$run->id]));
    }

    /** @return list<int|string> */
    private function row(Project $run, float $share): array
    {
        // Both duo members share one profile by design.
        $duo = $this->tag($run, MainRun::DUO_CATEGORY);

        return [
            $run->id,
            $this->tag($run, config('study.tags.batch')),
            $run->description,
            preg_replace('/Pipeline$/', '', $run->pipeline),
            $this->tag($run, MainRun::FOCUS_CATEGORY),
            $duo,
            $duo,
            number_format($share, 1, ',', ''),
        ];
    }

    private function tag(Project $run, string $category): string
    {
        return $run->tagValues->first(fn (TagValue $value) => TagNames::same($value->category->name, $category))?->name ?? '';
    }
}
