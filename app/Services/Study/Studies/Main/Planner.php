<?php

namespace App\Services\Study\Studies\Main;

use App\Services\Study\Studies\MainStudy;
use Illuminate\Support\Arr;

/**
 * Plans the main study: the matrix is fixed, names, seats and descriptions are drawn anew on every call. The draw that
 * counts is the one PlanWriter stored. Reads only the study, no database.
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
     * The runs of one scenario (1-based): block, then status cell and pipeline.
     *
     * @return list<MainRun>
     */
    public function plan(MainStudy $study, int $scenario): array
    {
        $names = new NameDraw($study, $scenario);
        $runs = [];

        foreach ($study->blocks() as $block) {
            // Seated by block, the focus seat and the descriptions are drawn once per scenario and block, apart from
            // each other; otherwise seats are drawn per run. Never balanced.
            $blockSeats = $study->seatsByBlock() ? $this->blockSeats() : null;
            $letters = $blockSeats === null ? self::LETTERS_BY_ROLE : array_combine($blockSeats, Arr::shuffle(self::LETTERS));

            foreach (self::STATUS_CELLS as $statuses) {
                $personas = $this->cast($study, $names, $scenario, $block, $statuses, $letters);

                foreach ($study->pipelines() as $pipeline) {
                    $runs[] = $this->run($study, $scenario, $block, $statuses, $pipeline, $blockSeats ?? Arr::shuffle(NameDraw::PLACES), $personas);
                }
            }
        }

        return $runs;
    }

    /**
     * The focus draws its seat, the duo takes the others, duo1 the lower. One draw serves a whole block, so the seat
     * cancels out of the comparisons between its cells and pipelines.
     *
     * @return list<'focus'|'duo1'|'duo2'> places in seat order
     */
    private function blockSeats(): array
    {
        $seats = ['duo1', 'duo2'];
        array_splice($seats, random_int(0, 2), 0, 'focus');

        return $seats;
    }

    /**
     * @param  list<'focus'|'duo1'|'duo2'>  $seats
     * @param  array{focus: MainPersona, duo1: MainPersona, duo2: MainPersona}  $personas
     */
    private function run(MainStudy $study, int $scenario, int $block, string $statuses, string $pipeline, array $seats, array $personas): MainRun
    {
        return new MainRun(
            study: $study->name(),
            scenario: $scenario,
            block: $block,
            focusStatus: $statuses[0],
            duoStatus: $statuses[1],
            pipeline: $pipeline,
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
            $drawn = $names->at($block, $place);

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
