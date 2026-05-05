<?php

declare(strict_types=1);

namespace App\Agents\Roles;

use App\Agents\Agent;

/**
 * Security-focused worker agent. Reviews implementations from backend /
 * frontend agents through a security lens (auth, input validation,
 * secrets, supply chain, OWASP Top 10) and flags concrete remediations.
 *
 * Currently a marker subclass — the system prompt in config/agents.php
 * carries the role-specific behaviour. Override here later if security
 * needs structured output (e.g., a vuln report DTO).
 */
final class CyberSecurityEngineerAgent extends Agent
{
}
