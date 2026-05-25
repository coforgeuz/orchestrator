@extends('layouts.admin')
@section('title', 'Integrations')

@section('content')
<style>
.int-grid {
    display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
    gap: 16px;
}
.int-card {
    background: #fff; border: 1px solid #e5e7eb; border-radius: 10px;
    padding: 18px; display: flex; flex-direction: column; gap: 12px;
}
.int-card-head { display: flex; align-items: center; gap: 12px; }
.int-card-icon {
    width: 44px; height: 44px; border-radius: 10px; background: #eef2ff;
    color: #4338ca; display: flex; align-items: center; justify-content: center;
    font-size: 20px;
}
.int-card h3 { margin: 0; font-size: 16px; }
.int-card .desc { color: #6b7280; font-size: 13px; min-height: 38px; }
.int-card-foot { display: flex; align-items: center; gap: 10px; }
.int-status {
    font-size: 12px; padding: 3px 8px; border-radius: 999px;
    background: #f1f5f9; color: #475569;
}
.int-status.enabled { background: #dcfce7; color: #166534; }
.int-card-foot .spacer { flex: 1; }

/* Modal */
.int-modal-backdrop {
    position: fixed; inset: 0; background: rgba(15, 23, 42, 0.55);
    display: none; align-items: center; justify-content: center; z-index: 1000;
}
.int-modal-backdrop.open { display: flex; }
.int-modal {
    background: #fff; border-radius: 10px; box-shadow: 0 20px 60px rgba(0,0,0,.25);
    width: min(640px, 94vw); max-height: 90vh; display: flex; flex-direction: column;
}
.int-modal-head {
    padding: 14px 18px; border-bottom: 1px solid #e5e7eb;
    display: flex; align-items: center; justify-content: space-between; gap: 10px;
}
.int-modal-head h3 { margin: 0; font-size: 16px; }
.int-modal-body { padding: 18px; overflow-y: auto; }
.int-modal-foot {
    padding: 12px 18px; border-top: 1px solid #e5e7eb;
    display: flex; gap: 8px; justify-content: flex-end;
}
.int-tabs { display: flex; gap: 4px; margin-bottom: 14px; border-bottom: 1px solid #e5e7eb; }
.int-tab {
    padding: 8px 14px; cursor: pointer; border: 0; background: none;
    font: inherit; color: #475569; border-bottom: 2px solid transparent;
}
.int-tab.active { color: #1e293b; border-bottom-color: #4338ca; font-weight: 600; }
.int-pane { display: none; }
.int-pane.active { display: block; }
.int-field { margin-bottom: 12px; }
.int-field label { display: block; font-size: 12px; color: #475569; margin-bottom: 4px; }
.int-field input, .int-field textarea {
    width: 100%; padding: 8px 10px; border: 1px solid #d1d5db; border-radius: 6px;
    font: inherit; box-sizing: border-box;
}
.int-help { font-size: 12px; color: #6b7280; margin-top: 4px; }
.int-oauth-msg {
    padding: 10px 12px; border-radius: 6px; background: #f1f5f9; color: #334155;
    font-size: 13px;
}
.int-oauth-msg.error { background: #fee2e2; color: #991b1b; }
.int-oauth-msg.success { background: #dcfce7; color: #166534; }
</style>

<div class="card">
    <div class="card-head"><h1 style="margin:0;">Available integrations</h1></div>

    <div class="int-grid">
        @foreach ($providers as $p)
            <div class="int-card">
                <div class="int-card-head">
                    <div class="int-card-icon"><i class="{{ $p['icon'] }}"></i></div>
                    <div>
                        <h3>{{ $p['name'] }}</h3>
                        @if ($p['enabled'])
                            <span class="int-status enabled">Enabled · {{ $p['count'] }}</span>
                        @else
                            <span class="int-status">Disabled</span>
                        @endif
                    </div>
                </div>
                <div class="desc">{{ $p['description'] }}</div>
                <div class="int-card-foot">
                    @if ($p['enabled'])
                        <span class="spacer"></span>
                        <button type="button" class="btn sm" data-open-modal="{{ $p['key'] }}">Add another</button>
                        <form method="POST" action="{{ route('admin.integrations.disable', $p['key']) }}"
                              onsubmit="return confirm('Disable {{ $p['name'] }}? This removes all stored credentials.');" style="margin:0;">
                            @csrf @method('DELETE')
                            <button type="submit" class="btn sm danger">Disable</button>
                        </form>
                    @else
                        <span class="spacer"></span>
                        <button type="button" class="btn sm primary" data-open-modal="{{ $p['key'] }}">Enable</button>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
</div>

{{-- =================== Claude modal =================== --}}
<div class="int-modal-backdrop" id="modal-claude" role="dialog" aria-modal="true">
    <div class="int-modal">
        <div class="int-modal-head">
            <h3>Enable Claude</h3>
            <button type="button" class="btn sm" data-close-modal aria-label="Close">×</button>
        </div>
        <div class="int-modal-body">
            <div class="int-tabs">
                <button type="button" class="int-tab active" data-tab="subscription">Subscription (OAuth)</button>
                <button type="button" class="int-tab" data-tab="api_token">API token</button>
            </div>

            {{-- Subscription pane: OAuth via `claude setup-token` --}}
            <div class="int-pane active" data-pane="subscription">
                <p class="int-help">Connect your Claude subscription or API key to run cloud agents on Anthropic's infrastructure.</p>
                <button type="button" class="btn primary" id="oauth-start">Authorize on Claude.ai</button>
                <div id="oauth-progress" style="display:none; margin-top:14px;">
                    <div class="int-oauth-msg" id="oauth-msg">Starting…</div>
                    <div id="oauth-code-wrap" class="int-field" style="display:none; margin-top:12px;">
                        <label>Paste the auth code from your browser</label>
                        <textarea id="oauth-code" rows="3"></textarea>
                        <div style="margin-top:8px; display:flex; gap:8px;">
                            <button type="button" class="btn primary" id="oauth-submit">Connect</button>
                            <button type="button" class="btn" id="oauth-cancel">Cancel</button>
                        </div>
                    </div>
                </div>
            </div>

            {{-- API token pane (paste existing) --}}
            <div class="int-pane" data-pane="api_token">
                <form method="POST" action="{{ route('admin.integrations.store') }}">
                    @csrf
                    <input type="hidden" name="provider" value="claude">
                    <input type="hidden" name="mode" value="api_token">
                    <div class="int-field">
                        <label>Label</label>
                        <input type="text" name="label" placeholder="e.g. team-anthropic-key">
                    </div>
                    <div class="int-field">
                        <label>Anthropic API key</label>
                        <input type="password" name="token" required autocomplete="new-password" placeholder="sk-ant-...">
                        <div class="int-help">Stored encrypted at rest.</div>
                    </div>
                    <div style="display:flex; gap:8px; justify-content:flex-end;">
                        <button type="button" class="btn" data-close-modal>Cancel</button>
                        <button type="submit" class="btn primary">Save token</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    const CSRF = document.querySelector('meta[name="csrf-token"]').content;

    // Open/close modal
    document.querySelectorAll('[data-open-modal]').forEach(btn => {
        btn.addEventListener('click', () => {
            const key = btn.getAttribute('data-open-modal');
            const modal = document.getElementById('modal-' + key);
            if (modal) { modal.classList.add('open'); }
        });
    });
    document.querySelectorAll('.int-modal-backdrop').forEach(bd => {
        bd.addEventListener('click', e => {
            if (e.target === bd || e.target.closest('[data-close-modal]')) {
                bd.classList.remove('open');
            }
        });
    });
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape') {
            document.querySelectorAll('.int-modal-backdrop.open').forEach(m => m.classList.remove('open'));
        }
    });

    // Tab switching (mode + sub-flow)
    function setupTabs(tabSel, paneAttr) {
        document.querySelectorAll(tabSel).forEach(tab => {
            tab.addEventListener('click', () => {
                const target = tab.getAttribute('data-' + (paneAttr === 'pane' ? 'tab' : 'subtab'));
                const scope = tab.closest('.int-modal-body') || document;
                // Only affect siblings within the same tab bar
                const bar = tab.parentElement;
                bar.querySelectorAll('.int-tab').forEach(t => t.classList.remove('active'));
                tab.classList.add('active');
                // Toggle panes that are siblings of this tab bar
                const container = bar.parentElement;
                container.querySelectorAll(':scope > [data-' + paneAttr + ']').forEach(p => {
                    p.classList.toggle('active', p.getAttribute('data-' + paneAttr) === target);
                });
            });
        });
    }
    setupTabs('[data-tab]', 'pane');

    // OAuth interactive flow
    let oauthSession = null;
    let oauthPoll = null;
    const startBtn = document.getElementById('oauth-start');
    const submitBtn = document.getElementById('oauth-submit');
    const cancelBtn = document.getElementById('oauth-cancel');
    const msgEl = document.getElementById('oauth-msg');
    const progressEl = document.getElementById('oauth-progress');
    const codeWrap = document.getElementById('oauth-code-wrap');
    const codeEl = document.getElementById('oauth-code');

    function setMsg(text, kind) {
        msgEl.className = 'int-oauth-msg' + (kind ? ' ' + kind : '');
        msgEl.textContent = text;
    }

    startBtn?.addEventListener('click', async () => {
        startBtn.disabled = true;
        progressEl.style.display = '';
        setMsg('Starting subprocess…');
        const res = await fetch("{{ route('admin.integrations.claude.oauth.start') }}", {
            method: 'POST',
            headers: {'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json'},
        });
        const json = await res.json();
        oauthSession = json.session_id;
        oauthPoll = setInterval(pollOauth, 1500);
    });

    async function pollOauth() {
        if (!oauthSession) { return; }
        const res = await fetch("/admin/integrations/claude/oauth/" + oauthSession + "/status", {
            headers: {'Accept': 'application/json'},
        });
        const s = await res.json();
        if (s.url && !window._oauthOpened) {
            window._oauthOpened = true;
            window.open(s.url, '_blank', 'noopener,noreferrer');
        }
        if (s.status === 'awaiting_code') {
            setMsg('Signed in on Claude? Paste the auth code from the new tab below.');
            codeWrap.style.display = '';
        } else if (s.status === 'awaiting_url') {
            setMsg('Waiting for the OAuth URL from claude CLI…');
        } else if (s.status === 'completed') {
            setMsg('OAuth completed. Reloading…', 'success');
            clearInterval(oauthPoll);
            setTimeout(() => window.location.reload(), 800);
        } else if (s.status === 'failed') {
            clearInterval(oauthPoll);
            setMsg('Failed: ' + (s.error || 'unknown error'), 'error');
            startBtn.disabled = false;
        }
    }

    async function submitOauthCode(rawCode) {
        const code = (rawCode || codeEl.value).trim();
        if (!code || !oauthSession) { return; }
        codeEl.value = code;
        submitBtn.disabled = true;
        setMsg('Sending code to claude…');
        try {
            const res = await fetch("/admin/integrations/claude/oauth/" + oauthSession + "/code", {
                method: 'POST',
                headers: {'X-CSRF-TOKEN': CSRF, 'Content-Type': 'application/json', 'Accept': 'application/json'},
                body: JSON.stringify({code}),
            });
            if (res.ok) {
                setMsg('Code submitted, waiting for claude to issue the token…');
            } else {
                setMsg('Failed to submit code (HTTP ' + res.status + ').', 'error');
            }
        } catch (e) {
            setMsg('Network error sending code: ' + (e?.message || e), 'error');
        } finally {
            submitBtn.disabled = false;
        }
    }

    submitBtn?.addEventListener('click', () => submitOauthCode());

    cancelBtn?.addEventListener('click', async () => {
        if (!oauthSession) { return; }
        await fetch("/admin/integrations/claude/oauth/" + oauthSession + "/cancel", {
            method: 'POST',
            headers: {'X-CSRF-TOKEN': CSRF},
        });
        clearInterval(oauthPoll);
        setMsg('Cancelled.', 'error');
        startBtn.disabled = false;
    });

    // Auto-open modal on validation error
    @if ($errors->any())
        document.getElementById('modal-claude')?.classList.add('open');
    @endif
})();
</script>
@endsection
