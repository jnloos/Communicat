<?php

namespace App\Services\Study;

use App\Models\Project;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\TagValue;
use App\Services\Tags\TagNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Runs of a study, read from the project tags `study` and `batch`; there is no studies table. */
final class StudyRuns
{
    /** The study of the newest study run (highest project id with a `study` tag), or null before the first plan. */
    public static function newest(): ?string
    {
        $valueId = DB::table('taggables')
            ->where('taggable_type', (new Project)->getMorphClass())
            ->whereIn('tag_category_id', self::categoryIds('study'))
            ->orderByDesc('taggable_id')
            ->value('tag_value_id');

        return $valueId === null ? null : TagValue::whereKey($valueId)->value('name');
    }

    /** @return Builder<Project> the runs of the study, or of one of its batches (`S03`) */
    public static function of(string $study, ?string $batch = null): Builder
    {
        $query = Project::query();

        foreach (array_filter(['study' => $study, 'batch' => $batch], fn (?string $value) => $value !== null) as $key => $value) {
            $valueIds = TagValue::whereIn('tag_category_id', self::categoryIds($key))->where('name', $value)->pluck('id');
            $query->whereHas('tagValues', fn ($tagged) => $tagged->whereIn('tag_values.id', $valueIds));
        }

        return $query;
    }

    /**
     * The stored runs among these titles. Study tag and title identify a run: Run::title() is the same on every plan.
     *
     * @param  list<string>  $titles
     * @return Builder<Project>
     */
    public static function titled(string $study, array $titles): Builder
    {
        return self::of($study)->whereIn('title', $titles);
    }

    /** @return list<int> the project tag categories of config('study.tags') key $key, matched by name like everywhere else */
    public static function categoryIds(string $key): array
    {
        return TagCategory::ofScope(TagScope::Project)->get()
            ->filter(fn (TagCategory $category) => self::isCategory($category->name, $key))
            ->modelKeys();
    }

    /** Whether a tag category's name is the one of config('study.tags') key $key, matched like everywhere else (case and space ignored). */
    public static function isCategory(string $name, string $key): bool
    {
        return TagNames::same($name, config("study.tags.{$key}"));
    }
}
