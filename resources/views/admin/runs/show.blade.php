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
                @foreach ($prLinks as $pr)
                    <a class="btn sm" href="{{ $pr['url'] }}" target="_blank" rel="noopener" title="{{ $pr['url'] }}">
                        @if (count($prLinks) === 1)
                            View PR
                        @else
                            PR · {{ $pr['label'] }}
                        @endif
                    </a>
                @endforeach
                @if (in_array($run->status, [\App\Models\Run::STATUS_PENDING, \App\Models\Run::STATUS_RUNNING, \App\Models\Run::STATUS_PAUSED], true))
                    <form method="POST" action="{{ route('admin.runs.stop', $run) }}"
                          onsubmit="return confirm('Stop run {{ $run->issue_key }} and SIGTERM any in-flight CLI processes?');"
                          style="display:inline;">
                        @csrf
                        <button type="submit" class="btn sm danger">Stop run</button>
                    </form>
                @endif
                @if (in_array($run->status, [\App\Models\Run::STATUS_COMPLETED, \App\Models\Run::STATUS_FAILED, \App\Models\Run::STATUS_STOPPED], true))
                    <form method="POST" action="{{ route('admin.runs.restart', $run) }}"
                          onsubmit="return confirm('Restart {{ $run->issue_key }} as a new run? The current run is kept as audit.');"
                          style="display:inline;">
                        @csrf
                        <button type="submit" class="btn sm primary">Restart run</button>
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
                @php
                    $isTerminal = in_array($run->status, [\App\Models\Run::STATUS_COMPLETED, \App\Models\Run::STATUS_FAILED, \App\Models\Run::STATUS_STOPPED], true);
                    $durationEnd = $isTerminal ? $run->updated_at : null;
                @endphp
                <tr><th>Duration</th><td>{{ \App\Support\Duration::humanize($run->created_at, $durationEnd) }}@unless ($isTerminal) <span class="muted">(running)</span>@endunless</td></tr>
                @if ($run->summary)
                    <tr><th>Summary</th><td><pre style="margin:0; white-space:pre-wrap;">{{ $run->summary }}</pre></td></tr>
                @endif
            </tbody>
        </table>
    </div>

    <div class="card">
        <div class="card-head"><h2>Subtasks</h2></div>
        <table id="subtasks-table">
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
                @forelse ($run->tasks as $tr)
                    <tr>
                        <td class="mono">{{ $tr->task_id }}</td>
                        <td><span class="tag tag-status">{{ $tr->role }}</span></td>
                        <td>{{ $tr->title }}</td>
                        <td><span class="tag tag-status {{ str_replace('_', '-', $tr->status) }}">{{ $tr->status }}</span></td>
                        <td><span data-ts="{{ $tr->started_at?->toIso8601String() }}" data-empty="—">{{ $tr->started_at?->diffForHumans() ?? '—' }}</span></td>
                        <td><span data-ts="{{ $tr->finished_at?->toIso8601String() }}" data-empty="—">{{ $tr->finished_at?->diffForHumans() ?? '—' }}</span></td>
                        <td class="actions">
                            <a class="btn sm ghost" href="{{ route('admin.runs.show', ['run' => $run, 'task_run_id' => $tr->id]) }}#logs">Logs</a>
                            <button type="button"
                                    class="btn sm ghost live-output-toggle"
                                    data-task-run-id="{{ $tr->id }}"
                                    data-task-id="{{ $tr->task_id }}"
                                    data-role="{{ $tr->role }}"
                                    data-url="{{ route('admin.runs.tasks.live-output', ['run' => $run, 'taskRun' => $tr->id]) }}">
                                Live
                            </button>
                        </td>
                    </tr>
                @empty
                    <tr id="subtasks-empty-row"><td colspan="7" class="empty" style="text-align:center;">No subtasks created yet.</td></tr>
                @endforelse
            </tbody>
        </table>

        <div id="live-output-panel" style="display:none; margin-top:14px; border:1px solid #e2e2e8; border-radius:6px; background:#0f111a; color:#e6e6e6;">
            <div style="display:flex; align-items:center; gap:10px; padding:8px 12px; border-bottom:1px solid #2a2d3a; background:#181a24;">
                <strong style="color:#fff;">Live output</strong>
                <span id="live-output-target" class="muted" style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:12px;"></span>
                <span id="live-output-state" class="tag" style="margin-left:auto;"></span>
                <button type="button" id="live-output-close" class="btn sm ghost">Close</button>
            </div>
            <pre id="live-output-pre" style="margin:0; padding:10px 12px; max-height:420px; overflow:auto; white-space:pre-wrap; word-break:break-word; font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:12px; line-height:1.45;"></pre>
            <div id="live-output-empty" class="muted" style="padding:10px 12px; font-size:12px;">Waiting for output…</div>
        </div>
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

    <script>
    (function () {
        'use strict';

        const panel    = document.getElementById('live-output-panel');
        const preEl    = document.getElementById('live-output-pre');
        const emptyEl  = document.getElementById('live-output-empty');
        const stateEl  = document.getElementById('live-output-state');
        const targetEl = document.getElementById('live-output-target');
        const closeBtn = document.getElementById('live-output-close');
        if (!panel || !preEl) return;

        let activeUrl = null;
        let activeTaskRunId = null;
        let timer = null;

        function applyState(running) {
            if (!stateEl) return;
            stateEl.textContent = running ? '● live' : 'idle';
            stateEl.className = 'tag ' + (running ? 'green' : 'gray');
        }

        function stop() {
            if (timer) {
                clearTimeout(timer);
                timer = null;
            }
        }

        function close() {
            stop();
            activeUrl = null;
            activeTaskRunId = null;
            panel.style.display = 'none';
            preEl.textContent = '';
            if (emptyEl) emptyEl.style.display = '';
        }

        async function tick() {
            if (!activeUrl) return;
            try {
                const res = await fetch(activeUrl, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
                if (!res.ok) throw new Error('http ' + res.status);
                const data = await res.json();
                const output = (data && typeof data.output === 'string') ? data.output : '';
                if (output.length > 0) {
                    if (emptyEl) emptyEl.style.display = 'none';
                    if (preEl.textContent !== output) {
                        const wasNearBottom = (preEl.scrollHeight - preEl.scrollTop - preEl.clientHeight) < 40;
                        preEl.textContent = output;
                        if (wasNearBottom) preEl.scrollTop = preEl.scrollHeight;
                    }
                } else if (!data.running) {
                    if (emptyEl) {
                        emptyEl.style.display = '';
                        emptyEl.textContent = data.has_buffer === false
                            ? 'No live output captured (task is ' + (data.status || 'idle') + ').'
                            : 'Waiting for output…';
                    }
                }
                applyState(!!data.running);

                if (data.running) {
                    timer = setTimeout(tick, 1500);
                } else {
                    timer = setTimeout(() => {
                        if (activeTaskRunId) {
                            applyState(false);
                        }
                    }, 0);
                }
            } catch (_e) {
                // transient — try again shortly
                timer = setTimeout(tick, 3000);
            }
        }

        function bindLiveToggles() {
            document.querySelectorAll('.live-output-toggle').forEach(btn => {
                if (btn.dataset.bound === '1') return;
                btn.dataset.bound = '1';
                btn.addEventListener('click', () => {
                    const url = btn.getAttribute('data-url');
                    const taskRunId = btn.getAttribute('data-task-run-id');
                    const taskId = btn.getAttribute('data-task-id') || '';
                    const role = btn.getAttribute('data-role') || '';

                    if (activeTaskRunId === taskRunId && panel.style.display !== 'none') {
                        close();
                        return;
                    }

                    stop();
                    activeUrl = url;
                    activeTaskRunId = taskRunId;
                    if (targetEl) targetEl.textContent = taskId + (role ? ' (' + role + ')' : '');
                    preEl.textContent = '';
                    if (emptyEl) {
                        emptyEl.style.display = '';
                        emptyEl.textContent = 'Waiting for output…';
                    }
                    applyState(false);
                    panel.style.display = '';
                    tick();
                });
            });
        }

        bindLiveToggles();
        document.addEventListener('subtasks:rerendered', bindLiveToggles);

        if (closeBtn) closeBtn.addEventListener('click', close);
    })();
    </script>
@endsection
