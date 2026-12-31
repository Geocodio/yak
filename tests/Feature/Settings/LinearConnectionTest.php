<?php

use App\Channels\Linear\OAuthService;
use App\Jobs\Settings\ConnectLinearJob;
use App\Jobs\Settings\RevokeLinearAccessTokenJob;
use App\Models\ActionRun;
use App\Models\LinearOauthConnection;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('yak.channels.linear.oauth_client_id', 'cid');
    config()->set('yak.channels.linear.oauth_client_secret', 'csecret');
    config()->set('yak.channels.linear.oauth_redirect_uri', 'http://localhost/auth/linear/callback');
    config()->set('yak.channels.linear.oauth_scopes', 'read,write');
});

test('redirect route sends the user to Linear with correct params', function () {
    $this->actingAs(User::factory()->create());

    $response = $this->get('/auth/linear');

    $response->assertRedirect();
    $location = $response->headers->get('Location');
    expect($location)->toStartWith('https://linear.app/oauth/authorize?');

    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    expect($query)->toMatchArray([
        'client_id' => 'cid',
        'redirect_uri' => 'http://localhost/auth/linear/callback',
        'response_type' => 'code',
        'actor' => 'app',
        'prompt' => 'consent',
    ])
        ->and($query['scope'])->toBe('read write')
        ->and($query)->toHaveKey('state');
});

test('callback persists a connection on success', function () {
    Http::fake([
        'api.linear.app/oauth/token' => Http::response([
            'access_token' => 'lin_access_abc',
            'refresh_token' => 'lin_refresh_abc',
            'expires_in' => 86400,
            'scope' => 'read write',
            'token_type' => 'Bearer',
        ]),
        'api.linear.app/graphql' => Http::response([
            'data' => [
                'viewer' => ['id' => 'user-123', 'name' => 'Installer'],
                'organization' => ['id' => 'org-456', 'name' => 'Acme', 'urlKey' => 'acme'],
            ],
        ]),
    ]);

    $user = User::factory()->create();
    $this->actingAs($user);

    session()->put('linear_oauth_state', 'good-state');

    $this->get('/auth/linear/callback?code=xyz&state=good-state')
        ->assertRedirect(route('settings.linear'));

    $connection = LinearOauthConnection::query()->first();
    expect($connection)->not->toBeNull()
        ->and($connection->workspace_id)->toBe('org-456')
        ->and($connection->workspace_name)->toBe('Acme')
        ->and((string) $connection->access_token)->toBe('lin_access_abc')
        ->and((string) $connection->refresh_token)->toBe('lin_refresh_abc')
        ->and($connection->created_by_user_id)->toBe($user->id)
        ->and($connection->actor)->toBe('app');
});

test('callback flashes error when Linear returns an error response', function () {
    $this->actingAs(User::factory()->create());
    session()->put('linear_oauth_state', 'good');

    $this->get('/auth/linear/callback?state=good&error=access_denied')
        ->assertRedirect(route('settings.linear'));

    expect(LinearOauthConnection::count())->toBe(0);
});

test('callback checks the state in the request and exchanges the code in a job', function () {
    Queue::fake();
    $user = User::factory()->create();
    $this->actingAs($user);
    session()->put('linear_oauth_state', 'good-state');

    $this->get('/auth/linear/callback?code=xyz&state=good-state')->assertRedirect(route('settings.linear'));

    Queue::assertPushed(ConnectLinearJob::class, fn ($job) => $job instanceof ShouldBeEncrypted && $job->userId === $user->id);
    $run = ActionRun::query()->where('kind', 'linear.connect')->firstOrFail();
    expect($run->status)->toBe('pending')->and(json_encode($run->toArray()))->not->toContain('xyz');
});

test('a state mismatch or a missing code queues nothing', function () {
    Queue::fake();
    $this->actingAs(User::factory()->create());

    session()->put('linear_oauth_state', 'expected');
    $this->get('/auth/linear/callback?code=abc&state=tampered')->assertForbidden();

    session()->put('linear_oauth_state', 'good');
    $this->get('/auth/linear/callback?state=good')->assertRedirect(route('settings.linear'));

    Queue::assertNothingPushed();
});

test('the connect job reports the workspace on the run', function () {
    Http::fake([
        'api.linear.app/oauth/token' => Http::response(['access_token' => 'lin_access_abc', 'refresh_token' => 'r', 'expires_in' => 86400, 'scope' => 'read']),
        'api.linear.app/graphql' => Http::response(['data' => ['viewer' => ['id' => 'u', 'name' => 'I'], 'organization' => ['id' => 'o', 'name' => 'Acme', 'urlKey' => 'acme']]]),
    ]);
    $user = User::factory()->create();
    $run = ActionRuns::start($user, 'linear.connect', $user);

    (new ConnectLinearJob('secret-code', $user->id, $run->id))->handle(app(OAuthService::class));

    expect($run->fresh()->status)->toBe('done')->and($run->fresh()->result)->toBe(['workspaceName' => 'Acme']);
});

test('the connect job fails the run without leaking the code', function () {
    Http::fake(['api.linear.app/oauth/token' => Http::response('bad code secret-code', 400)]);
    $user = User::factory()->create();
    $run = ActionRuns::start($user, 'linear.connect', $user);

    (new ConnectLinearJob('secret-code', $user->id, $run->id))->handle(app(OAuthService::class));

    $run->refresh();
    expect($run->status)->toBe('failed')
        ->and($run->message)->toBe('Linear did not accept the sign-in. Try again.')
        ->and($run->message)->not->toContain('secret-code');
    expect(LinearOauthConnection::count())->toBe(0);
});

test('the revoke job tells Linear to drop the token', function () {
    Http::fake(['*linear.app/*' => Http::response()]);

    (new RevokeLinearAccessTokenJob('lin_access_abc'))->handle(app(OAuthService::class));

    Http::assertSent(fn ($request) => str_contains($request->url(), 'linear.app') && $request->hasHeader('Authorization', 'Bearer lin_access_abc'));
});

test('disconnect clears the row at once and revokes the token in a job', function () {
    Queue::fake();
    $this->actingAs(User::factory()->create());
    LinearOauthConnection::factory()->create(['access_token' => 'lin_access_abc']);

    $this->delete(route('settings.linear.disconnect'))->assertRedirect(route('settings.linear'));

    expect(LinearOauthConnection::count())->toBe(0);
    Queue::assertPushed(RevokeLinearAccessTokenJob::class);
});

test('the Linear page shows the stored toggle, and turning it off and on is saved', function () {
    $this->actingAs(User::factory()->create());
    $connection = LinearOauthConnection::factory()->create(['move_issues_to_started_state' => true]);

    $this->get(route('settings.linear'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Linear')
            ->where('linear.isConnected', true)
            ->where('linear.moveIssuesToStartedState', true)
            ->etc());

    foreach ([false, true] as $isOn) {
        $this->patch(route('settings.linear.update'), ['moveIssuesToStartedState' => $isOn])->assertRedirect();
        expect($connection->fresh()->move_issues_to_started_state)->toBe($isOn);
    }
});

test('the Linear page reports no connection, and whether OAuth is set up', function () {
    $this->actingAs(User::factory()->create());

    foreach ([['cid', true], [null, false]] as [$clientId, $isConfigured]) {
        config()->set('yak.channels.linear.oauth_client_id', $clientId);

        $this->get(route('settings.linear'))->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Linear')
            ->where('linear.isConnected', false)
            ->where('linear.oauthConfigured', $isConfigured)
            ->etc());
    }
});

test('exposes a human-readable expiry and disconnected-ago alongside the ISO values', function () {
    $this->actingAs(User::factory()->create());

    $connection = LinearOauthConnection::factory()->disconnected()->create(['expires_at' => now()->addDay()]);

    $this->get(route('settings.linear'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Linear')
            ->where('linear.expiresAt', $connection->expires_at->toIso8601String())
            ->where('linear.expiresIn', $connection->expires_at->diffForHumans())
            ->where('linear.disconnectedAt', $connection->disconnected_at->toIso8601String())
            ->where('linear.disconnectedAgo', $connection->disconnected_at->diffForHumans())
            ->etc());
});
