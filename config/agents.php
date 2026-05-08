<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Filesystem root
    |--------------------------------------------------------------------------
    |
    | The directory the admin "Browse…" picker is allowed to traverse. Any
    | requested path must resolve (via realpath) to a descendant of this
    | root, otherwise the request is rejected with 403. Defaults to the
    | filesystem root ("/") so working directories can live anywhere on the
    | machine — set AGENTS_FILESYSTEM_ROOT to tighten this in deployments
    | where the admin should be sandboxed.
    |
    */

    'filesystem_root' => env('AGENTS_FILESYSTEM_ROOT', DIRECTORY_SEPARATOR),

];
