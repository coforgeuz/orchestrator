<?php

declare(strict_types=1);

namespace App\AI\Contracts;

/**
 * Single, narrow contract every model transport conforms to. The agent
 * layer only depends on this — swapping API for CLI (or vice versa) is a
 * config change, not a code change.
 *
 * Tool-use, streaming, and other provider-specific features deliberately
 * sit outside this contract. CLI drivers (claude/gemini/agent) bring their
 * own tool execution; API drivers can be extended later via tool-aware
 * subclasses without changing the agent layer.
 */
interface LlmDriver
{
    /**
     * Run a single non-streaming completion. The driver is responsible for
     * any retry/error policy; on terminal failure it should throw rather
     * than return an empty string.
     */
    public function generate(string $systemPrompt, string $userPrompt, ?string $workingDirectory = null): string;

    public function name(): string;
}
