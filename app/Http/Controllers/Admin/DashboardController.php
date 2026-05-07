<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AiDriver;
use App\Models\Project;
use App\Models\Run;
use App\Models\TrackerConfig;
use App\Support\Health;
use App\Support\ProcessControl\ProcessControl;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

final class DashboardController extends Controller
{
    public function __construct(private readonly ProcessControl $processes) {}

    public function index(): View
    {
        $runs = Run::query()
            ->latest('id')
            ->with('project')
            ->paginate(15)
            ->withQueryString();

        return view('admin.dashboard', $this->payload($runs));
    }

    public function health(): JsonResponse
    {
        $runs = Run::query()
            ->latest('id')
            ->with('project')
            ->limit(15)
            ->get();

        $poller = Health::poller();
        $queue  = Health::queue();

        return response()->json([
            'counts' => [
                'projects' => Project::count(),
                'agents'   => Agent::count(),
                'trackers' => TrackerConfig::count(),
                'drivers'  => AiDriver::count(),
            ],
            'control' => [
                'mode'   => $this->processes->mode(),
                'source' => $this->processes->source(),
                'poller' => $this->processes->status('poller'),
                'queue'  => $this->processes->status('queue'),
            ],
            'poller' => [
                'state'             => $poller['state'],
                'message'           => $poller['message'],
                'interval_seconds'  => $poller['interval_seconds'],
                'last_tick'         => $poller['last_tick']?->toIso8601String(),
                'last_tick_human'   => $poller['last_tick']?->toDateTimeString(),
                'last_error'        => $poller['last_error']?->toIso8601String(),
                'last_error_text'   => $poller['last_error_text'],
                'last_dispatched'   => $poller['last_dispatched'],
            ],
            'queue' => [
                'state'              => $queue['state'],
                'message'            => $queue['message'],
                'pending'            => $queue['pending'],
                'reserved'           => $queue['reserved'],
                'failed'             => $queue['failed'],
                'last_tick'          => $queue['last_tick']?->toIso8601String(),
                'last_tick_human'    => $queue['last_tick']?->toDateTimeString(),
                'last_processed'     => $queue['last_processed']?->toIso8601String(),
                'last_failed'        => $queue['last_failed']?->toIso8601String(),
                'last_activity'      => $queue['last_activity']?->toIso8601String(),
            ],
            'runs' => $runs->map(fn (Run $run) => [
                'id'          => $run->id,
                'issue_key'   => $run->issue_key,
                'project'     => $run->project?->name,
                'status'      => $run->status,
                'pr_url'      => $run->pr_url,
                'created_at'  => $run->created_at?->toIso8601String(),
                'show_url'    => route('admin.runs.show', $run),
                'stop_url'    => route('admin.runs.stop', $run),
                'stoppable'   => in_array($run->status, [
                    Run::STATUS_PENDING, Run::STATUS_RUNNING, Run::STATUS_PAUSED,
                ], true),
            ])->all(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /**
     * @param  \Illuminate\Pagination\LengthAwarePaginator<int,\App\Models\Run>  $runs
     * @return array<string,mixed>
     */
    private function payload($runs): array
    {
        return [
            'counts' => [
                'projects' => Project::count(),
                'agents'   => Agent::count(),
                'trackers' => TrackerConfig::count(),
                'drivers'  => AiDriver::count(),
            ],
            'runs'   => $runs,
            'poller' => Health::poller(),
            'queue'  => Health::queue(),
            'control' => [
                'mode'   => $this->processes->mode(),
                'source' => $this->processes->source(),
                'poller' => $this->processes->status('poller'),
                'queue'  => $this->processes->status('queue'),
            ],
        ];
    }
}
