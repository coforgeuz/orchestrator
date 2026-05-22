<?php

declare(strict_types=1);

use App\Models\Integration;
use App\Models\User;

function makeIntegrationAdmin(): User
{
    return User::create([
        'name' => 'Admin',
        'email' => 'admin-integrations@example.test',
        'password' => 'secret',
    ]);
}

it('redirects guests away from the integrations index', function (): void {
    $this->get(route('admin.integrations.index'))->assertRedirect('/login');
});

it('renders the integrations index for an authenticated user', function (): void {
    $this->actingAs(makeIntegrationAdmin())
        ->get(route('admin.integrations.index'))
        ->assertOk()
        ->assertSee('Integrations');
});

it('persists an api_token integration with encrypted token', function (): void {
    $this->actingAs(makeIntegrationAdmin());

    $this->post(route('admin.integrations.store'), [
        'provider' => 'claude',
        'mode' => 'api_token',
        'label' => 'team-key',
        'token' => 'sk-ant-secret-123',
    ])->assertRedirect(route('admin.integrations.index'));

    /** @var Integration $row */
    $row = Integration::firstWhere('label', 'team-key');
    expect($row)->not->toBeNull();
    expect($row->mode)->toBe('api_token');
    expect($row->status)->toBe('authorized');
    expect($row->token)->toBe('sk-ant-secret-123');

    // Encrypted at rest — raw DB column should differ from plaintext.
    $raw = DB::table('integrations')->where('id', $row->id)->value('token');
    expect($raw)->not->toBe('sk-ant-secret-123');
});

it('persists a manual subscription integration', function (): void {
    $this->actingAs(makeIntegrationAdmin());

    $this->post(route('admin.integrations.store'), [
        'provider' => 'claude',
        'mode' => 'subscription',
        'label' => 'personal-oauth',
        'token' => '{"accessToken":"abc","expiresAt":1234567890}',
    ])->assertRedirect(route('admin.integrations.index'));

    $row = Integration::firstWhere('label', 'personal-oauth');
    expect($row)->not->toBeNull();
    expect($row->mode)->toBe('subscription');
    expect($row->meta)->toHaveKey('expires_at');
});

it('deletes an integration', function (): void {
    $this->actingAs(makeIntegrationAdmin());
    $row = Integration::factory()->create();

    $this->delete(route('admin.integrations.destroy', $row))
        ->assertRedirect(route('admin.integrations.index'));

    expect(Integration::find($row->id))->toBeNull();
});

it('shows an integration with masked token', function (): void {
    $this->actingAs(makeIntegrationAdmin());
    $row = Integration::factory()->create(['token' => 'sk-ant-supersecret-abcd']);

    $this->get(route('admin.integrations.show', $row))
        ->assertOk()
        ->assertSee('abcd')
        ->assertDontSee('sk-ant-supersecret-abcd');
});

it('starts an oauth session and returns a session id', function (): void {
    $this->actingAs(makeIntegrationAdmin());

    $res = $this->postJson(route('admin.integrations.claude.oauth.start'));

    $res->assertOk()->assertJsonStructure(['session_id', 'status']);
});

it('accepts a submitted oauth code', function (): void {
    $this->actingAs(makeIntegrationAdmin());

    $session = 'test-session-uuid';
    $this->postJson(route('admin.integrations.claude.oauth.code', $session), ['code' => 'xyz'])
        ->assertOk()
        ->assertJson(['ok' => true]);

    expect(cache()->get('claude_oauth:'.$session.':code'))->toBe('xyz');
});
