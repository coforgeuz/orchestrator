<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\ProcessControl\ProcessControl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rule;
use Illuminate\Http\Request;

final class ProcessController extends Controller
{
    public function __construct(private readonly ProcessControl $processes) {}

    public function start(Request $request, string $service): RedirectResponse
    {
        return $this->dispatchAction($request, $service, 'start');
    }

    public function stop(Request $request, string $service): RedirectResponse
    {
        return $this->dispatchAction($request, $service, 'stop');
    }

    public function restart(Request $request, string $service): RedirectResponse
    {
        return $this->dispatchAction($request, $service, 'restart');
    }

    public function restartAll(): RedirectResponse
    {
        $results = [];
        foreach (ProcessControl::SERVICES as $service) {
            $results[$service] = $this->processes->restart($service);
        }

        $failures = array_filter($results, static fn (array $r): bool => ! $r['ok']);

        if ($failures === []) {
            $message = 'Restarted: ' . implode(', ', array_keys($results)) . '.';
            return redirect()->route('admin.dashboard')->with('status', $message);
        }

        $detail = collect($failures)
            ->map(static fn (array $r, string $name): string => "{$name}: {$r['message']}")
            ->implode(' | ');

        return redirect()->route('admin.dashboard')->with('error', "Restart failed — {$detail}");
    }

    private function dispatchAction(Request $request, string $service, string $action): RedirectResponse
    {
        $request->merge(['service' => $service])->validate([
            'service' => ['required', Rule::in(ProcessControl::SERVICES)],
        ]);

        $result = match ($action) {
            'start'   => $this->processes->start($service),
            'stop'    => $this->processes->stop($service),
            'restart' => $this->processes->restart($service),
        };

        $key = $result['ok'] ? 'status' : 'error';
        return redirect()->route('admin.dashboard')->with($key, $result['message']);
    }
}
