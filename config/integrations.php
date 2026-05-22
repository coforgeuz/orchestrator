<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Claude binary
    |--------------------------------------------------------------------------
    |
    | Absolute path or PATH-resolvable name of the Claude Code CLI binary.
    | Used by the integrations OAuth flow to drive `claude /login` over
    | a piped subprocess.
    |
    */
    'claude_binary' => env('CLAUDE_BINARY', 'claude'),
];
