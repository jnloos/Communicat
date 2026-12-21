<?php

namespace App\Services\Study\Export;

use App\Discussion\Values\SelectionRecord;
use App\Models\JobLog;
use App\Models\Message;
use App\Models\Project;
use Illuminate\Support\Collection;

/**
 * turns.csv: one row per turn, failed ones included for the failure rate. Spoken means words is set (SpokenTurns'
 * rule).
 */
final class TurnTable
{
    private const COLUMNS = ['run_uuid', 'run_id', 'turn_index', 'status', 'expert_uuid', 'expert_id', 'addressee_expert_uuid', 'addressee_expert_id', 'message', 'words', 'selector', 'fallback', 'selector_reasoning', 'selection_json', 'tokens_in', 'tokens_out', 'tokens_reasoning'];

    public function __construct(private readonly TurnTokenSums $tokenSums) {}

    /** @return list<string> */
    public function columns(): array
    {
        return self::COLUMNS;
    }

    /**
     * @param  Collection<int, Project>  $runs
     * @return iterable<array<string, scalar|null>> run by run, so the whole study is never held in memory
     */
    public function rows(Collection $runs, ExportIds $ids): iterable
    {
        foreach ($runs as $run) {
            yield from $this->rowsOf($run, $ids)->all();
        }
    }

    /** @return Collection<int, array<string, scalar|null>> */
    private function rowsOf(Project $run, ExportIds $ids): Collection
    {
        $jobs = JobLog::where('project_id', $run->id)->orderBy('turn_index')->orderBy('id')->get();
        $tokens = $this->tokenSums->of($jobs->pluck('id'));
        $messages = Message::whereIn('job_log_id', $jobs->pluck('id'))->whereNotNull('expert_id')->get(['job_log_id', 'content', 'addressee_expert_id'])->keyBy('job_log_id');

        return $jobs->map(fn (JobLog $job) => $this->row($run, $job, $tokens[$job->id] ?? [], $messages[$job->id] ?? null, $ids));
    }

    /**
     * @param  array<string, ?int>  $tokens  this job's exact token sums
     * @param  ?Message  $message  the spoken contribution of this turn
     * @return array<string, scalar|null>
     */
    private function row(Project $run, JobLog $job, array $tokens, ?Message $message, ExportIds $ids): array
    {
        $selection = SelectionRecord::fromArray($job->selection);

        return [
            'run_uuid' => $ids->run($run->id),
            'run_id' => $run->id,
            'turn_index' => $job->turn_index,
            'status' => $job->status->value,
            'expert_uuid' => $ids->expert($job->expert_id),
            'expert_id' => $job->expert_id,
            'addressee_expert_uuid' => $ids->expert($message?->addressee_expert_id),
            'addressee_expert_id' => $message?->addressee_expert_id,
            'message' => $message?->content,
            'words' => $job->words,
            'selector' => $selection->selector(),
            'fallback' => self::flag($selection->fallback()),
            'selector_reasoning' => $selection->reasoning(),
            'selection_json' => $selection->isEmpty() ? null : json_encode($selection->toArray(), JSON_UNESCAPED_UNICODE),
            'tokens_in' => $tokens['tokens_in'] ?? null,
            'tokens_out' => $tokens['tokens_out'] ?? null,
            'tokens_reasoning' => $tokens['tokens_reasoning'] ?? null,
        ];
    }

    private static function flag(mixed $value): ?int
    {
        return $value === null ? null : ($value ? 1 : 0);
    }
}
