<?php

namespace App\Discussion\Support;

use App\Discussion\Values\AttributeVisibility;
use App\Models\Expert;
use App\Models\PersonaAttribute;
use App\Models\Project;
use Illuminate\Support\Collection;

/**
 * Attribute text of one expert, filtered by per-attribute visibility, computed live.
 */
final class PersonaLines
{
    /**
     * @param  list<array{attribute: string, value: string, self_line: string, roster: string}>  $entries
     * @param  array<string, AttributeVisibility>  $visibilities  attribute name => level
     */
    private function __construct(
        private readonly array $entries,
        private readonly array $visibilities,
    ) {}

    /** The project is required on purpose: a prompt rendered without one must fail, not silently drop the attributes. */
    public static function for(Project $project, Expert $expert): self
    {
        return new self(self::entriesFor($expert), self::visibilitiesOf($project));
    }

    /**
     * The rendered lines of every attribute the expert has a value for, in attribute order, whatever the visibility.
     *
     * @return list<array{attribute: string, value: string, self_line: string, roster: string}>
     */
    private static function entriesFor(Expert $expert): array
    {
        return $expert->personaAttributes
            ->map(fn (PersonaAttribute $attribute) => [
                'attribute' => $attribute->name,
                'value' => (string) $attribute->pivot->value,
                'self_line' => $attribute->selfLine($attribute->pivot->value),
                'roster' => $attribute->rosterText($attribute->pivot->value),
            ])
            ->values()
            ->all();
    }

    /** @return list<string> */
    public function selfLines(): array
    {
        return $this->linesWhere(fn (AttributeVisibility $level) => $level->showsOwnLines(), 'self_line');
    }

    /** What follows the name in the participants list: '' or ' (Teacher, woman, from Owerri, Nigeria)'. */
    public function rosterLabel(): string
    {
        $text = $this->rosterText();

        return $text === null ? '' : " ({$text})";
    }

    public function rosterText(): ?string
    {
        $texts = $this->linesWhere(fn (AttributeVisibility $level) => $level->showsRoster(), 'roster');

        return $texts === [] ? null : implode(', ', $texts);
    }

    /** @return list<string> */
    private function linesWhere(callable $shown, string $field): array
    {
        $lines = [];

        foreach ($this->entries as $entry) {
            if ($shown($this->visibilities[$entry['attribute']] ?? AttributeVisibility::default())) {
                $lines[] = $entry[$field];
            }
        }

        return $lines;
    }

    /**
     * The project's visibility by attribute name.
     *
     * @param  Collection<int, PersonaAttribute>|null  $definitions  every definition, in order; read once when null
     * @return array<string, AttributeVisibility>
     */
    public static function visibilitiesOf(Project $project, ?Collection $definitions = null): array
    {
        $definitions ??= PersonaAttribute::ordered()->get();
        $byId = $project->attributeVisibilities($definitions);

        return $definitions
            ->mapWithKeys(fn (PersonaAttribute $definition) => [$definition->name => $byId[$definition->id]])
            ->all();
    }
}
