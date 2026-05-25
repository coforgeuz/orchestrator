<?php

declare(strict_types=1);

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

it('persists a manual subscription token', function (): void {
    $service = app(ClaudeAuthService::class);

    $integration = $service->saveManualSubscriptionToken('raw-access-token', 'sub-1');

    expect($integration->mode)->toBe('subscription');
    expect($integration->label)->toBe('sub-1');
    expect($integration->status)->toBe('authorized');
    expect($integration->meta)->toMatchArray(['source' => 'manual_paste']);
});

it('uses the integration factory', function (): void {
    $row = Integration::factory()->create(['label' => 'factory-test']);
    expect($row->status)->toBe('authorized');
    expect($row->provider)->toBe('claude');
});
