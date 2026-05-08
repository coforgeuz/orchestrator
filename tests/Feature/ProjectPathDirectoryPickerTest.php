<?php

declare(strict_types=1);

use App\Models\Project;
use App\Models\TrackerConfig;
use App\Models\User;

function makePickerAdmin(): User
{
    return User::create([
        'name' => 'Admin',
        'email' => 'picker-admin@example.test',
        'password' => 'secret',
    ]);
}

function makePickerProject(): Project
{
    $tracker = TrackerConfig::create(['name' => 't', 'type' => 'jira']);

    return Project::create([
        'name' => 'p',
        'tracker_config_id' => $tracker->id,
        'tracker_project_key' => 'X',
    ]);
}

beforeEach(function (): void {
    $this->pickerRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ai-team-picker-'.bin2hex(random_bytes(4));
    mkdir($this->pickerRoot, 0o755, true);
    config()->set('agents.filesystem_root', $this->pickerRoot);
});

afterEach(function (): void {
    $root = $this->pickerRoot ?? null;
    if (is_string($root) && is_dir($root)) {
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iter as $node) {
            @chmod($node->getPathname(), 0o755);
            $node->isDir() ? @rmdir($node->getPathname()) : @unlink($node->getPathname());
        }
        @rmdir($root);
    }
});

it('lists directories under the configured root', function (): void {
    mkdir($this->pickerRoot.'/alpha');
    mkdir($this->pickerRoot.'/beta');
    mkdir($this->pickerRoot.'/beta/.git');
    file_put_contents($this->pickerRoot.'/ignored.txt', 'no');

    $this->actingAs(makePickerAdmin())
        ->get(route('admin.filesystem.browse', ['path' => $this->pickerRoot]))
        ->assertOk()
        ->assertJsonPath('path', realpath($this->pickerRoot))
        ->assertJsonPath('parent', null)
        ->assertJsonCount(2, 'entries')
        ->assertJsonPath('entries.0.name', 'alpha')
        ->assertJsonPath('entries.1.name', 'beta')
        ->assertJsonPath('entries.1.is_git', true);
});

it('returns 403 when browsing outside the root', function (): void {
    $outside = sys_get_temp_dir();

    $this->actingAs(makePickerAdmin())
        ->get(route('admin.filesystem.browse', ['path' => $outside]))
        ->assertForbidden();
});

it('rejects parent-traversal attempts that escape the root', function (): void {
    mkdir($this->pickerRoot.'/inside');
    $rootReal = realpath($this->pickerRoot);

    // Resolves outside the configured root via "..", into a real existing
    // directory (the parent of the root). Must still be rejected.
    $escape = $rootReal.'/inside/../..';

    $this->actingAs(makePickerAdmin())
        ->get(route('admin.filesystem.browse', ['path' => $escape]))
        ->assertForbidden();
});

it('rejects addPath when the directory does not exist', function (): void {
    $this->actingAs(makePickerAdmin());
    $project = makePickerProject();
    $missing = $this->pickerRoot.'/does-not-exist';

    $this->post(route('admin.projects.paths.store', $project), ['path' => $missing])
        ->assertSessionHasErrors('path');

    expect($project->paths()->count())->toBe(0);
});

it('rejects addPath when the directory is not writable', function (): void {
    if (DIRECTORY_SEPARATOR !== '/') {
        $this->markTestSkipped('Permission semantics differ on this OS.');
    }
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('Running as root — chmod cannot make a directory unwritable.');
    }

    $this->actingAs(makePickerAdmin());
    $project = makePickerProject();

    $readOnly = $this->pickerRoot.'/read-only';
    mkdir($readOnly, 0o500);

    try {
        $this->post(route('admin.projects.paths.store', $project), ['path' => $readOnly])
            ->assertSessionHasErrors('path');

        expect($project->paths()->count())->toBe(0);
    } finally {
        chmod($readOnly, 0o755);
    }
});

it('accepts addPath for an existing writable directory', function (): void {
    $this->actingAs(makePickerAdmin());
    $project = makePickerProject();

    $writable = $this->pickerRoot.'/work';
    mkdir($writable, 0o755);

    $this->post(route('admin.projects.paths.store', $project), [
        'path' => $writable,
        'is_default' => '1',
    ])->assertRedirect();

    expect($project->paths()->count())->toBe(1);
    expect($project->paths()->first()->path)->toBe($writable);
});
