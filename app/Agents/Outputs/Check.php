<?php

declare(strict_types=1);

namespace App\Agents\Outputs;

use InvalidArgumentException;

final class Check
{
    public function __construct(
        public readonly string $command,
        public readonly string $result,
    ) {}

    public static function fromArray(array $raw): self
    {
        $command = (string) ($raw['command'] ?? '');
        $result  = (string) ($raw['result'] ?? '');
        if ($command === '') {
            throw new InvalidArgumentException("Check 'command' must be a non-empty string.");
        }
        if ($result === '') {
            throw new InvalidArgumentException("Check 'result' must be a non-empty string.");
        }
        return new self($command, $result);
    }

    public function toString(): string
    {
        return "{$this->command} → {$this->result}";
    }
}
