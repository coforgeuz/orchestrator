<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Orchestration\Contracts\TaskOrchestrator;
use App\Support\AiTeamLog;
use App\Support\Settings;
use App\Support\SystemLogWriter;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\TaskPoller;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('task:poll
    {--once : Run a single poll tick instead of looping.}
    {--interval= : Seconds between ticks when looping. Defaults to ai_settings.poll_interval (5).}')]
#[Description('Poll all enabled projects for open tasks and dispatch the agent team.')]
final class TaskPollCommand extends Command
{
    public function handle(TrackerRegistry $trackers, TaskOrchestrator $orchestrator): int
    {
        $poller = new TaskPoller($trackers, $orchestrator);

        $interval = (int) ($this->option('interval') ?: Settings::int('poll_interval', 5));
        $once = (bool) $this->option('once');

        $this->components->info("Polling every {$interval}s. Press Ctrl+C to stop.");
        SystemLogWriter::poller('info', "poller started — interval {$interval}s, mode=" . ($once ? 'once' : 'loop'), [
            'interval' => $interval,
            'once'     => $once,
        ], action: 'poller.started');

        do {
            try {
                $count = $poller->tick();
                Settings::set('poller_last_tick', (string) now()->getTimestamp());
                Settings::set('poller_last_dispatched', (string) $count);
                if ($count > 0) {
                    $this->line("dispatched {$count} task(s).");
                    SystemLogWriter::poller('info', "tick dispatched {$count} task(s)", [
                        'dispatched' => $count,
                    ], action: 'poller.tick');
                } else {
                    SystemLogWriter::poller('debug', 'tick: no new tasks', [], action: 'poller.tick');
                }
            } catch (Throwable $e) {
                Settings::set('poller_last_error_at', (string) now()->getTimestamp());
                Settings::set('poller_last_error', mb_substr($e->getMessage(), 0, 500));
                $this->components->error("Poll error: {$e->getMessage()}");
                AiTeamLog::warning("[ai-team] poll error: {$e->getMessage()}", [
                    'exception' => $e::class,
                ]);
                SystemLogWriter::poller('error', "poll error: {$e->getMessage()}", [
                    'exception' => $e::class,
                ], action: 'poller.error');
            }

            if ($once) break;
            sleep(max(1, $interval));
        } while (true);

        SystemLogWriter::poller('info', 'poller stopped', [], action: 'poller.stopped');
        return self::SUCCESS;
    }
}
