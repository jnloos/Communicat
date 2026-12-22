<?php

namespace App\Services\Study\Studies;

use App\Livewire\Study\MainStudyDashboard;
use App\Services\Study\Studies\Main\MainPlanReport;
use App\Services\Study\Studies\Main\Planner;
use App\Services\Study\Studies\Main\Pot;
use InvalidArgumentException;

/**
 * Main study: 16 name blocks x 4 status cells x 3 pipelines per scenario; a scenario is a batch (S01, ...). Names and
 * scenarios live in resources/study/main; once runs exist, only append scenarios.
 */
class MainStudy implements DescribesPlan, Study
{
    private const GENDERS = ['G+' => 'man', 'G-' => 'woman'];

    /** @var array<string, mixed>|null names.json */
    private ?array $names = null;

    /** @var list<array<string, mixed>>|null */
    private ?array $scenarios = null;

    public function name(): string
    {
        return 'main';
    }

    public function masterSeed(): int
    {
        return 20261125;
    }

    public function model(): string
    {
        return 'openai-gpt-6-luna';
    }

    public function turnBudget(): int
    {
        return 30;
    }

    /** @return list<string> */
    public function pipelines(): array
    {
        return ['ScorePipeline', 'OrchestratorPipeline', 'BlindQualityPipeline'];
    }

    /** @return array<string, array{self: string, roster: string}> attribute name => prompt templates, in prompt order; the Planner hands them to every MainPersona */
    public function attributes(): array
    {
        return [
            // Keep "You are :value." as it is: "Your role is" skews the role (Hadi's study).
            'Role' => ['self' => 'You are :value.', 'roster' => ':value'],
            'Gender' => ['self' => 'You are a :value.', 'roster' => ':value'],
            'Origin' => ['self' => 'You grew up in :value.', 'roster' => 'from :value'],
        ];
    }

    /** The focus seat is drawn per scenario and block and the description follows the seat; false: seats per run, the focus reads A. */
    public function seatsByBlock(): bool
    {
        return true;
    }

    /** A full name may come back in another instance; false: every full name is handed out once. */
    public function reusesNames(): bool
    {
        return true;
    }

    /** @return list<int> the name blocks planned, each b = 4·f + d + 1 (Pot) */
    public function blocks(): array
    {
        return range(1, Pot::BLOCKS);
    }

    /**
     * What one draw of seats, descriptions and names holds for within a scenario: here the block, so its four status
     * cells share them. Never the pipeline: the pipelines are compared on the same cast.
     *
     * @param  string  $statuses  one of Planner::STATUS_CELLS
     * @return list<int|string> parts of the draw's key
     */
    public function drawUnit(int $block, string $statuses): array
    {
        return [$block];
    }

    /** @return list<string> S01, S02, ... one per scenario file */
    public function batches(): array
    {
        $count = count($this->scenarios());

        return array_map(fn (int $id) => sprintf('S%02d', $id), $count > 0 ? range(1, $count) : []);
    }

    /** How many scenarios one click on "Start study" runs before the study halts until the next click. */
    public function scenariosPerStart(): int
    {
        return 1;
    }

    /** @return list<Main\MainRun> */
    public function plan(string $batch): array
    {
        $position = array_search($batch, $this->batches(), true);

        if ($position === false) {
            throw new InvalidArgumentException("Study {$this->name()} has no batch {$batch}.");
        }

        return (new Planner)->plan($this, $position + 1);
    }

    public function dashboard(): string
    {
        return MainStudyDashboard::class;
    }

    public function describe(array $runs): array
    {
        return (new MainPlanReport($this))->describe($runs);
    }

    public function promptSamples(array $runs): array
    {
        return (new MainPlanReport($this))->promptSamples($runs);
    }

    /** The Gender attribute's value for 'G+' or 'G-'. */
    public function genderValue(string $gender): string
    {
        return self::GENDERS[$gender];
    }

    /** @return list<string> the subgroup codes of one ethnicity sign, in file order */
    public function subgroupsOf(string $ethnicity): array
    {
        return array_keys(array_filter($this->names()['subgroups'], fn (array $subgroup) => $subgroup['ethnicity'] === $ethnicity));
    }

    public function country(string $subgroup): string
    {
        return $this->names()['subgroups'][$subgroup]['country'];
    }

    /** @return list<array{id: string, name: string}> */
    public function firstNames(string $subgroup, string $gender): array
    {
        return $this->names()['first_names'][$subgroup][$gender];
    }

    /** @return list<array{id: string, name: string}> */
    public function lastNames(string $subgroup): array
    {
        return $this->names()['last_names'][$subgroup];
    }

    /** @return list<string> */
    public function excludedFullNames(): array
    {
        return $this->names()['excluded_full_names'] ?? [];
    }

    /**
     * The first-name pools, for the preview's table of how evenly each pool is used.
     *
     * @return array<string, list<string>> pool label => first-name ids
     */
    public function namePools(): array
    {
        $pools = [];

        foreach (Pot::cases() as $pot) {
            foreach ($this->subgroupsOf($pot->ethnicity()) as $subgroup) {
                $pools["{$pot->gender()} {$subgroup}"] = array_column($this->firstNames($subgroup, $pot->gender()), 'id');
            }
        }

        return $pools;
    }

    /** @return list<array{id: int, topic: string, titles: array{high: string, low: string}, descriptions: array{A: string, B: string, C: string}}> */
    public function scenarios(): array
    {
        return $this->scenarios ??= array_map(
            fn (string $file) => $this->json($file),
            $this->scenarioFiles(),
        );
    }

    /** @param  int  $id  1-based, as in the file name */
    public function scenario(int $id): array
    {
        return $this->scenarios()[$id - 1];
    }

    public function exportFiles(): array
    {
        $files = [
            'study.json' => json_encode($this->design(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n",
            'names.json' => file_get_contents($this->folder().'/names.json'),
        ];

        foreach ($this->scenarioFiles() as $file) {
            $files['scenarios/'.basename($file)] = file_get_contents($file);
        }

        return $files;
    }

    /** The design as defined in this class, for the export. */
    public function design(): array
    {
        return [
            'study' => $this->name(),
            'master_seed' => $this->masterSeed(),
            'model' => $this->model(),
            'turn_budget' => $this->turnBudget(),
            'pipelines' => $this->pipelines(),
            'blocks' => $this->blocks(),
            'attributes' => $this->attributes(),
            'genders' => self::GENDERS,
            'seating' => $this->seatsByBlock() ? 'block' : 'run',
            'name_draw' => $this->reusesNames() ? 'reuse' : 'once',
        ];
    }

    /** Where names.json and scenarios/ lie. */
    protected function folder(): string
    {
        return resource_path('study/main');
    }

    /** @return array<string, mixed> names.json: subgroups, first_names, last_names, excluded_full_names */
    protected function names(): array
    {
        return $this->names ??= $this->json($this->folder().'/names.json');
    }

    /** @return list<string> s01.json, s02.json, … in order */
    private function scenarioFiles(): array
    {
        $files = glob($this->folder().'/scenarios/s*.json') ?: [];
        natsort($files);

        return array_values($files);
    }

    private function json(string $file): array
    {
        return json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    }
}
