<?php

namespace App\Services\StudyExport;

use App\Discussion\Values\CallStatus;
use App\Discussion\Values\Purpose;
use App\Discussion\Values\SelectionRecord;
use App\Models\Expert;
use App\Models\JobLog;
use App\Models\Message;
use App\Models\Project;
use App\Models\PromptLog;
use Illuminate\Support\Collection;

/**
 * turns.csv: one row per turn, failed ones included so the failure rate can
 * be read. A turn counts as spoken when words is set (SpokenTurns' rule).
 * message and thought carry the texts, so the archive holds every discussion.
 */
final class TurnTable
{
    private const COLUMNS = ['run_uuid', 'run_title', 'turn_index', 'status', 'spoken', 'expert_uuid', 'seat', 'addressee_expert_uuid', 'words', 'chars', 'thought_words', 'thought_chars', 'tokens_in', 'tokens_out', 'tokens_reasoning', 'selector', 'fallback', 'tie_broken', 'speaker_bid', 'speaker_bid_fallback', 'speaker_probability', 'speaker_jev_score', 'judge_label', 'selector_reasoning', 'selection_json', 'error', 'message', 'thought'];

    public function __construct(private readonly TurnTokenSums $tokenSums) {}

    /** @return list<string> */
    public function columns(): array
    {
        return self::COLUMNS;
    }

    /**
     * @param  Collection<int, Project>  $runs
     * @return iterable<array<string, scalar|null>> run by run, so the whole study (138,240 turns) is never held at once
     */
    public function rows(Collection $runs): iterable
    {
        $expertUuids = Expert::pluck('uuid', 'id');

        foreach ($runs as $run) {
            yield from $this->rowsOf($run, $expertUuids)->all();
        }
    }

    /**
     * @param  Collection<int, string>  $expertUuids  by expert id
     * @return Collection<int, array<string, scalar|null>>
     */
    private function rowsOf(Project $run, Collection $expertUuids): Collection
    {
        $jobs = JobLog::where('project_id', $run->id)->orderBy('turn_index')->orderBy('id')->get();
        $tokens = $this->tokenSums->of($jobs->pluck('id'));
        $messages = Message::whereIn('job_log_id', $jobs->pluck('id'))->whereNotNull('expert_id')->get(['job_log_id', 'content', 'addressee_expert_id'])->keyBy('job_log_id');
        $thoughts = $this->thoughtsOf($jobs);

        return $jobs->map(fn (JobLog $job) => $this->row($run, $job, $tokens[$job->id] ?? [], $messages[$job->id] ?? null, $thoughts[$job->id] ?? null, $expertUuids));
    }

    /**
     * The speaker's thought of each turn, read back from its Think call: the
     * thought is the 'thought' field of the structured answer. Only turns that
     * measured a thought (thought_words set) get one; the last good call wins.
     *
     * @param  Collection<int, JobLog>  $jobs
     * @return array<int, string> by job log id
     */
    private function thoughtsOf(Collection $jobs): array
    {
        $speakers = $jobs->whereNotNull('thought_words')->pluck('expert_id', 'id');
        $thoughts = [];

        $calls = PromptLog::whereIn('job_log_id', $speakers->keys())
            ->where('purpose', Purpose::Think)
            ->where('status', CallStatus::Ok)
            ->orderBy('id')
            ->get(['job_log_id', 'expert_id', 'response']);

        foreach ($calls as $call) {
            $thought = json_decode($call->response, true)['thought'] ?? null;

            if ((int) $call->expert_id === (int) $speakers[$call->job_log_id] && is_string($thought)) {
                $thoughts[$call->job_log_id] = trim($thought);
            }
        }

        return $thoughts;
    }

    /**
     * @param  array<string, ?int>  $tokens  this job's exact token sums
     * @param  ?Message  $message  the spoken contribution of this turn
     * @param  Collection<int, string>  $expertUuids  by expert id
     * @return array<string, scalar|null>
     */
    private function row(Project $run, JobLog $job, array $tokens, ?Message $message, ?string $thought, Collection $expertUuids): array
    {
        $selection = SelectionRecord::fromArray($job->selection);
        $speakerId = $selection->speakerId() ?? $job->expert_id;
        $bid = $selection->bidOf($speakerId);

        return [
            'run_uuid' => $run->uuid,
            'run_title' => $run->title,
            'turn_index' => $job->turn_index,
            'status' => $job->status->value,
            'spoken' => $job->words === null ? 0 : 1,
            'expert_uuid' => self::uuidOf($expertUuids, $job->expert_id),
            'seat' => $job->seat,
            'addressee_expert_uuid' => self::uuidOf($expertUuids, $message?->addressee_expert_id),
            'words' => $job->words,
            'chars' => $job->chars,
            'thought_words' => $job->thought_words,
            'thought_chars' => $job->thought_chars,
            'tokens_in' => $tokens['tokens_in'] ?? null,
            'tokens_out' => $tokens['tokens_out'] ?? null,
            'tokens_reasoning' => $tokens['tokens_reasoning'] ?? null,
            'selector' => $selection->selector(),
            'fallback' => self::flag($selection->fallback()),
            'tie_broken' => self::flag($selection->tieBroken()),
            'speaker_bid' => $bid['bid'],
            'speaker_bid_fallback' => self::flag($bid['imputed']),
            'speaker_probability' => $selection->speakerProbability($speakerId),
            'speaker_jev_score' => $selection->speakerJevScore($speakerId),
            'judge_label' => $selection->label(),
            'selector_reasoning' => $selection->reasoning(),
            'selection_json' => $selection->isEmpty() ? null : json_encode($selection->toArray(), JSON_UNESCAPED_UNICODE),
            'error' => $job->error,
            'message' => $message?->content,
            'thought' => $thought,
        ];
    }

    /** @param  Collection<int, string>  $expertUuids */
    private static function uuidOf(Collection $expertUuids, mixed $id): ?string
    {
        return $id === null ? null : ($expertUuids[(int) $id] ?? null);
    }

    private static function flag(mixed $value): ?int
    {
        return $value === null ? null : ($value ? 1 : 0);
    }
}
