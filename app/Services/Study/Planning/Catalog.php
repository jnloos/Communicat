<?php

namespace App\Services\Study\Planning;

use App\Discussion\Values\AttributeVisibility;
use App\Models\PersonaAttribute;
use App\Models\TagCategory;
use App\Models\TagScope;
use App\Services\Study\Studies\Persona;
use App\Services\Study\Studies\Run;
use App\Services\Tags\TagNames;
use Illuminate\Support\Collection;

/**
 * Finds or creates the tag categories, values and attribute definitions a plan needs, matched by name, never changed.
 * Differing attribute templates refuse the plan: started runs froze the old ones.
 */
final class Catalog
{
    /** The attribute that holds the role ("Teacher", "CEO"). */
    public const ROLE = 'Role';

    public const ROLE_SELF_TEMPLATE = 'You are :value.';

    public const ROLE_ROSTER_TEMPLATE = ':value';

    /** The Role definition by name; created in front of the others when this database has none. */
    public static function role(): PersonaAttribute
    {
        $existing = PersonaAttribute::query()->get()->first(fn (PersonaAttribute $attribute) => TagNames::same($attribute->name, self::ROLE));

        if ($existing !== null) {
            return $existing;
        }

        PersonaAttribute::query()->increment('position');

        return PersonaAttribute::create([
            'name' => self::ROLE,
            'self_template' => self::ROLE_SELF_TEMPLATE,
            'roster_template' => self::ROLE_ROSTER_TEMPLATE,
            'position' => 0,
        ]);
    }

    /**
     * @param  list<Run>  $plans
     * @return list<string>
     */
    public function problems(array $plans): array
    {
        [$definitions, $problems] = $this->definitions($plans);

        foreach ($definitions as $name => $templates) {
            $wanted = [$templates['self'], $templates['roster']];
            $existing = $this->definition($name);
            // A missing Role is created by role(), with its default templates.
            $actual = match (true) {
                $existing !== null => [$existing->self_template, $existing->roster_template],
                $name === self::ROLE => [self::ROLE_SELF_TEMPLATE, self::ROLE_ROSTER_TEMPLATE],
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
    public function ensure(array $plans): CatalogIds
    {
        $attributes = $this->attributes($plans);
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

    /**
     * The attribute definitions the personas of the runs bring: name => templates, in order of first appearance.
     * A name two personas define with different templates is a problem, the first definition stays.
     *
     * @param  list<Run>  $plans
     * @return array{0: array<string, array{self: string, roster: string}>, 1: list<string>} definitions, problems
     */
    private function definitions(array $plans): array
    {
        $definitions = [];
        $problems = [];

        foreach ($plans as $run) {
            foreach ($run->seating() as $persona) {
                foreach ($persona->attributeTemplates() as $name => $templates) {
                    $definitions[$name] ??= $templates;

                    if ($definitions[$name] !== $templates && ! isset($problems[$name])) {
                        $problems[$name] = "Attribute {$name}: personas of the plan define different templates.";
                    }
                }
            }
        }

        return [$definitions, array_values($problems)];
    }

    /**
     * @param  list<Run>  $plans
     * @return array<string, int>
     */
    private function attributes(array $plans): array
    {
        $ids = [];
        foreach ($this->definitions($plans)[0] as $name => $templates) {
            $definition = $name === self::ROLE
                ? self::role()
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
