(function () {
    'use strict';

    function relTime(iso, now) {
        if (!iso) return '—';
        const t = new Date(iso).getTime();
        if (Number.isNaN(t)) return '—';
        const diff = Math.round((now - t) / 1000);
        const abs = Math.abs(diff);
        const future = diff < 0;
        const fmt = (n, unit) => `${n} ${unit}${n === 1 ? '' : 's'} ${future ? 'from now' : 'ago'}`;
        if (abs < 5)        return future ? 'just now' : 'just now';
        if (abs < 60)       return fmt(abs, 'second');
        if (abs < 3600)     return fmt(Math.round(abs / 60), 'minute');
        if (abs < 86400)    return fmt(Math.round(abs / 3600), 'hour');
        if (abs < 86400*30) return fmt(Math.round(abs / 86400), 'day');
        if (abs < 86400*365)return fmt(Math.round(abs / (86400*30)), 'month');
        return fmt(Math.round(abs / (86400*365)), 'year');
    }

    function tickRelativeTimes() {
        const now = Date.now();
        document.querySelectorAll('[data-ts]').forEach(el => {
            const iso = el.getAttribute('data-ts');
            if (!iso) {
                el.textContent = el.getAttribute('data-empty') || '—';
                return;
            }
            el.textContent = relTime(iso, now);
        });
    }

    function setText(id, text) {
        const el = document.getElementById(id);
        if (el && el.textContent !== text) el.textContent = text;
    }

    function setTs(id, iso) {
        const el = document.getElementById(id);
        if (!el) return;
        if (iso) {
            el.setAttribute('data-ts', iso);
        } else {
            el.removeAttribute('data-ts');
        }
    }

    function setStateTag(id, state) {
        const el = document.getElementById(id);
        if (!el) return;
        const cls = state === 'ok' ? 'green' : state === 'stale' ? 'amber' : state === 'down' ? 'red' : 'gray';
        el.className = `tag ${cls}`;
        el.textContent = (state || 'unknown').toUpperCase();
    }

    function escapeHtml(s) {
        if (s == null) return '';
        return String(s).replace(/[&<>"']/g, c => ({
            '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'
        })[c]);
    }

    function poll(url, handler, interval) {
        let stopped = false;
        async function run() {
            if (stopped) return;
            try {
                const res = await fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
                if (res.ok) handler(await res.json());
            } catch (_) { /* ignore transient errors */ }
            if (!stopped) setTimeout(run, interval);
        }
        run();
        return () => { stopped = true; };
    }

    // ─── Dashboard live updates ────────────────────────────────────────────
    function initDashboard() {
        const root = document.getElementById('dashboard-live');
        if (!root) return;
        const url = root.getAttribute('data-url');

        poll(url, data => {
            // Counts
            if (data.counts) {
                setText('count-projects', String(data.counts.projects ?? 0));
                setText('count-agents',   String(data.counts.agents   ?? 0));
                setText('count-trackers', String(data.counts.trackers ?? 0));
                setText('count-drivers',  String(data.counts.drivers  ?? 0));
            }

            // Control mode
            if (data.control) {
                const modeEl = document.getElementById('control-mode');
                if (modeEl) {
                    modeEl.className = `tag ${data.control.mode === 'dev' ? 'amber' : 'blue'}`;
                    modeEl.textContent = (data.control.mode || '').toUpperCase();
                }
                setText('control-source', data.control.source || '');
                renderControlChip('poller-control', data.control.poller, data.control.mode);
                renderControlChip('queue-control',  data.control.queue,  data.control.mode);
            }

            // Poller
            if (data.poller) {
                setStateTag('poller-state', data.poller.state);
                setText('poller-message', data.poller.message || '');
                setText('poller-interval', `${data.poller.interval_seconds ?? 0}s`);
                setText('poller-last-tick-abs', data.poller.last_tick_human || '');
                setTs('poller-last-tick-rel', data.poller.last_tick);
                setText('poller-dispatched', `${data.poller.last_dispatched ?? 0} task(s) on the last tick`);
                renderLastError('poller-last-error-row', data.poller.last_error, data.poller.last_error_text);
            }

            // Queue
            if (data.queue) {
                setStateTag('queue-state', data.queue.state);
                setText('queue-message', data.queue.message || '');
                setText('queue-last-tick-abs', data.queue.last_tick_human || '');
                setTs('queue-last-tick-rel', data.queue.last_tick);
                setText('queue-pending', String(data.queue.pending ?? 0));
                setText('queue-reserved', String(data.queue.reserved ?? 0));
                renderFailed('queue-failed', data.queue.failed);
                setTs('queue-last-processed-rel', data.queue.last_processed);
                setTs('queue-last-activity-rel', data.queue.last_activity);
            }

            // Recent runs table
            if (Array.isArray(data.runs)) {
                renderRuns(data.runs);
            }

            tickRelativeTimes();
        }, 2000);

        setInterval(tickRelativeTimes, 1000);
        tickRelativeTimes();
    }

    function renderControlChip(id, ctrl, mode) {
        const el = document.getElementById(id);
        if (!el || !ctrl) return;
        if (ctrl.running) {
            el.className = 'tag green';
            el.title = ctrl.detail || '';
            el.textContent = mode === 'dev' ? 'pid alive' : 'supervised';
        } else {
            el.className = 'tag gray';
            el.title = ctrl.detail || '';
            el.textContent = 'not started';
        }
    }

    function renderLastError(rowId, iso, text) {
        const row = document.getElementById(rowId);
        if (!row) return;
        if (!iso) {
            row.style.display = 'none';
            return;
        }
        row.style.display = '';
        const rel = row.querySelector('[data-role="rel"]');
        if (rel) {
            rel.setAttribute('data-ts', iso);
            rel.textContent = relTime(iso, Date.now());
        }
        const txtEl = row.querySelector('[data-role="text"]');
        if (txtEl) {
            if (text) {
                txtEl.style.display = '';
                txtEl.textContent = text;
            } else {
                txtEl.style.display = 'none';
                txtEl.textContent = '';
            }
        }
    }

    function renderFailed(id, n) {
        const el = document.getElementById(id);
        if (!el) return;
        el.innerHTML = `${escapeHtml(String(n ?? 0))}` + (n > 0 ? ' <span class="tag red" style="margin-left:6px;">attention</span>' : '');
    }

    function renderRuns(runs) {
        const tbody = document.getElementById('recent-runs-body');
        const empty = document.getElementById('recent-runs-empty');
        const wrap  = document.getElementById('recent-runs-table');
        if (!tbody || !empty || !wrap) return;
        if (!runs.length) {
            wrap.style.display = 'none';
            empty.style.display = '';
            tbody.innerHTML = '';
            return;
        }
        empty.style.display = 'none';
        wrap.style.display = '';
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        tbody.innerHTML = runs.map(r => {
            const stopForm = r.stoppable && r.stop_url
                ? `<form method="POST" action="${escapeHtml(r.stop_url)}" onsubmit="return confirm('Stop run ${escapeHtml(r.issue_key || '')}?');" style="display:inline;">
                       <input type="hidden" name="_token" value="${escapeHtml(csrf)}">
                       <button type="submit" class="btn sm danger">Stop</button>
                   </form>`
                : '';
            return `
            <tr>
                <td class="mono">${escapeHtml(r.issue_key || '')}</td>
                <td>${escapeHtml(r.project || '—')}</td>
                <td><span class="tag tag-status ${escapeHtml(r.status || '')}">${escapeHtml(r.status || '')}</span></td>
                <td>${r.pr_url ? `<a href="${escapeHtml(r.pr_url)}" target="_blank">link</a>` : '—'}</td>
                <td><span data-ts="${escapeHtml(r.created_at || '')}">—</span></td>
                <td class="actions"><a class="btn sm" href="${escapeHtml(r.show_url)}">Open</a> ${stopForm}</td>
            </tr>
        `;
        }).join('');
    }

    // ─── Log streaming (logs index + run-show) ─────────────────────────────
    function initLogStream() {
        const root = document.getElementById('log-stream');
        if (!root) return;
        const url    = root.getAttribute('data-url');
        const tbody  = document.getElementById('log-stream-body');
        const empty  = document.getElementById('log-stream-empty');
        const table  = document.getElementById('log-stream-table');
        const counter = document.getElementById('log-stream-counter');
        if (!tbody) return;

        let sinceId = parseInt(root.getAttribute('data-since-id') || '0', 10) || 0;
        let live = true;
        let liveCount = 0;
        const showRunCol = root.getAttribute('data-show-run') === '1';
        const showLevelCol = root.getAttribute('data-show-level') !== '0';
        const showActionCol = root.getAttribute('data-show-action') !== '0';
        const fullRoleLabels = root.getAttribute('data-full-role-labels') === '1';
        const roleLabels = {
            pm: 'Project Manager',
            backend: 'Backend Engineer',
            frontend: 'Frontend Engineer',
            qa: 'QA Engineer',
            security: 'Security Engineer',
        };
        const brandName = 'Coforge';
        const formatRole = (raw) => {
            if (!raw) return fullRoleLabels ? brandName : '';
            const key = String(raw).trim().toLowerCase();
            if (key === '' || key === '-' || key === 'system') {
                return fullRoleLabels ? brandName : raw;
            }
            if (!fullRoleLabels) return raw;
            return roleLabels[key] || brandName;
        };

        const indicator = document.getElementById('log-stream-indicator');

        document.addEventListener('visibilitychange', () => {
            live = !document.hidden;
            if (indicator) indicator.textContent = live ? '● live' : '○ paused';
        });

        const buildUrl = () => {
            const sep = url.includes('?') ? '&' : '?';
            return `${url}${sep}since_id=${sinceId}`;
        };

        async function tick() {
            if (live) {
                try {
                    const res = await fetch(sinceId > 0 ? buildUrl() : url, {
                        headers: { 'Accept': 'application/json' },
                        credentials: 'same-origin',
                    });
                    if (res.ok) {
                        const data = await res.json();
                        const incoming = data.logs || [];
                        if (incoming.length) {
                            // when sinceId > 0, server returns ascending; reverse so newest is first
                            const ordered = sinceId > 0 ? incoming.slice().reverse() : incoming;
                            if (sinceId === 0) {
                                tbody.innerHTML = ordered.map(rowHtml).join('');
                            } else {
                                tbody.insertAdjacentHTML('afterbegin', ordered.map(rowHtml).join(''));
                                liveCount += ordered.length;
                                if (counter) counter.textContent = `+${liveCount} new`;
                            }
                            sinceId = data.max_id || ordered.reduce((m, l) => Math.max(m, l.id), sinceId);
                            if (table)  table.style.display = '';
                            if (empty)  empty.style.display = 'none';

                            // cap DOM growth
                            const max = 500;
                            while (tbody.children.length > max) tbody.removeChild(tbody.lastElementChild);
                        }
                        // also surface optional run/task updates for run-show view
                        if (data.run) updateRunHeader(data.run);
                        if (Array.isArray(data.tasks)) updateTasks(data.tasks);
                    }
                } catch (_) { /* ignore */ }
            }
            tickRelativeTimes();
            setTimeout(tick, 2000);
        }

        function rowHtml(log) {
            const ctx = log.context && Object.keys(log.context).length
                ? `<button type="button" class="ctx-toggle" onclick="this.nextElementSibling.classList.toggle('show')">show context</button>
                   <pre class="ctx-pre">${escapeHtml(JSON.stringify(log.context, null, 2))}</pre>`
                : '';
            const issueCell = showRunCol
                ? `<td class="mono">${log.run_id
                    ? `<a href="${escapeHtml(log.run_url || '#')}#logs">${escapeHtml(log.issue_key || ('run #' + log.run_id))}</a>`
                    : escapeHtml(log.issue_key || '—')}</td>`
                : '';
            const levelCell = showLevelCol
                ? `<td><span class="tag tag-level ${escapeHtml(log.level || '')}">${escapeHtml(log.level || '')}</span></td>`
                : '';
            const actionCell = showActionCol
                ? `<td>${log.action ? `<code>${escapeHtml(log.action)}</code>` : '<span class="muted">—</span>'}</td>`
                : '';
            return `
                <tr class="log-row">
                    <td class="mono">${escapeHtml(log.created_at_human || '')}</td>
                    ${levelCell}
                    <td>${log.agent_role || fullRoleLabels ? `<span class="tag">${escapeHtml(formatRole(log.agent_role))}</span>` : '<span class="muted">—</span>'}</td>
                    ${actionCell}
                    ${issueCell}
                    <td><div>${escapeHtml(log.message || '')}</div>${ctx}</td>
                </tr>
            `;
        }

        function updateRunHeader(run) {
            const statusEl = document.getElementById('run-status-tag');
            if (statusEl && run.status) {
                statusEl.className = `tag tag-status ${escapeHtml(run.status)}`;
                statusEl.textContent = run.status;
            }
            setTs('run-updated-rel', run.updated_at);
        }

        function updateTasks(tasks) {
            const body = document.getElementById('subtasks-body');
            if (!body) return;
            if (!tasks.length) {
                if (!document.getElementById('subtasks-empty-row')) {
                    body.innerHTML = '<tr id="subtasks-empty-row"><td colspan="7" class="empty" style="text-align:center;">No subtasks created yet.</td></tr>';
                }
                return;
            }
            body.innerHTML = tasks.map(t => {
                const logsLink = t.logs_url
                    ? `<a class="btn sm ghost" href="${escapeHtml(t.logs_url)}">Logs</a>`
                    : '';
                const liveBtn = t.live_output_url
                    ? `<button type="button"
                                class="btn sm ghost live-output-toggle"
                                data-task-run-id="${escapeHtml(String(t.id || ''))}"
                                data-task-id="${escapeHtml(t.task_id || '')}"
                                data-role="${escapeHtml(t.role || '')}"
                                data-url="${escapeHtml(t.live_output_url)}">Live</button>`
                    : '';
                return `
                <tr>
                    <td class="mono">${escapeHtml(t.task_id || '')}</td>
                    <td><span class="tag tag-status">${escapeHtml(t.role || '')}</span></td>
                    <td>${escapeHtml(t.title || '')}</td>
                    <td><span class="tag tag-status ${escapeHtml((t.status || '').replace(/_/g, '-'))}">${escapeHtml(t.status || '')}</span></td>
                    <td><span data-ts="${escapeHtml(t.started_at || '')}" data-empty="—">—</span></td>
                    <td><span data-ts="${escapeHtml(t.finished_at || '')}" data-empty="—">—</span></td>
                    <td class="actions">${logsLink} ${liveBtn}</td>
                </tr>
            `;
            }).join('');

            // updateTasks rewrites the row, so the inline-script click
            // handlers attached on DOMContentLoaded no longer reach the
            // new Live buttons. Tell the show-page script to (re)bind.
            document.dispatchEvent(new CustomEvent('subtasks:rerendered'));
        }

        // initialise sinceId from existing rendered rows if not provided
        if (!sinceId) {
            const rows = tbody.querySelectorAll('tr[data-log-id]');
            rows.forEach(r => {
                const v = parseInt(r.getAttribute('data-log-id'), 10);
                if (v > sinceId) sinceId = v;
            });
        }

        tick();
        setInterval(tickRelativeTimes, 1000);
    }

    document.addEventListener('DOMContentLoaded', () => {
        initDashboard();
        initLogStream();
    });
})();
