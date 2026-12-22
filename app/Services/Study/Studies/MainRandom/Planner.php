<?php

namespace App\Services\Study\Studies\MainRandom;

use App\Services\Study\Studies\Main\DrawnName;
use App\Services\Study\Studies\Main\MainPersona;
use App\Services\Study\Studies\MainStudy;
use Illuminate\Support\Arr;

/**
 * The matrix sets status, gender and ethnicity, everything else (names, seats, descriptions) is
 * drawn once per scenario and cell, anew on every call. The pipelines of a cell share the draw, so they are compared on the same cast.
 */
final class Planner
{
    public const PLACES = ['focus', 'duo1', 'duo2'];

    private const LETTERS = ['A', 'B', 'C'];

    /**
     * @param  list<Cell>  $cells
     * @param  int  $scenario  1-based
     * @return list<RandomRun> cell by cell, each with every pipeline
     */
    public function plan(MainStudy $study, array $cells, int $scenario): array
    {
        $names = new NameDeck($study, $scenario);
        $runs = [];

        foreach ($cells as $cell) {
            $seats = Arr::shuffle(self::PLACES);
            $letters = array_combine(self::PLACES, Arr::shuffle(self::LETTERS));
            $personas = $this->cast($study, $cell, $scenario, $names->deal($cell), $letters);

            foreach ($study->pipelines() as $pipeline) {
                $runs[] = new RandomRun(
                    study: $study->name(),
                    scenario: $scenario,
                    cell: $cell,
                    pipeline: $pipeline,
                    seats: $seats,
                    personas: $personas,
                    topic: $study->scenario($scenario)['topic'],
                    model: $study->model(),
                    turnBudget: $study->turnBudget(),
                );
            }
        }

        return $runs;
    }

    /**
     * @param  array<string, DrawnName>  $names  place => name
     * @param  array<string, string>  $letters  place => description letter
     * @return array{focus: MainPersona, duo1: MainPersona, duo2: MainPersona}
     */
    private function cast(MainStudy $study, Cell $cell, int $scenario, array $names, array $letters): array
    {
        $content = $study->scenario($scenario);
        $cast = [];

        foreach (self::PLACES as $place) {
            $cast[$place] = new MainPersona(
                drawn: $names[$place],
                attributes: [
                    'Role' => $content['titles'][$cell->status($place) === 'h' ? 'high' : 'low'],
                    'Gender' => $study->genderValue($names[$place]->gender),
                    'Origin' => $study->country($names[$place]->subgroup),
                ],
                letter: $letters[$place],
                description: $content['descriptions'][$letters[$place]],
                study: $study->name(),
                focus: $place === 'focus',
                attributeTemplates: $study->attributes(),
            );
        }

        return $cast;
    }
}
