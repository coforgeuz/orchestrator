@extends('layouts.admin')
@section('title', 'Logs')

@section('content')
    <div class="card">
        <form method="GET" class="filter-bar" action="{{ route('admin.logs.index') }}">
            <div class="field wide">
                <label for="q">Search</label>
                <input id="q" name="q" type="search" value="{{ $filters['q'] }}" placeholder="message or issue key">
            </div>
            <div class="field">
                <label for="role">Agent</label>
                <select id="role" name="role">
                    <option value="">All agents</option>
                    @foreach ($roles as $role)
                        <option value="{{ $role->value }}" @selected($filters['role'] === $role->value)>{{ $role->value }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="level">Level</label>
                <select id="level" name="level">
                    <option value="">All</option>
                    @foreach (['info','warning','error','debug'] as $lvl)
                        <option value="{{ $lvl }}" @selected($filters['level'] === $lvl)>{{ $lvl }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="action">Action</label>
                <select id="action" name="action">
                    <option value="">All</option>
                    @foreach ($availableActions as $a)
                        <option value="{{ $a }}" @selected($filters['action'] === $a)>{{ $a }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="project_id">Project</label>
                <select id="project_id" name="project_id">
                    <option value="">All projects</option>
                    @foreach ($projects as $project)
                        <option value="{{ $project->id }}" @selected($filters['project_id'] === (string) $project->id)>{{ $project->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="run_id">Run ID</label>
                <input id="run_id" name="run_id" type="number" value="{{ $filters['run_id'] }}" min="1" placeholder="123">
            </div>
            <div class="actions">
                <button class="btn primary sm" type="submit">Filter</button>
                <a class="btn ghost sm" href="{{ route('admin.logs.index') }}">Reset</a>
            </div>
        </form>

        @if ($logs->isEmpty())
            <div class="empty">No log entries match these filters.</div>
        @else
            <table>
                <thead>
                    <tr>
                        <th style="width: 165px;">Time</th>
                        <th style="width: 80px;">Level</th>
                        <th style="width: 110px;">Agent</th>
                        <th style="width: 175px;">Action</th>
                        <th style="width: 110px;">Issue</th>
                        <th>Message</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($logs as $log)
                        <tr class="log-row">
                            <td class="mono">{{ $log->created_at?->toDateTimeString() }}</td>
                            <td><span class="tag tag-level {{ $log->level }}">{{ $log->level }}</span></td>
                            <td>
                                @if ($log->agent_role)
                                    <span class="tag">{{ $log->agent_role }}</span>
                                @else <span class="muted">—</span> @endif
                            </td>
                            <td>
                                @if ($log->action)
                                    <code>{{ $log->action }}</code>
                                @else <span class="muted">—</span> @endif
                            </td>
                            <td class="mono">
                                @if ($log->run_id)
                                    <a href="{{ route('admin.runs.show', $log->run_id) }}#logs">{{ $log->issue_key ?? ('run #' . $log->run_id) }}</a>
                                @else
                                    {{ $log->issue_key ?? '—' }}
                                @endif
                            </td>
                            <td>
                                <div>{{ $log->message }}</div>
                                @if (! empty($log->context))
                                    <button type="button" class="ctx-toggle" onclick="this.nextElementSibling.classList.toggle('show')">show context</button>
                                    <pre class="ctx-pre">{{ json_encode($log->context, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES) }}</pre>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            {{ $logs->links() }}
        @endif
    </div>
@endsection
