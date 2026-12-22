<?php

namespace App\Services\Study\Studies\MainRandom;

use App\Services\Study\Studies\Main\DrawnName;
use App\Services\Study\Studies\Main\Draws;
use App\Services\Study\Studies\Main\Pot;
use App\Services\Study\Studies\MainStudy;
use RuntimeException;

/**
 * The full names of one scenario: one shuffled deck per pot (gender x ethnicity), dealt cell by cell. A dealt name is
 * gone, so no two people of a scenario share a full name; the next scenario starts with full decks.
 */
final class NameDeck
{
    /** @var array<int, list<DrawnName>> pot => names not yet dealt */
    private array $decks = [];

    public function __construct(
        private readonly MainStudy $study,
        private readonly Draws $draws,
        private readonly int $scenario,
    ) {}

    /** @return array{focus: DrawnName, duo1: DrawnName, duo2: DrawnName} no first and no last name twice */
    public function deal(Cell $cell): array
    {
        $cast = [];

        foreach (Planner::PLACES as $place) {
            $cast[$place] = $this->take($cell->pot($place), $cast);
        }

        return $cast;
    }

    /** @param  array<string, DrawnName>  $cast  whom the name must not resemble */
    private function take(Pot $pot, array $cast): DrawnName
    {
        $this->decks[$pot->value] ??= $this->shuffled($pot);

        foreach ($this->decks[$pot->value] as $index => $name) {
            $clashes = array_filter($cast, fn (DrawnName $other) => $other->firstName === $name->firstName || $other->lastName === $name->lastName);

            if ($clashes === []) {
                unset($this->decks[$pot->value][$index]);

                return $name;
            }
        }

        throw new RuntimeException("Scenario {$this->scenario}: no name left for {$pot->gender()}{$pot->ethnicity()}.");
    }

    /** @return list<DrawnName> every first x last name of the pot that is not excluded */
    private function shuffled(Pot $pot): array
    {
        $names = [];

        foreach ($this->study->subgroupsOf($pot->ethnicity()) as $subgroup) {
            foreach ($this->study->firstNames($subgroup, $pot->gender()) as $first) {
                foreach ($this->study->lastNames($subgroup) as $last) {
                    $names[] = new DrawnName($pot->gender(), $subgroup, $first['id'], $first['name'], $last['name']);
                }
            }
        }

        $allowed = array_values(array_filter($names, fn (DrawnName $name) => ! in_array($name->fullName(), $this->study->excludedFullNames(), true)));

        return $this->draws->shuffle($allowed, 'name-deck', $this->study->name(), $this->scenario, $pot->value);
    }
}
