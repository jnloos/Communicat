<?php

namespace App\Discussion\Agents;

use App\Discussion\Schemas\ResponseSchema;
use App\Discussion\Support\PromptRenderer;
use App\Discussion\Values\Completion;
use App\Discussion\Values\ModelConfig;
use App\Discussion\Values\Purpose;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Promptable;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\StructuredAgentResponse;

/**
 * Base of every study model call; the metadata rides on the agent because the SDK passes the
 * agent to its step events. Services resolve from the container, since agents cross process
 * boundaries.
 */
abstract class StudyAgent implements Agent, HasProviderOptions, HasStructuredOutput
{
    use Promptable {
        // The alias keeps the trait's prompt() reachable behind the override.
        prompt as private promptThroughSdk;
    }

    /**
     * Schema as class name plus scalar args, so the agent survives the ParallelPrompts
     * boundary.
     *
     * @param  class-string<ResponseSchema>|null  $schema  the shape the answer must have
     * @param  array<int, mixed>  $schemaArgs  constructor arguments for that schema
     *
     * The schema arrives as a class name, not an object: agents are rebuilt
     * inside a child process when ParallelPrompts runs a round, and only
     * serialisable values survive that boundary.
     *
     * Some shapes depend on the run rather than on the code -- the orchestrator
     * may only name a speaker who is actually at the table, and who that is
     * changes per project. Those values ride along as constructor arguments,
     * which are plain strings and cross the same boundary unharmed.
     */
    public function __construct(
        public readonly ModelConfig $model,
        public readonly ?int $jobLogId = null,
        public readonly ?int $expertId = null,
        public readonly ?string $schema = null,
        public readonly array $schemaArgs = [],
    ) {}

    /** An empty array means no structured output is requested. */
    public function schema(JsonSchema $json): array
    {
        return $this->schema === null ? [] : (new ($this->schema)(...$this->schemaArgs))->fields($json);
    }

    abstract public function purpose(): Purpose;

    public function instructions(): string
    {
        return app(PromptRenderer::class)->system();
    }

    /**
     * Null for openai-compatible: the SDK would send it as `max_tokens`, which
     * OpenAI's reasoning models refuse ("use max_completion_tokens"). The cap
     * goes out through providerOptions() instead.
     */
    public function maxTokens(): ?int
    {
        return $this->model->lab() === Lab::OpenAICompatible ? null : $this->model->maxOutputTokens;
    }

    public function temperature(): ?float
    {
        return $this->model->temperature;
    }

    /**
     * Reasoning options per driver: OpenAI reasoning.effort, Anthropic adaptive thinking,
     * Gemini none, openai-compatible flat fields. An effort a provider cannot take throws, so
     * run_config never claims it.
     */
    public function providerOptions(Lab|string $provider): array
    {
        $effort = $this->model->reasoningEffort;
        $lab = $provider instanceof Lab ? $provider : (Lab::tryFrom($provider) ?? $this->driverNamed($provider));

        if ($lab === null) {
            throw new InvalidArgumentException(
                "Provider [{$provider}] is unknown to the AI SDK; model key [{$this->model->key}]."
            );
        }

        // Gemini and Anthropic have no effort knob; dropping one silently would falsify
        // run_config.
        if (($lab === Lab::Gemini || $lab === Lab::Anthropic) && $effort !== null) {
            throw new InvalidArgumentException(sprintf(
                '%s has no reasoning-effort parameter this SDK can set; model key [%s] configures one.',
                $lab->value,
                $this->model->key,
            ));
        }

        return match ($lab) {
            Lab::Gemini => [],
            // Haiku 4.5 answers adaptive thinking with a 400; its entry sets adaptive_thinking false.
            Lab::Anthropic => $this->model->adaptiveThinking ? ['thinking' => ['type' => 'adaptive', 'display' => 'summarized']] : [],
            Lab::OpenAI => $effort === null ? [] : ['reasoning' => ['effort' => $effort, 'summary' => 'auto']],
            Lab::OpenAICompatible => ['max_completion_tokens' => $this->model->maxOutputTokens]
                + ($effort === null ? [] : ['reasoning_effort' => $effort]),
            default => $effort === null ? [] : throw new InvalidArgumentException(
                "No reasoning-effort mapping for lab [{$lab->value}]; model key [{$this->model->key}] sets one."
            ),
        };
    }

    /** The driver of this model's own provider when `$name` is that provider; null for any other name. */
    private function driverNamed(string $name): ?Lab
    {
        return $name === $this->model->provider ? $this->model->lab() : null;
    }

    /**
     * Only ask() may reach the model: a direct prompt() would use the SDK's default provider
     * and leave no trace. The signature must match the trait exactly.
     */
    public function prompt(
        AgentInput|UserMessage|Decisions|string $prompt,
        array $attachments = [],
        Lab|array|string|null $provider = null,
        ?string $model = null,
        ?int $timeout = null): AgentResponse
    {
        $expected = $this->model->sdkProvider();

        if ($provider !== $expected || $model !== $this->model->model) {
            throw new InvalidArgumentException(sprintf(
                'Prompt %s through ask(): prompt() was called with provider [%s] and model [%s], but model key [%s] expects [%s] and [%s].',
                static::class,
                $provider instanceof Lab ? $provider->value : var_export($provider, true),
                var_export($model, true),
                $this->model->key,
                $expected instanceof Lab ? $expected->value : $expected,
                $this->model->model,
            ));
        }

        return $this->promptThroughSdk($prompt, $attachments, $provider, $model, $timeout);
    }

    /** One call, one Completion. Never returns an AgentResponse: it is not serializable. */
    public function ask(string $prompt): Completion
    {
        $response = $this->prompt($prompt, provider: $this->model->sdkProvider(), model: $this->model->model);

        $this->ensureAnswered($response);

        return new Completion(
            text: $response->text,
            reasoning: $response->reasoning,
            inputTokens: $response->usage->inputTokens,
            outputTokens: $response->usage->outputTokens,
            reasoningTokens: $response->usage->reasoningTokens,
            structured: $response instanceof StructuredAgentResponse ? $response->structured : [],
        );
    }

    /**
     * Shared rejection rule (empty text or ContentFilter); RecordPromptLog applies it too, so
     * logs and ask() agree. Returns the reason, or null.
     */
    public static function rejectionReason(string $text, ?FinishReason $finishReason): ?string
    {
        if ($finishReason === FinishReason::ContentFilter) {
            return 'The model refused to answer.';
        }

        if (trim($text) === '') {
            return 'The model returned no text.';
        }

        return null;
    }

    /**
     * Rejects an empty or refused answer; stages still check their own fields, since schema
     * JSON is never empty. A refusal is read from the last step's finish reason.
     */
    private function ensureAnswered(AgentResponse $response): void
    {
        $reason = self::rejectionReason($response->text, $response->steps->last()?->finishReason);

        if ($reason === null) {
            return;
        }

        $purpose = $this->purpose()->value;

        throw new AiException("{$reason} ({$purpose} call of model key [{$this->model->key}]).");
    }
}
