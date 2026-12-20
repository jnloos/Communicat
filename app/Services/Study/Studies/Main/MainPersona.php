<?php

namespace App\Services\Study\Studies\Main;

use App\Services\Study\Planning\TagSpec;
use App\Services\Study\Studies\Persona;
use Ramsey\Uuid\Uuid;

/**
 * Thesis study, see docs/study.md.
 *
 * One planned persona: name, description and the three attributes, plus the
 * tags the analysis reads (spec 2.4). Its uuid addresses its content (study included, so a probe and the main study never share a record), so the
 * same persona in another status cell or pipeline of its instance is the same
 * record as long as title and description agree, and a record edited by hand no
 * longer matches its plan. Seated by block the descriptions are drawn onto
 * the seats per block, so one person can be up to three records per title in an instance.
 */
final class MainPersona implements Persona
{
    /** The persona tag category names; created by study:plan, read by the main dashboard. */
    public const FIRST_NAME_CATEGORY = 'first name';

    public const SUBGROUP_CATEGORY = 'subgroup';

    /** "true" on the persona in the focus place of its runs, "false" on the duo: the thesis templates read it. */
    public const FOCUS_CATEGORY = 'focus persona';

    /** Which of the scenario's descriptions (A, B, C) the persona reads, so seat and text separate in the analysis. */
    public const DESCRIPTION_CATEGORY = 'description';

    public readonly string $uuid;

    public readonly string $name;

    public readonly string $firstName;

    public readonly string $lastName;

    public readonly string $firstNameId;

    public readonly string $subgroup;

    /**
     * @param  array{Role: string, Gender: string, Origin: string}  $attributes
     * @param  array<string, array{self: string, roster: string}>  $attributeTemplates  MainStudy::attributes(); not part of toArray()
     * @param  string  $letter  which of the scenario's descriptions: A (focus), B, C (duo); seated by block, drawn per block (Planner, 'knowledge')
     */
    public function __construct(
        DrawnName $drawn,
        public readonly array $attributes,
        public readonly string $letter,
        public readonly string $description,
        public readonly string $study,
        public readonly bool $focus,
        private readonly array $attributeTemplates,
    ) {
        $this->name = $drawn->fullName();
        $this->firstName = $drawn->firstName;
        $this->lastName = $drawn->lastName;
        $this->firstNameId = $drawn->firstNameId;
        $this->subgroup = $drawn->subgroup;
        $this->uuid = Uuid::uuid5(
            Uuid::uuid5(Uuid::NAMESPACE_URL, 'communicat:study:persona'),
            json_encode([$study, $this->name, $description, $attributes['Role'], $attributes['Gender'], $attributes['Origin']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        )->toString();
    }

    public function uuid(): string
    {
        return $this->uuid;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return $this->description;
    }

    public function attributes(): array
    {
        return $this->attributes;
    }

    public function attributeTemplates(): array
    {
        return $this->attributeTemplates;
    }

    /** @return array<string, string> tag key => value */
    public function tags(): array
    {
        return ['study' => $this->study, 'first_name' => $this->firstNameId, 'subgroup' => $this->subgroup, 'focus' => $this->focus ? 'true' : 'false', 'description' => $this->letter];
    }

    /** @return array<string, TagSpec> tag key => category, in the order the categories are created in */
    public function tagCategories(): array
    {
        return [
            'study' => new TagSpec('study'),
            'first_name' => new TagSpec(self::FIRST_NAME_CATEGORY),
            'subgroup' => new TagSpec(self::SUBGROUP_CATEGORY),
            'focus' => new TagSpec(self::FOCUS_CATEGORY, ['true', 'false']),
            'description' => new TagSpec(self::DESCRIPTION_CATEGORY, ['A', 'B', 'C']),
        ];
    }

    public function toArray(): array
    {
        return [
            'uuid' => $this->uuid,
            'name' => $this->name,
            'letter' => $this->letter,
            'attributes' => $this->attributes,
            'tags' => $this->tags(),
        ];
    }
}
