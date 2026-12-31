<?php

use App\Channels\GitHub\AppService;
use App\Models\GitHubInstallationToken;
use App\Services\RepositoryConfigParser;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    GitHubInstallationToken::factory()->create(['installation_id' => 42]);
});

it('returns the raw contents of a file at a commit, and null when the file does not exist', function () {
    $sha = str_repeat('a', 40);
    Http::fake([
        'api.github.com/repos/acme/api/contents/.yak/config.yml*' => Http::response("version: 1\n"),
        'api.github.com/repos/acme/api/contents/missing*' => Http::response(['message' => 'Not Found'], 404),
    ]);

    expect(app(AppService::class)->getFileContents(42, 'acme/api', '.yak/config.yml', $sha))->toBe("version: 1\n")
        ->and(app(AppService::class)->getFileContents(42, 'acme/api', 'missing', 'main'))->toBeNull();
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), "/contents/.yak/config.yml?ref={$sha}")
        && $request->hasHeader('Accept', 'application/vnd.github.raw+json'));
});

it('asks GitHub for no file whose path would leave the repository', function (string $path) {
    Http::fake();

    expect(app(AppService::class)->getFileContents(42, 'acme/api', $path, 'main'))->toBeNull();
    Http::assertNothingSent();
})->with(['../../other/contents/x', '.yak/../../../x', './config.yml']);

it('throws instead of reporting a missing file when GitHub fails', function (int $status, string $message) {
    Http::fake(['api.github.com/repos/acme/api/contents/*' => Http::response(['message' => $message], $status)]);

    expect(fn () => app(AppService::class)->getFileContents(42, 'acme/api', '.yak/config.yml', 'abc'))->toThrow(RuntimeException::class);
})->with([[403, 'Forbidden'], [500, 'down'], [503, 'down'], [404, 'No commit found for the ref abc']]);

it('reads an oversize file only far enough to be over the limit', function (array $headers) {
    Http::fake(['api.github.com/repos/acme/api/contents/*' => Http::response(str_repeat("a: 1\n", 2 * 1024 * 1024 / 5), 200, $headers)]);

    $contents = app(AppService::class)->getFileContents(42, 'acme/api', '.yak/config.yml', 'main');

    expect(strlen($contents))->toBe(RepositoryConfigParser::MAX_BYTES + 1)
        ->and((new RepositoryConfigParser)->parse('config.yml', $contents)['errors'])->toBe(['config.yml: must be at most 1 MiB']);
})->with([
    'with content length' => [['Content-Length' => (string) (2 * 1024 * 1024)]],
    'without content length' => [[]],
]);

it('finds the merged pull request of a commit, and none when GitHub fails', function () {
    Http::fake(['api.github.com/repos/acme/api/commits/*/pulls' => Http::sequence()->push([
        ['number' => 7, 'title' => 'Open PR', 'html_url' => 'https://github.com/acme/api/pull/7', 'merged_at' => null],
        ['number' => 1482, 'title' => 'Loosen review limits', 'html_url' => 'https://github.com/acme/api/pull/1482', 'merged_at' => '2026-10-09T10:00:00Z', 'user' => ['login' => 'octocat']],
    ])->push('', 500)]);

    expect(app(AppService::class)->findPullRequestForCommit(42, 'acme/api', 'bbb'))
        ->toBe(['number' => 1482, 'title' => 'Loosen review limits', 'url' => 'https://github.com/acme/api/pull/1482', 'author' => 'octocat', 'mergedAt' => '2026-10-09T10:00:00Z'])
        ->and(app(AppService::class)->findPullRequestForCommit(42, 'acme/api', 'bbb'))->toBeNull();
});

it('returns the latest commit of a path, null without one, and throws when GitHub fails', function () {
    Http::fake(['api.github.com/repos/o/r/commits*' => Http::sequence()
        ->push([['sha' => 'bbb', 'commit' => ['message' => "Update the risk profile\n\nMore detail", 'author' => ['name' => 'Ada', 'date' => '2026-10-09T10:00:00Z']]]])
        ->push([])->push([], 503)]);
    $latest = fn (): ?array => app(AppService::class)->latestCommitForPath(42, 'o/r', '.yak/risk-profile.yml', 'main');

    expect($latest())->toBe(['sha' => 'bbb', 'authorName' => 'Ada', 'date' => '2026-10-09T10:00:00Z', 'message' => 'Update the risk profile'])
        ->and($latest())->toBeNull()
        ->and($latest)->toThrow(RequestException::class);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/commits?path=.yak%2Frisk-profile.yml&sha=main&per_page=1'));
});

it('lists the files of a commit tree and gives up on a truncated one', function () {
    Http::fake([
        'api.github.com/repos/acme/api/git/trees/aaa?recursive=1' => Http::response(['truncated' => false, 'tree' => [['path' => 'app', 'type' => 'tree'], ['path' => 'app/Invoice.php', 'type' => 'blob']]]),
        'api.github.com/repos/acme/api/git/trees/bbb?recursive=1' => Http::response(['truncated' => true, 'tree' => []]),
    ]);

    expect(app(AppService::class)->listTreePaths(42, 'acme/api', 'aaa'))->toBe(['app/Invoice.php'])
        ->and(app(AppService::class)->listTreePaths(42, 'acme/api', 'bbb'))->toBeNull();
});

it('commits files onto a branch based on the base branch, and moves a branch that exists', function (bool $isExisting) {
    Http::fake([
        'api.github.com/repos/acme/api/branches/main' => Http::response(['commit' => ['sha' => 'base111', 'commit' => ['tree' => ['sha' => 'tree111']]]]),
        'api.github.com/repos/acme/api/git/blobs' => Http::sequence()->push(['sha' => 'blobA'], 201)->push(['sha' => 'blobB'], 201),
        'api.github.com/repos/acme/api/git/trees' => Http::response(['sha' => 'tree222'], 201),
        'api.github.com/repos/acme/api/git/commits' => Http::response(['sha' => 'commit333'], 201),
        'api.github.com/repos/acme/api/git/refs' => $isExisting ? Http::response(['message' => 'Reference already exists'], 422) : Http::response([], 201),
        'api.github.com/repos/acme/api/git/refs/heads/yak/migration' => Http::response([]),
    ]);

    $sha = app(AppService::class)->createBranchWithFiles(42, 'acme/api', 'main', 'yak/migration', ['.yak/config.yml' => "version: 1\n", '.yak/AGENTS.md' => "# Rules\n"], 'Move settings');

    expect($sha)->toBe('commit333');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/git/trees') && $request['base_tree'] === 'tree111'
        && array_column($request['tree'], 'sha', 'path') === ['.yak/config.yml' => 'blobA', '.yak/AGENTS.md' => 'blobB']
        && array_column($request['tree'], 'mode') === ['100644', '100644']);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/git/commits') && $request['parents'] === ['base111'] && $request['tree'] === 'tree222');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/git/refs') && $request['ref'] === 'refs/heads/yak/migration' && $request['sha'] === 'commit333');
    Http::assertSentCount($isExisting ? 7 : 6);
    if ($isExisting) {
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && $request->data() === ['sha' => 'commit333', 'force' => true]);
    }
})->with(['new branch' => false, 'existing branch' => true]);

it('moves no branch when the commit or the ref is rejected', function (int $commitStatus, int $calls) {
    Http::fake([
        'api.github.com/repos/acme/api/branches/main' => Http::response(['commit' => ['sha' => 'base111', 'commit' => ['tree' => ['sha' => 'tree111']]]]),
        'api.github.com/repos/acme/api/git/blobs' => Http::response(['sha' => 'blobA'], 201),
        'api.github.com/repos/acme/api/git/trees' => Http::response(['sha' => 'tree222'], 201),
        'api.github.com/repos/acme/api/git/commits' => Http::response(['sha' => 'commit333'], $commitStatus),
        'api.github.com/repos/acme/api/git/refs' => Http::response(['message' => 'Validation Failed'], 422),
    ]);

    expect(fn () => app(AppService::class)->createBranchWithFiles(42, 'acme/api', 'main', 'yak/migration', ['a' => 'b'], 'msg'))->toThrow(RequestException::class);
    Http::assertSentCount($calls);
})->with(['commit fails' => [500, 4], 'ref rejected' => [201, 5]]);

it('reads the collaborator role and the current login of a user id, with null for a 404', function () {
    Http::fake([
        'api.github.com/repos/o/r/collaborators/alice/permission' => Http::response(['role_name' => 'write']),
        'api.github.com/repos/o/r/collaborators/bob/permission' => Http::response([], 404),
        'api.github.com/repos/o/r/collaborators/eve/permission' => Http::response([], 500),
        'api.github.com/user/4242' => Http::response(['login' => 'renamed']),
        'api.github.com/user/1' => Http::response([], 404),
    ]);
    $github = app(AppService::class);

    expect($github->collaboratorRole(42, 'o/r', 'alice'))->toBe('write')
        ->and($github->collaboratorRole(42, 'o/r', 'bob'))->toBeNull()
        ->and(fn () => $github->collaboratorRole(42, 'o/r', 'eve'))->toThrow(RequestException::class)
        ->and($github->loginForUserId(42, 4242))->toBe('renamed')
        ->and($github->loginForUserId(42, 1))->toBeNull();
});

it('deletes a branch, encoding each segment, and counts a missing one as deleted', function () {
    Http::fake([
        'api.github.com/repos/o/r/git/refs/heads/yak/fix-a%20b' => Http::response('', 204),
        'api.github.com/repos/o/r/git/refs/heads/yak/gone' => Http::response(['message' => 'Reference does not exist'], 422),
    ]);

    expect(app(AppService::class)->deleteBranch(42, 'o/r', 'yak/fix-a b'))->toBeTrue()
        ->and(app(AppService::class)->deleteBranch(42, 'o/r', 'yak/gone'))->toBeTrue();
});

it('creates, updates and deletes a GitHub deployment', function () {
    Http::fake([
        'api.github.com/repos/acme/web/deployments' => Http::response(['id' => 987654], 201),
        'api.github.com/repos/acme/web/deployments/987654/statuses' => Http::response(['id' => 111], 201),
        'api.github.com/repos/acme/web/deployments/987654' => Http::response('', 204),
    ]);
    $github = app(AppService::class);

    expect($github->createDeployment(42, 'acme/web', 'abc1234', 'preview/feat-x', 'Yak preview'))->toBe(987654);
    $github->createDeploymentStatus(42, 'acme/web', 987654, 'success', environmentUrl: 'https://x.yak.example.com', description: 'preview up');
    $github->deleteDeployment(42, 'acme/web', 987654);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/deployments') && $request['ref'] === 'abc1234'
        && $request['environment'] === 'preview/feat-x' && $request['transient_environment'] === true && $request['required_contexts'] === []);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/statuses') && $request['state'] === 'success' && $request['environment_url'] === 'https://x.yak.example.com');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE');
});
