@extends('layouts.admin')
@section('title', 'Run ' . $run->issue_key)

@section('actions')
    <a class="btn ghost sm" href="{{ route('admin.runs.index') }}">← Back to runs</a>
@endsection

@section('content')
    <div class="card">
        <div class="card-head">
            <h2>{{ $run->issue_key }}</h2>
            <div class="hstack">
                <span id="run-status-tag" class="tag tag-status {{ $run->status }}">{{ $run->status }}</span>
                @if ($run->pr_url)
                    <a class="btn sm" href="{{ $run->pr_url }}" target="_blank">View PR</a>
                @endif
                @if (in_array($run->status, [\App\Models\Run::STATUS_PENDING, \App\Models\Run::STATUS_RUNNING, \App\Models\Run::STATUS_PAUSED], true))
                    <form method="POST" action="{{ route('admin.runs.stop', $run) }}"
                          onsubmit="return confirm('Stop run {{ $run->issue_key }} and SIGTERM any in-flight CLI processes?');"
                          style="display:inline;">
                        @csrf
                        <button type="submit" class="btn sm danger">Stop run</button>
                    </form>
                @endif
            </div>
        </div>

        <table>
            <tbody>
                <tr><th style="width:200px;">Project</th><td>{{ $run->project?->name ?? '—' }}</td></tr>
                <tr>
                    <th>Working dirs</th>
                    <td>
                        @if (empty($workingDirs))
                            <span class="muted">— (delegation-only run)</span>
                        @else
                            <div style="display:flex; flex-direction:column; gap:6px;">
                                @foreach ($workingDirs as $role => $entries)
                                    <div>
                                        <span class="tag">{{ $role }}</span>
                                        @if (count($entries) === 1)
                                            <code class="mono">{{ $entries[0]['path'] }}</code>
                                            @if (! empty($entries[0]['label']))
                                                <span class="muted">— {{ $entries[0]['label'] }}</span>
                                            @endif
                                        @else
                                            <ul style="margin:4px 0 0; padding-left:16px;">
                                                @foreach ($entries as $entry)
                                                    <li>
                                                        <code class="mono">{{ $entry['path'] }}</code>
                                                        @if (! empty($entry['label']))
                                                            <span class="muted">— {{ $entry['label'] }}</span>
                                                        @endif
                                                    </li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </td>
                </tr>
                <tr><th>Created</th><td>{{ $run->created_at?->toDateTimeString() }} <span class="muted">(<span data-ts="{{ $run->created_at?->toIso8601String() }}">{{ $run->created_at?->diffForHumans() }}</span>)</span></td></tr>
                <tr><th>Updated</th><td><span id="run-updated-rel" data-ts="{{ $run->updated_at?->toIso8601String() }}" data-empty="—">{{ $run->updated_at?->diffForHumans() ?? '—' }}</span></td></tr>
                @if ($run->summary)
                    <tr><th>Summary</th><td><pre style="margin:0; white-space:pre-wrap;">{{ $run->summary }}</pre></td></tr>
                @endif
            </tbody>
        </table>
    </div>

    <div class="card">
        <div class="card-head"><h2>Subtasks</h2></div>
        @if ($run->tasks->isEmpty())
            <div class="empty">No subtasks created yet.</div>
        @else
            <table>
                <thead>
                    <tr>
                        <th>Task</th>
                        <th>Role</th>
                        <th>Title</th>
                        <th>Status</th>
                        <th>Started</th>
                        <th>Finished</th>
                        <th class="actions"></th>
                    </tr>
                </thead>
                <tbody id="subtasks-body">
                    @foreach ($run->tasks as $tr)
                        <tr>
                            <td class="mono">{{ $tr->task_id }}</td>
                            <td><span class="tag tag-status">{{ $tr->role }}</span></td>
                            <td>{{ $tr->title }}</td>
                            <td><span class="tag tag-status {{ str_replace('_', '-', $tr->status) }}">{{ $tr->status }}</span></td>
                            <td><span data-ts="{{ $tr->started_at?->toIso8601String() }}" data-empty="—">{{ $tr->started_at?->diffForHumans() ?? '—' }}</span></td>
                            <td><span data-ts="{{ $tr->finished_at?->toIso8601String() }}" data-empty="—">{{ $tr->finished_at?->diffForHumans() ?? '—' }}</span></td>
                            <td class="actions">
                                <a class="btn sm ghost" href="{{ route('admin.runs.show', ['run' => $run, 'task_run_id' => $tr->id]) }}#logs">Logs</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    <div class="card" id="logs">
        <div class="card-head">
            <h2>Activity log</h2>
            <span class="muted">Newest first · {{ $logs->total() }} entries</span>
        </div>

        <form method="GET" class="filter-bar" action="{{ route('admin.runs.show', $run) }}">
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
                <label for="task_run_id">Subtask</label>
                <select id="task_run_id" name="task_run_id">
                    <option value="">All</option>
                    @foreach ($run->tasks as $tr)
                        <option value="{{ $tr->id }}" @selected((string) $filters['task_run_id'] === (string) $tr->id)>{{ $tr->task_id }} ({{ $tr->role }})</option>
                    @endforeach
                </select>
            </div>
            <div class="actions">
                <button class="btn primary sm" type="submit">Apply</button>
                <a class="btn ghost sm" href="{{ route('admin.runs.show', $run) }}#logs">Reset</a>
            </div>
        </form>

        @php
            $runStreamUrl = route('admin.runs.logs.json', array_filter([
                'run'         => $run->id,
                'role'        => $filters['role'] ?: null,
                'level'       => $filters['level'] ?: null,
                'action'      => $filters['action'] ?: null,
                'task_run_id' => $filters['task_run_id'] ?: null,
            ]));
            $runMaxId = $logs->isNotEmpty() ? (int) $logs->first()->id : 0;
        @endphp

        <div id="log-stream"
             data-url="{{ $runStreamUrl }}"
             data-since-id="{{ $runMaxId }}"
             data-show-run="0"
             style="display:flex; align-items:center; gap:10px; margin: 6px 0 10px;">
            <span id="log-stream-indicator" class="tag green">● live</span>
            <span id="log-stream-counter" class="muted" style="font-size:12px;"></span>
        </div>

        <div id="log-stream-empty" class="empty" style="{{ $logs->isEmpty() ? '' : 'display:none;' }}">No log entries match these filters.</div>
        <table id="log-stream-table" style="{{ $logs->isEmpty() ? 'display:none;' : '' }}">
            <thead>
                <tr>
                    <th style="width: 165px;">Time</th>
                    <th style="width: 80px;">Level</th>
                    <th style="width: 110px;">Agent</th>
                    <th style="width: 175px;">Action</th>
                    <th>Message</th>
                </tr>
            </thead>
            <tbody id="log-stream-body">
                @foreach ($logs as $log)
                    <tr class="log-row" data-log-id="{{ $log->id }}">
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
        @if (! $logs->isEmpty())
            {{ $logs->links() }}
        @endif
    </div>
@endsection
