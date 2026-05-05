<?php

declare(strict_types=1);

namespace App\Agents;

use InvalidArgumentException;

/**
 * Validated value object for a single subtask in the PM's plan.
 *
 * Validation lives here (not in ProjectManagerAgent) so the agent stays
 * focused on prompt orchestration and so the same shape is reusable from
 * a hand-built test fixture or seeder.
 */
final class PlanItem
{
    /**
     * @param  list<string>  $dependsOn
     */
    public function __construct(
        public readonly string $id,
        public readonly Role $role,
        public readonly string $title,
        public readonly string $description,
        public readonly array $dependsOn,
    ) {}

    public static function fromArray(array $raw): self
    {
        foreach (['id', 'role', 'title', 'description'] as $required) {
            if (! isset($raw[$required]) || ! is_string($raw[$required]) || $raw[$required] === '') {
                throw new InvalidArgumentException("PlanItem missing required string field '{$required}'.");
            }
        }

        $role = Role::tryFrom($raw['role']);
        if ($role === null || ! in_array($role, Role::plannableRoles(), true)) {
            throw new InvalidArgumentException(
                "PlanItem role '{$raw['role']}' is not one of: " . implode(', ', Role::plannableValues())
            );
        }

        $deps = $raw['depends_on'] ?? [];
        if (! is_array($deps) || ! array_is_list($deps)) {
            throw new InvalidArgumentException("PlanItem 'depends_on' must be a list of strings.");
        }
        foreach ($deps as $d) {
            if (! is_string($d)) {
                throw new InvalidArgumentException("PlanItem 'depends_on' must be a list of strings.");
            }
        }

        return new self(
            id: $raw['id'],
            role: $role,
            title: $raw['title'],
            description: $raw['description'],
            dependsOn: $deps,
        );
    }

    public function toArray(): array
    {
        return [
            'id'          => $this->id,
            'role'        => $this->role->value,
            'title'       => $this->title,
            'description' => $this->description,
            'depends_on'  => $this->dependsOn,
        ];
    }
}
