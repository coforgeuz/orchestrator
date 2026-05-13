<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TrackerConfig;
use App\Support\HttpErrorContext;
use App\Tasks\Contracts\TrackerRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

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

    /**
     * JSON endpoint that returns the projects/boards visible to this
     * tracker config's workspace credentials. Used by the project
     * create/edit form to populate the project-key dropdown so operators
     * don't hand-type keys. Returns a structured error (with HTTP status
     * + truncated response body) when the tracker call fails so the
     * frontend can show a useful hint instead of falling back silently.
     */
    public function projects(TrackerConfig $tracker, TrackerRegistry $trackers): JsonResponse
    {
        if (! $tracker->enabled) {
            return response()->json([
                'projects' => [],
                'error' => "Tracker '{$tracker->name}' is disabled.",
            ], 422);
        }

        try {
            $client = $trackers->forConfig($tracker);
            $projects = $client->listProjects();
        } catch (Throwable $e) {
            return response()->json([
                'projects' => [],
                'error' => $e->getMessage(),
                ...HttpErrorContext::from($e),
            ], 502);
        }

        return response()->json(['projects' => $projects]);
    }

    private function validated(Request $request, ?int $id): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('tracker_configs', 'name')->ignore($id)],
            'type' => ['required', Rule::in(['jira'])],
            'base_url' => ['nullable', 'string'],
            'email' => ['nullable', 'string', 'max:255'],
            'api_token' => ['nullable', 'string'],
            'account_id' => ['nullable', 'string', 'max:255'],
            'options' => ['nullable', 'string'],
            'enabled' => ['nullable', 'boolean'],
        ]);

        $data['base_url'] = $data['base_url'] !== null ? rtrim((string) $data['base_url'], '/') : null;
        $data['enabled'] = (bool) ($data['enabled'] ?? false);

        if (! empty($data['options'])) {
            $decoded = json_decode((string) $data['options'], true);
            if (! is_array($decoded)) {
                throw ValidationException::withMessages([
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
