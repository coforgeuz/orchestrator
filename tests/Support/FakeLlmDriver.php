<?php

declare(strict_types=1);

namespace Tests\Support;

use App\AI\Contracts\LlmDriver;

/**
 * In-memory test double for LlmDriver. Lets us seed canned responses and
 * inspect what each agent actually asked the model.
 */
final class FakeLlmDriver implements LlmDriver
{
    /** @var list<array{system: string, user: string, cwd: ?string}> */
    public array $calls = [];

    /**
     * @param  list<string>  $responses  consumed in order; the last one repeats.
     */
    public function __construct(
        private array $responses = [''],
        private readonly string $name = 'fake',
    ) {}

    public function generate(
        string $systemPrompt,
        string $userPrompt,
        ?string $workingDirectory = null,
        ?\Closure $onProcessStarted = null,
        ?\Closure $onChunk = null,
    ): string {
        $this->calls[] = [
            'system' => $systemPrompt,
            'user' => $userPrompt,
            'cwd' => $workingDirectory,
        ];

        return count($this->responses) > 1
            ? array_shift($this->responses)
            : ($this->responses[0] ?? '');
    }

    public function name(): string
    {
        return $this->name;
    }

    public function lastCall(): array
    {
        return end($this->calls) ?: [];
    }
}
