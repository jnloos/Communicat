<?php

namespace Tests\Feature\Study;

use App\Services\Study\Studies\MainStudy;

/** A study read from a fixture array (tests/Feature/Study/fixtures): header, names and scenarios as the JSON has them. */
class FixtureStudy extends MainStudy
{
    private const NAME_KEYS = ['subgroups', 'first_names', 'last_names', 'excluded_full_names'];

    /** @param  array<string, mixed>  $data */
    public function __construct(private readonly array $data) {}

    public static function fixture(string $file): self
    {
        return new self(self::decode($file));
    }

    /** @return array<string, mixed> */
    public static function decode(string $file): array
    {
        return json_decode(file_get_contents(__DIR__.'/fixtures/'.$file), true, flags: JSON_THROW_ON_ERROR);
    }

    /** The same study with changes to the array. @param  array<string, mixed>  $changes */
    public function with(array $changes): self
    {
        return new self($changes + $this->data);
    }

    public function name(): string
    {
        return $this->data['study'];
    }

    public function masterSeed(): int
    {
        return $this->data['master_seed'];
    }

    public function model(): string
    {
        return $this->data['model'];
    }

    public function turnBudget(): int
    {
        return $this->data['turn_budget'];
    }

    public function pipelines(): array
    {
        return $this->data['pipelines'];
    }

    public function attributes(): array
    {
        return $this->data['attributes'];
    }

    public function seatsByBlock(): bool
    {
        return ($this->data['seating'] ?? null) === 'block';
    }

    public function reusesNames(): bool
    {
        return ($this->data['name_draw'] ?? null) === 'reuse';
    }

    public function genderValue(string $gender): string
    {
        return $this->data['genders'][$gender];
    }

    public function scenarios(): array
    {
        return $this->data['scenarios'];
    }

    public function design(): array
    {
        return array_diff_key($this->data, array_flip([...self::NAME_KEYS, 'schema', 'scenarios']));
    }

    public function exportFiles(): array
    {
        $files = [
            'study.json' => json_encode($this->design()),
            'names.json' => json_encode($this->names()),
        ];

        foreach ($this->scenarios() as $scenario) {
            $files[sprintf('scenarios/s%02d.json', $scenario['id'])] = json_encode($scenario);
        }

        return $files;
    }

    protected function names(): array
    {
        return array_intersect_key($this->data, array_flip(self::NAME_KEYS));
    }
}
