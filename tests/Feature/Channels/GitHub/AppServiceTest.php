<?php

use App\Channels\GitHub\AppService;
use App\Models\GitHubInstallationToken;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', testRsaKey());
});

it('lists the repositories of an installation, last pushed first and never pushed at the end', function () {
    GitHubInstallationToken::factory()->create(['installation_id' => 99]);
    $repository = fn (int $id, string $name, ?string $pushedAt, bool $isPrivate, ?string $language): array => [
        'id' => $id, 'full_name' => "acme/{$name}", 'name' => $name, 'default_branch' => 'main',
        'clone_url' => "https://github.com/acme/{$name}.git", 'pushed_at' => $pushedAt, 'private' => $isPrivate, 'language' => $language,
    ];
    Http::fake(['api.github.com/installation/repositories*' => Http::response(['total_count' => 4, 'repositories' => [
        $repository(1, 'older', '2026-01-01T00:00:00Z', true, 'Ruby'),
        $repository(2, 'unknown', null, false, null),
        $repository(3, 'newest', '2026-04-15T00:00:00Z', false, 'PHP'),
        $repository(4, 'middle', '2026-03-01T00:00:00Z', false, null),
    ]])]);

    $repositories = app(AppService::class)->listInstallationRepositories(99);

    expect(array_column($repositories, 'full_name'))->toBe(['acme/newest', 'acme/middle', 'acme/older', 'acme/unknown'])
        ->and(array_column($repositories, 'private'))->toBe([false, false, true, false])
        ->and(array_column($repositories, 'language'))->toBe(['PHP', null, 'Ruby', null]);
});

it('stores no installation token when GitHub refuses or answers without one', function (int $status, array $answer, string $exception) {
    Http::fake(['api.github.com/app/installations/42/access_tokens' => Http::response($answer, $status)]);

    expect(fn () => app(AppService::class)->getInstallationToken(42))->toThrow($exception)
        ->and(GitHubInstallationToken::query()->count())->toBe(0);
})->with([
    'refused' => [401, ['message' => 'Bad credentials'], RequestException::class],
    'empty answer' => [200, [], 'empty installation token'],
]);

it('mints an agent token that writes at most issues and pull requests, and reads the permissions once', function (array $granted, array $requested) {
    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_agent', 'repository_selection' => 'selected', 'repositories' => [['name' => 'app']], 'permissions' => $requested], 201),
        'api.github.com/app/installations/42' => Http::response(['permissions' => $granted]),
    ]);

    expect(app(AppService::class)->getAgentInstallationToken(42, ['app']))->toBe('ghs_agent');
    app(AppService::class)->getAgentInstallationToken(42, ['app']);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/access_tokens')
        && $request['permissions'] === $requested
        && $request['repositories'] === ['app']);
    // Two mints, and one read of the installation's permissions, which stay cached between them.
    Http::assertSentCount(3);
})->with([
    'write grants never widen contents or add admin' => [
        ['contents' => 'write', 'pull_requests' => 'write', 'issues' => 'write', 'metadata' => 'read', 'administration' => 'write', 'workflows' => 'write'],
        ['contents' => 'read', 'issues' => 'write', 'metadata' => 'read', 'pull_requests' => 'write'],
    ],
    'read-only grants stay read, missing ones are left out' => [
        ['issues' => 'read', 'pull_requests' => 'write', 'metadata' => 'read'],
        ['issues' => 'read', 'metadata' => 'read', 'pull_requests' => 'write'],
    ],
]);

it('keeps the permissions of an installation for ten minutes', function () {
    Http::fake(['api.github.com/app/installations/99' => Http::response(['permissions' => ['workflows' => 'write']])]);

    expect(app(AppService::class)->installationPermissions(99))->toBe(['workflows' => 'write'])
        ->and(app(AppService::class)->installationPermissions(99))->toBe(['workflows' => 'write']);
    Http::assertSentCount(1);

    $this->travel(11)->minutes();
    app(AppService::class)->installationPermissions(99);

    Http::assertSentCount(2);
});

it('takes the configured bot login over GitHub', function () {
    config()->set('yak.channels.github.app_bot_login_override', 'my-app[bot]');
    Http::fake();

    expect(app(AppService::class)->confirmedAppBotLogin())->toBe('my-app[bot]')
        ->and(app(AppService::class)->appBotLogin())->toBe('my-app[bot]');
    Http::assertNothingSent();
});

it('keeps a bot login that GitHub confirmed', function () {
    config()->set('yak.channels.github.app_bot_login_override', '');
    Http::fake(['api.github.com/app' => Http::response(['slug' => 'acme-yak'])]);

    expect(app(AppService::class)->confirmedAppBotLogin())->toBe('acme-yak[bot]')
        ->and(app(AppService::class)->appBotLogin())->toBe('acme-yak[bot]');
    Http::assertSentCount(1);
});

it('confirms no login after a failed lookup, falls back to the default and asks again a minute later', function () {
    config()->set('yak.channels.github.app_bot_login_override', '');
    config()->set('yak.channels.github.app_bot_login', 'yak-bot[bot]');
    Http::fake(['api.github.com/app' => Http::sequence()->push(['message' => 'down'], 500)->push(['slug' => 'acme-yak'])]);

    expect(app(AppService::class)->confirmedAppBotLogin())->toBeNull()
        ->and(app(AppService::class)->appBotLogin())->toBe('yak-bot[bot]');
    Http::assertSentCount(1);

    $this->travel(61)->seconds();

    expect(app(AppService::class)->appBotLogin())->toBe('acme-yak[bot]');
});
