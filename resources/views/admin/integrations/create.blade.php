@extends('layouts.admin')
@section('title', 'New integration')
@section('content')
<div class="card">
    <h1>New integration</h1>

    <div class="row">
        <div class="field">
            <label>Provider</label>
            <select id="provider-picker">
                <option value="claude" {{ $provider === 'claude' ? 'selected' : '' }}>Claude</option>
            </select>
        </div>
        <div class="field">
            <label>Mode</label>
            <select id="mode-picker" onchange="onModeChange()">
                <option value="subscription" {{ $mode === 'subscription' ? 'selected' : '' }}>Subscription (OAuth)</option>
                <option value="api_token" {{ $mode === 'api_token' ? 'selected' : '' }}>API token</option>
            </select>
        </div>
    </div>

    {{-- API token form --}}
    <div id="pane-api_token" class="mode-pane" style="display:none;">
        <form method="POST" action="{{ route('admin.integrations.store') }}">
            @csrf
            <input type="hidden" name="provider" value="claude">
            <input type="hidden" name="mode" value="api_token">
            <div class="row">
                <div class="field">
                    <label>Label</label>
                    <input type="text" name="label" value="{{ old('label') }}" placeholder="e.g. team-anthropic-key">
                </div>
                <div class="field full">
                    <label>Anthropic API key</label>
                    <input type="password" name="token" value="{{ old('token') }}" required autocomplete="new-password" placeholder="sk-ant-...">
                    <div class="help">Stored encrypted at rest. You will need to set <code>ANTHROPIC_API_KEY</code> in env to use it.</div>
                </div>
            </div>
            <div class="submit-row">
                <button type="submit" class="btn primary">Save token</button>
                <a class="btn" href="{{ route('admin.integrations.index') }}">Cancel</a>
            </div>
        </form>
    </div>

    {{-- Subscription pane: Interactive + Manual sub-tabs --}}
    <div id="pane-subscription" class="mode-pane" style="display:none;">
        <div class="row">
            <div class="field">
                <label>Flow</label>
                <select id="sub-picker" onchange="onSubChange()">
                    <option value="interactive">Interactive (browser OAuth)</option>
                    <option value="manual">Manual paste</option>
                </select>
            </div>
        </div>

        {{-- Interactive flow --}}
        <div id="sub-interactive" class="sub-pane">
            <div class="field">
                <button type="button" id="oauth-start" class="btn primary" onclick="startOauth()">Start OAuth flow</button>
                <div class="help">Runs <code>claude /login</code> on the server in a subprocess. Watch progress below.</div>
            </div>
            <div id="oauth-progress" style="display:none;margin-top:12px;">
                <div class="flash" id="oauth-msg">Starting…</div>
                <div id="oauth-url-wrap" style="display:none;margin-top:8px;">
                    <label>Authorization URL</label>
                    <div style="word-break:break-all;">
                        <a id="oauth-url" href="#" target="_blank" rel="noopener noreferrer"></a>
                    </div>
                </div>
                <div id="oauth-code-wrap" style="display:none;margin-top:12px;">
                    <label>Paste the code from your browser</label>
                    <textarea id="oauth-code" rows="3" style="width:100%;"></textarea>
                    <div class="submit-row">
                        <button type="button" class="btn primary" onclick="submitOauthCode()">Submit code</button>
                        <button type="button" class="btn" onclick="cancelOauth()">Cancel</button>
                    </div>
                </div>
            </div>
        </div>

        {{-- Manual paste --}}
        <div id="sub-manual" class="sub-pane" style="display:none;">
            <form method="POST" action="{{ route('admin.integrations.store') }}">
                @csrf
                <input type="hidden" name="provider" value="claude">
                <input type="hidden" name="mode" value="subscription">
                <div class="row">
                    <div class="field">
                        <label>Label</label>
                        <input type="text" name="label" value="{{ old('label') }}" placeholder="e.g. personal-claude-oauth">
                    </div>
                    <div class="field full">
                        <label>Credential blob or access token</label>
                        <textarea name="token" rows="6" required placeholder='{"accessToken":"...","refreshToken":"...","expiresAt":...} OR raw token'>{{ old('token') }}</textarea>
                        <div class="help">Paste the contents of <code>~/.claude/.credentials.json</code> or a raw access token.</div>
                    </div>
                </div>
                <div class="submit-row">
                    <button type="submit" class="btn primary">Save credential</button>
                    <a class="btn" href="{{ route('admin.integrations.index') }}">Cancel</a>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
const CSRF = document.querySelector('meta[name="csrf-token"]').content;
let oauthSession = null;
let oauthPoll = null;

function onModeChange() {
    const m = document.getElementById('mode-picker').value;
    document.querySelectorAll('.mode-pane').forEach(el => el.style.display = 'none');
    document.getElementById('pane-' + m).style.display = '';
}
function onSubChange() {
    const s = document.getElementById('sub-picker').value;
    document.querySelectorAll('.sub-pane').forEach(el => el.style.display = 'none');
    document.getElementById('sub-' + s).style.display = '';
}
onModeChange();
onSubChange();

async function startOauth() {
    document.getElementById('oauth-start').disabled = true;
    document.getElementById('oauth-progress').style.display = '';
    setOauthMsg('Starting subprocess…');
    const res = await fetch("{{ route('admin.integrations.claude.oauth.start') }}", {
        method: 'POST',
        headers: {'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json'},
    });
    const json = await res.json();
    oauthSession = json.session_id;
    oauthPoll = setInterval(pollOauth, 1500);
}

async function pollOauth() {
    if (!oauthSession) return;
    const res = await fetch("/admin/integrations/claude/oauth/" + oauthSession + "/status", {
        headers: {'Accept': 'application/json'},
    });
    const s = await res.json();
    if (s.url) {
        document.getElementById('oauth-url-wrap').style.display = '';
        const a = document.getElementById('oauth-url');
        a.href = s.url;
        a.textContent = s.url;
    }
    if (s.status === 'awaiting_code') {
        setOauthMsg('Open the URL, sign in, paste the code below.');
        document.getElementById('oauth-code-wrap').style.display = '';
    } else if (s.status === 'awaiting_url') {
        setOauthMsg('Waiting for the OAuth URL from claude CLI…');
    } else if (s.status === 'completed') {
        setOauthMsg('OAuth completed. Redirecting…', 'success');
        clearInterval(oauthPoll);
        setTimeout(() => window.location = "{{ route('admin.integrations.index') }}", 800);
    } else if (s.status === 'failed') {
        clearInterval(oauthPoll);
        setOauthMsg('Failed: ' + (s.error || 'unknown error'), 'error');
        document.getElementById('oauth-start').disabled = false;
    } else if (s.status === 'starting') {
        setOauthMsg('Starting…');
    }
}

async function submitOauthCode() {
    const code = document.getElementById('oauth-code').value.trim();
    if (!code || !oauthSession) return;
    const res = await fetch("/admin/integrations/claude/oauth/" + oauthSession + "/code", {
        method: 'POST',
        headers: {
            'X-CSRF-TOKEN': CSRF,
            'Content-Type': 'application/json',
            'Accept': 'application/json',
        },
        body: JSON.stringify({code}),
    });
    if (res.ok) {
        setOauthMsg('Code submitted, waiting for claude to finish…');
    } else {
        setOauthMsg('Failed to submit code.', 'error');
    }
}

async function cancelOauth() {
    if (!oauthSession) return;
    await fetch("/admin/integrations/claude/oauth/" + oauthSession + "/cancel", {
        method: 'POST',
        headers: {'X-CSRF-TOKEN': CSRF},
    });
    clearInterval(oauthPoll);
    setOauthMsg('Cancelled.', 'error');
    document.getElementById('oauth-start').disabled = false;
}

function setOauthMsg(text, kind) {
    const el = document.getElementById('oauth-msg');
    el.className = 'flash ' + (kind || '');
    el.textContent = text;
}
</script>
@endsection
