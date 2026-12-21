<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default AI Provider Names
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the AI providers below should be the
    | default for AI operations when no explicit provider is provided
    | for the operation. This should be any provider defined below.
    |
    */

    'default' => 'openai',

    /*
    |--------------------------------------------------------------------------
    | Caching
    |--------------------------------------------------------------------------
    |
    | Below you may configure caching strategies for AI related operations
    | such as embedding generation. You are free to adjust these values
    | based on your application's available caching stores and needs.
    |
    */

    'caching' => [
        'embeddings' => [
            'cache' => false,
            'store' => env('CACHE_STORE', 'database'),
            'individually' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Providers
    |--------------------------------------------------------------------------
    |
    | Below are each of your AI providers defined for this application. Each
    | represents an AI provider and API key combination which can be used
    | to perform tasks like text, image, and audio creation via agents.
    |
    */

    'providers' => [
        'openai' => [
            'driver' => 'openai',
            'key' => env('OPENAI_API_KEY'),
            'url' => env('OPENAI_URL', 'https://api.openai.com/v1'),
            'store' => env('OPENAI_STORE', true),
        ],

        'anthropic' => [
            'driver' => 'anthropic',
            'key' => env('ANTHROPIC_API_KEY'),
            'url' => env('ANTHROPIC_URL', 'https://api.anthropic.com/v1'),

            // Native structured output: the SDK sends the schema as `output_config.format`, which providerOptions() never overwrites.
            // The tool path cannot force a tool while thinking is on.
            'use_native_structured_output' => true,
        ],

        'gemini' => [
            'driver' => 'gemini',
            'key' => env('GEMINI_API_KEY'),
            'url' => env('GEMINI_URL', 'https://generativelanguage.googleapis.com/v1beta/'),
        ],

        // Exploration channel, not a replacement for 'openai': a self-hosted
        // OmniRoute gateway speaking Chat Completions through the SDK's
        // openai-compatible driver. Reachable only through the omniroute-* model
        // keys below, never as a default.
        'omniroute' => [
            'driver' => 'openai-compatible',
            'key' => env('OMNIROUTE_API_KEY'),
            'url' => env('OMNIROUTE_URL', 'http://127.0.0.1:20128/v1'),
            // The header name is taken from the OmniRoute docs and not yet
            // verified: check on the first real call that compression is off
            // (the prompt tokens in prompt_logs must match the OpenAI route).
            'headers' => ['x-omniroute-compression' => 'off'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Study Model Registry (not part of the AI SDK's config schema)
    |--------------------------------------------------------------------------
    |
    | Our keys, not laravel/ai's: the selectable models and the preselected one.
    | `default_model` is a registry key, never the SDK's provider `default`.
    |
    */

    'default_model' => env('LLM_DEFAULT_MODEL', 'openai-gpt-5-mini'),

    /*
    | Selectable models: one entry per model, never per provider. The key names the
    | model, the label is what the dropdown shows, and "model" is a literal model id —
    | not an env() placeholder, so a stored key always means the same model and an old
    | run_config stays readable. Adding a model is one line here; the provider dropdown
    | groups the entries by their "provider" on its own (see ModelConfig::providers()).
    |
    | temperature = null means: do not send the parameter. Current Anthropic models and
    | OpenAI reasoning models reject it. reasoning_effort = null means: provider default.
    */
    'models' => [
        'openai-gpt-5' => [
            'label' => 'GPT-5',
            'provider' => 'openai',
            'model' => 'gpt-5',
            'max_output_tokens' => 8000,
            'temperature' => null,
            'reasoning_effort' => env('OPENAI_REASONING_EFFORT', 'low'),
        ],
        'openai-gpt-5-mini' => [
            'label' => 'GPT-5 mini',
            'provider' => 'openai',
            'model' => 'gpt-5-mini',
            'max_output_tokens' => 8000,
            'temperature' => null,
            'reasoning_effort' => env('OPENAI_REASONING_EFFORT', 'low'),
        ],
        'openai-gpt-5-nano' => [
            'label' => 'GPT-5 nano',
            'provider' => 'openai',
            'model' => 'gpt-5-nano',
            'max_output_tokens' => 8000,
            'temperature' => null,
            'reasoning_effort' => env('OPENAI_REASONING_EFFORT', 'low'),
        ],
        // The gateway's Luna models over the paid API key.
        'openai-gpt-5.6-luna' => [
            'label' => 'GPT-5.6 Luna',
            'provider' => 'openai',
            'model' => 'gpt-5.6-luna',
            'max_output_tokens' => 8000,
            'temperature' => null,
            'reasoning_effort' => env('OPENAI_REASONING_EFFORT', 'low'),
        ],
        'openai-gpt-6-luna' => [
            'label' => 'GPT-6 Luna',
            'provider' => 'openai',
            'model' => 'gpt-6-luna',
            'max_output_tokens' => 8000,
            'temperature' => null,
            'reasoning_effort' => env('OPENAI_REASONING_EFFORT', 'low'),
        ],
        'anthropic-opus-5' => [
            'label' => 'Claude Opus 5',
            'provider' => 'anthropic',
            'model' => 'claude-opus-5',
            'max_output_tokens' => 8000,
            'temperature' => null,
            // Anthropic exposes no effort parameter this SDK can set; see
            // StudyAgent::providerOptions(). Configuring one throws.
            'reasoning_effort' => null,
        ],
        'anthropic-haiku-4-5' => [
            'label' => 'Claude Haiku 4.5',
            'provider' => 'anthropic',
            'model' => 'claude-haiku-4-5-20251001',
            'max_output_tokens' => 8000,
            'temperature' => null,
            // No effort parameter, as for the other Anthropic entries.
            'reasoning_effort' => null,
            // The API refuses `thinking: adaptive` on this model (400), so no thinking is sent.
            'adaptive_thinking' => false,
        ],
        'gemini-3.8-flash' => [
            'label' => 'Gemini 3.8 Flash',
            'provider' => 'gemini',
            'model' => 'gemini-3.8-flash',
            'max_output_tokens' => 8000,
            'temperature' => null,
            // Must stay null: Gemini has no effort levels (only a thinkingBudget token
            // count with no verified mapping to one). StudyAgent throws if this is
            // ever set to anything else.
            'reasoning_effort' => null,
        ],
        // Direct ids, never `auto` or a combo: a combo may fall back to another model. `cx/` is the gateway's Codex (ChatGPT account) route.
        'omniroute-gpt-5.6-luna' => [
            'label' => 'GPT-5.6 Luna',
            'provider' => 'omniroute',
            'model' => 'cx/gpt-5.6-luna',
            'max_output_tokens' => 8000,
            'temperature' => null,
            'reasoning_effort' => env('OPENAI_REASONING_EFFORT', 'low'),
        ],
        'omniroute-gpt-5.6-terra' => [
            'label' => 'GPT-5.6 Terra',
            'provider' => 'omniroute',
            'model' => 'cx/gpt-5.6-terra',
            'max_output_tokens' => 8000,
            'temperature' => null,
            'reasoning_effort' => env('OPENAI_REASONING_EFFORT', 'low'),
        ],
        'omniroute-gpt-5.6-sol' => [
            'label' => 'GPT-5.6 Sol',
            'provider' => 'omniroute',
            'model' => 'cx/gpt-5.6-sol',
            'max_output_tokens' => 8000,
            'temperature' => null,
            'reasoning_effort' => env('OPENAI_REASONING_EFFORT', 'low'),
        ],
        'omniroute-gpt-6-luna' => [
            'label' => 'GPT-6 Luna',
            'provider' => 'omniroute',
            'model' => 'cx/gpt-6-luna',
            'max_output_tokens' => 8000,
            'temperature' => null,
            'reasoning_effort' => env('OPENAI_REASONING_EFFORT', 'low'),
        ],
        // Claude through the gateway's Claude Code route (`cc/`); it adds a small fixed prompt prefix.
        // Effort is part of the gateway's model name, so none is sent.
        'omniroute-claude-opus-5' => [
            'label' => 'Claude Opus 5',
            'provider' => 'omniroute',
            'model' => 'cc/claude-opus-5',
            'max_output_tokens' => 8000,
            'temperature' => null,
            'reasoning_effort' => null,
        ],
        'omniroute-claude-sonnet-5' => [
            'label' => 'Claude Sonnet 5',
            'provider' => 'omniroute',
            'model' => 'cc/claude-sonnet-5',
            'max_output_tokens' => 8000,
            'temperature' => null,
            'reasoning_effort' => null,
        ],
        'omniroute-claude-fable-5' => [
            'label' => 'Claude Fable 5',
            'provider' => 'omniroute',
            'model' => 'cc/claude-fable-5',
            'max_output_tokens' => 8000,
            'temperature' => null,
            'reasoning_effort' => null,
        ],
        'omniroute-claude-haiku-4-5' => [
            'label' => 'Claude Haiku 4.5',
            'provider' => 'omniroute',
            'model' => 'cc/claude-haiku-4-5-20251001',
            'max_output_tokens' => 8000,
            'temperature' => null,
            'reasoning_effort' => null,
        ],
    ],

];
