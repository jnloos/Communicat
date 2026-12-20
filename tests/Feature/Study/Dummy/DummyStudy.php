<?php

namespace Tests\Feature\Study\Dummy;

use App\Livewire\Study\StandardDashboard;
use App\Models\PersonaAttribute;
use App\Services\Study\Studies\Study;
use InvalidArgumentException;

/**
 * A study of a different design than the main one: two batches A and B, two runs each, five agents, no focus, duo,
 * block or scenario. It implements Study and nothing else, so it shows what a study needs: no code outside tests/
 * knows it (DummyStudyTest registers it in config('study.studies')).
 */
final class DummyStudy implements Study
{
    public function name(): string
    {
        return 'dummy';
    }

    public function attributes(): array
    {
        return ['Role' => ['self' => PersonaAttribute::ROLE_SELF_TEMPLATE, 'roster' => PersonaAttribute::ROLE_ROSTER_TEMPLATE]];
    }

    public function exportFiles(): array
    {
        return ['study.json' => json_encode(['name' => $this->name(), 'batches' => $this->batches(), 'agents' => DummyRun::AGENTS], JSON_PRETTY_PRINT)."\n"];
    }

    public function batches(): array
    {
        return ['A', 'B'];
    }

    public function plan(string $batch): array
    {
        if (! in_array($batch, $this->batches(), true)) {
            throw new InvalidArgumentException("Study dummy has no batch {$batch}.");
        }

        return [
            new DummyRun($batch, 1, 'ScorePipeline', 'x'),
            new DummyRun($batch, 2, 'OrchestratorPipeline', 'y'),
        ];
    }

    public function dashboard(): string
    {
        return StandardDashboard::class;
    }
}
