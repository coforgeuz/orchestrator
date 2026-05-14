<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Models\Run;
use App\Models\TaskRun;
use App\Models\TelegramRecipient;
use App\Support\AiTeamLog;
use App\Support\Settings;
use Throwable;

/**
 * High-level facade over TelegramClient. Reads the master switch and the
 * per-event flags, fans out one sendMessage per enabled recipient, and
 * swallows transport errors so a Telegram outage never breaks the
 * orchestration loop.
 */
final class TelegramNotifier
{
    public function __construct(private readonly TelegramClient $client) {}

    /**
     * @param  array<string, string>  $prUrls  working-dir => PR URL (FinalizeRun shape)
     */
    public function notifyRunCompleted(Run $run, array $prUrls = []): void
    {
        if (! $this->gate('telegram_notify_completed')) {
            return;
        }

        $project = $run->project?->name ?? 'unknown project';
        $lines = [
            'ai-team: run COMPLETED',
            "Issue: {$run->issue_key}",
            "Project: {$project}",
            "Run id: {$run->id}",
        ];
        foreach ($this->formatPrLines($prUrls) as $line) {
            $lines[] = $line;
        }

        $this->fanOut(implode("\n", $lines), [
            'action' => 'telegram.notify_completed',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
        ]);
    }

    /**
     * @param  array<string, string>  $prUrls  working-dir => PR URL (FinalizeRun shape)
     */
    public function notifyRunFailed(Run $run, ?TaskRun $task = null, ?string $reason = null, array $prUrls = []): void
    {
        if (! $this->gate('telegram_notify_failed')) {
            return;
        }

        $project = $run->project?->name ?? 'unknown project';
        $lines = [
            'ai-team: run FAILED',
            "Issue: {$run->issue_key}",
            "Project: {$project}",
            "Run id: {$run->id}",
        ];
        if ($task !== null) {
            $lines[] = "Failed task: {$task->task_id} ({$task->role})";
        }
        if ($reason !== null && $reason !== '') {
            $lines[] = 'Reason: '.mb_substr($reason, 0, 800);
        }
        foreach ($this->formatPrLines($prUrls) as $line) {
            $lines[] = $line;
        }

        $this->fanOut(implode("\n", $lines), [
            'action' => 'telegram.notify_failed',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
            'task_run_id' => $task?->id,
        ]);
    }

    /**
     * Renders the PR section for completed/failed messages. Empty array
     * yields no lines so the existing message shape stays intact for
     * PM-only runs or runs that produced nothing on disk.
     *
     * @param  array<string, string>  $prUrls
     * @return list<string>
     */
    private function formatPrLines(array $prUrls): array
    {
        $urls = array_values(array_filter(array_map('strval', $prUrls), static fn (string $u): bool => $u !== ''));
        if ($urls === []) {
            return [];
        }
        if (count($urls) === 1) {
            return ['', 'PR: '.$urls[0]];
        }

        $lines = ['', 'PRs:'];
        foreach ($urls as $url) {
            $lines[] = '- '.$url;
        }

        return $lines;
    }

    public function notifyRunPaused(Run $run, string $role, string $question): void
    {
        if (! $this->gate('telegram_notify_paused')) {
            return;
        }

        $project = $run->project?->name ?? 'unknown project';
        $text = "ai-team: run PAUSED — clarification requested\n"
            ."Issue: {$run->issue_key}\n"
            ."Project: {$project}\n"
            ."Run id: {$run->id}\n"
            ."Role: {$role}\n\n"
            .'Question: '.mb_substr($question, 0, 800);

        $this->fanOut($text, [
            'action' => 'telegram.notify_paused',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
            'role' => $role,
        ]);
    }

    /**
     * Returns true when the master switch AND the given per-event flag are
     * both on. Either being off is a no-op (no recipient lookup, no send).
     */
    private function gate(string $eventKey): bool
    {
        if (! Settings::bool('telegram_enabled', false)) {
            return false;
        }

        return Settings::bool($eventKey, true);
    }

    /**
     * @param  array<string, mixed>  $logContext
     */
    private function fanOut(string $text, array $logContext): void
    {
        $recipients = TelegramRecipient::where('enabled', true)->get();
        if ($recipients->isEmpty()) {
            return;
        }

        foreach ($recipients as $recipient) {
            try {
                $this->client->sendMessage((int) $recipient->chat_id, $text);
            } catch (Throwable $e) {
                AiTeamLog::warning('[ai-team] telegram send failed', $logContext + [
                    'chat_id' => (int) $recipient->chat_id,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }
    }
}
