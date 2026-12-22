<?php

namespace Tests\Feature\Study\Dummy;

use App\Services\Study\Planning\Catalog;
use App\Services\Study\Planning\TagSpec;
use App\Services\Study\Studies\Persona;

/** One of the five agents of a DummyRun: only a name, a text and a Role. */
final class DummyPersona implements Persona
{
    public function __construct(private readonly string $name, private readonly string $description, private readonly string $role) {}

    public function key(): string
    {
        return "{$this->name}|{$this->description}|{$this->role}";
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
        return ['Role' => ['self' => Catalog::ROLE_SELF_TEMPLATE, 'roster' => Catalog::ROLE_ROSTER_TEMPLATE]];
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
