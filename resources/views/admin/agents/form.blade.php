@extends('layouts.admin')
@section('title', $agent->exists ? 'Edit agent' : 'New agent')
@section('content')
<div class="card">
    <h1>{{ $agent->exists ? 'Edit' : 'New' }} agent</h1>
    <form method="POST" action="{{ $agent->exists ? route('admin.agents.update', $agent) : route('admin.agents.store') }}">
        @csrf
        @if ($agent->exists) @method('PUT') @endif

        <div class="row">
            <div class="field">
                <label>Name</label>
                <input type="text" name="name" value="{{ old('name', $agent->name) }}" required>
            </div>
            <div class="field">
                <label>Role</label>
                <select name="role" id="role-select" required>
                    <option value="">— choose —</option>
                    @foreach ($roles as $r)
                        <option value="{{ $r->value }}"
                                data-default-class="{{ $r->defaultClass() ?? '' }}"
                                @selected(old('role', $agent->role) === $r->value)>{{ $r->value }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label>AI driver</label>
                <select name="driver_id">
                    <option value="">(default)</option>
                    @foreach ($drivers as $d)
                        <option value="{{ $d->id }}" @selected(old('driver_id', $agent->driver_id) == $d->id)>{{ $d->name }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="row">
            <div class="field full">
                <label>
                    <input type="checkbox" id="class-override-toggle"
                           @checked(old('class_override', $agent->class_override))>
                    Use a custom Agent subclass
                </label>
                <div id="class-override-wrap" style="margin-top:8px; display:none;">
                    <input type="text" name="class_override" id="class-override"
                           value="{{ old('class_override', $agent->class_override) }}"
                           placeholder="App\Agents\Roles\YourCustomAgent">
                    <div class="help" id="class-help">
                        Fully-qualified class name. Leave the checkbox off to use the role's default class.
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="field full">
                <label>
                    Skill (system prompt)
                    <button type="button" id="load-default-skill" class="btn sm" style="margin-left:8px; font-weight:400;">Load default for role</button>
                </label>
                <textarea name="skill" id="skill-input" rows="20" required>{{ old('skill', $agent->skill) }}</textarea>
                <div class="help" id="skill-help">The full system prompt the agent runs with. Markdown-friendly.</div>
            </div>
        </div>

        <div class="row">
            <div class="field">
                <label><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $agent->enabled ?? true))> Enabled</label>
            </div>
        </div>

        <div class="submit-row">
            <button type="submit" class="btn primary">Save</button>
            <a href="{{ route('admin.agents.index') }}" class="btn">Cancel</a>
        </div>
    </form>
</div>

<script>
(function () {
    const select = document.getElementById('role-select');
    const input  = document.getElementById('class-override');
    const wrap   = document.getElementById('class-override-wrap');
    const toggle = document.getElementById('class-override-toggle');
    const skillInput  = document.getElementById('skill-input');
    const skillHelp   = document.getElementById('skill-help');
    const skillButton = document.getElementById('load-default-skill');
    const defaultSkills = @json($defaultSkillMap);
    const defaultSkillBodies = new Set(Object.values(defaultSkills));

    function defaultSkillForCurrentRole() {
        return defaultSkills[select.value] || '';
    }

    function syncOverride() {
        if (toggle.checked) {
            wrap.style.display = 'block';
            input.disabled = false;
        } else {
            wrap.style.display = 'none';
            input.disabled = true;
            input.value = '';
        }
    }

    function renderSkillHint() {
        const hasDefaultSkill = !!defaultSkillForCurrentRole();
        skillButton.style.display = hasDefaultSkill ? 'inline-block' : 'none';
        skillHelp.textContent = hasDefaultSkill
            ? "A bundled default skill is available for this role — click \"Load default for role\" to populate."
            : "The full system prompt the agent runs with. Markdown-friendly.";
    }

    toggle.addEventListener('change', syncOverride);

    select.addEventListener('change', function () {
        const skillDef = defaultSkillForCurrentRole();
        if (skillDef && (skillInput.value.trim() === '' || defaultSkillBodies.has(skillInput.value.trim()))) {
            skillInput.value = skillDef;
        }
        renderSkillHint();
    });

    skillButton.addEventListener('click', function () {
        const def = defaultSkillForCurrentRole();
        if (! def) return;
        if (skillInput.value.trim() !== '' && ! defaultSkillBodies.has(skillInput.value.trim())) {
            if (! confirm('Replace your current skill text with the default for this role?')) return;
        }
        skillInput.value = def;
    });

    syncOverride();
    renderSkillHint();
})();
</script>
@endsection
