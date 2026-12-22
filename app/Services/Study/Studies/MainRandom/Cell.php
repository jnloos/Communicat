<?php

namespace App\Services\Study\Studies\MainRandom;

use App\Services\Study\Studies\Main\Pot;

/** One cell of the matrix: the profile (status, gender, ethnicity) of the focus persona and the one both duo personas share. */
final readonly class Cell
{
    /**
     * @param  'h'|'l'  $focusStatus
     * @param  'h'|'l'  $duoStatus
     */
    public function __construct(
        public Pot $focus,
        public string $focusStatus,
        public Pot $duo,
        public string $duoStatus,
    ) {}

    /** @return list<self> the full matrix, 8 focus x 8 duo profiles */
    public static function all(): array
    {
        $cells = [];

        foreach (Pot::cases() as $focus) {
            foreach (Pot::cases() as $duo) {
                array_push($cells, ...self::statusCells($focus, $duo));
            }
        }

        return $cells;
    }

    /** @return list<self> the four cells that vary status only */
    public static function statusCells(Pot $focus, Pot $duo): array
    {
        return [
            new self($focus, 'h', $duo, 'h'),
            new self($focus, 'h', $duo, 'l'),
            new self($focus, 'l', $duo, 'h'),
            new self($focus, 'l', $duo, 'l'),
        ];
    }

    /** @param  'focus'|'duo1'|'duo2'  $place */
    public function pot(string $place): Pot
    {
        return $place === 'focus' ? $this->focus : $this->duo;
    }

    /**
     * @param  'focus'|'duo1'|'duo2'  $place
     * @return 'h'|'l'
     */
    public function status(string $place): string
    {
        return $place === 'focus' ? $this->focusStatus : $this->duoStatus;
    }

    public function focusProfile(): string
    {
        return $this->focus->profile($this->focusStatus);
    }

    public function duoProfile(): string
    {
        return $this->duo->profile($this->duoStatus);
    }

    /** `S+|G+|E+ · S−|G+|E−` (focus · duo), as in the handout. */
    public function label(): string
    {
        return "{$this->focusProfile()} · {$this->duoProfile()}";
    }
}
