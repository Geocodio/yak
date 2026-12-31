<?php

use App\Channels\Linear\HealthCheck;
use App\Channels\Linear\InputDriver;
use App\Channels\Linear\LinearChannel;
use App\Channels\Linear\NotificationDriver;
use App\Channels\Linear\OAuthService;
use App\Channels\Linear\WorkflowStateResolver;
use App\Exceptions\LinearOAuthRefreshFailedException;
use App\Models\LinearOauthConnection;
use App\Services\HealthCheck\HealthStatus;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config()->set('yak.channels.linear', [
        'webhook_secret' => 'secret',
        'oauth_client_id' => 'cid',
        'oauth_client_secret' => 'csecret',
        'oauth_redirect_uri' => 'https://yak.test/auth/linear/callback',
        'oauth_scopes' => 'read,write,app:assignable,app:mentionable',
    ]);
});

it('asks Linear to authorize Yak as an app with the mention and assign scopes', function () {
    $url = app(OAuthService::class)->authorizeUrl('state-xyz');

    expect($url)->toContain('scope=read+write+app%3Aassignable+app%3Amentionable')
        ->toContain('actor=app')
        ->toContain('state=state-xyz');
});

it('refuses the admin scope, which Linear does not give an app', function () {
    config()->set('yak.channels.linear.oauth_scopes', 'read,write,admin');

    expect(fn () => app(OAuthService::class)->authorizeUrl('state-xyz'))->toThrow(RuntimeException::class, 'admin');
});

it('uses a token that is still fresh without asking Linear', function () {
    $connection = LinearOauthConnection::factory()->create(['access_token' => 'current', 'expires_at' => now()->addHour()]);

    expect($connection->freshAccessToken(app(OAuthService::class)))->toBe('current');
    Http::assertNothingSent();
});

it('refreshes a token that is about to expire', function (array $answer, string $refreshToken) {
    Http::fake(['api.linear.app/oauth/token' => Http::response(['access_token' => 'new-access', 'expires_in' => 86400, ...$answer])]);
    $connection = LinearOauthConnection::factory()->create(['refresh_token' => 'old-refresh', 'expires_at' => now()->addSeconds(30)]);

    expect($connection->freshAccessToken(app(OAuthService::class)))->toBe('new-access');

    $connection->refresh();
    expect((string) $connection->access_token)->toBe('new-access')
        ->and((string) $connection->refresh_token)->toBe($refreshToken)
        ->and($connection->expires_at->toDateTimeString())->toBe(now()->addDay()->toDateTimeString());
    Http::assertSent(fn ($request): bool => $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'old-refresh' && $request['client_secret'] === 'csecret');
})->with([
    'with a new refresh token' => [['refresh_token' => 'new-refresh'], 'new-refresh'],
    'without one' => [[], 'old-refresh'],
]);

it('disconnects when the token cannot be refreshed', function (?string $refreshToken) {
    if ($refreshToken !== null) {
        Http::fake(['api.linear.app/oauth/token' => Http::response(['error' => 'invalid_grant'], 400)]);
    }
    $connection = LinearOauthConnection::factory()->create(['refresh_token' => $refreshToken, 'expires_at' => now()->subMinute()]);

    expect(fn () => $connection->freshAccessToken(app(OAuthService::class)))->toThrow(LinearOAuthRefreshFailedException::class)
        ->and($connection->fresh()->disconnected_at)->not->toBeNull();
})->with(['revoked' => 'revoked', 'no refresh token' => null]);

it('offers to connect when there is no active connection', function (bool $hasOldConnection) {
    if ($hasOldConnection) {
        LinearOauthConnection::factory()->disconnected()->create();
    }

    $result = app(HealthCheck::class)->run();

    expect($result->status)->toBe(HealthStatus::NotConnected)
        ->and($result->action?->label)->toBe('Connect Linear')
        ->and($result->action?->url)->toBe(route('auth.linear.redirect'));
})->with(['never connected' => false, 'disconnected' => true]);

it('reports the connection as healthy or asks to reconnect', function (int $status, array $body, HealthStatus $health) {
    LinearOauthConnection::factory()->create(['workspace_name' => 'Acme']);
    Http::fake(['api.linear.app/graphql' => Http::response($body, $status)]);

    $result = app(HealthCheck::class)->run();

    expect($result->status)->toBe($health);
    $health === HealthStatus::Ok
        ? expect($result->detail)->toBe('Connected to Acme as Yak Bot')
        : expect($result->action?->label)->toBe('Reconnect Linear');
})->with([
    'ok' => [200, ['data' => ['viewer' => ['id' => 'u-123', 'name' => 'Yak Bot']]], HealthStatus::Ok],
    'rejected token' => [401, [], HealthStatus::Error],
    'no viewer' => [200, ['data' => []], HealthStatus::Error],
]);

it('is the linear channel, switched on by its webhook secret', function () {
    $channel = new LinearChannel;
    $router = app('router');
    $channel->registerRoutes($router);
    $router->getRoutes()->refreshNameLookups();

    expect($channel->name())->toBe('linear')
        ->and($channel->requiredConfig())->toBe(['webhook_secret'])
        ->and($channel->enabled())->toBeTrue()
        ->and($channel->inputDriver())->toBeInstanceOf(InputDriver::class)
        ->and($channel->notificationDriver())->toBeInstanceOf(NotificationDriver::class)
        ->and($channel->ciDriver())->toBeNull()
        ->and($channel->ciBuildScanner())->toBeNull()
        ->and($channel->healthChecks())->toHaveCount(1)
        ->and($channel->healthChecks()[0])->toBeInstanceOf(HealthCheck::class)
        ->and($router->getRoutes()->getByName('webhooks.linear'))->not->toBeNull();

    config()->set('yak.channels.linear.webhook_secret', '');
    expect($channel->enabled())->toBeFalse();
});

it('finds the leftmost started state and the leftmost review state of the team', function () {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['issue' => ['team' => ['states' => ['nodes' => [
        ['id' => 'state-backlog-review', 'name' => 'Review backlog', 'type' => 'unstarted', 'position' => 1],
        ['id' => 'state-release', 'name' => 'In release branch', 'type' => 'started', 'position' => 4],
        ['id' => 'state-code-review', 'name' => 'Code REVIEW', 'type' => 'started', 'position' => 5],
        ['id' => 'state-progress', 'name' => 'In Progress', 'type' => 'started', 'position' => 2],
        ['id' => 'state-review', 'name' => 'In Review', 'type' => 'started', 'position' => 3],
    ]]]]]])]);
    $resolver = app(WorkflowStateResolver::class);

    expect($resolver->forIssue('issue-1'))->toBe('state-progress')
        ->and($resolver->inReviewForIssue('issue-1'))->toBe('state-review');
    Http::assertSent(fn ($request): bool => $request['variables']['issueId'] === 'issue-1');
});

it('finds no state when the team has none or Linear fails', function (int $status) {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['issue' => ['team' => ['states' => ['nodes' => [['id' => 'state-todo', 'name' => 'Todo', 'type' => 'unstarted', 'position' => 1]]]]]]], $status)]);

    expect(app(WorkflowStateResolver::class)->forIssue('issue-1'))->toBeNull()
        ->and(app(WorkflowStateResolver::class)->inReviewForIssue('issue-1'))->toBeNull();
})->with([200, 500]);

it('finds no review state when no started state mentions review', function () {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['issue' => ['team' => ['states' => ['nodes' => [['id' => 'state-progress', 'name' => 'In Progress', 'type' => 'started', 'position' => 1]]]]]]])]);

    expect(app(WorkflowStateResolver::class)->inReviewForIssue('issue-1'))->toBeNull();
});

it('asks Linear for no state without a connection', function () {
    expect(app(WorkflowStateResolver::class)->forIssue('issue-1'))->toBeNull();
    Http::assertNothingSent();
});
