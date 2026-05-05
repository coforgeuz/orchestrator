<?php

declare(strict_types=1);

namespace App\Agents\Outputs;

use InvalidArgumentException;

final class Finding
{
    public const SEVERITY_CRITICAL = 'critical';
    public const SEVERITY_HIGH     = 'high';
    public const SEVERITY_MEDIUM   = 'medium';
    public const SEVERITY_LOW      = 'low';
    public const SEVERITY_INFO     = 'info';

    private const ALLOWED_SEVERITIES = [
        self::SEVERITY_CRITICAL,
        self::SEVERITY_HIGH,
        self::SEVERITY_MEDIUM,
        self::SEVERITY_LOW,
        self::SEVERITY_INFO,
    ];

    public function __construct(
        public readonly string $severity,
        public readonly string $location,
        public readonly string $issue,
        public readonly string $fix,
    ) {
        if (! in_array($severity, self::ALLOWED_SEVERITIES, true)) {
            throw new InvalidArgumentException(
                "Finding.severity must be one of: " . implode(', ', self::ALLOWED_SEVERITIES) . "; got '{$severity}'."
            );
        }
        foreach (['location' => $location, 'issue' => $issue, 'fix' => $fix] as $field => $val) {
            if ($val === '') {
                throw new InvalidArgumentException("Finding.{$field} must be a non-empty string.");
            }
        }
    }

    public static function fromArray(array $raw): self
    {
        return new self(
            severity: strtolower((string) ($raw['severity'] ?? '')),
            location: (string) ($raw['location'] ?? ''),
            issue:    (string) ($raw['issue'] ?? ''),
            fix:      (string) ($raw['fix'] ?? ''),
        );
    }

    public function toString(): string
    {
        return "[{$this->severity}] {$this->location} — {$this->issue} (fix: {$this->fix})";
    }
}
