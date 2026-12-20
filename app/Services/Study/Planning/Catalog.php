<?php

namespace App\Services\Study\Planning;

use App\Discussion\Values\AttributeVisibility;
use App\Models\PersonaAttribute;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Services\Study\Studies\Persona;
use App\Services\Study\Studies\Run;
use App\Services\Study\Studies\Study;
use App\Services\Tags\TagNames;
use Illuminate\Support\Collection;

/**
 * Thesis study, see docs/study.md.
 *
 * The tag categories, tag values and attribute definitions study:plan writes with
 * (spec 3), the categories as the study's runs and personas declare them: matched by name like everywhere else, created where missing, never
 * changed. A definition whose templates differ from the study's refuses the
 * plan, because started runs have frozen the existing templates and the
 * prompts would no longer be the ones the study describes.
 */
final class Catalog
{
    /** @return list<string> */
    public function problems(Study $study): array
    {
        $problems = [];

        foreach ($study->attributes() as $name => $templates) {
            $wanted = [$templates['self'], $templates['roster']];
            $existing = $this->definition($name);
            // A missing Role is created by PersonaAttribute::role(), with its default templates.
            $actual = match (true) {
                $existing !== null => [$existing->self_template, $existing->roster_template],
                $name === PersonaAttribute::ROLE => [PersonaAttribute::ROLE_SELF_TEMPLATE, PersonaAttribute::ROLE_ROSTER_TEMPLATE],
                default => $wanted,
            };

            if ($actual !== $wanted) {
                $problems[] = "Attribute {$name}: this database uses \"{$actual[0]}\" / \"{$actual[1]}\", the study \"{$wanted[0]}\" / \"{$wanted[1]}\".";
            }
        }

        return $problems;
    }

    /**
     * Run inside a transaction; call problems() first. The tag categories are those the runs and personas declare
     * (Run::tagCategories(), Persona::tagCategories()).
     *
     * @param  list<Run>  $plans
     */
    public function ensure(Study $study, array $plans): CatalogIds
    {
        $attributes = $this->attributes($study);
        $personas = collect($plans)->flatMap(fn (Run $run) => $run->seating())->all();

        return new CatalogIds(
            projectTags: $this->tags(TagScope::Project, $this->schema($plans, fn (Run $run) => $run->tagCategories(), fn (Run $run) => $run->tags())),
            personaTags: $this->tags(TagScope::Persona, $this->schema($personas, fn (Persona $persona) => $persona->tagCategories(), fn (Persona $persona) => $persona->tags())),
            attributes: $attributes,
            visibilities: PersonaAttribute::pluck('id')->mapWithKeys(fn (int $id) => [
                $id => in_array($id, $attributes, true) ? AttributeVisibility::All : AttributeVisibility::None,
            ])->all(),
        );
    }

    /** @return array<string, int> */
    private function attributes(Study $study): array
    {
        $ids = [];
        foreach ($study->attributes() as $name => $templates) {
            $definition = $name === PersonaAttribute::ROLE
                ? PersonaAttribute::role()
                : $this->definition($name) ?? PersonaAttribute::create(['name' => $name, 'self_template' => $templates['self'], 'roster_template' => $templates['roster']]);
            $ids[$name] = $definition->id;
        }

        return $ids;
    }

    private function definition(string $name): ?PersonaAttribute
    {
        return PersonaAttribute::ordered()->get()->first(fn (PersonaAttribute $attribute) => TagNames::same($attribute->name, $name));
    }

    /**
     * @param  array<string, array{0: string, 1: list<string>}>  $schema  tag key => [category name, value names in the order to create them]
     * @return array<string, array{0: int, 1: array<string, int>}> tag key => [category id, value name => value id]
     */
    private function tags(TagScope $scope, array $schema): array
    {
        $categories = TagCategory::ofScope($scope)->with('values')->get();
        $ids = [];

        foreach ($schema as $key => [$name, $wanted]) {
            $category = $categories->first(fn (TagCategory $category) => TagNames::same($category->name, $name))
                ?? TagCategory::create(['scope' => $scope, 'name' => $name])->setRelation('values', new Collection);
            $ids[$key] = [$category->id, $this->valueIds($category, $wanted)];
        }

        return $ids;
    }

    /** @return array<string, int> value name => id; a new value goes to the end */
    private function valueIds(TagCategory $category, array $names): array
    {
        $ids = [];
        foreach ($names as $name) {
            $value = $category->values->first(fn ($value) => TagNames::same($value->name, $name))
                ?? $category->values()->create(['name' => $name]);
            $ids[$name] = $value->id;
        }

        return $ids;
    }

    /**
     * The categories of the items in the order their keys first appear; the values of a category are the list its
     * TagSpec gives, else the values the items carry, naturally sorted (so S2 comes before S10).
     *
     * @template T of Run|Persona
     *
     * @param  list<T>  $items
     * @param  callable(T): array<string, TagSpec>  $categories
     * @param  callable(T): array<string, string>  $tags
     * @return array<string, array{0: string, 1: list<string>}> tag key => [category name, value names]
     */
    private function schema(array $items, callable $categories, callable $tags): array
    {
        $schema = [];
        $observed = [];

        foreach ($items as $item) {
            foreach ($categories($item) as $key => $spec) {
                $schema[$key] ??= [$spec->name, $spec->values];
            }
            foreach ($tags($item) as $key => $value) {
                $observed[$key][$value] = true;
            }
        }

        foreach ($schema as $key => $category) {
            if ($category[1] === null) {
                $values = array_map('strval', array_keys($observed[$key] ?? []));
                sort($values, SORT_NATURAL);
                $schema[$key][1] = $values;
            }
        }

        return $schema;
    }
}
