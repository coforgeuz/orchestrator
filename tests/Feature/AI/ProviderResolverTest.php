<?php

declare(strict_types=1);

use App\AI\CliLlmDriver;
use App\AI\PrismLlmDriver;
use App\AI\ProviderResolver;
use App\Models\AiDriver;

it('resolves a CLI driver from the ai_drivers table', function (): void {
    AiDriver::create([
        'name' => 'claude-cli',
        'transport' => 'cli',
        'binary' => 'claude',
        'args' => ['-p'],
        'timeout' => 60,
        'enabled' => true,
    ]);

    $driver = (new ProviderResolver())->resolve('claude-cli');

    expect($driver)->toBeInstanceOf(CliLlmDriver::class);
    expect($driver->name())->toBe('claude-cli');
});

it('resolves an API driver from the ai_drivers table', function (): void {
    AiDriver::create([
        'name' => 'claude-api',
        'transport' => 'api',
        'provider' => 'anthropic',
        'model' => 'claude-opus-4-7',
        'api_key' => 'sk-test',
        'enabled' => true,
    ]);

    $driver = (new ProviderResolver())->resolve('claude-api');

    expect($driver)->toBeInstanceOf(PrismLlmDriver::class);
    expect($driver->name())->toBe('claude-api');
});

it('falls back to the row flagged is_default when no name is given', function (): void {
    AiDriver::create(['name' => 'a', 'transport' => 'cli', 'binary' => 'a', 'enabled' => true]);
    AiDriver::create(['name' => 'b', 'transport' => 'cli', 'binary' => 'b', 'is_default' => true, 'enabled' => true]);

    expect((new ProviderResolver())->resolve(null)->name())->toBe('b');
});

it('throws when no drivers exist', function (): void {
    (new ProviderResolver())->resolve(null);
})->throws(RuntimeException::class, 'No default AI driver');

it('throws on an unknown driver name', function (): void {
    (new ProviderResolver())->resolve('nope');
})->throws(RuntimeException::class, "Unknown or disabled AI driver 'nope'");
