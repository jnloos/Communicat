<?php

namespace App\Services\Study\Studies\Main;

use App\Services\Study\Planning\TagSpec;
use App\Services\Study\Studies\Run;
use Ramsey\Uuid\Uuid;

/**
 * Thesis study, see docs/study.md.
 *
 * One planned run of the main study (spec 2.4): which project to open, with whom on which seat.
 * Its uuid derives from the run key, so finding the project again needs no
 * table of its own.
 */
final class MainRun implements Run
{
    /** The tag category names the focus x duo grid of the main dashboard reads. */
    public const FOCUS_CATEGORY = 'focus profile';

    public const DUO_CATEGORY = 'duo profile';

    public readonly string $key;

    public readonly string $uuid;

    /**
     * @param  'h'|'l'  $focusStatus
     * @param  'h'|'l'  $duoStatus
     * @param  array{focus: MainPersona, duo1: MainPersona, duo2: MainPersona}  $personas
     * @param  list<'focus'|'duo1'|'duo2'>  $seats  places in seat order: seat n is $seats[n - 1]
     */
    public function __construct(
        public readonly string $study,
        public readonly int $scenario,
        public readonly int $block,
        public readonly string $focusStatus,
        public readonly string $duoStatus,
        public readonly string $pipeline,
        public readonly int $seed,
        public readonly array $seats,
        public readonly array $personas,
        public readonly string $topic,
        public readonly string $model,
        public readonly int $turnBudget,
        /** 1 for the planned run, 2 up to ReplaceRun::MAX_ATTEMPT for a replacement (study:replace). */
        public readonly int $attempt = 1,
    ) {
        $this->key = self::keyOf($study, $scenario, $block, $focusStatus.$duoStatus, $pipeline).($attempt > 1 ? ":a{$attempt}" : '');
        $this->uuid = self::uuidOf($this->key);
    }

    /** The project uuid of a run key, so a report that only has the key can find the project. */
    public static function uuidOf(string $key): string
    {
        return Uuid::uuid5(Uuid::uuid5(Uuid::NAMESPACE_URL, 'communicat:study:run'), $key)->toString();
    }

    /** `main:s03:b07:hl:ScorePipeline`. A later replacement run appends `:a2`; attempt 1 has no suffix, so its uuid stays. */
    public static function keyOf(string $study, int $scenario, int $block, string $statuses, string $pipeline): string
    {
        return sprintf('%s:s%02d:b%02d:%s:%s', $study, $scenario, $block, $statuses, $pipeline);
    }

    /** The same run again under the key `...:aN`: everything identical, only the key and so the uuid differ. */
    public function withAttempt(int $attempt): static
    {
        return new self($this->study, $this->scenario, $this->block, $this->focusStatus, $this->duoStatus, $this->pipeline, $this->seed,
            $this->seats, $this->personas, $this->topic, $this->model, $this->turnBudget, $attempt);
    }

    /** @return list<MainPersona> in seat order, as OpenProject seats them */
    public function seating(): array
    {
        return array_map(fn (string $place) => $this->personas[$place], $this->seats);
    }

    public function seatOf(string $place): int
    {
        return array_search($place, $this->seats, true) + 1;
    }

    public function focusProfile(): string
    {
        return Pot::focusOf($this->block)->profile($this->focusStatus);
    }

    public function duoProfile(): string
    {
        return Pot::duoOf($this->block)->profile($this->duoStatus);
    }

    /** The handout's cell, `S+|G+|E+ · S−|G+|E−` (focus · duo): one sidebar group per cell and study. */
    public function cell(): string
    {
        return $this->focusProfile().' · '.$this->duoProfile();
    }

    /** `ScorePipeline` → `Score`, as the handout names the pipelines. */
    public function pipelineName(): string
    {
        return preg_replace('/Pipeline$/', '', $this->pipeline);
    }

    /** The researcher's label, `S+|G+|E+ · S−|G+|E− · Score · S03 B07`; it reaches no prompt (partials/project shows the description only). */
    public function title(): string
    {
        // The suffix is the only place a replacement shows in the project row; the key itself is not stored.
        return sprintf('%s · %s · S%02d B%02d', $this->cell(), $this->pipelineName(), $this->scenario, $this->block).($this->attempt > 1 ? " a{$this->attempt}" : '');
    }

    public function key(): string
    {
        return $this->key;
    }

    public function uuid(): string
    {
        return $this->uuid;
    }

    /** `S03`, the scenario's label and the value of its `scenario` tag. */
    public function batch(): string
    {
        return sprintf('S%02d', $this->scenario);
    }

    /** `B07`: the runs of one scenario and name block share their personas, so they are written together. */
    public function unit(): string
    {
        return sprintf('B%02d', $this->block);
    }

    public function group(): string
    {
        return "{$this->cell()} ({$this->study})";
    }

    /** @return array<string, string> tag key => value */
    public function tags(): array
    {
        return [
            'study' => $this->study,
            'scenario' => $this->batch(),
            'block' => $this->unit(),
            'focus' => $this->focusProfile(),
            'duo' => $this->duoProfile(),
            'focus_seat' => (string) $this->seatOf('focus'),
            'pipeline' => $this->pipelineName(),
        ];
    }

    /** @return array<string, TagSpec> tag key => category, in the order the categories are created in */
    public function tagCategories(): array
    {
        // Canonical order P0..P3 x S±: the main dashboard lays out its grid by value position.
        $profiles = [];
        foreach (Pot::cases() as $pot) {
            $profiles[] = $pot->profile('h');
            $profiles[] = $pot->profile('l');
        }

        return [
            'study' => TagSpec::configured('study'),
            'scenario' => TagSpec::configured('batch'),
            'block' => new TagSpec('block'),
            'focus' => new TagSpec(self::FOCUS_CATEGORY, $profiles),
            'duo' => new TagSpec(self::DUO_CATEGORY, $profiles),
            'focus_seat' => new TagSpec('focus seat', ['1', '2', '3']),
            'pipeline' => TagSpec::configured('pipeline'),
        ];
    }

    /** @return array<string, mixed> the project columns OpenProject takes */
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

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'uuid' => $this->uuid,
            ...$this->projectAttributes(),
            'tags' => $this->tags(),
            'seats' => array_map(fn (string $place) => ['place' => $place, ...$this->personas[$place]->toArray()], $this->seats),
        ];
    }
}
