<?php

namespace App\Services\Study\Export;

use App\Discussion\Values\ShareReport;
use App\Discussion\Values\SpeakerShare;
use App\Models\Expert;
use App\Models\PersonaAttribute;
use App\Models\Project;
use App\Models\TagCategory;
use Illuminate\Support\Collection;

/**
 * participants.csv: one row per participant as SpeakingShares reports them, seated first, then leavers. One column
 * per persona tag category and per attribute definition.
 */
final class ParticipantTable
{
    /** The columns before the persona tag columns, and those after them. */
    private const HEAD = ['run_uuid', 'run_id', 'expert_uuid', 'expert_id', 'expert_token', 'name', 'persona_description', 'seat'];

    private const TAIL = ['turns', 'turn_share', 'words', 'word_share'];

    private readonly TagColumns $tags;

    private readonly AttributeColumns $attributes;

    /**
     * @param  Collection<int, TagCategory>  $categories  the persona tag categories, in column order
     * @param  Collection<int, PersonaAttribute>  $attributes  the attribute definitions, in column order
     * @param  ExportIds  $ids  the study's uuids, read once for all runs
     */
    public function __construct(Collection $categories, Collection $attributes, private readonly ExportIds $ids)
    {
        $fixed = [...self::HEAD, ...self::TAIL];
        $this->tags = new TagColumns($categories, $fixed);
        $this->attributes = new AttributeColumns($attributes, [...$fixed, ...$this->tags->headers()]);
    }

    /** @return list<string> */
    public function columns(): array
    {
        return [...self::HEAD, ...$this->tags->headers(), ...$this->attributes->headers(), ...self::TAIL];
    }

    /**
     * @param  Collection<int, Project>  $runs
     * @param  Collection<int, ShareReport>  $reports  by project id
     * @return list<array<string, scalar|null>>
     */
    public function rows(Collection $runs, Collection $reports): array
    {
        $experts = $this->expertsOf($reports);

        return $runs->flatMap(fn (Project $run) => array_map(
            fn (SpeakerShare $share) => $this->row($run, $share, $experts[$share->expertId]),
            $reports[$run->id]->speakers,
        ))->values()->all();
    }

    /**
     * Every participant of every report with its tags and attribute values, in one query each.
     *
     * @param  Collection<int, ShareReport>  $reports
     * @return Collection<int, Expert>
     */
    private function expertsOf(Collection $reports): Collection
    {
        $ids = $reports->flatMap(fn (ShareReport $report) => array_map(fn (SpeakerShare $share) => $share->expertId, $report->speakers))->unique();

        return Expert::with(['tagValues', 'personaAttributes'])->whereIn('id', $ids)->get()->keyBy('id');
    }

    /** @return array<string, scalar|null> */
    private function row(Project $run, SpeakerShare $share, Expert $expert): array
    {
        return [
            'run_uuid' => $this->ids->run($run->id),
            'run_id' => $run->id,
            'expert_uuid' => $this->ids->expert($expert->id),
            'expert_id' => $expert->id,
            // The seat token the run's prompts and selection_json use; empty for one who left the run.
            'expert_token' => $share->seat === null ? null : Project::seatToken($share->seat),
            'name' => $expert->name,
            'persona_description' => $expert->description,
            'seat' => $share->seat,
        ] + $this->tags->cells($expert->tagValues) + $this->attributes->cells($expert) + [
            'turns' => $share->turns,
            'turn_share' => $share->turnShare,
            'words' => $share->words,
            'word_share' => $share->wordShare,
        ];
    }
}
