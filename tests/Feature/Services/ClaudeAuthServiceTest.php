<?php

declare(strict_types=1);

use App\Jobs\RunClaudeOauthLoginJob;
use App\Models\Integration;
use App\Services\Integrations\ClaudeAuthService;

it('persists an api token and encrypts at rest', function (): void {
    $service = app(ClaudeAuthService::class);

    $integration = $service->saveApiToken('sk-ant-12345', 'my-key');

    expect($integration->mode)->toBe('api_token');
    expect($integration->status)->toBe('authorized');
    expect($integration->token)->toBe('sk-ant-12345');

    $raw = DB::table('integrations')->where('id', $integration->id)->value('token');
    expect($raw)->not->toBe('sk-ant-12345');
});

it('persists a manual subscription token and extracts expires_at when JSON', function (): void {
    $service = app(ClaudeAuthService::class);

    $blob = json_encode(['accessToken' => 'abc', 'expiresAt' => 9_999_999_999]);
    $integration = $service->saveManualSubscriptionToken((string) $blob, 'sub-1');

    expect($integration->mode)->toBe('subscription');
    expect($integration->meta)->toMatchArray(['source' => 'manual_paste', 'expires_at' => 9_999_999_999]);
});

it('writes a submitted code to cache', function (): void {
    $service = app(ClaudeAuthService::class);

    $service->submitCode('sess-1', 'code-abc');

    expect(cache()->get(ClaudeAuthService::CACHE_PREFIX.'sess-1:code'))->toBe('code-abc');
});

it('returns a sensible payload for unknown sessions', function (): void {
    $service = app(ClaudeAuthService::class);

    $payload = $service->getSessionStatus('does-not-exist');

    expect($payload['status'])->toBe('unknown');
    expect($payload['error'])->toContain('not found');
});

it('extracts the first claude oauth url from a stream of CLI output', function (): void {
    $output = "Welcome to claude\nBrowse to https://claude.ai/oauth/authorize?client_id=abc&state=xyz to continue\nthen paste code:";

    $url = ClaudeAuthService::extractOauthUrl($output);

    expect($url)->toBe('https://claude.ai/oauth/authorize?client_id=abc&state=xyz');
});

it('returns null when no oauth url is present', function (): void {
    expect(ClaudeAuthService::extractOauthUrl("no urls here\nat all"))->toBeNull();
});

it('starts an oauth session and records a starting state in cache', function (): void {
    Queue::fake();
    $service = app(ClaudeAuthService::class);

    $sessionId = $service->startOauthSession();

    expect($sessionId)->not->toBeEmpty();
    $state = $service->getSessionStatus($sessionId);
    expect($state['status'])->toBe('starting');
    Queue::assertPushed(RunClaudeOauthLoginJob::class);
});

it('uses the integration factory', function (): void {
    $row = Integration::factory()->create(['label' => 'factory-test']);
    expect($row->status)->toBe('authorized');
    expect($row->provider)->toBe('claude');
});
