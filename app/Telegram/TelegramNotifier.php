<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Models\Run;
use App\Models\TaskRun;
use App\Models\TelegramRecipient;
use App\Support\AiTeamLog;
use App\Support\Duration;
use App\Support\Settings;
use Throwable;

/**
 * High-level facade over TelegramClient. Reads the master switch, fans
 * out one sendMessage per enabled recipient with parse_mode=HTML, and
 * swallows transport errors so a Telegram outage never breaks the
 * orchestration loop.
 *
 * Messages are HTML — only `<b>`, `<i>`, `<u>`, `<s>`, `<a>`, `<code>`,
 * and `<pre>` are honoured by Telegram; everything dynamic must be
 * escaped with e() to avoid the API rejecting the payload with a 400.
 */
final class TelegramNotifier
{
    public function __construct(private readonly TelegramClient $client) {}

    /**
     * @param  array<string, string>  $prUrls  working-dir => PR URL (FinalizeRun shape)
     */
    public function notifyRunCompleted(Run $run, array $prUrls = []): void
    {
        if (! $this->enabled()) {
            return;
        }

        $lines = [
            '🟢 <b>ai-team — run COMPLETED</b>',
            '',
            ...$this->runHeader($run),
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
        if (! $this->enabled()) {
            return;
        }

        $lines = [
            '🔴 <b>ai-team — run FAILED</b>',
            '',
            ...$this->runHeader($run),
        ];
        if ($task !== null) {
            $lines[] = '<b>Failed task:</b> '.e($task->task_id).' ('.e((string) $task->role).')';
        }
        if ($reason !== null && $reason !== '') {
            $lines[] = '<b>Reason:</b> <code>'.e(mb_substr($reason, 0, 800)).'</code>';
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

    public function notifyRunPaused(Run $run, string $role, string $question): void
    {
        if (! $this->enabled()) {
            return;
        }

        $lines = [
            '⏸ <b>ai-team — run PAUSED</b> (clarification requested)',
            '',
            ...$this->runHeader($run),
            '<b>Role:</b> '.e($role),
            '',
            '<b>Question:</b> '.e(mb_substr($question, 0, 800)),
        ];

        $this->fanOut(implode("\n", $lines), [
            'action' => 'telegram.notify_paused',
            'run_id' => $run->id,
            'issue_key' => $run->issue_key,
            'role' => $role,
        ]);
    }

    /**
     * @return list<string>
     */
    private function runHeader(Run $run): array
    {
        $project = $run->project?->name ?? 'unknown project';

        $lines = [
            '<b>Issue:</b> '.e($run->issue_key),
            '<b>Project:</b> '.e($project),
            '<b>Run id:</b> '.e((string) $run->id),
        ];

        $payload = is_array($run->issue_payload) ? $run->issue_payload : [];
        $title = trim((string) ($payload['title'] ?? ''));
        if ($title !== '') {
            $lines[] = '<b>Title:</b> '.e($title);
        }

        $description = trim((string) ($payload['description'] ?? ''));
        if ($description !== '') {
            $lines[] = '<b>Description:</b> '.e(mb_substr($description, 0, 400));
        }

        $end = in_array($run->status, [
            Run::STATUS_COMPLETED,
            Run::STATUS_FAILED,
            Run::STATUS_STOPPED,
        ], true) ? $run->updated_at : null;

        $lines[] = '<b>Duration:</b> '.e(Duration::humanize($run->created_at, $end));

        return $lines;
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
            return ['', '<b>PR:</b> '.$this->anchor($urls[0])];
        }

        $lines = ['', '<b>PRs:</b>'];
        foreach ($urls as $url) {
            $lines[] = '• '.$this->anchor($url);
        }

        return $lines;
    }

    private function anchor(string $url): string
    {
        return '<a href="'.e($url).'">'.e($url).'</a>';
    }

    /**
     * Master switch — when off, every public method is a no-op. There are
     * no per-event toggles: enabling the integration opts every recipient
     * into completed, failed, and paused events together.
     */
    private function enabled(): bool
    {
        return Settings::bool('telegram_enabled', false);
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
                $this->client->sendMessage((int) $recipient->chat_id, $text, parseMode: 'HTML');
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
