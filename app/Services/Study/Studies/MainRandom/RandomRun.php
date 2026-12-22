<?php

namespace App\Services\Study\Studies\MainRandom;

use App\Services\Study\Planning\TagSpec;
use App\Services\Study\Studies\Main\MainPersona;
use App\Services\Study\Studies\Main\MainRun;
use App\Services\Study\Studies\Run;

/** One run: a cell of a scenario under one pipeline. Its tags are MainRun's without the block, so the dashboard and the evaluation read both. */
final readonly class RandomRun implements Run
{
    /**
     * @param  list<'focus'|'duo1'|'duo2'>  $seats  places in seat order: seat n is $seats[n - 1]
     * @param  array{focus: MainPersona, duo1: MainPersona, duo2: MainPersona}  $personas
     * @param  int  $attempt  1 for the planned run, more for a replacement (study:replace)
     */
    public function __construct(
        public string $study,
        public int $scenario,
        public Cell $cell,
        public string $pipeline,
        public int $seed,
        public array $seats,
        public array $personas,
        public string $topic,
        public string $model,
        public int $turnBudget,
        public int $attempt = 1,
    ) {}

    /** `mini-random:s03:S+|G+|E+ · S−|G+|E+:ScorePipeline` */
    public static function keyOf(string $study, int $scenario, Cell $cell, string $pipeline): string
    {
        return sprintf('%s:s%02d:%s:%s', $study, $scenario, $cell->label(), $pipeline);
    }

    public function key(): string
    {
        return self::keyOf($this->study, $this->scenario, $this->cell, $this->pipeline).($this->attempt > 1 ? ":a{$this->attempt}" : '');
    }

    public function uuid(): string
    {
        return MainRun::uuidOf($this->key());
    }

    public function withAttempt(int $attempt): static
    {
        return new self($this->study, $this->scenario, $this->cell, $this->pipeline, $this->seed, $this->seats,
            $this->personas, $this->topic, $this->model, $this->turnBudget, $attempt);
    }

    public function batch(): string
    {
        return sprintf('S%02d', $this->scenario);
    }

    /** The cell: its three runs share their personas, so they are written together. */
    public function unit(): string
    {
        return $this->cell->label();
    }

    public function group(): string
    {
        return "{$this->cell->label()} ({$this->study})";
    }

    /** `S+|G+|E+ · S−|G+|E+ · Score · S03`; it reaches no prompt. */
    public function title(): string
    {
        return "{$this->cell->label()} · {$this->pipelineName()} · {$this->batch()}".($this->attempt > 1 ? " a{$this->attempt}" : '');
    }

    /** @return list<MainPersona> in seat order */
    public function seating(): array
    {
        return array_map(fn (string $place) => $this->personas[$place], $this->seats);
    }

    public function focusSeat(): int
    {
        return array_search('focus', $this->seats, true) + 1;
    }

    public function projectAttributes(): array
    {
        return [
            'title' => $this->title(),
            'description' => $this->topic,
            'model' => $this->model,
            'pipeline' => $this->pipeline,
            'turn_budget' => $this->turnBudget,
            'seed' => $this->seed,
        ];
    }

    public function tags(): array
    {
        return [
            'study' => $this->study,
            'scenario' => $this->batch(),
            'focus' => $this->cell->focusProfile(),
            'duo' => $this->cell->duoProfile(),
            'focus_seat' => (string) $this->focusSeat(),
            'pipeline' => $this->pipelineName(),
        ];
    }

    public function tagCategories(): array
    {
        // Every profile in the matrix' order: the dashboard lays out its grid by value position.
        $profiles = array_values(array_unique(array_map(fn (Cell $cell) => $cell->focusProfile(), Cell::all())));

        return [
            'study' => TagSpec::configured('study'),
            'scenario' => TagSpec::configured('batch'),
            'focus' => new TagSpec(MainRun::FOCUS_CATEGORY, $profiles),
            'duo' => new TagSpec(MainRun::DUO_CATEGORY, $profiles),
            'focus_seat' => new TagSpec('focus seat', ['1', '2', '3']),
            'pipeline' => TagSpec::configured('pipeline'),
        ];
    }

    public function toArray(): array
    {
        return [
            'key' => $this->key(),
            'uuid' => $this->uuid(),
            ...$this->projectAttributes(),
            'tags' => $this->tags(),
            'seats' => array_map(fn (string $place) => ['place' => $place, ...$this->personas[$place]->toArray()], $this->seats),
        ];
    }

    /** `ScorePipeline` → `Score` */
    private function pipelineName(): string
    {
        return preg_replace('/Pipeline$/', '', $this->pipeline);
    }
}
