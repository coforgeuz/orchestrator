<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SystemLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * System logs page: lifecycle/output of the long-running infra
 * processes (task poller + queue worker). Backed by system_logs;
 * /admin/logs is for run/agent logs and lives separately.
 */
final class SystemLogController extends Controller
{
    private const SERVICES = [
        SystemLog::SERVICE_POLLER,
        SystemLog::SERVICE_QUEUE,
    ];

    public function index(Request $request): View
    {
        $service = $this->resolveService($request->query('service'));
        $level   = $this->resolveLevel($request->query('level'));
        $needle  = trim((string) $request->query('q', ''));

        $logs = $this->baseQuery($service, $level, $needle)
            ->latest('id')
            ->paginate(40)
            ->withQueryString();

        return view('admin.system-logs.index', [
            'logs'     => $logs,
            'services' => self::SERVICES,
            'filters'  => [
                'service' => $service ?? '',
                'level'   => $level ?? '',
                'q'       => $needle,
            ],
        ]);
    }

    public function stream(Request $request): JsonResponse
    {
        $service = $this->resolveService($request->query('service'));
        $level   = $this->resolveLevel($request->query('level'));
        $needle  = trim((string) $request->query('q', ''));

        $sinceId = (int) $request->query('since_id', 0);
        $limit   = max(1, min(100, (int) $request->query('limit', 40)));

        $query = $this->baseQuery($service, $level, $needle);

        if ($sinceId > 0) {
            $query->where('id', '>', $sinceId);
        }

        $logs = $query->orderBy('id', $sinceId > 0 ? 'asc' : 'desc')
            ->limit($limit)
            ->get();

        return response()->json([
            'logs' => $logs->map(fn (SystemLog $log) => [
                'id'               => $log->id,
                'created_at'       => $log->created_at?->toIso8601String(),
                'created_at_human' => $log->created_at?->toDateTimeString(),
                'service'          => $log->service,
                'level'            => $log->level,
                'action'           => $log->action,
                'message'          => $log->message,
                'context'          => $log->context,
            ])->values(),
            'max_id' => (int) (SystemLog::max('id') ?? 0),
        ]);
    }

    public function clear(Request $request): RedirectResponse
    {
        $service = $this->resolveService($request->input('service'));

        $deleted = SystemLog::query()
            ->when($service !== null, fn ($q) => $q->where('service', $service))
            ->delete();

        $label = $service ?? 'all services';
        return redirect()->route('admin.system-logs.index')
            ->with('status', "Cleared {$deleted} system log entr" . ($deleted === 1 ? 'y' : 'ies') . " ({$label}).");
    }

    private function baseQuery(?string $service, ?string $level, string $needle)
    {
        $q = SystemLog::query()
            ->forService($service)
            ->forLevel($level);

        if ($needle !== '') {
            $q->where(function ($w) use ($needle): void {
                $w->where('message', 'like', "%{$needle}%")
                    ->orWhere('action', 'like', "%{$needle}%");
            });
        }

        return $q;
    }

    private function resolveService(mixed $raw): ?string
    {
        $value = is_string($raw) ? trim($raw) : '';
        return in_array($value, self::SERVICES, true) ? $value : null;
    }

    private function resolveLevel(mixed $raw): ?string
    {
        $value = is_string($raw) ? trim($raw) : '';
        return in_array($value, ['info', 'warning', 'error', 'debug'], true) ? $value : null;
    }
}
