<?php

namespace App\Services\Study\Studies\Main;

use App\Discussion\Metrics\SpokenTurns;
use App\Models\Expert;
use App\Models\Project;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\TagValue;
use App\Services\Tags\TagNames;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The focus persona's turn share per run: its spoken turns out of all spoken turns, in percent. */
class FocusShares
{
    public function __construct(private readonly SpokenTurns $spokenTurns) {}

    /**
     * @param  Collection<int, Project>  $runs
     * @return array<int, float> project id => percent
     */
    public function of(Collection $runs): array
    {
        $all = $this->spokenTurns->counts($runs);
        $focus = $this->spokenTurns->counts($runs, $this->focusExperts());

        return $runs->mapWithKeys(fn (Project $run) => [$run->id => 100 * ($focus[$run->id] ?? 0) / max(1, $all[$run->id] ?? 0)])->all();
    }

    /** The ids of every persona tagged `focus persona: true`. */
    private function focusExperts(): Builder
    {
        $categories = TagCategory::ofScope(TagScope::Persona)->get()
            ->filter(fn (TagCategory $category) => TagNames::same($category->name, MainPersona::FOCUS_CATEGORY))->modelKeys();

        return DB::table('taggables')->where('taggable_type', (new Expert)->getMorphClass())
            ->whereIn('tag_value_id', TagValue::whereIn('tag_category_id', $categories)->where('name', 'true')->select('id'))
            ->select('taggable_id');
    }
}
