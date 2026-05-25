<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Services\Integrations\ClaudeAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class IntegrationController extends Controller
{
    /**
     * Statically defined catalogue of available providers. Credentials for
     * each are stored in the `integrations` table; this list is the source
     * of truth for what shows up as a card on the index page.
     *
     * @var list<array{key: string, name: string, description: string, icon: string, modes: list<string>}>
     */
    private const PROVIDERS = [
        [
            'key' => 'claude',
            'name' => 'Claude',
            'description' => 'Anthropic Claude via subscription (OAuth) or API token.',
            'icon' => 'fa-solid fa-robot',
            'modes' => ['subscription', 'api_token'],
        ],
    ];

    public function __construct(private readonly ClaudeAuthService $claudeAuth) {}

    public function index(): View
    {
        $existing = Integration::query()
            ->orderByDesc('id')
            ->get()
            ->groupBy('provider');

        $providers = array_map(static function (array $p) use ($existing): array {
            $rows = $existing->get($p['key']);
            $primary = $rows?->first();

            return [
                ...$p,
                'enabled' => $primary !== null,
                'integration' => $primary,
                'count' => $rows?->count() ?? 0,
            ];
        }, self::PROVIDERS);

        return view('admin.integrations.index', [
            'providers' => $providers,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        if ($data['mode'] === 'api_token') {
            $row = $this->claudeAuth->saveApiToken($data['token'], $data['label']);

            return redirect()->route('admin.integrations.index')
                ->with('status', "Claude API token '{$row->label}' saved.");
        }

        $row = $this->claudeAuth->saveManualSubscriptionToken($data['token'], $data['label']);

        return redirect()->route('admin.integrations.index')
            ->with('status', "Claude subscription credential '{$row->label}' saved.");
    }

    public function disable(string $provider): RedirectResponse
    {
        if (! in_array($provider, array_column(self::PROVIDERS, 'key'), true)) {
            abort(404);
        }

        $count = Integration::query()->where('provider', $provider)->delete();

        return redirect()->route('admin.integrations.index')
            ->with('status', "Disabled {$provider} ({$count} credential(s) removed).");
    }

    public function oauthStart(): JsonResponse
    {
        $sessionId = $this->claudeAuth->startOauthSession();

        return response()->json([
            'session_id' => $sessionId,
            'status' => 'starting',
        ]);
    }

    public function oauthStatus(string $session): JsonResponse
    {
        return response()->json($this->claudeAuth->getSessionStatus($session));
    }

    public function oauthCode(Request $request, string $session): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string']]);
        $this->claudeAuth->submitCode($session, $data['code']);

        return response()->json(['ok' => true]);
    }

    public function oauthCancel(string $session): JsonResponse
    {
        $this->claudeAuth->cancelSession($session);

        return response()->json(['ok' => true]);
    }

    /**
     * @return array{provider: string, mode: string, label: ?string, token: string}
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'provider' => ['required', 'string', Rule::in(['claude'])],
            'mode' => ['required', 'string', Rule::in(['subscription', 'api_token'])],
            'label' => ['nullable', 'string', 'max:255'],
            'token' => ['required', 'string'],
        ]);

        return [
            'provider' => $data['provider'],
            'mode' => $data['mode'],
            'label' => $data['label'] ?? null,
            'token' => $data['token'],
        ];
    }
}
