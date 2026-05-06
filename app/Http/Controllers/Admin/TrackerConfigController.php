<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TrackerConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class TrackerConfigController extends Controller
{
    public function index(): View
    {
        return view('admin.trackers.index', [
            'trackers' => TrackerConfig::orderBy('id')->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.trackers.form', ['tracker' => new TrackerConfig(['type' => 'jira', 'enabled' => true])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        TrackerConfig::create($data);
        return redirect()->route('admin.trackers.index')->with('status', "Tracker '{$data['name']}' created.");
    }

    public function edit(TrackerConfig $tracker): View
    {
        return view('admin.trackers.form', ['tracker' => $tracker]);
    }

    public function update(Request $request, TrackerConfig $tracker): RedirectResponse
    {
        $data = $this->validated($request, $tracker->id);
        $tracker->update($data);
        return redirect()->route('admin.trackers.index')->with('status', "Tracker '{$tracker->name}' updated.");
    }

    public function destroy(TrackerConfig $tracker): RedirectResponse
    {
        $name = $tracker->name;
        $tracker->delete();
        return redirect()->route('admin.trackers.index')->with('status', "Tracker '{$name}' deleted.");
    }

    private function validated(Request $request, ?int $id): array
    {
        $data = $request->validate([
            'name'       => ['required', 'string', 'max:255', Rule::unique('tracker_configs', 'name')->ignore($id)],
            'type'       => ['required', Rule::in(['jira'])],
            'base_url'   => ['nullable', 'string'],
            'email'      => ['nullable', 'string', 'max:255'],
            'api_token'  => ['nullable', 'string'],
            'account_id' => ['nullable', 'string', 'max:255'],
            'options'    => ['nullable', 'string'],
            'enabled'    => ['nullable', 'boolean'],
        ]);

        $data['base_url'] = $data['base_url'] !== null ? rtrim((string) $data['base_url'], '/') : null;
        $data['enabled'] = (bool) ($data['enabled'] ?? false);

        if (! empty($data['options'])) {
            $decoded = json_decode((string) $data['options'], true);
            if (! is_array($decoded)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'options' => 'Options must be valid JSON (object or array).',
                ]);
            }
            $data['options'] = $decoded;
        } else {
            $data['options'] = null;
        }

        return $data;
    }
}
