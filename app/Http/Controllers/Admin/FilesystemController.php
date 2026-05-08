<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class FilesystemController extends Controller
{
    /**
     * Browse a directory under the configured filesystem root.
     *
     * Returns the canonical path, its parent (clamped to the root), and an
     * alphabetically sorted list of subdirectories. Files are intentionally
     * omitted — the picker is for choosing a working directory.
     */
    public function browse(Request $request): JsonResponse
    {
        $root = $this->root();
        $requested = $request->query('path');

        if ($requested === null || $requested === '') {
            $resolved = $root;
        } else {
            $resolved = realpath((string) $requested);
            abort_if($resolved === false || ! is_dir($resolved), 403, 'Path is outside the allowed filesystem root.');
        }

        abort_unless($this->isUnderRoot($resolved, $root), 403, 'Path is outside the allowed filesystem root.');

        $entries = [];
        $handle = @opendir($resolved);
        if ($handle !== false) {
            while (($name = readdir($handle)) !== false) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $child = $resolved.DIRECTORY_SEPARATOR.$name;
                if (! is_dir($child)) {
                    continue;
                }
                $entries[] = [
                    'name' => $name,
                    'path' => $child,
                    'is_git' => is_dir($child.DIRECTORY_SEPARATOR.'.git'),
                ];
            }
            closedir($handle);
        }

        usort($entries, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        $parent = null;
        if ($resolved !== $root) {
            $candidate = dirname($resolved);
            if ($this->isUnderRoot($candidate, $root)) {
                $parent = $candidate;
            }
        }

        return response()->json([
            'path' => $resolved,
            'parent' => $parent,
            'root' => $root,
            'entries' => $entries,
        ]);
    }

    private function root(): string
    {
        $configured = (string) config('agents.filesystem_root', base_path());
        $resolved = realpath($configured);

        return $resolved !== false ? $resolved : base_path();
    }

    private function isUnderRoot(string $path, string $root): bool
    {
        $path = rtrim($path, DIRECTORY_SEPARATOR);
        $root = rtrim($root, DIRECTORY_SEPARATOR);
        if ($path === $root) {
            return true;
        }

        return str_starts_with($path.DIRECTORY_SEPARATOR, $root.DIRECTORY_SEPARATOR);
    }
}
