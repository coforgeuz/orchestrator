<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Orchestration\Contracts\TaskOrchestrator;
use App\Support\AiTeamLog;
use App\Tasks\Contracts\TrackerRegistry;
use App\Tasks\TaskPoller;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('task:poll
    {--tracker= : Tracker name (jira, trello, clickup). Defaults to config(trackers.default).}
    {--once : Run a single poll tick instead of looping.}
    {--interval=5 : Seconds between ticks when looping.}')]
#[Description('Poll the active task tracker for assigned open tasks and dispatch the agent team.')]
final class TaskPollCommand extends Command
{
    public function handle(TrackerRegistry $registry, TaskOrchestrator $orchestrator): int
    {
        $trackerName = (string) $this->option('tracker') ?: null;
        $tracker = $registry->get($trackerName);
        $poller = new TaskPoller($tracker, $orchestrator);

        $interval = (int) $this->option('interval');
        $once = (bool) $this->option('once');

        $this->components->info(sprintf(
            'Polling tracker [%s] every %ds. Press Ctrl+C to stop.',
            $tracker->name(),
            $interval,
        ));

        do {
            try {
                $count = $poller->tick();
                if ($count > 0) {
                    $this->line("[{$tracker->name()}] dispatched {$count} task(s).");
                }
            } catch (Throwable $e) {
                $this->components->error("Poll error: {$e->getMessage()}");
                AiTeamLog::warning("[ai-team] poll error: {$e->getMessage()}", [
                    'tracker'   => $tracker->name(),
                    'exception' => $e::class,
                ]);
            }

            if ($once) {
                break;
            }

            sleep(max(1, $interval));
        } while (true);

        return self::SUCCESS;
    }
}
