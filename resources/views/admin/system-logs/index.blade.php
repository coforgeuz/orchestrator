@extends('layouts.admin')
@section('title', 'System logs')

@section('content')
    <div class="card">
        <div class="card-head">
            <h2 style="margin:0;">System logs</h2>
            <form method="POST" action="{{ route('admin.system-logs.clear') }}"
                  onsubmit="return confirm('Clear {{ $filters['service'] !== '' ? $filters['service'] : 'ALL' }} system logs? This cannot be undone.');"
                  style="display:inline;">
                @csrf
                @if ($filters['service'] !== '')
                    <input type="hidden" name="service" value="{{ $filters['service'] }}">
                @endif
                <button type="submit" class="btn sm danger">Clear logs</button>
            </form>
        </div>

        @if (session('status'))
            <div class="empty" style="background:#ecfdf5; color:#065f46; border-color:#10b98133;">{{ session('status') }}</div>
        @endif

        <form method="GET" class="filter-bar" action="{{ route('admin.system-logs.index') }}">
            <div class="field wide">
                <label for="q">Search</label>
                <input id="q" name="q" type="search" value="{{ $filters['q'] }}" placeholder="message or action">
            </div>
            <div class="field">
                <label for="service">Type</label>
                <select id="service" name="service">
                    <option value="">All</option>
                    @foreach ($services as $s)
                        <option value="{{ $s }}" @selected($filters['service'] === $s)>{{ $s }}</option>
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
            <div class="actions">
                <button class="btn primary sm" type="submit">Filter</button>
                <a class="btn ghost sm" href="{{ route('admin.system-logs.index') }}">Reset</a>
            </div>
        </form>

        @php
            $streamUrl = route('admin.system-logs.json', array_filter([
                'service' => $filters['service'] ?: null,
                'level'   => $filters['level'] ?: null,
                'q'       => $filters['q'] ?: null,
            ]));
            $maxId = $logs->isNotEmpty() ? (int) $logs->first()->id : 0;
        @endphp

        <div id="syslog-stream"
             data-url="{{ $streamUrl }}"
             data-since-id="{{ $maxId }}"
             style="display:flex; align-items:center; gap:10px; margin: 6px 0 10px;">
            <span id="syslog-stream-indicator" class="tag green">● live</span>
            <span id="syslog-stream-counter" class="muted" style="font-size:12px;"></span>
        </div>

        <div id="syslog-stream-empty" class="empty" style="{{ $logs->isEmpty() ? '' : 'display:none;' }}">No system log entries match these filters.</div>
        <table id="syslog-stream-table" style="{{ $logs->isEmpty() ? 'display:none;' : '' }}">
            <thead>
                <tr>
                    <th style="width: 165px;">Time</th>
                    <th style="width: 80px;">Level</th>
                    <th style="width: 90px;">Service</th>
                    <th style="width: 175px;">Action</th>
                    <th>Message</th>
                </tr>
            </thead>
            <tbody id="syslog-stream-body">
                @foreach ($logs as $log)
                    <tr class="log-row" data-log-id="{{ $log->id }}">
                        <td class="mono">{{ $log->created_at?->toDateTimeString() }}</td>
                        <td><span class="tag tag-level {{ $log->level }}">{{ $log->level }}</span></td>
                        <td><span class="tag">{{ $log->service }}</span></td>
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
        const root = document.getElementById('syslog-stream');
        if (!root) return;
        const url    = root.getAttribute('data-url');
        const tbody  = document.getElementById('syslog-stream-body');
        const empty  = document.getElementById('syslog-stream-empty');
        const table  = document.getElementById('syslog-stream-table');
        const counter = document.getElementById('syslog-stream-counter');
        const indicator = document.getElementById('syslog-stream-indicator');
        let sinceId = parseInt(root.getAttribute('data-since-id') || '0', 10) || 0;
        let live = true;
        let liveCount = 0;

        document.addEventListener('visibilitychange', () => {
            live = !document.hidden;
            if (indicator) indicator.textContent = live ? '● live' : '○ paused';
        });

        function escapeHtml(s) {
            return String(s ?? '').replace(/[&<>"']/g, c => ({
                '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'
            }[c]));
        }

        function rowHtml(log) {
            const ctx = log.context && Object.keys(log.context).length
                ? `<button type="button" class="ctx-toggle" onclick="this.nextElementSibling.classList.toggle('show')">show context</button>
                   <pre class="ctx-pre">${escapeHtml(JSON.stringify(log.context, null, 2))}</pre>`
                : '';
            return `
                <tr class="log-row">
                    <td class="mono">${escapeHtml(log.created_at_human || '')}</td>
                    <td><span class="tag tag-level ${escapeHtml(log.level || '')}">${escapeHtml(log.level || '')}</span></td>
                    <td><span class="tag">${escapeHtml(log.service || '')}</span></td>
                    <td>${log.action ? `<code>${escapeHtml(log.action)}</code>` : '<span class="muted">—</span>'}</td>
                    <td><div>${escapeHtml(log.message || '')}</div>${ctx}</td>
                </tr>
            `;
        }

        async function tick() {
            if (live) {
                try {
                    const sep = url.includes('?') ? '&' : '?';
                    const u = sinceId > 0 ? `${url}${sep}since_id=${sinceId}` : url;
                    const res = await fetch(u, {
                        headers: { 'Accept': 'application/json' },
                        credentials: 'same-origin',
                    });
                    if (res.ok) {
                        const data = await res.json();
                        const incoming = data.logs || [];
                        if (incoming.length) {
                            const ordered = sinceId > 0 ? incoming.slice().reverse() : incoming;
                            if (sinceId === 0) {
                                tbody.innerHTML = ordered.map(rowHtml).join('');
                            } else {
                                tbody.insertAdjacentHTML('afterbegin', ordered.map(rowHtml).join(''));
                                liveCount += ordered.length;
                                if (counter) counter.textContent = `+${liveCount} new`;
                            }
                            sinceId = data.max_id || ordered.reduce((m, l) => Math.max(m, l.id), sinceId);
                            if (table) table.style.display = '';
                            if (empty) empty.style.display = 'none';
                            const max = 500;
                            while (tbody.children.length > max) tbody.removeChild(tbody.lastElementChild);
                        }
                    }
                } catch (_) {}
            }
            setTimeout(tick, 2000);
        }
        tick();
    })();
    </script>
@endsection
