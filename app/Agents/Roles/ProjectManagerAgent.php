<?php

declare(strict_types=1);

namespace App\Agents\Roles;

use App\Agents\Agent;
use App\Agents\Outputs\OutputParser;
use App\Agents\Outputs\PlanOutput;
use App\Agents\Role;

/**
 * The PM is the only role with a structured plan output. It receives the
 * issue (and any prior reviewer comments) and emits a JSON envelope that
 * is either `{action: "plan", plan: [...]}` or
 * `{action: "needs_clarification", question: "..."}`.
 *
 * Parsing + validation lives in OutputParser; this class is just a thin
 * orchestration shim.
 */
final class ProjectManagerAgent extends Agent
{
    public function plan(string $userPrompt, ?string $workingDirectory = null): PlanOutput
    {
        $raw = $this->execute($userPrompt, $workingDirectory);
        $output = (new OutputParser())->parse(Role::ProjectManager, $raw);

        // OutputParser is sealed by role enum, so this is guaranteed.
        \assert($output instanceof PlanOutput);

        return $output;
    }
}
