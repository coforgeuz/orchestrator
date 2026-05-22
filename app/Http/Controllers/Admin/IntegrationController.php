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
    public function __construct(private readonly ClaudeAuthService $claudeAuth) {}

    public function index(): View
    {
        return view('admin.integrations.index', [
            'integrations' => Integration::orderByDesc('id')->get(),
        ]);
    }

    public function create(Request $request): View
    {
        $provider = (string) $request->query('provider', 'claude');
        $mode = (string) $request->query('mode', 'subscription');

        return view('admin.integrations.create', [
            'provider' => $provider,
            'mode' => in_array($mode, ['subscription', 'api_token'], true) ? $mode : 'subscription',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        if ($data['mode'] === 'api_token') {
            $row = $this->claudeAuth->saveApiToken($data['token'], $data['label']);

            return redirect()->route('admin.integrations.index')
                ->with('status', "API token integration '{$row->label}' saved.");
        }

        // mode = subscription (manual paste path — interactive flow uses the
        // dedicated oauth endpoints, not this one).
        $row = $this->claudeAuth->saveManualSubscriptionToken($data['token'], $data['label']);

        return redirect()->route('admin.integrations.index')
            ->with('status', "Subscription credential '{$row->label}' saved.");
    }

    public function show(Integration $integration): View
    {
        return view('admin.integrations.show', ['integration' => $integration]);
    }

    public function destroy(Integration $integration): RedirectResponse
    {
        $label = $integration->label ?? ('#'.$integration->id);
        $integration->delete();

        return redirect()->route('admin.integrations.index')
            ->with('status', "Integration '{$label}' deleted.");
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
