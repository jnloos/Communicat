<?php

namespace App\Services\Tags;

use App\Models\Concerns\HasTags;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Models\TagValue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Tags as {category name: value name} for transfer between instances; never creates a category or value, reports what
 * it skips. Caches categories per scope, so use one instance per import, after tags.json is imported.
 */
class TagsByName
{
    /** @var array<string, Collection<int, TagCategory>> scope => its categories with their values */
    private array $categories = [];

    /**
     * @param  Model&HasTags  $model
     * @return array<string, string>
     */
    public function export(Model $model): array
    {
        return $model->tagValues()->with('category')->get()
            ->sortBy(fn (TagValue $value) => [$value->category->position, $value->category->id])
            ->mapWithKeys(fn (TagValue $value) => [$value->category->name => $value->name])
            ->all();
    }

    /**
     * @param  Model&HasTags  $model
     * @param  bool  $overwrite  false keeps a value the model already has in a category
     * @return list<string> "category: value" for every pair that was skipped
     */
    public function assign(Model $model, mixed $tags, bool $overwrite = true): array
    {
        if (! is_array($tags)) {
            return [];
        }

        $categories = $this->categoriesOf($model->tagScope());
        $held = $overwrite ? [] : $model->tagSelection();
        $skipped = [];

        foreach ($tags as $categoryName => $valueName) {
            if (! is_scalar($valueName)) {
                $skipped[] = (string) $categoryName;

                continue;
            }

            $category = $categories->first(fn (TagCategory $category) => TagNames::same($category->name, (string) $categoryName));
            $value = $category?->values->first(fn (TagValue $value) => TagNames::same($value->name, (string) $valueName));

            if ($value === null) {
                $skipped[] = "{$categoryName}: {$valueName}";

                continue;
            }

            if (isset($held[$category->id])) {
                continue;
            }

            $model->setTag($category, $value);
        }

        return $skipped;
    }

    /** @return Collection<int, TagCategory> */
    private function categoriesOf(TagScope $scope): Collection
    {
        return $this->categories[$scope->value] ??= TagCategory::ofScope($scope)->with('values')->get();
    }
}
