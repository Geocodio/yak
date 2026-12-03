<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Models\GitHubInstallationToken;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    GitHubInstallationToken::create([
        'installation_id' => 99,
        'token' => 'test-token',
        'expires_at' => now()->addHour(),
    ]);
});

it('returns repositories sorted by pushed_at descending with private and language fields', function () {
    Http::fake([
        'https://api.github.com/installation/repositories*' => Http::response([
            'total_count' => 3,
            'repositories' => [
                [
                    'id' => 1001,
                    'full_name' => 'acme/older',
                    'name' => 'older',
                    'description' => null,
                    'default_branch' => 'main',
                    'clone_url' => 'https://github.com/acme/older.git',
                    'pushed_at' => '2026-01-01T00:00:00Z',
                    'private' => true,
                    'language' => 'Ruby',
                ],
                [
                    'id' => 1002,
                    'full_name' => 'acme/newest',
                    'name' => 'newest',
                    'description' => null,
                    'default_branch' => 'main',
                    'clone_url' => 'https://github.com/acme/newest.git',
                    'pushed_at' => '2026-04-15T00:00:00Z',
                    'private' => false,
                    'language' => 'PHP',
                ],
                [
                    'id' => 1003,
                    'full_name' => 'acme/middle',
                    'name' => 'middle',
                    'description' => null,
                    'default_branch' => 'main',
                    'clone_url' => 'https://github.com/acme/middle.git',
                    'pushed_at' => '2026-03-01T00:00:00Z',
                    'private' => false,
                    'language' => null,
                ],
            ],
        ], 200),
    ]);

    $repos = app(GitHubAppService::class)->listInstallationRepositories(99);

    expect(array_column($repos, 'full_name'))->toBe([
        'acme/newest',
        'acme/middle',
        'acme/older',
    ]);

    expect($repos[0])->toMatchArray([
        'full_name' => 'acme/newest',
        'private' => false,
        'language' => 'PHP',
    ]);

    expect($repos[2])->toMatchArray([
        'full_name' => 'acme/older',
        'private' => true,
        'language' => 'Ruby',
    ]);

    expect($repos[1]['language'])->toBeNull();
});

it('places repos with null pushed_at at the end', function () {
    Http::fake([
        'https://api.github.com/installation/repositories*' => Http::response([
            'total_count' => 2,
            'repositories' => [
                [
                    'id' => 1006,
                    'full_name' => 'acme/unknown',
                    'name' => 'unknown',
                    'description' => null,
                    'default_branch' => 'main',
                    'clone_url' => 'https://github.com/acme/unknown.git',
                    'pushed_at' => null,
                    'private' => false,
                    'language' => null,
                ],
                [
                    'id' => 1007,
                    'full_name' => 'acme/recent',
                    'name' => 'recent',
                    'description' => null,
                    'default_branch' => 'main',
                    'clone_url' => 'https://github.com/acme/recent.git',
                    'pushed_at' => '2026-04-01T00:00:00Z',
                    'private' => false,
                    'language' => null,
                ],
            ],
        ], 200),
    ]);

    $repos = app(GitHubAppService::class)->listInstallationRepositories(99);

    expect(array_column($repos, 'full_name'))->toBe([
        'acme/recent',
        'acme/unknown',
    ]);
});

it('throws when GitHub returns a non-2xx for installation token mint', function () {
    GitHubInstallationToken::query()->delete();

    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['message' => 'Bad credentials'], 401),
    ]);

    app(GitHubAppService::class)->getInstallationToken(42);
})->throws(RequestException::class);

it('throws when GitHub returns a 2xx with an empty token body', function () {
    GitHubInstallationToken::query()->delete();

    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([], 200),
    ]);

    app(GitHubAppService::class)->getInstallationToken(42);

    expect(GitHubInstallationToken::where('installation_id', 42)->exists())->toBeFalse();
})->throws(RuntimeException::class, 'empty installation token');

it('mints a read-only token limited to the read permissions the installation holds', function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);

    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_read'], 201),
        'api.github.com/app/installations/42' => Http::response(['permissions' => [
            'contents' => 'write',
            'pull_requests' => 'write',
            'metadata' => 'read',
            'administration' => 'write',
        ]]),
    ]);

    expect(app(GitHubAppService::class)->getReadOnlyInstallationToken(42))->toBe('ghs_read');

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/access_tokens')
        && $request['permissions'] === ['contents' => 'read', 'metadata' => 'read', 'pull_requests' => 'read']);

    app(GitHubAppService::class)->getReadOnlyInstallationToken(42);

    Http::assertSentCount(4);
});

it('mints the requested write permissions only when the installation grants them', function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);

    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_pr'], 201),
        'api.github.com/app/installations/42' => Http::response(['permissions' => ['contents' => 'write', 'pull_requests' => 'write', 'metadata' => 'read']]),
    ]);

    app(GitHubAppService::class)->getReadOnlyInstallationToken(42, null, ['pull_requests', 'issues']);

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/access_tokens')
        && $request['permissions'] === ['contents' => 'read', 'metadata' => 'read', 'pull_requests' => 'write']);
});

function fakeAppBotLoginKey(): void
{
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.app_bot_login', 'yak-bot[bot]');
    config()->set('yak.channels.github.app_bot_login_override', '');
    Cache::flush();
}

it('caches a slug GitHub confirmed so a second call makes no request', function () {
    fakeAppBotLoginKey();
    Http::fake(['api.github.com/app' => Http::response(['slug' => 'acme-yak'])]);

    expect(app(GitHubAppService::class)->appBotLogin())->toBe('acme-yak[bot]')
        ->and(app(GitHubAppService::class)->appBotLogin())->toBe('acme-yak[bot]');
    Http::assertSentCount(1);
});

it('returns the default after a failed call and asks GitHub again after the short cache', function () {
    fakeAppBotLoginKey();
    Http::fake(['api.github.com/app' => Http::sequence()->push(['message' => 'down'], 500)->push(['slug' => 'acme-yak'])]);

    expect(app(GitHubAppService::class)->appBotLogin())->toBe('yak-bot[bot]')
        ->and(app(GitHubAppService::class)->appBotLogin())->toBe('yak-bot[bot]');
    Http::assertSentCount(1);

    $this->travel(61)->seconds();

    expect(app(GitHubAppService::class)->appBotLogin())->toBe('acme-yak[bot]');
    Http::assertSentCount(2);
});

it('confirms the bot login from the override, the slug, or not at all', function () {
    fakeAppBotLoginKey();
    config()->set('yak.channels.github.app_bot_login_override', 'custom[bot]');
    expect(app(GitHubAppService::class)->confirmedAppBotLogin())->toBe('custom[bot]');

    config()->set('yak.channels.github.app_bot_login_override', '');
    Http::fake(['api.github.com/app' => Http::sequence()->push(['slug' => 'acme-yak'])->push(['message' => 'down'], 500)]);
    expect(app(GitHubAppService::class)->confirmedAppBotLogin())->toBe('acme-yak[bot]');

    Cache::flush();
    expect(app(GitHubAppService::class)->confirmedAppBotLogin())->toBeNull();
});

it('returns the configured override for both login methods without asking GitHub', function () {
    fakeAppBotLoginKey();
    config()->set('yak.channels.github.app_bot_login_override', 'my-app[bot]');
    Http::fake();

    expect(app(GitHubAppService::class)->confirmedAppBotLogin())->toBe('my-app[bot]')
        ->and(app(GitHubAppService::class)->appBotLogin())->toBe('my-app[bot]');
    Http::assertNothingSent();
});

it('keeps only the newest check run per name when several suites ran on the same commit', function () {
    Http::fake([
        'api.github.com/repos/acme/app/commits/main/check-runs*' => Http::response(['check_runs' => [
            ['id' => 1, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'started_at' => '2026-12-01T10:00:00Z', 'completed_at' => '2026-12-01T10:05:00Z'],
            ['id' => 2, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'success', 'started_at' => '2026-12-03T10:00:00Z', 'completed_at' => '2026-12-03T10:05:00Z'],
            ['id' => 3, 'name' => 'lint', 'status' => 'completed', 'conclusion' => 'success', 'started_at' => '2026-12-03T10:00:00Z', 'completed_at' => '2026-12-03T10:01:00Z'],
            ['id' => 4, 'name' => 'lint', 'status' => 'queued', 'conclusion' => null, 'started_at' => null, 'completed_at' => null],
        ]]),
    ]);

    $runs = app(GitHubAppService::class)->listCheckRuns(99, 'acme/app', 'main');

    expect(collect($runs)->pluck('conclusion', 'name')->all())->toBe(['tests' => 'success', 'lint' => null])
        ->and($runs)->toHaveCount(2);
});
