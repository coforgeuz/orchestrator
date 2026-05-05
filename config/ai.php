<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| AI driver configuration
|--------------------------------------------------------------------------
| `mode` is the global default (api | cli). Each entry under `drivers`
| describes a concrete provider. A driver name like `claude-api` or
| `gemini-cli` is what the agents.php config references.
|
| The AI\ProviderResolver inspects each driver's `transport` and either
| - hands it to Prism's HTTP-based provider for `transport: api`, or
| - constructs one of our custom CliProvider classes for `transport: cli`.
|
| Adding a new model = add a driver entry. No call-site changes.
*/

return [

    'mode' => env('AI_MODE', 'cli'),

    'default' => env('AI_DEFAULT_DRIVER', 'claude-cli'),

    'drivers' => [

        'claude-api' => [
            'transport' => 'api',
            'provider'  => 'anthropic',
            'model'     => env('ANTHROPIC_MODEL', 'claude-opus-4-7'),
            'api_key'   => env('ANTHROPIC_API_KEY'),
        ],

        'gemini-api' => [
            'transport' => 'api',
            'provider'  => 'gemini',
            'model'     => env('GEMINI_MODEL', 'gemini-2.5-pro'),
            'api_key'   => env('GEMINI_API_KEY'),
        ],

        'claude-cli' => [
            'transport' => 'cli',
            'binary'    => env('CLAUDE_BINARY', 'claude'),
            'args'      => ['--dangerously-skip-permissions', '-p'],
            'timeout'   => (int) env('CLAUDE_CLI_TIMEOUT', 600),
        ],

        'gemini-cli' => [
            'transport' => 'cli',
            'binary'    => env('GEMINI_BINARY', 'gemini'),
            'args'      => ['-p'],
            'timeout'   => (int) env('GEMINI_CLI_TIMEOUT', 600),
        ],

        'agent-cli' => [
            'transport' => 'cli',
            'binary'    => env('AGENT_BINARY', 'agent'),
            'args'      => [],
            'timeout'   => (int) env('AGENT_CLI_TIMEOUT', 600),
        ],
    ],
];
