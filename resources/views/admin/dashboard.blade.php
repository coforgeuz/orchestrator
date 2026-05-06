@extends('layouts.admin')
@section('title', 'Dashboard')

@section('content')
    <div class="stats">
        <div class="stat">
            <div class="label">Projects</div>
            <div class="value">{{ $counts['projects'] }}</div>
        </div>
        <div class="stat">
            <div class="label">Agents</div>
            <div class="value">{{ $counts['agents'] }}</div>
        </div>
        <div class="stat">
            <div class="label">Trackers</div>
            <div class="value">{{ $counts['trackers'] }}</div>
        </div>
        <div class="stat">
            <div class="label">AI Drivers</div>
            <div class="value">{{ $counts['drivers'] }}</div>
        </div>
    </div>

    @php
        $stateClass = fn (string $s) => match ($s) {
            'ok'      => 'green',
            'stale'   => 'amber',
            'down'    => 'red',
            default   => 'gray',
        };
    @endphp

    <div class="card" style="display:flex; align-items:center; gap:10px; padding:10px 14px; flex-wrap:wrap;">
        <strong>Process control mode:</strong>
        <span class="tag {{ $control['mode'] === 'dev' ? 'amber' : 'blue' }}">{{ strtoupper($control['mode']) }}</span>
        <span class="muted" style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:12px;">{{ $control['source'] }}</span>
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
                    <span class="tag {{ $stateClass($poller['state']) }}">{{ strtoupper($poller['state']) }}</span>
                    @if ($control['poller']['running'])
                        <span class="tag green" title="{{ $control['poller']['detail'] }}">{{ $control['mode'] === 'dev' ? 'pid alive' : 'supervised' }}</span>
                    @else
                        <span class="tag gray" title="{{ $control['poller']['detail'] }}">not started</span>
                    @endif
                </div>
            </div>
            <p class="muted" style="margin:0 0 10px;">{{ $poller['message'] }}</p>
            <div style="margin-bottom:10px;">
                @include('admin._partials.process_controls', ['service' => 'poller', 'running' => $control['poller']['running'] ?? false])
            </div>
            <table class="kv">
                <tr><th>Poll interval</th><td>{{ $poller['interval_seconds'] }}s</td></tr>
                <tr><th>Last tick</th><td>
                    @if ($poller['last_tick'])
                        {{ $poller['last_tick']->toDateTimeString() }} <span class="muted">({{ $poller['last_tick']->diffForHumans() }})</span>
                    @else <span class="muted">never</span> @endif
                </td></tr>
                <tr><th>Last dispatched</th><td>{{ $poller['last_dispatched'] }} task(s) on the last tick</td></tr>
                @if ($poller['last_error'])
                    <tr>
                        <th>Last error</th>
                        <td>
                            <div>{{ $poller['last_error']->diffForHumans() }}</div>
                            @if ($poller['last_error_text'])
                                <code style="display:block; margin-top:4px; font-size:12px; color:#8a2222; white-space:pre-wrap;">{{ $poller['last_error_text'] }}</code>
                            @endif
                        </td>
                    </tr>
                @endif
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
                    <span class="tag {{ $stateClass($queue['state']) }}">{{ strtoupper($queue['state']) }}</span>
                    @if ($control['queue']['running'])
                        <span class="tag green" title="{{ $control['queue']['detail'] }}">{{ $control['mode'] === 'dev' ? 'pid alive' : 'supervised' }}</span>
                    @else
                        <span class="tag gray" title="{{ $control['queue']['detail'] }}">not started</span>
                    @endif
                </div>
            </div>
            <p class="muted" style="margin:0 0 10px;">{{ $queue['message'] }}</p>
            <div style="margin-bottom:10px;">
                @include('admin._partials.process_controls', ['service' => 'queue', 'running' => $control['queue']['running'] ?? false])
            </div>
            <table class="kv">
                <tr><th>Worker heartbeat</th><td>
                    @if ($queue['last_tick'])
                        {{ $queue['last_tick']->toDateTimeString() }} <span class="muted">({{ $queue['last_tick']->diffForHumans() }})</span>
                    @else <span class="muted">never</span> @endif
                </td></tr>
                <tr><th>Pending jobs</th><td>{{ $queue['pending'] }}</td></tr>
                <tr><th>In flight</th><td>{{ $queue['reserved'] }}</td></tr>
                <tr><th>Failed</th><td>
                    {{ $queue['failed'] }}
                    @if ($queue['failed'] > 0)
                        <span class="tag red" style="margin-left:6px;">attention</span>
                    @endif
                </td></tr>
                <tr><th>Last processed</th><td>
                    @if ($queue['last_processed'])
                        {{ $queue['last_processed']->diffForHumans() }}
                    @else <span class="muted">never</span> @endif
                </td></tr>
                <tr><th>Last agent activity</th><td>
                    @if ($queue['last_activity'])
                        {{ $queue['last_activity']->diffForHumans() }}
                    @else <span class="muted">never</span> @endif
                </td></tr>
            </table>
            @if ($queue['state'] !== 'ok')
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

        @if ($runs->isEmpty())
            <div class="empty">No runs yet.</div>
        @else
            <table>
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
                <tbody>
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
                            <td>{{ $run->created_at?->diffForHumans() }}</td>
                            <td class="actions">
                                <a class="btn sm" href="{{ route('admin.runs.show', $run) }}">Open</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            {{ $runs->links() }}
        @endif
    </div>
@endsection
