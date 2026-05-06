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
            'name'       => ['required', 'string', 'max:255', Rule::unique('ai_drivers', 'name')->ignore($id)],
            'transport'  => ['required', Rule::in(['api', 'cli'])],
            'provider'   => ['nullable', 'string', 'max:255'],
            'model'      => ['nullable', 'string', 'max:255'],
            'api_key'    => ['nullable', 'string'],
            'binary'     => ['nullable', 'string', 'max:255'],
            'args'       => ['nullable', 'string'],
            'timeout'    => ['required', 'integer', 'min:1'],
            'is_default' => ['nullable', 'boolean'],
            'enabled'    => ['nullable', 'boolean'],
        ]);

        $data['args'] = $this->parseLines($data['args'] ?? null);
        $data['is_default'] = (bool) ($data['is_default'] ?? false);
        $data['enabled'] = (bool) ($data['enabled'] ?? false);
        return $data;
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
        if ($blob === null || trim($blob) === '') return null;
        $lines = preg_split('/\r?\n/', $blob) ?: [];
        $out = array_values(array_filter(array_map('trim', $lines), static fn ($s) => $s !== ''));
        return $out === [] ? null : $out;
    }
}
