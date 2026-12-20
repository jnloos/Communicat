<?php

namespace Tests\Feature\Study\Dummy;

use App\Services\Study\Planning\TagSpec;
use App\Services\Study\Studies\Run;
use Ramsey\Uuid\Uuid;

/** A run of the dummy study: five agents, one arm (x or y), no focus, duo or scenario. */
final class DummyRun implements Run
{
    public const AGENTS = 5;

    public function __construct(
        private readonly string $batch,
        private readonly int $index,
        private readonly string $pipeline,
        private readonly string $arm,
        private readonly int $attempt = 1,
    ) {}

    public function key(): string
    {
        return "dummy:{$this->batch}:r{$this->index}".($this->attempt > 1 ? ":a{$this->attempt}" : '');
    }

    public function uuid(): string
    {
        return Uuid::uuid5(Uuid::uuid5(Uuid::NAMESPACE_URL, 'communicat:study:run'), $this->key())->toString();
    }

    public function batch(): string
    {
        return $this->batch;
    }

    public function unit(): string
    {
        return 'u';
    }

    public function group(): string
    {
        return "Dummy ({$this->batch})";
    }

    public function title(): string
    {
        return "Dummy {$this->batch}{$this->index}".($this->attempt > 1 ? " a{$this->attempt}" : '');
    }

    public function projectAttributes(): array
    {
        return [
            'title' => $this->title(),
            'description' => 'Should the dummy team ship on Friday?',
            'model' => 'openai-gpt-5-mini',
            'pipeline' => $this->pipeline,
            'turn_budget' => 2,
            'seed' => 100 + $this->index,
        ];
    }

    public function tags(): array
    {
        return ['study' => 'dummy', 'batch' => $this->batch, 'pipeline' => $this->pipeline, 'arm' => $this->arm];
    }

    public function tagCategories(): array
    {
        return [
            'study' => TagSpec::configured('study'),
            'batch' => TagSpec::configured('batch'),
            'pipeline' => TagSpec::configured('pipeline'),
            'arm' => new TagSpec('arm', ['x', 'y']),
        ];
    }

    public function seating(): array
    {
        return array_map(
            fn (int $agent) => new DummyPersona("Dummy Agent {$this->batch}-r{$this->index}-{$agent}", "Agent {$agent} of run {$this->index}.", "Agent {$agent}"),
            range(1, self::AGENTS),
        );
    }

    public function withAttempt(int $attempt): static
    {
        return new self($this->batch, $this->index, $this->pipeline, $this->arm, $attempt);
    }

    public function toArray(): array
    {
        return ['key' => $this->key(), 'uuid' => $this->uuid(), ...$this->projectAttributes(), 'tags' => $this->tags()];
    }
}
