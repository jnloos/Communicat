<?php

namespace App\Services\Study\Control;

use App\Models\Project;
use App\Models\TagCategory;
use App\Models\Taggable;
use App\Models\TagScope;
use App\Models\TagValue;
use App\Services\Tags\TagNames;

/**
 * A run given up for good carries the project tag `superseded: true`. The tag is the
 * lasting record: it outlives failed_jobs:prune and reaches runs.csv through the tag
 * columns. The planner (sub-project B) decides whether a replacement run is created.
 */
class GiveUp
{
    private const VALUE = 'true';

    public function mark(Project $project): void
    {
        $category = $this->category() ?? TagCategory::create(['scope' => TagScope::Project, 'name' => config('study.tags.superseded')]);
        $value = $category->values()->get()->first(fn (TagValue $value) => TagNames::same($value->name, self::VALUE))
            ?? $category->values()->create(['name' => self::VALUE]);

        $project->setTag($category, $value);
    }

    /** study:continue: the run may be queued again. The tag is the only record; the run_continued event keeps the history. */
    public function unmark(Project $project): void
    {
        $category = $this->category();

        if ($category !== null) {
            $project->setTag($category, null);
        }
    }

    /** @return list<int> every given-up run */
    public function all(): array
    {
        $category = $this->category();

        if ($category === null) {
            return [];
        }

        return Taggable::where('taggable_type', (new Project)->getMorphClass())
            ->whereIn('tag_value_id', $this->valueIds($category))
            ->pluck('taggable_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function isMarked(Project $project): bool
    {
        return $this->markedAmong([$project->id]) !== [];
    }

    /**
     * @param  list<int>  $projectIds
     * @return list<int>
     */
    public function markedAmong(array $projectIds): array
    {
        $category = $this->category();

        if ($category === null) {
            return [];
        }

        return Taggable::where('taggable_type', (new Project)->getMorphClass())
            ->whereIn('taggable_id', $projectIds)
            ->whereIn('tag_value_id', $this->valueIds($category))
            ->pluck('taggable_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return list<int> */
    private function valueIds(TagCategory $category): array
    {
        return $category->values()->get()->filter(fn (TagValue $value) => TagNames::same($value->name, self::VALUE))->modelKeys();
    }

    private function category(): ?TagCategory
    {
        return TagCategory::ofScope(TagScope::Project)->get()
            ->first(fn (TagCategory $category) => TagNames::same($category->name, config('study.tags.superseded')));
    }
}
