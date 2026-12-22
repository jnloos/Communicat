<?php

namespace App\Services\Study\Studies\Main;

use App\Services\Study\Studies\MainStudy;

/**
 * Pure planning function of the main study: run key to cast. Reads only the study (no DB, no global RNG), so
 * study:replace can recompute any run.
 */
final class Planner
{
    /** Focus status, duo status, in their fixed order. */
    public const STATUS_CELLS = ['hh', 'hl', 'lh', 'll'];

    /** Drawn seats per run: each role reads its own description. */
    private const LETTERS_BY_ROLE = ['focus' => 'A', 'duo1' => 'B', 'duo2' => 'C'];

    /** Seated by block, the descriptions are dealt to the seats by a draw of their own. */
    private const LETTERS = ['A', 'B', 'C'];

    /**
     * The runs of one scenario (1-based): block, then status cell and pipeline. Nothing carries over from
     * another scenario, so the scenarios planned one after the other are the scenarios planned together.
     *
     * @return list<MainRun>
     */
    public function plan(MainStudy $study, int $scenario): array
    {
        $names = NameDraw::through($study, $scenario);
        $draws = new Draws($study->masterSeed());
        $runs = [];

        foreach ($study->blocks() as $block) {
            foreach (self::STATUS_CELLS as $statuses) {
                foreach ($study->pipelines() as $pipeline) {
                    $key = MainRun::keyOf($study->name(), $scenario, $block, $statuses, $pipeline);
                    $unit = $study->drawUnit($block, $statuses);
                    // Seated by block, the focus seat and the descriptions are drawn once per scenario and
                    // draw unit, apart from each other; otherwise seats are drawn per run. Never balanced.
                    $seats = $study->seatsByBlock()
                        ? $this->unitSeats($draws, $study->name(), $scenario, $unit)
                        : $draws->shuffle(NameDraw::PLACES, 'seats', $key);
                    $letters = $study->seatsByBlock()
                        ? array_combine($seats, $draws->shuffle(self::LETTERS, 'knowledge', $study->name(), $scenario, ...$unit))
                        : self::LETTERS_BY_ROLE;
                    $personas = $this->cast($study, $names, $scenario, $unit, $statuses, $letters);

                    $runs[] = $this->run($study, $draws, $key, $scenario, $block, $statuses, $pipeline, $seats, $personas);
                }
            }
        }

        return $runs;
    }

    /**
     * Focus seat drawn per scenario and draw unit (MainStudy::drawUnit()), never per pipeline, so it cancels out of
     * that comparison. The duo takes the other seats, duo1 the lower.
     *
     * @param  list<int|string>  $unit
     * @return list<'focus'|'duo1'|'duo2'> places in seat order
     */
    private function unitSeats(Draws $draws, string $study, int $scenario, array $unit): array
    {
        $seats = ['duo1', 'duo2'];
        $focus = $draws->shuffle([0, 1, 2], 'focus-seat', $study, $scenario, ...$unit)[0];
        array_splice($seats, $focus, 0, 'focus');

        return $seats;
    }

    /**
     * @param  list<'focus'|'duo1'|'duo2'>  $seats
     * @param  array{focus: MainPersona, duo1: MainPersona, duo2: MainPersona}  $personas
     */
    private function run(MainStudy $study, Draws $draws, string $key, int $scenario, int $block, string $statuses, string $pipeline, array $seats, array $personas): MainRun
    {
        return new MainRun(
            study: $study->name(),
            scenario: $scenario,
            block: $block,
            focusStatus: $statuses[0],
            duoStatus: $statuses[1],
            pipeline: $pipeline,
            seed: $draws->seed($key),
            seats: $seats,
            personas: $personas,
            topic: $study->scenario($scenario)['topic'],
            model: $study->model(),
            turnBudget: $study->turnBudget(),
        );
    }

    /**
     * @param  list<int|string>  $unit
     * @param  array{focus: string, duo1: string, duo2: string}  $letters  place => description letter
     * @return array{focus: MainPersona, duo1: MainPersona, duo2: MainPersona}
     */
    private function cast(MainStudy $study, NameDraw $names, int $scenario, array $unit, string $statuses, array $letters): array
    {
        $content = $study->scenario($scenario);
        $cast = [];

        foreach (NameDraw::PLACES as $place) {
            $letter = $letters[$place];
            $status = $place === 'focus' ? $statuses[0] : $statuses[1];
            $drawn = $names->at($scenario, $unit, $place);

            $cast[$place] = new MainPersona(
                drawn: $drawn,
                attributes: [
                    'Role' => $content['titles'][$status === 'h' ? 'high' : 'low'],
                    'Gender' => $study->genderValue($drawn->gender),
                    'Origin' => $study->country($drawn->subgroup),
                ],
                letter: $letter,
                description: $content['descriptions'][$letter],
                study: $study->name(),
                focus: $place === 'focus',
                attributeTemplates: $study->attributes(),
            );
        }

        return $cast;
    }
}
