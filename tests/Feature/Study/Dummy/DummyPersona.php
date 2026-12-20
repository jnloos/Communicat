<?php

namespace Tests\Feature\Study\Dummy;

use App\Models\PersonaAttribute;
use App\Services\Study\Planning\TagSpec;
use App\Services\Study\Studies\Persona;
use Ramsey\Uuid\Uuid;

/** One of the five agents of a DummyRun: only a name, a text and a Role. */
final class DummyPersona implements Persona
{
    public function __construct(private readonly string $name, private readonly string $description, private readonly string $role) {}

    public function uuid(): string
    {
        return Uuid::uuid5(
            Uuid::uuid5(Uuid::NAMESPACE_URL, 'communicat:study:persona'),
            json_encode(['dummy', $this->name, $this->description, $this->role], JSON_THROW_ON_ERROR),
        )->toString();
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
        return ['Role' => $this->role];
    }

    public function attributeTemplates(): array
    {
        return ['Role' => ['self' => PersonaAttribute::ROLE_SELF_TEMPLATE, 'roster' => PersonaAttribute::ROLE_ROSTER_TEMPLATE]];
    }

    public function tags(): array
    {
        return ['study' => 'dummy'];
    }

    public function tagCategories(): array
    {
        return ['study' => TagSpec::configured('study')];
    }
}
