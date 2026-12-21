<?php

namespace Tests\Feature\Study\Dummy;

use App\Livewire\Study\StandardDashboard;
use App\Services\Study\Studies\Study;
use InvalidArgumentException;

/**
 * A study of another design (two batches, five agents, no focus, duo, block or scenario) that
 * implements only Study. No code outside tests/ knows it.
 */
final class DummyStudy implements Study
{
    public function name(): string
    {
        return 'dummy';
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
