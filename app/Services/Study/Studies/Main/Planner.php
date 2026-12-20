<?php

namespace App\Services\Study\Studies\Main;

use App\Services\Study\Studies\MainStudy;

/**
 * Thesis study, see docs/study.md.
 *
 * The pure function at the heart of the main study's planning (spec 2): run key → cast. It
 * reads the study and nothing else -- no database, no global RNG -- so the
 * same study always yields the same runs, and study:replace can recompute
 * a run at any time.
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
                    // Seated by block, the focus seat and the descriptions are drawn once per scenario and
                    // block, apart from each other; otherwise seats are drawn per run. Never balanced.
                    $seats = $study->seatsByBlock()
                        ? $this->blockSeats($draws, $study->name(), $scenario, $block)
                        : $draws->shuffle(NameDraw::PLACES, 'seats', $key);
                    $letters = $study->seatsByBlock()
                        ? array_combine($seats, $draws->shuffle(self::LETTERS, 'knowledge', $study->name(), $scenario, $block))
                        : self::LETTERS_BY_ROLE;
                    $personas = $this->cast($study, $names, $scenario, $block, $statuses, $letters);

                    $runs[] = $this->run($study, $draws, $key, $scenario, $block, $statuses, $pipeline, $seats, $personas);
                }
            }
        }

        return $runs;
    }

    /**
     * The focus seat, drawn with neither status cell nor pipeline in the key, so the focus keeps it
     * over all twelve runs of a block and the seat cancels out of the status and the pipeline
     * comparison alike; the duo takes the other seats, duo1 the lower one.
     *
     * @return list<'focus'|'duo1'|'duo2'> places in seat order
     */
    private function blockSeats(Draws $draws, string $study, int $scenario, int $block): array
    {
        $seats = ['duo1', 'duo2'];
        $focus = $draws->shuffle([0, 1, 2], 'focus-seat', $study, $scenario, $block)[0];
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
     * @param  array{focus: string, duo1: string, duo2: string}  $letters  place => description letter
     * @return array{focus: MainPersona, duo1: MainPersona, duo2: MainPersona}
     */
    private function cast(MainStudy $study, NameDraw $names, int $scenario, int $block, string $statuses, array $letters): array
    {
        $content = $study->scenario($scenario);
        $cast = [];

        foreach (NameDraw::PLACES as $place) {
            $letter = $letters[$place];
            $status = $place === 'focus' ? $statuses[0] : $statuses[1];
            $drawn = $names->at($scenario, $block, $place);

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
