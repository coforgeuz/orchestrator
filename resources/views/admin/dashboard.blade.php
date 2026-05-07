@extends('layouts.admin')
@section('title', 'Dashboard')

@section('content')
    <div id="dashboard-live" data-url="{{ route('admin.health.json') }}"></div>

    <div class="stats">
        <div class="stat">
            <div class="label">Projects</div>
            <div class="value" id="count-projects">{{ $counts['projects'] }}</div>
        </div>
        <div class="stat">
            <div class="label">Agents</div>
            <div class="value" id="count-agents">{{ $counts['agents'] }}</div>
        </div>
        <div class="stat">
            <div class="label">Trackers</div>
            <div class="value" id="count-trackers">{{ $counts['trackers'] }}</div>
        </div>
        <div class="stat">
            <div class="label">AI Drivers</div>
            <div class="value" id="count-drivers">{{ $counts['drivers'] }}</div>
        </div>
    </div>

    @php
        $stateClass = fn (string $s) => match ($s) {
            'ok'       => 'green',
            'stale'    => 'amber',
            'down'     => 'red',
            'disabled' => 'gray',
            default    => 'gray',
        };
    @endphp

    <div class="card" style="display:flex; align-items:center; gap:10px; padding:10px 14px; flex-wrap:wrap;">
        <strong>Process control mode:</strong>
        <span id="control-mode" class="tag {{ $control['mode'] === 'dev' ? 'amber' : 'blue' }}">{{ strtoupper($control['mode']) }}</span>
        <span id="control-source" class="muted" style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:12px;">{{ $control['source'] }}</span>
        <form method="POST" action="{{ route('admin.processes.restart-all') }}" style="margin-left:auto; display:inline;"
              onsubmit="return confirm('Restart all processes (poller + queue)?');">
            @csrf
            <button type="submit" class="btn sm"><i class="fa-solid fa-rotate"></i> Restart all</button>
        </form>
        <span class="muted" style="font-size:12.5px;">
            Switches automatically based on <code>APP_ENV</code> ({{ app()->environment() }}).
        </span>
    </div>

    <div class="health-grid">
        <div class="card health-card">
            <div class="card-head">
                <h2><i class="fa-solid fa-satellite-dish" style="margin-right:6px;"></i> Task poller</h2>
                <div class="hstack">
                    <span id="poller-state" class="tag {{ $stateClass($poller['state']) }}">{{ strtoupper($poller['state']) }}</span>
                    @if ($control['poller']['running'])
                        <span id="poller-control" class="tag green" title="{{ $control['poller']['detail'] }}">{{ $control['mode'] === 'dev' ? 'pid alive' : 'supervised' }}</span>
                    @else
                        <span id="poller-control" class="tag gray" title="{{ $control['poller']['detail'] }}">not started</span>
                    @endif
                </div>
            </div>
            <p id="poller-message" class="muted" style="margin:0 0 10px;">{{ $poller['message'] }}</p>
            <div style="margin-bottom:10px;">
                @include('admin._partials.process_controls', ['service' => 'poller', 'running' => $control['poller']['running'] ?? false])
            </div>
            <table class="kv">
                <tr><th>Poll interval</th><td id="poller-interval">{{ $poller['interval_seconds'] }}s</td></tr>
                <tr><th>Last tick</th><td>
                    <span id="poller-last-tick-abs">{{ $poller['last_tick']?->toDateTimeString() }}</span>
                    <span class="muted">(<span id="poller-last-tick-rel" data-ts="{{ $poller['last_tick']?->toIso8601String() }}" data-empty="never">{{ $poller['last_tick']?->diffForHumans() ?? 'never' }}</span>)</span>
                </td></tr>
                <tr><th>Last dispatched</th><td id="poller-dispatched">{{ $poller['last_dispatched'] }} task(s) on the last tick</td></tr>
                <tr id="poller-last-error-row" style="{{ $poller['last_error'] ? '' : 'display:none;' }}">
                    <th>Last error</th>
                    <td>
                        <div data-role="rel" data-ts="{{ $poller['last_error']?->toIso8601String() }}">{{ $poller['last_error']?->diffForHumans() ?? '' }}</div>
                        <code data-role="text" style="display:{{ $poller['last_error_text'] ? 'block' : 'none' }}; margin-top:4px; font-size:12px; color:#8a2222; white-space:pre-wrap;">{{ $poller['last_error_text'] }}</code>
                    </td>
                </tr>
            </table>
            @if ($poller['state'] !== 'ok')
                <div class="help muted" style="margin-top:10px;">
                    @if ($control['mode'] === 'dev')
                        Click <strong>Start</strong> above (dev mode spawns a detached <code>php artisan task:poll</code> tracked by PID file).
                    @else
                        Configure the supervisor program name in <a href="{{ route('admin.settings.index') }}">Settings → Supervisor (production)</a>, then click Start above.
                    @endif
                </div>
            @endif
        </div>

        <div class="card health-card">
            <div class="card-head">
                <h2><i class="fa-solid fa-conveyor-belt" style="margin-right:6px;"></i> Queue worker</h2>
                <div class="hstack">
                    <span id="queue-state" class="tag {{ $stateClass($queue['state']) }}">{{ strtoupper($queue['state']) }}</span>
                    @if ($control['queue']['running'])
                        <span id="queue-control" class="tag green" title="{{ $control['queue']['detail'] }}">{{ $control['mode'] === 'dev' ? 'pid alive' : 'supervised' }}</span>
                    @else
                        <span id="queue-control" class="tag gray" title="{{ $control['queue']['detail'] }}">not started</span>
                    @endif
                </div>
            </div>
            <p id="queue-message" class="muted" style="margin:0 0 10px;">{{ $queue['message'] }}</p>
            <div style="margin-bottom:10px;">
                @include('admin._partials.process_controls', ['service' => 'queue', 'running' => $control['queue']['running'] ?? false])
            </div>
            <table class="kv">
                <tr><th>Worker heartbeat</th><td>
                    <span id="queue-last-tick-abs">{{ $queue['last_tick']?->toDateTimeString() }}</span>
                    <span class="muted">(<span id="queue-last-tick-rel" data-ts="{{ $queue['last_tick']?->toIso8601String() }}" data-empty="never">{{ $queue['last_tick']?->diffForHumans() ?? 'never' }}</span>)</span>
                </td></tr>
                <tr><th>Pending jobs</th><td id="queue-pending">{{ $queue['pending'] }}</td></tr>
                <tr><th>In flight</th><td id="queue-reserved">{{ $queue['reserved'] }}</td></tr>
                <tr><th>Failed</th><td id="queue-failed">
                    {{ $queue['failed'] }}
                    @if ($queue['failed'] > 0)
                        <span class="tag red" style="margin-left:6px;">attention</span>
                    @endif
                </td></tr>
                <tr><th>Last processed</th><td>
                    <span id="queue-last-processed-rel" data-ts="{{ $queue['last_processed']?->toIso8601String() }}" data-empty="never">{{ $queue['last_processed']?->diffForHumans() ?? 'never' }}</span>
                </td></tr>
                <tr><th>Last agent activity</th><td>
                    <span id="queue-last-activity-rel" data-ts="{{ $queue['last_activity']?->toIso8601String() }}" data-empty="never">{{ $queue['last_activity']?->diffForHumans() ?? 'never' }}</span>
                </td></tr>
            </table>
            @if (! in_array($queue['state'], ['ok', 'disabled'], true))
                <div class="help muted" style="margin-top:10px;">
                    @if ($control['mode'] === 'dev')
                        Click <strong>Start</strong> above (dev mode spawns a detached <code>php artisan queue:work</code> tracked by PID file).
                    @else
                        Configure the supervisor program name in <a href="{{ route('admin.settings.index') }}">Settings → Supervisor (production)</a>, then click Start above.
                    @endif
                </div>
            @endif
        </div>
    </div>

    <div class="card">
        <div class="card-head">
            <h2>Recent runs</h2>
            <a class="btn sm ghost" href="{{ route('admin.runs.index') }}">View all</a>
        </div>

        <div id="recent-runs-empty" class="empty" style="{{ $runs->isEmpty() ? '' : 'display:none;' }}">No runs yet.</div>
        <table id="recent-runs-table" style="{{ $runs->isEmpty() ? 'display:none;' : '' }}">
            <thead>
                <tr>
                    <th>Issue</th>
                    <th>Project</th>
                    <th>Status</th>
                    <th>PR</th>
                    <th>Created</th>
                    <th class="actions"></th>
                </tr>
            </thead>
            <tbody id="recent-runs-body">
                @foreach ($runs as $run)
                    <tr>
                        <td class="mono">{{ $run->issue_key }}</td>
                        <td>{{ $run->project?->name ?? '—' }}</td>
                        <td><span class="tag tag-status {{ $run->status }}">{{ $run->status }}</span></td>
                        <td>
                            @if ($run->pr_url)
                                <a href="{{ $run->pr_url }}" target="_blank">link</a>
                            @else — @endif
                        </td>
                        <td><span data-ts="{{ $run->created_at?->toIso8601String() }}">{{ $run->created_at?->diffForHumans() }}</span></td>
                        <td class="actions">
                            <a class="btn sm" href="{{ route('admin.runs.show', $run) }}">Open</a>
                            @if (in_array($run->status, [\App\Models\Run::STATUS_PENDING, \App\Models\Run::STATUS_RUNNING, \App\Models\Run::STATUS_PAUSED], true))
                                <form method="POST" action="{{ route('admin.runs.stop', $run) }}"
                                      onsubmit="return confirm('Stop run {{ $run->issue_key }}?');"
                                      style="display:inline;">
                                    @csrf
                                    <button type="submit" class="btn sm danger">Stop</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if (! $runs->isEmpty())
            {{ $runs->links() }}
        @endif
    </div>
@endsection
