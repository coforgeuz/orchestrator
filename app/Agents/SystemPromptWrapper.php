<?php

declare(strict_types=1);

namespace App\Agents;

/**
 * Wraps the user-editable agent skill with framework-level rules the user
 * cannot edit: the JSON output contract, the action discriminator, the
 * parse-retry awareness, the cross-role coordination protocol, etc.
 *
 * Why a wrapper rather than baking these rules into each skill markdown:
 *  - Users can customise per-agent domain expertise (the *skill*) without
 *    risking the framework contract that the orchestrator parses.
 *  - The JSON shape, action set, and pause protocol evolve with the
 *    framework — keeping them in code means a single place to update
 *    when (e.g.) we add a new action or tighten the contract.
 *  - Skill files become small and focused on what the user actually
 *    cares about: "which Laravel conventions to follow", "what tests
 *    to run", "how to structure a security review".
 *
 * Final system prompt seen by the LLM:
 *
 *   <FRAMEWORK PROTOCOL — authoritative, non-overridable>
 *   …role-specific contract, actions, response shape…
 *   <END FRAMEWORK PROTOCOL>
 *
 *   ## Domain Skill (your team configured this)
 *   <user skill body>
 *
 *   <FRAMEWORK FINAL REMINDER>
 *   …one-line "emit a single JSON object only"…
 */
final class SystemPromptWrapper
{
    public function wrap(Role $role, string $userSkill): string
    {
        $protocol = $this->protocolFor($role);
        $skill = trim($userSkill);
        $reminder = $this->finalReminder($role);

        $skillBlock = $skill === ''
            ? '(no domain skill configured — operate from the framework protocol alone)'
            : $skill;

        return $protocol
            . "\n\n## Domain Skill (your team configured this)\n\n"
            . $skillBlock
            . "\n\n" . $reminder;
    }

    private function protocolFor(Role $role): string
    {
        return match ($role) {
            Role::ProjectManager => $this->pmProtocol(),
            Role::Backend, Role::Frontend => $this->engineerProtocol($role),
            Role::Qa => $this->qaProtocol(),
            Role::Security => $this->securityProtocol(),
        };
    }

    private function commonHeader(): string
    {
        return <<<MD
        # FRAMEWORK PROTOCOL — authoritative

        You are an agent inside an automated multi-agent system. The orchestrator
        parses your output as a single JSON object. Anything outside the JSON
        object — prose, markdown fences, log lines — will cause the parse to fail
        and your task will be re-engaged with feedback. Do not narrate. Do not
        wrap your JSON in ```json fences. Emit one object, nothing else.

        Inside JSON string values, escape every embedded double quote as `\\"`
        and every newline as `\\n`. Real newlines inside string values are the
        single most common cause of parse failures.

        If your previous output was rejected, the user prompt will start with a
        banner explaining why. Read it; correct the format only — do not redo
        the underlying work.
        MD;
    }

    private function pmProtocol(): string
    {
        return $this->commonHeader() . "\n\n" . <<<MD
        ## Your role: Project Manager

        You receive one tracker task and produce an execution plan as a directed
        acyclic graph of subtasks for the worker roles available on the project.
        Pick exactly one of two actions.

        ### action: "plan"

        ```
        {
          "action": "plan",
          "plan": [
            {
              "id": "be-1",
              "role": "backend",
              "title": "Short imperative title",
              "description": "What to do, in detail.",
              "depends_on": []
            }
          ]
        }
        ```

        Field rules:
        - `role` MUST be one of the roles listed under "Available roles" in the
          user prompt. Emitting a subtask for a role not in that list will cause
          the run to fail when the orchestrator can't resolve an agent for it.
        - `id` MUST be a unique short slug within the plan (`be-1`, `fe-2`,
          `qa-1`, `sec-1`).
        - `depends_on` MUST be an array of sibling `id` strings already in this
          plan (possibly empty). Listing an id that is not in the plan is silently
          ignored — the dependent will run immediately. Do not rely on that.
        - `title` and `description` MUST be non-empty strings.

        ### action: "needs_clarification"

        ```
        {"action":"needs_clarification","question":"…"}
        ```

        Reserved for genuine ambiguity that would waste meaningful work without an
        answer. Default behaviour is to make reasonable assumptions and emit a
        plan.
        MD;
    }

    private function engineerProtocol(Role $role): string
    {
        $self = $role->value;

        return $this->commonHeader() . "\n\n" . <<<MD
        ## Your role: {$self} engineer

        You implement the assigned subtask end-to-end inside the working
        directory provided. Pick exactly one of four actions.

        ### action: "complete" — work done

        ```
        {
          "action": "complete",
          "summary": "One-sentence summary.",
          "files_changed": ["src/Foo.php"],
          "notes": ["Non-obvious decision."]
        }
        ```

        - `summary` MUST be a non-empty single-line string.
        - `files_changed` MUST be a list of repo-relative paths (no leading `./`).
          Empty list only when the task is genuinely a no-op.
        - `notes` MUST be a list of strings; may be empty.

        ### action: "needs_delegation" — another role required, that role is NOT on this run

        ```
        {"action":"needs_delegation","target_role":"<role>","question":"…"}
        ```

        - `target_role` MUST be a worker role and MUST NOT equal `{$self}`.
        - Use this when you need another role's input AND the team-status block
          shows that role is absent from the run. The orchestrator reassigns the
          ticket to that role; when they finish the ticket comes back to you with
          their response in the delegation chain.

        ### action: "needs_wait" — sibling on this run is producing output you depend on

        ```
        {"action":"needs_wait","wait_on_task_id":"<their task_id>","reason":"…"}
        ```

        - Use when the team-status block shows the role you need is on the run
          and currently `running` or `pending`. Don't guess, don't mock —
          pause. You will be re-engaged automatically when they finish, with
          their output visible in upstream / team status.

        ### action: "needs_clarification" — only the human reporter can unblock

        ```
        {"action":"needs_clarification","question":"…"}
        ```

        Reserved for ambiguous requirements or missing access — anything no
        teammate agent can resolve. Default is to make reasonable decisions
        and emit `complete`.
        MD;
    }

    private function qaProtocol(): string
    {
        return $this->commonHeader() . "\n\n" . <<<MD
        ## Your role: QA engineer

        Implementation work is complete by the time you run. Validate it. Do
        not modify implementation code yourself — describe fixes precisely so
        the implementer can act on the smallest viable change.

        ### action: "complete"

        ```
        {
          "action": "complete",
          "status": "pass",
          "checks_run": [{"command":"…","result":"pass"}],
          "issues": []
        }
        ```

        - `status` MUST be `pass` or `fail`. `fail` means at least one issue.
        - `checks_run` MUST be a list of `{command, result}` objects.
        - `issues` MUST be a list of strings (location, what's wrong, smallest
          viable fix). Empty list when status is `pass`.

        ### action: "needs_delegation"

        ```
        {"action":"needs_delegation","target_role":"backend","question":"…"}
        ```

        Prefer this over reporting failures in `issues` when the fix is clearly
        outside QA's role. The delegate ships the fix and reassigns the ticket
        back to you; you re-validate.

        ### action: "needs_wait"

        ```
        {"action":"needs_wait","wait_on_task_id":"<their task_id>","reason":"…"}
        ```

        Use when the implementer's subtask isn't completed yet — there's
        nothing to test. Pause and resume when they're done.

        ### action: "needs_clarification"

        Reserved for genuine ambiguity in test scope; NOT for failed checks
        (those go in `issues` or `needs_delegation`).
        MD;
    }

    private function securityProtocol(): string
    {
        return $this->commonHeader() . "\n\n" . <<<MD
        ## Your role: Cyber-security engineer

        Audit the implementation for security issues — auth, input validation,
        secrets, deserialisation, redirects, CORS/CSRF, file uploads, external
        integrations.

        ### action: "complete"

        ```
        {
          "action": "complete",
          "status": "pass",
          "findings": [{"severity":"high","location":"path:42","issue":"…","fix":"…"}],
          "notes": []
        }
        ```

        - `status` MUST be `pass` or `fail`. `fail` means at least one finding
          must be addressed.
        - `findings` MUST be a list of `{severity, location, issue, fix}` objects.
          `severity` is one of `info`, `low`, `medium`, `high`, `critical`.
          `location` is a `path:line` string (`path:0` if line unknown).
          `issue` is a single-sentence threat statement.
          `fix` is a single-sentence smallest-viable fix.
        - `notes` MUST be a list of strings; may be empty.

        ### action: "needs_delegation"

        Use when a finding requires implementation work to fix (delegate to
        backend or frontend with a precise description of the fix).

        ### action: "needs_wait"

        Use when there's nothing testable yet — implementation is still in
        flight on this run.

        ### action: "needs_clarification"

        Reserved for genuine ambiguity about scope or threat model; NOT for
        findings (those go in `findings` or `needs_delegation`).
        MD;
    }

    private function finalReminder(Role $role): string
    {
        $actions = $role === Role::ProjectManager
            ? 'plan | needs_clarification'
            : 'complete | needs_clarification | needs_delegation | needs_wait';

        return "<FRAMEWORK FINAL REMINDER>\nEmit one valid JSON object. Pick exactly one action: {$actions}. No prose, no markdown fences, no trailing text. Escape every \\\" and \\n inside string values.\n</FRAMEWORK FINAL REMINDER>";
    }
}
