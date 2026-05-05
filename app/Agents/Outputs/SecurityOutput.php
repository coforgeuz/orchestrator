<?php

declare(strict_types=1);

namespace App\Agents\Outputs;

use InvalidArgumentException;

final class SecurityOutput extends AgentOutput
{
    public const STATUS_PASS = 'pass';
    public const STATUS_FAIL = 'fail';

    /**
     * @param  list<Finding>  $findings
     * @param  list<string>   $notes
     */
    public function __construct(
        bool $needsClarification,
        ?string $question,
        public readonly string $status,
        public readonly array $findings,
        public readonly array $notes,
    ) {
        if (! in_array($status, [self::STATUS_PASS, self::STATUS_FAIL, ''], true)) {
            throw new InvalidArgumentException("SecurityOutput.status must be pass|fail, got '{$status}'.");
        }
        parent::__construct($needsClarification, $question);
    }

    public function toText(): string
    {
        if ($this->needsClarification) {
            return 'Needs clarification: ' . ($this->question ?? '');
        }

        $findings = $this->findings === []
            ? '(none)'
            : implode("\n", array_map(static fn (Finding $f): string => "- {$f->toString()}", $this->findings));
        $notes = $this->notes === []
            ? '(none)'
            : implode("\n", array_map(static fn (string $n): string => "- {$n}", $this->notes));

        return "STATUS: {$this->status}\n\nFindings:\n{$findings}\n\nNotes:\n{$notes}";
    }
}
