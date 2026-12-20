<?php

namespace App\Services\Study\Studies\Main;

use App\Services\Study\Studies\MainStudy;
use RuntimeException;

/**
 * Thesis study, see docs/study.md.
 *
 * Who sits on every place of scenarios 1..n (spec 2.3): first the subgroup of
 * each place, then a full name from that subgroup's shuffled pairs.
 *
 * Always drawn from scenario 1 upwards, whatever range is planned: the names of scenario
 * s then depend only on the study's core and on s, so planning appended
 * scenarios later reproduces every earlier name.
 */
final class NameDraw
{
    public const PLACES = ['focus', 'duo1', 'duo2'];

    /** Places per pot and scenario (4 focus + 8 duo); the k subgroups of an ethnicity share them, so k must divide it. */
    private const PLACES_PER_POT = 12;

    private readonly Draws $draws;

    /** @var array<string, true> full names handed out, across all pots (with "name_draw": "reuse", in the current scenario) */
    private array $used = [];

    /** @var array<string, true> */
    private readonly array $excluded;

    /** @var array<string, list<array{0: array{id: string, name: string}, 1: array{id: string, name: string}}>> "G+|DE" => pairs not yet handed out, in drawn order */
    private array $candidates = [];

    /** @var array<int, array<int, array<string, DrawnName>>> scenario => block => place => name */
    private array $names = [];

    private function __construct(private readonly MainStudy $study)
    {
        $this->draws = new Draws($study->masterSeed());
        $this->excluded = array_fill_keys($study->excludedFullNames(), true);
    }

    /**
     * Seats every block of scenarios 1 to $last, whichever blocks the study plans, so a study
     * of fewer blocks draws the same names in them.
     *
     * @throws RuntimeException when a pool runs dry before scenario $last is seated
     */
    public static function through(MainStudy $study, int $last): self
    {
        $draw = new self($study);

        for ($scenario = 1; $scenario <= $last; $scenario++) {
            $draw->seat($scenario);
        }

        return $draw;
    }

    public function at(int $scenario, int $block, string $place): DrawnName
    {
        return $this->names[$scenario][$block][$place];
    }

    private function seat(int $scenario): void
    {
        $subgroups = $this->subgroups($scenario);
        if ($this->study->reusesNames()) {
            $this->used = [];
        }

        for ($block = 1; $block <= Pot::BLOCKS; $block++) {
            $cast = [];
            foreach (self::PLACES as $place) {
                $pot = $place === 'focus' ? Pot::focusOf($block) : Pot::duoOf($block);
                $cast[$place] = $this->pick($pot, $subgroups[$block][$place], $cast, $scenario, $block, $place)
                    ?? throw new RuntimeException("Scenario {$scenario}: no name left in pot {$pot->gender()}{$pot->ethnicity()}, subgroup {$subgroups[$block][$place]}.");
            }
            $this->names[$scenario][$block] = $cast;
        }
    }

    /**
     * The subgroup of every place of one scenario. A focus place cycles through
     * the subgroups, so over three scenarios each pot's focus is exactly
     * balanced; the duo places take what is left of 12/k per subgroup, shuffled.
     *
     * @return array<int, array<string, string>> block => place => subgroup code
     */
    private function subgroups(int $scenario): array
    {
        $places = [];

        foreach (Pot::cases() as $pot) {
            $subgroups = $this->study->subgroupsOf($pot->ethnicity());
            $k = count($subgroups);
            $left = array_fill_keys($subgroups, intdiv(self::PLACES_PER_POT, $k));

            foreach (Pot::cases() as $duo) {
                $subgroup = $subgroups[(4 * ($scenario - 1) + $duo->value + $pot->value) % $k];
                $places[Pot::block($pot, $duo)]['focus'] = $subgroup;
                $left[$subgroup]--;
            }

            $rest = [];
            foreach ($left as $subgroup => $count) {
                array_push($rest, ...array_fill(0, $count, $subgroup));
            }
            $rest = $this->draws->shuffle($rest, 'duo-subgroups', $scenario, $pot->value);

            foreach (Pot::cases() as $focus) {
                $block = Pot::block($focus, $pot);
                $places[$block]['duo1'] = array_shift($rest);
                $places[$block]['duo2'] = array_shift($rest);
            }
        }

        return $places;
    }

    /**
     * The first pair in drawn order that is not excluded, not handed out yet, and
     * shares neither first nor last name with anyone already in this cast: two
     * "Müller" would read as a family, two "Thomas" make an address ambiguous.
     * With "name_draw": "reuse" a name is used up only within its scenario: every
     * place draws afresh from all pairs, so a name comes back in later scenarios and
     * its own effect can be estimated (the runs are stateless, a model meets no name
     * twice), while one scenario never holds two people of one name.
     *
     * @param  array<string, DrawnName>  $cast
     */
    private function pick(Pot $pot, string $subgroup, array $cast, int $scenario, int $block, string $place): ?DrawnName
    {
        $gender = $pot->gender();
        if ($this->study->reusesNames()) {
            $pairs = $this->draws->shuffle($this->sortedPairs($gender, $subgroup), 'names-reused', $scenario, $block, $place);
        } else {
            $pairs = &$this->candidates["{$gender}|{$subgroup}"];
            $pairs ??= $this->draws->shuffle($this->sortedPairs($gender, $subgroup), 'names', $gender, $subgroup);
        }
        $firstNames = array_map(fn (DrawnName $name) => $name->firstName, $cast);
        $lastNames = array_map(fn (DrawnName $name) => $name->lastName, $cast);

        foreach ($pairs as $index => [$first, $last]) {
            $full = "{$first['name']} {$last['name']}";

            if (isset($this->excluded[$full]) || isset($this->used[$full])
                || in_array($first['name'], $firstNames, true) || in_array($last['name'], $lastNames, true)) {
                continue;
            }

            unset($pairs[$index]);
            $this->used[$full] = true;

            return new DrawnName($gender, $subgroup, $first['id'], $first['name'], $last['name']);
        }

        return null;
    }

    /** Every first × last pair of the subgroup, sorted by id. */
    private function sortedPairs(string $gender, string $subgroup): array
    {
        $byId = fn (array $a, array $b) => strcmp($a['id'], $b['id']);
        $firstNames = $this->study->firstNames($subgroup, $gender);
        $lastNames = $this->study->lastNames($subgroup);
        usort($firstNames, $byId);
        usort($lastNames, $byId);

        $pairs = [];
        foreach ($firstNames as $first) {
            foreach ($lastNames as $last) {
                $pairs[] = [$first, $last];
            }
        }

        return $pairs;
    }
}
