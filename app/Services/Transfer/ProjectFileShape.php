<?php

namespace App\Services\Transfer;

use App\Discussion\Values\AttributeVisibility;
use Illuminate\Support\Facades\Validator;

/**
 * Checks a project file's fields have the types ProjectWriter reads, before
 * anything decides on or writes the project. A wrong type then fails the
 * project with "could not be read" instead of an unexpected error from deep
 * inside the write. Fields whose content is free (run_config, selection,
 * payload, config) are only checked to be objects where the import reads into
 * them.
 */
final class ProjectFileShape
{
    /** @throws UnreadableEntry with the first finding */
    public static function check(mixed $data): void
    {
        $data = EntryFields::entry($data);
        $validator = Validator::make($data, self::rules());

        if ($validator->fails()) {
            throw new UnreadableEntry($validator->errors()->first());
        }

        self::visibility($data);
    }

    /** Texts may be any scalar, as EntryFields::text() reads them; numbers are whole; times must parse. */
    private static function rules(): array
    {
        $text = ['nullable', fn (string $field, mixed $value, \Closure $fail) => is_scalar($value) || $fail("The field {$field} is not a text.")];
        $number = ['nullable', 'integer'];
        $time = [...$text, 'date'];
        $list = ['nullable', 'array'];
        $entry = ['array'];

        return [
            ...array_fill_keys(['uuid', 'title', 'description', 'pipeline', 'model', 'long_term_memory'], $text),
            ...array_fill_keys(['seed', 'turn_budget', 'summarize_threshold', 'summarize_oldest', 'summarized_until_message'], $number),
            'created_at' => $time,
            ...array_fill_keys(['run_config', 'tags', 'expert_ids', 'seats', 'messages', 'summaries', 'jobs'], $list),
            'expert_ids.*' => $text,

            'seats.*' => $entry,
            'seats.*.expert' => ['required', ...$text],
            'seats.*.seat' => $number,

            'messages.*' => $entry,
            'messages.*.key' => ['required', 'integer'],
            ...array_fill_keys(['messages.*.content', 'messages.*.expert', 'messages.*.addressee'], $text),
            'messages.*.job' => $number,
            'messages.*.created_at' => $time,

            'summaries.*' => $entry,
            'summaries.*.expert' => ['required', ...$text],
            'summaries.*.content' => $text,
            'summaries.*.updated_at' => $time,

            'jobs.*' => $entry,
            'jobs.*.key' => ['required', 'integer'],
            ...array_fill_keys(['jobs.*.job_class', 'jobs.*.status', 'jobs.*.error', 'jobs.*.expert'], $text),
            ...array_fill_keys(['jobs.*.turn_index', 'jobs.*.seat', 'jobs.*.words', 'jobs.*.chars', 'jobs.*.thought_words', 'jobs.*.thought_chars', 'jobs.*.reasoning_tokens'], $number),
            ...array_fill_keys(['jobs.*.started_at', 'jobs.*.finished_at'], $time),
            'jobs.*.selection' => $list,
            'jobs.*.prompts' => $list,

            'jobs.*.prompts.*' => $entry,
            ...array_fill_keys(array_map(fn (string $field) => "jobs.*.prompts.*.{$field}", ['label', 'model', 'prompt', 'response', 'provider', 'checkpoint', 'model_served', 'purpose', 'expert', 'reasoning', 'status', 'error']), $text),
            ...array_fill_keys(array_map(fn (string $field) => "jobs.*.prompts.*.{$field}", ['latency_ms', 'tokens_in', 'tokens_out', 'tokens_reasoning', 'tokens_cached']), $number),
            'jobs.*.prompts.*.created_at' => $time,
        ];
    }

    /**
     * The visibility is an object {attribute name: level}; a single level as
     * text is the format of the first bundles and means every attribute.
     */
    private static function visibility(array $data): void
    {
        $visibility = $data['attribute_visibility'] ?? null;

        if ($visibility === null) {
            return;
        }

        if (is_string($visibility)) {
            $levels = [$visibility];
        } elseif (! is_array($visibility) || ($visibility !== [] && array_is_list($visibility))) {
            throw new UnreadableEntry('The field attribute_visibility is not an object of attribute names and levels.');
        } else {
            $levels = $visibility;
        }

        foreach ($levels as $level) {
            if (! is_string($level) || AttributeVisibility::tryFrom($level) === null) {
                throw new UnreadableEntry('The field attribute_visibility is not a known visibility.');
            }
        }
    }
}
