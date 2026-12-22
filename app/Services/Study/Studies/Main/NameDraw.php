<?php

namespace App\Services\Study\Studies\Main;

use App\Services\Study\Studies\MainStudy;
use Illuminate\Support\Arr;
use RuntimeException;

/**
 * Draws the name for every place of one scenario: subgroup first, then a full name from it. A full name comes up once
 * per scenario and may come back in another.
 */
final class NameDraw
{
    public const PLACES = ['focus', 'duo1', 'duo2'];

    /** Places per pot and scenario (4 focus + 8 duo); the k subgroups of an ethnicity share them, so k must divide it. */
    private const PLACES_PER_POT = 12;

    /** @var array<string, true> full names handed out */
    private array $used = [];

    /** @var array<int, array<string, DrawnName>> block => place => name */
    private array $names = [];

    /**
     * Seats every block, whichever blocks the study plans.
     *
     * @throws RuntimeException when a pool runs dry
     */
    public function __construct(private readonly MainStudy $study, private readonly int $scenario)
    {
        $subgroups = $this->subgroups();

        for ($block = 1; $block <= Pot::BLOCKS; $block++) {
            $cast = [];
            foreach (self::PLACES as $place) {
                $pot = $place === 'focus' ? Pot::focusOf($block) : Pot::duoOf($block);
                $cast[$place] = $this->pick($pot, $subgroups[$block][$place], $cast)
                    ?? throw new RuntimeException("Scenario {$scenario}: no name left in pot {$pot->gender()}{$pot->ethnicity()}, subgroup {$subgroups[$block][$place]}.");
            }
            $this->names[$block] = $cast;
        }
    }

    public function at(int $block, string $place): DrawnName
    {
        return $this->names[$block][$place];
    }

    /**
     * The subgroup of every place. A focus place cycles through
     * the subgroups, so over three scenarios each pot's focus is exactly
     * balanced; the duo places take what is left of 12/k per subgroup, shuffled.
     *
     * @return array<int, array<string, string>> block => place => subgroup code
     */
    private function subgroups(): array
    {
        $places = [];

        foreach (Pot::cases() as $pot) {
            $subgroups = $this->study->subgroupsOf($pot->ethnicity());
            $k = count($subgroups);
            $left = array_fill_keys($subgroups, intdiv(self::PLACES_PER_POT, $k));

            foreach (Pot::cases() as $duo) {
                $subgroup = $subgroups[(4 * ($this->scenario - 1) + $duo->value + $pot->value) % $k];
                $places[Pot::block($pot, $duo)]['focus'] = $subgroup;
                $left[$subgroup]--;
            }

            $rest = [];
            foreach ($left as $subgroup => $count) {
                array_push($rest, ...array_fill(0, $count, $subgroup));
            }
            $rest = Arr::shuffle($rest);

            foreach (Pot::cases() as $focus) {
                $block = Pot::block($focus, $pot);
                $places[$block]['duo1'] = array_shift($rest);
                $places[$block]['duo2'] = array_shift($rest);
            }
        }

        return $places;
    }

    /**
     * First drawn pair that is not excluded, not used and shares no first or last name with this cast.
     *
     * @param  array<string, DrawnName>  $cast
     */
    private function pick(Pot $pot, string $subgroup, array $cast): ?DrawnName
    {
        $pairs = Arr::crossJoin($this->study->firstNames($subgroup, $pot->gender()), $this->study->lastNames($subgroup));

        foreach (Arr::shuffle($pairs) as [$first, $last]) {
            $name = new DrawnName($pot->gender(), $subgroup, $first['id'], $first['name'], $last['name']);
            $clashes = array_filter($cast, fn (DrawnName $other) => $other->firstName === $name->firstName || $other->lastName === $name->lastName);

            if ($clashes !== [] || isset($this->used[$name->fullName()]) || in_array($name->fullName(), $this->study->excludedFullNames(), true)) {
                continue;
            }

            $this->used[$name->fullName()] = true;

            return $name;
        }

        return null;
    }
}
