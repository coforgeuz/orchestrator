<?php

declare(strict_types=1);

namespace App\AI;

use App\AI\Contracts\LlmDriver;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Facades\Prism;
use RuntimeException;

/**
 * Adapts Prism for `transport: api` drivers. Each driver in config/ai.php
 * maps onto a Prism Provider enum and a model id; an optional api_key is
 * injected via providerConfig so we don't depend on Prism's own env names.
 *
 * Tool-use is intentionally not enabled here — see LlmDriver docblock.
 */
final class PrismLlmDriver implements LlmDriver
{
    public function __construct(
        private readonly string $driverName,
        private readonly Provider $provider,
        private readonly string $model,
        private readonly array $providerConfig = [],
    ) {}

    public function generate(
        string $systemPrompt,
        string $userPrompt,
        ?string $workingDirectory = null,
        ?\Closure $onProcessStarted = null,
        ?\Closure $onChunk = null,
    ): string {
        $request = Prism::text()
            ->using($this->provider, $this->model, $this->providerConfig)
            ->withSystemPrompt($systemPrompt)
            ->withPrompt($userPrompt);

        $response = $request->asText();

        $text = trim((string) ($response->text ?? ''));

        if ($text === '') {
            throw new RuntimeException(
                "Prism driver '{$this->driverName}' returned an empty response."
            );
        }

        return $text;
    }

    public function name(): string
    {
        return $this->driverName;
    }
}
