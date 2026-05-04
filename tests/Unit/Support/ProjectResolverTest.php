<?php

declare(strict_types=1);

use App\Support\ProjectResolver;

beforeEach(function (): void {
    $this->existingDir = sys_get_temp_dir();
});

it('returns a per-project override when set', function (): void {
    $resolver = new ProjectResolver(defaultPath: '/nope', paths: ['TODO' => $this->existingDir]);

    expect($resolver->resolve('TODO'))->toBe($this->existingDir);
});

it('falls back to the default path when no override is set', function (): void {
    $resolver = new ProjectResolver(defaultPath: $this->existingDir, paths: []);

    expect($resolver->resolve('UNKNOWN'))->toBe($this->existingDir);
});

it('uppercases the project key when looking up overrides', function (): void {
    $resolver = new ProjectResolver(defaultPath: '/nope', paths: ['TODO' => $this->existingDir]);

    expect($resolver->resolve('todo'))->toBe($this->existingDir);
});

it('throws when neither default nor override is configured', function (): void {
    $resolver = new ProjectResolver(defaultPath: null, paths: []);

    $resolver->resolve('TODO');
})->throws(RuntimeException::class, "No working-directory configured");

it('throws when the resolved path does not exist on disk', function (): void {
    $resolver = new ProjectResolver(
        defaultPath: '/this/path/definitely/does/not/exist/12345',
        paths: [],
    );

    $resolver->resolve('TODO');
})->throws(RuntimeException::class, 'does not exist');

it('expands a leading tilde to the home directory', function (): void {
    $home = (string) (getenv('HOME') ?: '');

    if ($home === '' || ! is_dir($home)) {
        test()->markTestSkipped('No HOME directory available.');
    }

    $resolver = new ProjectResolver(defaultPath: '~/', paths: []);

    expect($resolver->resolve('ANY'))->toBe($home . '/');
});
