<?php

declare(strict_types=1);

use App\AI\CliLlmDriver;
use App\AI\PrismLlmDriver;
use App\AI\ProviderResolver;

it('resolves a CLI driver from config', function (): void {
    $resolver = new ProviderResolver([
        'default' => 'claude-cli',
        'drivers' => [
            'claude-cli' => [
                'transport' => 'cli',
                'binary'    => 'claude',
                'args'      => ['-p'],
                'timeout'   => 60,
            ],
        ],
    ]);

    $driver = $resolver->resolve('claude-cli');

    expect($driver)->toBeInstanceOf(CliLlmDriver::class);
    expect($driver->name())->toBe('claude-cli');
});

it('resolves an API driver from config', function (): void {
    $resolver = new ProviderResolver([
        'default' => 'claude-api',
        'drivers' => [
            'claude-api' => [
                'transport' => 'api',
                'provider'  => 'anthropic',
                'model'     => 'claude-opus-4-7',
                'api_key'   => 'sk-test',
            ],
        ],
    ]);

    $driver = $resolver->resolve('claude-api');

    expect($driver)->toBeInstanceOf(PrismLlmDriver::class);
    expect($driver->name())->toBe('claude-api');
});

it('falls back to the default driver when name is null or empty', function (): void {
    $resolver = new ProviderResolver([
        'default' => 'gemini-cli',
        'drivers' => [
            'gemini-cli' => ['transport' => 'cli', 'binary' => 'gemini'],
            'claude-cli' => ['transport' => 'cli', 'binary' => 'claude'],
        ],
    ]);

    expect($resolver->resolve(null)->name())->toBe('gemini-cli');
    expect($resolver->resolve('')->name())->toBe('gemini-cli');
});

it('caches resolved drivers', function (): void {
    $resolver = new ProviderResolver([
        'default' => 'claude-cli',
        'drivers' => ['claude-cli' => ['transport' => 'cli', 'binary' => 'claude']],
    ]);

    expect($resolver->resolve('claude-cli'))->toBe($resolver->resolve('claude-cli'));
});

it('throws on an unknown driver name', function (): void {
    $resolver = new ProviderResolver(['default' => 'x', 'drivers' => []]);

    $resolver->resolve('does-not-exist');
})->throws(RuntimeException::class, "Unknown AI driver 'does-not-exist'");

it('throws when default is missing', function (): void {
    $resolver = new ProviderResolver(['drivers' => []]);

    $resolver->resolve(null);
})->throws(RuntimeException::class, 'No AI driver configured');

it('throws on an unknown transport', function (): void {
    $resolver = new ProviderResolver([
        'default' => 'broken',
        'drivers' => ['broken' => ['transport' => 'carrier-pigeon']],
    ]);

    $resolver->resolve('broken');
})->throws(RuntimeException::class, "invalid transport 'carrier-pigeon'");

it('throws when an api driver references an unknown Prism provider', function (): void {
    $resolver = new ProviderResolver([
        'default' => 'bad',
        'drivers' => ['bad' => ['transport' => 'api', 'provider' => 'not-a-thing', 'model' => 'x']],
    ]);

    $resolver->resolve('bad');
})->throws(RuntimeException::class, "unknown Prism provider 'not-a-thing'");

it('throws when an api driver is missing a model', function (): void {
    $resolver = new ProviderResolver([
        'default' => 'bad',
        'drivers' => ['bad' => ['transport' => 'api', 'provider' => 'anthropic']],
    ]);

    $resolver->resolve('bad');
})->throws(RuntimeException::class, 'missing a model');

it('throws when a cli driver is missing a binary', function (): void {
    $resolver = new ProviderResolver([
        'default' => 'bad',
        'drivers' => ['bad' => ['transport' => 'cli']],
    ]);

    $resolver->resolve('bad');
})->throws(RuntimeException::class, 'missing a binary');
