<?php

declare(strict_types=1);

namespace App\AI;

use App\AI\Contracts\LlmDriver;
use App\AI\Contracts\ProviderRegistry;
use App\Models\AiDriver;
use Prism\Prism\Enums\Provider as PrismProvider;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Resolves a driver name to a concrete LlmDriver. Driver definitions
 * live in the ai_drivers table; one row per provider/model. Adding
 * a new model = `php artisan ai:driver:add`, no code change.
 */
final class ProviderResolver implements ProviderRegistry
{
    /** @var array<string, LlmDriver> */
    private array $cache = [];

    public function resolve(?string $driverName = null): LlmDriver
    {
        $name = $driverName !== null && $driverName !== '' ? $driverName : null;

        if ($name === null) {
            $default = AiDriver::query()->where('is_default', true)->where('enabled', true)->first()
                ?? AiDriver::query()->where('enabled', true)->orderBy('id')->first();

            if ($default === null) {
                throw new RuntimeException('No default AI driver configured. Add one with `php artisan ai:driver:add`.');
            }

            $name = $default->name;
        }

        if (isset($this->cache[$name])) {
            return $this->cache[$name];
        }

        $row = AiDriver::query()->where('name', $name)->where('enabled', true)->first();

        if ($row === null) {
            throw new RuntimeException("Unknown or disabled AI driver '{$name}'.");
        }

        return $this->cache[$name] = $this->make($row);
    }

    private function make(AiDriver $row): LlmDriver
    {
        return match ($row->transport) {
            'api' => $this->makeApi($row),
            'cli' => $this->makeCli($row),
            default => throw new RuntimeException(
                "Driver '{$row->name}' has invalid transport '{$row->transport}'."
            ),
        };
    }

    private function makeApi(AiDriver $row): PrismLlmDriver
    {
        $provider = PrismProvider::tryFrom((string) $row->provider);
        if ($provider === null) {
            throw new RuntimeException("Driver '{$row->name}' has unknown Prism provider '{$row->provider}'.");
        }

        $model = (string) $row->model;
        if ($model === '') {
            throw new RuntimeException("Driver '{$row->name}' is missing a model.");
        }

        $providerConfig = [];
        $key = (string) $row->api_key;
        if ($key !== '') {
            $providerConfig['api_key'] = $key;
        }

        return new PrismLlmDriver(
            driverName: $row->name,
            provider: $provider,
            model: $model,
            providerConfig: $providerConfig,
        );
    }

    private function makeCli(AiDriver $row): CliLlmDriver
    {
        $binary = trim((string) $row->binary);
        if ($binary === '' || ! $this->isAbsoluteExecutable($binary)) {
            $name = $binary !== '' ? $binary : 'claude';
            $binary = $this->findExecutable($name) ?? $binary ?: $name;
        }

        $args = array_values(array_map('strval', (array) ($row->args ?? [])));
        $args = $this->forceClaudeStreamJson($binary, $args);

        return new CliLlmDriver(
            driverName: $row->name,
            binary: $binary,
            args: $args,
            timeout: (int) ($row->timeout ?: 600),
        );
    }

    /**
     * Stream-json + verbose is mandatory for claude — the live panel and
     * the orchestrator both depend on the structured event stream. The
     * admin form normalises args on save, but a pre-existing DB row may
     * still hold the old arg list, so we force the required flags here
     * (deduping any duplicates the user typed) every time the driver is
     * constructed. Non-claude binaries are left alone.
     */
    private function forceClaudeStreamJson(string $binary, array $args): array
    {
        $base = strtolower(basename($binary));
        if (! str_contains($base, 'claude')) {
            return $args;
        }

        $cleaned = [];
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $a = $args[$i];
            if ($a === '--dangerously-skip-permissions') {
                continue;
            }
            if ($a === '-p' || $a === '--print') {
                continue;
            }
            if ($a === '--verbose') {
                continue;
            }
            if ($a === '--output-format=stream-json') {
                continue;
            }
            if ($a === '--output-format' && $i + 1 < $count && $args[$i + 1] === 'stream-json') {
                $i++;

                continue;
            }
            $cleaned[] = $a;
        }

        return array_values(array_merge($cleaned, [
            '--dangerously-skip-permissions',
            '-p',
            '--output-format', 'stream-json',
            '--verbose',
        ]));
    }

    private function isAbsoluteExecutable(string $path): bool
    {
        return str_starts_with($path, '/') && is_file($path) && is_executable($path);
    }

    private function findExecutable(string $name): ?string
    {
        $home = (string) (getenv('HOME') ?: ($_SERVER['HOME'] ?? ''));
        $extraDirs = array_filter([
            $home !== '' ? $home.'/.local/bin' : null,
            $home !== '' ? $home.'/.local/share/claude/versions' : null,
            $home !== '' ? $home.'/.claude/local' : null,
            '/usr/local/bin',
            '/opt/homebrew/bin',
            '/usr/bin',
        ]);

        $found = (new ExecutableFinder)->find($name, null, $extraDirs);

        return $found ?: null;
    }
}
