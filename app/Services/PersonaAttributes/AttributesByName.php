<?php

namespace App\Services\PersonaAttributes;

use App\Models\Expert;
use App\Models\PersonaAttribute;
use App\Services\Tags\TagNames;
use Illuminate\Database\Eloquent\Collection;

/**
 * Expert attribute values keyed by attribute name for transfer between instances; never creates a definition, reports
 * what it skips. Caches definitions, so use one instance per import, after persona-attributes.json is imported.
 */
class AttributesByName
{
    /** @var Collection<int, PersonaAttribute>|null */
    private ?Collection $definitions = null;

    /** @return array<string, string> in attribute order */
    public function export(Expert $expert): array
    {
        return $expert->personaAttributes()->get()
            ->mapWithKeys(fn (PersonaAttribute $attribute) => [$attribute->name => (string) $attribute->pivot->value])
            ->all();
    }

    /**
     * Returns the Role definition, creating it first in order if missing. For roles from outside the attribute system
     * (old bundle `role`, init:experts).
     */
    public function ensureRole(): PersonaAttribute
    {
        $role = PersonaAttribute::role();
        $this->definitions = null;

        return $role;
    }

    /** @param  bool  $overwrite  false keeps a value the expert already has for an attribute */
    public function assign(Expert $expert, mixed $values, bool $overwrite = true): SkippedAttributes
    {
        $skipped = new SkippedAttributes;

        if (! is_array($values)) {
            return $skipped;
        }

        $held = $overwrite ? [] : $expert->personaAttributes()->pluck('persona_attributes.id')->flip()->all();

        foreach ($values as $name => $value) {
            $attribute = $this->definitions()->first(fn (PersonaAttribute $definition) => TagNames::same($definition->name, (string) $name));

            if ($attribute === null || ! is_scalar($value)) {
                $skipped->unknown[] = is_scalar($value) ? "{$name}: {$value}" : (string) $name;

                continue;
            }

            $text = trim((string) $value);

            if ($text === '') {
                continue;
            }

            $problem = ValueProblem::of($text);

            if ($problem !== null) {
                $skipped->addInvalid($problem, "{$name}: {$text}");
            } elseif (! isset($held[$attribute->id])) {
                $expert->setAttributeValue($attribute, $text);
            }
        }

        return $skipped;
    }

    /** @return Collection<int, PersonaAttribute> */
    private function definitions(): Collection
    {
        return $this->definitions ??= PersonaAttribute::ordered()->get();
    }
}
