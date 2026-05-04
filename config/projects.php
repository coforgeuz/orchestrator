<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Project (working-directory) resolution
|--------------------------------------------------------------------------
| Each Jira project key can map to a different repo on disk. The
| ProjectResolver service uses this config to turn an issue key like
| "TODO-42" into the absolute path the agents should operate in.
|
| - default_path : fallback when no per-project override is set.
| - paths        : keyed by Jira project key (uppercase).
*/

return [

    'default_path' => env('TARGET_PROJECT_PATH'),

    'paths' => [
        // 'TODO' => '/Users/sobirjonovs/Projects/frontend/todo-app-react-typescript',
        // 'API'  => '/Users/sobirjonovs/Projects/php/some-api',
    ],
];
