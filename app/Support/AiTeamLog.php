<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AgentLog;
use App\Models\Run;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Orchestration log facade. Writes structured rows into agent_logs so the
 * admin UI can render them; falls back to Laravel's Log only if the DB
 * write fails (so we never silently swallow operational telemetry).
 *
 * Gated by the `logging_enabled` ai_settings row.
 */
final class AiTeamLog
{
    public static function debug(string $message, array $context = []): void
    {
        self::write('debug', $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    /** @var array<int,int|null> */
    private static array $runProjectCache = [];

    private static function write(string $level, string $message, array $context): void
    {
        if (! self::enabled()) {
            return;
        }

        $runId = self::pull($context, 'run_id');
        $projectId = self::pull($context, 'project_id');
        $taskRunId = self::pull($context, 'task_run_id');
        $agentId = self::pull($context, 'agent_id');
        $agentRole = self::pull($context, 'role') ?? self::pull($context, 'agent_role');
        $issueKey = self::pull($context, 'issue_key');
        $action = self::pull($context, 'action') ?? self::inferAction($message);

        $runIdInt = is_numeric($runId) ? (int) $runId : null;
        $projectIdInt = is_numeric($projectId) ? (int) $projectId : null;
        if ($projectIdInt === null && $runIdInt !== null) {
            $projectIdInt = self::resolveProjectIdForRun($runIdInt);
        }

        $storedMessage = self::stripBrandPrefix($message);

        try {
            AgentLog::create([
                'run_id' => $runIdInt,
                'project_id' => $projectIdInt,
                'task_run_id' => is_numeric($taskRunId) ? (int) $taskRunId : null,
                'agent_id' => is_numeric($agentId) ? (int) $agentId : null,
                'agent_role' => $agentRole !== null ? (string) $agentRole : null,
                'issue_key' => $issueKey !== null ? (string) $issueKey : null,
                'action' => $action !== null ? (string) $action : null,
                'level' => $level,
                'message' => $storedMessage,
                'context' => $context !== [] ? $context : null,
            ]);
        } catch (Throwable $e) {
            Log::log($level, $message, $context + ['_log_persist_error' => $e->getMessage()]);
        }
    }

    /**
     * Drop the legacy `[ai-team]` prefix from a free-form message before
     * it lands in the DB. New rows are clean; older rows are stripped
     * again at display time.
     */
    public static function stripBrandPrefix(string $message): string
    {
        $stripped = preg_replace('/^\s*\[ai-team\]\s*/i', '', $message);

        return $stripped ?? $message;
    }

    private static function resolveProjectIdForRun(int $runId): ?int
    {
        if (array_key_exists($runId, self::$runProjectCache)) {
            return self::$runProjectCache[$runId];
        }

        $projectId = Run::query()->whereKey($runId)->value('project_id');

        return self::$runProjectCache[$runId] = $projectId !== null ? (int) $projectId : null;
    }

    private static function pull(array &$context, string $key): mixed
    {
        if (! array_key_exists($key, $context)) {
            return null;
        }
        $value = $context[$key];
        unset($context[$key]);

        return $value;
    }

    /**
     * Best-effort extraction of an action slug from a free-form message,
     * so legacy call sites still get a tag in the UI without code edits.
     */
    private static function inferAction(string $message): ?string
    {
        $clean = trim(preg_replace('/^\[ai-team\]\s*/', '', $message) ?? '');
        if ($clean === '') {
            return null;
        }
        $first = strtok($clean, ':');
        $first = $first === false ? $clean : $first;
        $slug = strtolower(trim($first));
        $slug = preg_replace('/[^a-z0-9]+/', '_', $slug) ?? '';
        $slug = trim($slug, '_');

        return $slug === '' ? null : substr($slug, 0, 64);
    }

    private static function enabled(): bool
    {
        return Settings::bool('logging_enabled', true);
    }
}
