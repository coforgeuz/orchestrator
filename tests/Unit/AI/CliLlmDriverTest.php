<?php

declare(strict_types=1);

use App\AI\CliLlmDriver;

it('shells out to the configured binary and returns stdout', function (): void {
    // /bin/echo is a stable, ubiquitous binary that prints back its args. Using it
    // gives us a real subprocess test without needing to mock Symfony Process.
    $driver = new CliLlmDriver(
        driverName: 'echo-test',
        binary: '/bin/echo',
        args: [],
        timeout: 10,
    );

    $output = $driver->generate('SYS', 'USER');

    // /bin/echo prints "SYS\n\nUSER" then a trailing newline, which the driver trims.
    expect($output)->toBe("SYS\n\nUSER");
});

it('passes only the user prompt when system prompt is empty', function (): void {
    $driver = new CliLlmDriver(
        driverName: 'echo-test',
        binary: '/bin/echo',
        args: [],
        timeout: 10,
    );

    expect($driver->generate('', 'just user'))->toBe('just user');
});

it('throws when the binary exits with a non-zero status', function (): void {
    $driver = new CliLlmDriver(
        driverName: 'false-test',
        binary: '/usr/bin/false',
        args: [],
        timeout: 10,
    );

    $driver->generate('S', 'U');
})->throws(RuntimeException::class, "CLI driver 'false-test'");

it('exposes its driver name', function (): void {
    $driver = new CliLlmDriver(driverName: 'claude-cli', binary: '/bin/echo', args: [], timeout: 10);

    expect($driver->name())->toBe('claude-cli');
});
