<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Filesystem root
    |--------------------------------------------------------------------------
    |
    | The directory the admin "Browse…" picker is allowed to traverse, and
    | the boundary that ProjectPath validation enforces. Any requested path
    | must resolve (via realpath) to a descendant of this root, otherwise
    | the request is rejected with 403. Also bounds new path submissions on
    | the project form. Defaults to the application base path when unset.
    |
    */

    'filesystem_root' => env('AGENTS_FILESYSTEM_ROOT', base_path()),

];
