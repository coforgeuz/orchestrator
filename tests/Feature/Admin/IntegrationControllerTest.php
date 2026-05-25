<?php

declare(strict_types=1);

use App\Models\Integration;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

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
        'token' => 'raw-access-token',
    ])->assertRedirect(route('admin.integrations.index'));

    $row = Integration::where('provider', 'claude')->where('mode', 'subscription')->first();
    expect($row)->not->toBeNull();
    expect($row->meta)->toMatchArray(['source' => 'manual_paste']);
});

it('disables a provider by deleting all its integrations', function (): void {
    $this->actingAs(makeIntegrationAdmin());
    Integration::factory()->count(2)->create(['provider' => 'claude']);

    $this->delete(route('admin.integrations.disable', 'claude'))
        ->assertRedirect(route('admin.integrations.index'));

    expect(Integration::where('provider', 'claude')->count())->toBe(0);
});

it('rejects disabling an unknown provider', function (): void {
    $this->actingAs(makeIntegrationAdmin());

    $this->delete(route('admin.integrations.disable', 'unknown'))
        ->assertNotFound();
});

it('starts an oauth session and returns a session id', function (): void {
    Queue::fake();
    $this->actingAs(makeIntegrationAdmin());

    $this->postJson(route('admin.integrations.claude.oauth.start'))
        ->assertOk()
        ->assertJsonStructure(['session_id', 'status']);
});

it('accepts a submitted oauth code', function (): void {
    $this->actingAs(makeIntegrationAdmin());

    $session = 'test-session-uuid';
    $this->postJson(route('admin.integrations.claude.oauth.code', $session), ['code' => 'xyz'])
        ->assertOk()
        ->assertJson(['ok' => true]);

    expect(cache()->get('claude_oauth:'.$session.':code'))->toBe('xyz');
});
