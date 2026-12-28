<?php

use App\Channels\GitHub\AppService;
use App\Services\RepositoryConfigParser;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);

    config()->set('yak.channels.github.app_id', '12345');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 99999);
});

function fakeInstallationToken(): array
{
    return ['api.github.com/app/installations/*/access_tokens' => Http::response([
        'token' => 'ghs_token',
        'expires_at' => now()->addHour()->toIso8601String(),
    ])];
}

it('returns the raw contents of a file at a commit', function () {
    $sha = str_repeat('a', 40);
    Http::fake(fakeInstallationToken() + [
        'api.github.com/repos/acme/api/contents/.yak/config.yml*' => Http::response("version: 1\n"),
    ]);

    $contents = app(AppService::class)->getFileContents(99999, 'acme/api', '.yak/config.yml', $sha);

    expect($contents)->toBe("version: 1\n");
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), "/contents/.yak/config.yml?ref={$sha}")
        && $request->hasHeader('Accept', 'application/vnd.github.raw+json'));
});

it('returns null when the file does not exist', function () {
    Http::fake(fakeInstallationToken() + [
        'api.github.com/repos/acme/api/contents/*' => Http::response(['message' => 'Not Found'], 404),
    ]);

    expect(app(AppService::class)->getFileContents(99999, 'acme/api', '.yak/config.yml', 'main'))->toBeNull();
});

it('throws instead of reporting a missing file when GitHub fails', function (int $status) {
    Http::fake(fakeInstallationToken() + [
        'api.github.com/repos/acme/api/contents/*' => Http::response('', $status),
    ]);

    expect(fn () => app(AppService::class)->getFileContents(99999, 'acme/api', '.yak/config.yml', 'main'))
        ->toThrow(RuntimeException::class);
})->with([403, 500, 503]);

it('finds the merged pull request that introduced a commit', function () {
    Http::fake(fakeInstallationToken() + [
        'api.github.com/repos/acme/api/commits/*/pulls' => Http::response([
            ['number' => 7, 'title' => 'Open PR', 'html_url' => 'https://github.com/acme/api/pull/7', 'merged_at' => null],
            ['number' => 1482, 'title' => 'Loosen review limits', 'html_url' => 'https://github.com/acme/api/pull/1482', 'merged_at' => '2026-10-09T10:00:00Z', 'user' => ['login' => 'octocat']],
        ]),
    ]);

    expect(app(AppService::class)->findPullRequestForCommit(99999, 'acme/api', str_repeat('b', 40)))
        ->toBe(['number' => 1482, 'title' => 'Loosen review limits', 'url' => 'https://github.com/acme/api/pull/1482', 'author' => 'octocat', 'mergedAt' => '2026-10-09T10:00:00Z']);
});

it('returns no pull request when GitHub cannot list them', function () {
    Http::fake(fakeInstallationToken() + [
        'api.github.com/repos/acme/api/commits/*/pulls' => Http::response('', 500),
    ]);

    expect(app(AppService::class)->findPullRequestForCommit(99999, 'acme/api', str_repeat('b', 40)))->toBeNull();
});

it('throws when GitHub answers 404 for a missing commit instead of a missing file', function () {
    Http::fake(fakeInstallationToken() + [
        'api.github.com/repos/acme/api/contents/*' => Http::response(['message' => 'No commit found for the ref abc'], 404),
    ]);

    expect(fn () => app(AppService::class)->getFileContents(99999, 'acme/api', '.yak/config.yml', 'abc'))
        ->toThrow(RuntimeException::class);
});

it('reports an oversize file as over the limit without parsing it', function (array $headers) {
    Http::fake(fakeInstallationToken() + [
        'api.github.com/repos/acme/api/contents/*' => Http::response(str_repeat('a: 1' . "\n", 2 * 1024 * 1024 / 5), 200, $headers),
    ]);

    $contents = app(AppService::class)->getFileContents(99999, 'acme/api', '.yak/config.yml', 'main');
    $result = (new RepositoryConfigParser)->parse('config.yml', $contents);

    expect(strlen($contents))->toBe(RepositoryConfigParser::MAX_BYTES + 1)
        ->and($result['errors'])->toBe(['config.yml: must be at most 1 MiB']);
})->with([
    'with content length' => [['Content-Length' => (string) (2 * 1024 * 1024)]],
    'without content length' => [[]],
]);

it('returns the latest commit that touched a path', function () {
    Http::fake(fakeInstallationToken() + [
        'api.github.com/repos/o/r/commits*' => Http::response([['sha' => str_repeat('b', 40), 'commit' => ['message' => "Update the risk profile\n\nMore detail", 'author' => ['name' => 'Ada', 'date' => '2026-10-09T10:00:00Z']]]]),
    ]);

    expect(app(AppService::class)->latestCommitForPath(99999, 'o/r', '.yak/risk-profile.yml', 'main'))
        ->toBe(['sha' => str_repeat('b', 40), 'authorName' => 'Ada', 'date' => '2026-10-09T10:00:00Z', 'message' => 'Update the risk profile']);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'path=.yak%2Frisk-profile.yml')
        && str_contains($request->url(), 'per_page=1') && str_contains($request->url(), 'sha=main'));
});

it('returns null when no commit touched the path and throws on a GitHub error', function () {
    Http::fake(fakeInstallationToken() + ['api.github.com/repos/o/r/commits*' => Http::sequence()->push([])->push([], 503)]);

    expect(app(AppService::class)->latestCommitForPath(99999, 'o/r', '.yak/risk-profile.yml', 'main'))->toBeNull();
    app(AppService::class)->latestCommitForPath(99999, 'o/r', '.yak/risk-profile.yml', 'main');
})->throws(RequestException::class);
