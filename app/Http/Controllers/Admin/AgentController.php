<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Agents\Role;
use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\AgentTrackerIdentity;
use App\Models\AiDriver;
use App\Models\TrackerConfig;
use App\Support\DefaultSkills;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class AgentController extends Controller
{
    public function index(): View
    {
        return view('admin.agents.index', [
            'agents' => Agent::with('driver')->orderBy('id')->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.agents.form', [
            'agent'           => new Agent(['enabled' => true]),
            'drivers'         => AiDriver::orderBy('name')->get(),
            'roles'           => Role::cases(),
            'roleClassMap'    => Role::defaultClassMap(),
            'defaultSkillMap' => DefaultSkills::all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $agent = Agent::create($data);
        return redirect()->route('admin.agents.show', $agent)->with('status', "Agent '{$agent->name}' created.");
    }

    public function show(Agent $agent): View
    {
        $agent->load(['identities.trackerConfig', 'projects', 'driver']);
        return view('admin.agents.show', [
            'agent' => $agent,
            'trackers' => TrackerConfig::orderBy('name')->get()
                ->reject(fn (TrackerConfig $t) => $agent->identities->contains('tracker_config_id', $t->id)),
        ]);
    }

    public function edit(Agent $agent): View
    {
        return view('admin.agents.form', [
            'agent'           => $agent,
            'drivers'         => AiDriver::orderBy('name')->get(),
            'roles'           => Role::cases(),
            'roleClassMap'    => Role::defaultClassMap(),
            'defaultSkillMap' => DefaultSkills::all(),
        ]);
    }

    public function update(Request $request, Agent $agent): RedirectResponse
    {
        $data = $this->validated($request, $agent->id);
        $agent->update($data);
        return redirect()->route('admin.agents.show', $agent)->with('status', 'Agent updated.');
    }

    public function destroy(Agent $agent): RedirectResponse
    {
        $name = $agent->name;
        $agent->delete();
        return redirect()->route('admin.agents.index')->with('status', "Agent '{$name}' deleted.");
    }

    /**
     * Bulk-create the bundled default agents (one per role) using the
     * skill files under database/seeds/skills/. Existing agents named
     * "default-<role>" are left alone — re-running is safe.
     */
    public function seedDefaults(): RedirectResponse
    {
        $defaultDriver = AiDriver::where('is_default', true)->where('enabled', true)->first()
            ?? AiDriver::where('enabled', true)->orderBy('id')->first();

        $created = 0;
        $skipped = 0;

        foreach (DefaultSkills::all() as $roleValue => $skill) {
            $name = "default-{$roleValue}";
            if (Agent::where('name', $name)->exists()) {
                $skipped++;
                continue;
            }

            $role = Role::from($roleValue);
            Agent::create([
                'name' => $name,
                'role' => $role->value,
                'skill' => $skill,
                'class_override' => null,
                'driver_id' => $defaultDriver?->id,
                'enabled' => true,
            ]);
            $created++;
        }

        $msg = "Created {$created} default agent(s).";
        if ($skipped > 0) $msg .= " {$skipped} already existed.";
        return redirect()->route('admin.agents.index')->with('status', $msg);
    }

    public function storeIdentity(Request $request, Agent $agent): RedirectResponse
    {
        $data = $request->validate([
            'tracker_config_id' => ['required', 'integer', 'exists:tracker_configs,id'],
            'email'             => ['nullable', 'string', 'max:255'],
            'api_token'         => ['nullable', 'string'],
            'account_id'        => ['nullable', 'string', 'max:255'],
        ]);

        AgentTrackerIdentity::updateOrCreate(
            ['agent_id' => $agent->id, 'tracker_config_id' => $data['tracker_config_id']],
            [
                'email' => $data['email'] ?? null,
                'api_token' => $data['api_token'] ?? null,
                'account_id' => $data['account_id'] ?? null,
            ],
        );

        return back()->with('status', 'Identity saved.');
    }

    public function updateIdentity(Request $request, Agent $agent, AgentTrackerIdentity $identity): RedirectResponse
    {
        abort_unless($identity->agent_id === $agent->id, 404);
        $data = $request->validate([
            'email'      => ['nullable', 'string', 'max:255'],
            'api_token'  => ['nullable', 'string'],
            'account_id' => ['nullable', 'string', 'max:255'],
        ]);
        $identity->update($data);
        return back()->with('status', 'Identity updated.');
    }

    public function destroyIdentity(Agent $agent, AgentTrackerIdentity $identity): RedirectResponse
    {
        abort_unless($identity->agent_id === $agent->id, 404);
        $identity->delete();
        return back()->with('status', 'Identity removed.');
    }

    private function validated(Request $request, ?int $id): array
    {
        $data = $request->validate([
            'name'           => ['required', 'string', 'max:255', Rule::unique('agents', 'name')->ignore($id)],
            'role'           => ['required', Rule::in(array_map(fn (Role $r) => $r->value, Role::cases()))],
            'skill'          => ['required', 'string'],
            'class_override' => ['nullable', 'string', 'max:255'],
            'driver_id'      => ['nullable', 'integer', 'exists:ai_drivers,id'],
            'enabled'        => ['nullable', 'boolean'],
        ]);
        $data['enabled'] = (bool) ($data['enabled'] ?? false);
        $data['driver_id'] = $data['driver_id'] ?: null;
        $data['class_override'] = $data['class_override'] ?: null;
        return $data;
    }
}
