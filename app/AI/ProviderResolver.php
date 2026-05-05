<?php

declare(strict_types=1);

namespace App\AI;

use App\AI\Contracts\LlmDriver;
use App\AI\Contracts\ProviderRegistry;
use Prism\Prism\Enums\Provider as PrismProvider;
use RuntimeException;

/**
 * Maps a config driver name (e.g. "claude-cli", "gemini-api") onto a
 * concrete LlmDriver. The agent layer asks the resolver and never knows
 * whether it's getting Prism or a CLI — that's the whole point of the
 * abstraction.
 *
 * Adding a new transport: implement LlmDriver, add a `transport` case in
 * make(). Adding a new model on an existing transport: just add a config
 * entry — no code change.
 */
final class ProviderResolver implements ProviderRegistry
{
    /** @var array<string, LlmDriver> */
    private array $cache = [];

    public function __construct(
        private readonly array $config,
    ) {}

    public function resolve(?string $driverName = null): LlmDriver
    {
        $name = $driverName !== null && $driverName !== ''
            ? $driverName
            : (string) ($this->config['default'] ?? '');

        if ($name === '') {
            throw new RuntimeException('No AI driver configured. Set AI_DEFAULT_DRIVER in .env.');
        }

        if (isset($this->cache[$name])) {
            return $this->cache[$name];
        }

        $entry = $this->config['drivers'][$name] ?? null;

        if (! is_array($entry)) {
            throw new RuntimeException("Unknown AI driver '{$name}'. Check config/ai.php.");
        }

        return $this->cache[$name] = $this->make($name, $entry);
    }

    private function make(string $name, array $entry): LlmDriver
    {
        return match ($entry['transport'] ?? null) {
            'api' => $this->makeApi($name, $entry),
            'cli' => $this->makeCli($name, $entry),
            default => throw new RuntimeException(
                "Driver '{$name}' has invalid transport '" . ($entry['transport'] ?? 'null') . "'."
            ),
        };
    }

    private function makeApi(string $name, array $entry): PrismLlmDriver
    {
        $providerName = (string) ($entry['provider'] ?? '');
        $provider = PrismProvider::tryFrom($providerName);

        if ($provider === null) {
            throw new RuntimeException("Driver '{$name}' has unknown Prism provider '{$providerName}'.");
        }

        $model = (string) ($entry['model'] ?? '');

        if ($model === '') {
            throw new RuntimeException("Driver '{$name}' is missing a model.");
        }

        $providerConfig = [];
        if (! empty($entry['api_key'])) {
            $providerConfig['api_key'] = (string) $entry['api_key'];
        }

        return new PrismLlmDriver(
            driverName: $name,
            provider: $provider,
            model: $model,
            providerConfig: $providerConfig,
        );
    }

    private function makeCli(string $name, array $entry): CliLlmDriver
    {
        $binary = (string) ($entry['binary'] ?? '');

        if ($binary === '') {
            throw new RuntimeException("Driver '{$name}' is missing a binary.");
        }

        return new CliLlmDriver(
            driverName: $name,
            binary: $binary,
            args: array_values((array) ($entry['args'] ?? [])),
            timeout: (int) ($entry['timeout'] ?? 600),
        );
    }
}
