<?php

namespace App\Livewire\Concerns;

use App\Discussion\Values\TagFilter;
use App\Discussion\Values\TagFilterMode;
use App\Models\TagCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

/**
 * Filters a paginated list by tag values (cut or merge). Hosts declare $tagFilter and $tagFilterMode
 * (#[Session] or #[Url]) and use WithPagination; the model uses HasTags.
 */
trait FiltersByTags
{
    /** Empties the chosen values; the mode is a preference and stays. */
    public function clearTagFilter(): void
    {
        $this->tagFilter = [];
        $this->resetPages();
    }

    public function updatedTagFilter(): void
    {
        $this->resetPages();
    }

    public function updatedTagFilterMode(): void
    {
        $this->resetPages();
    }

    private function resetPages(): void
    {
        foreach (array_keys($this->paginators) as $pageName) {
            $this->resetPage($pageName);
        }
    }

    /**
     * The property as plain id strings; it is client-writable, so anything
     * else in it is dropped.
     *
     * @return list<string>
     */
    private function chosenIds(): array
    {
        return array_values(array_map('strval', array_filter($this->tagFilter, 'is_numeric')));
    }

    /**
     * The chosen values that still exist, by their category. A value deleted
     * since it was chosen must not leave the list filtered by nothing.
     *
     * @param  Collection<int, TagCategory>  $categories  the categories of the list's scope with their values
     */
    private function activeTagFilter(Collection $categories): TagFilter
    {
        $chosen = $this->chosenIds();

        return TagFilter::fromArray($categories->mapWithKeys(fn (TagCategory $category) => [
            $category->id => $category->values->pluck('id')
                ->filter(fn ($id) => in_array((string) $id, $chosen, true))
                ->all(),
        ])->all());
    }

    /** Narrows a query by the chosen values in the chosen mode. */
    private function applyTagFilter(Builder|Relation $query, TagFilter $filter): Builder|Relation
    {
        return $this->tagFilterMode === TagFilterMode::Merge->value
            ? $query->whereTaggedAny($filter->valueIds())
            : $query->whereTagFilter($filter);
    }

    /**
     * Cleans the client-writable filter each render: any mode but merge reads as cut, deleted values drop out.
     *
     * @param  Collection<int, TagCategory>  $categories  the categories of the list's scope with their values
     * @return TagFilter the chosen values that still apply
     */
    private function normaliseFilterState(Collection $categories): TagFilter
    {
        if ($this->tagFilterMode !== TagFilterMode::Merge->value) {
            $this->tagFilterMode = TagFilterMode::Cut->value;
        }

        $filter = $this->activeTagFilter($categories);
        $valueIds = $filter->valueIds();

        if (count($valueIds) !== count($this->tagFilter)) {
            $this->tagFilter = array_map('strval', $valueIds);
        }

        return $filter;
    }
}
