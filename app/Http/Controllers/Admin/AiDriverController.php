<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiDriver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class AiDriverController extends Controller
{
    public function index(): View
    {
        return view('admin.drivers.index', [
            'drivers' => AiDriver::orderBy('id')->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.drivers.form', ['driver' => new AiDriver(['transport' => 'cli', 'timeout' => 600, 'enabled' => true])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $this->applyDefaultFlag($data);
        AiDriver::create($data);

        return redirect()->route('admin.drivers.index')->with('status', "Driver '{$data['name']}' created.");
    }

    public function edit(AiDriver $driver): View
    {
        return view('admin.drivers.form', ['driver' => $driver]);
    }

    public function update(Request $request, AiDriver $driver): RedirectResponse
    {
        $data = $this->validated($request, $driver->id);
        $this->applyDefaultFlag($data, $driver->id);
        $driver->update($data);

        return redirect()->route('admin.drivers.index')->with('status', "Driver '{$driver->name}' updated.");
    }

    public function destroy(AiDriver $driver): RedirectResponse
    {
        $name = $driver->name;
        $driver->delete();

        return redirect()->route('admin.drivers.index')->with('status', "Driver '{$name}' deleted.");
    }

    private function validated(Request $request, ?int $id): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('ai_drivers', 'name')->ignore($id)],
            'transport' => ['required', Rule::in(['api', 'cli'])],
            'provider' => ['nullable', 'string', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            'api_key' => ['nullable', 'string'],
            'binary' => ['nullable', 'string', 'max:255'],
            'args' => ['nullable', 'string'],
            'timeout' => ['required', 'integer', 'min:1'],
            'is_default' => ['nullable', 'boolean'],
            'enabled' => ['nullable', 'boolean'],
        ]);

        $data['args'] = $this->parseLines($data['args'] ?? null);
        $data['args'] = $this->normaliseClaudeArgs($data);
        $data['is_default'] = (bool) ($data['is_default'] ?? false);
        $data['enabled'] = (bool) ($data['enabled'] ?? false);

        return $data;
    }

    /**
     * For claude-CLI rows, force-include the flags the live-output panel
     * and orchestrator both depend on, deduping any the user already
     * typed:
     *   --dangerously-skip-permissions  (no interactive prompts in worker)
     *   -p                              (print / non-interactive)
     *   --output-format stream-json     (parsed by ClaudeStreamJsonParser)
     *   --verbose                       (so events stream as they happen)
     * Only kicks in when transport is cli and the binary looks like
     * claude — leaves gemini-cli, agent-cli, and other CLIs untouched.
     */
    private function normaliseClaudeArgs(array $data): ?array
    {
        $transport = (string) ($data['transport'] ?? '');
        if ($transport !== 'cli') {
            return $data['args'] ?? null;
        }

        $binary = trim((string) ($data['binary'] ?? ''));
        $base = $binary !== '' ? basename($binary) : '';
        if (! str_contains(strtolower($base), 'claude')) {
            return $data['args'] ?? null;
        }

        $userArgs = (array) ($data['args'] ?? []);
        $userArgs = array_values(array_map('strval', $userArgs));

        // Drop every variant of the required flags so we can re-emit
        // them in canonical order. Handles:
        //   --output-format stream-json   (two tokens)
        //   --output-format=stream-json   (single token)
        //   --output-format anything-else (kept — not what we required)
        $cleaned = [];
        $count = count($userArgs);
        for ($i = 0; $i < $count; $i++) {
            $a = $userArgs[$i];
            if ($a === '--dangerously-skip-permissions') {
                continue;
            }
            if ($a === '-p' || $a === '--print') {
                continue;
            }
            if ($a === '--verbose') {
                continue;
            }
            if ($a === '--output-format=stream-json') {
                continue;
            }
            if ($a === '--output-format' && $i + 1 < $count && $userArgs[$i + 1] === 'stream-json') {
                $i++; // skip the value too

                continue;
            }
            $cleaned[] = $a;
        }

        $required = [
            '--dangerously-skip-permissions',
            '-p',
            '--output-format', 'stream-json',
            '--verbose',
        ];

        return array_values(array_merge($cleaned, $required));
    }

    private function applyDefaultFlag(array &$data, ?int $exceptId = null): void
    {
        if (! empty($data['is_default'])) {
            AiDriver::query()->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
                ->update(['is_default' => false]);
        }
    }

    private function parseLines(?string $blob): ?array
    {
        if ($blob === null || trim($blob) === '') {
            return null;
        }
        $lines = preg_split('/\r?\n/', $blob) ?: [];
        $out = array_values(array_filter(array_map('trim', $lines), static fn ($s) => $s !== ''));

        return $out === [] ? null : $out;
    }
}
