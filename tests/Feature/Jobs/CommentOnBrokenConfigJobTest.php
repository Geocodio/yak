<?php

use App\Channels\GitHub\AppService;
use App\Jobs\CommentOnBrokenConfigJob;
use App\Models\Repository;
use App\Models\RepositoryConfigFile;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    configureFakeGitHubApp();
    $this->repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
});

/** @param array<string, mixed> $overrides */
function mediaBrokenConfig(Repository $repository, array $overrides = []): CommentOnBrokenConfigJob
{
    RepositoryConfigFile::create($overrides + [
        'repository_id' => $repository->id,
        'name' => 'config.yml',
        'valid_commit_sha' => 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2',
        'error' => 'review.approval.max_lines: must be between 1 and 5000 (got 8000)',
        'error_commit_sha' => str_repeat('2', 40),
        'error_pull_request' => ['number' => 1482, 'title' => 'Loosen review limits', 'url' => 'https://github.com/acme/api/pull/1482'],
    ]);

    return new CommentOnBrokenConfigJob($repository->id, 'config.yml', str_repeat('2', 40));
}

/** @return list<string> the bodies of the comments sent to the pull request */
function mediaBrokenConfigComments(): array
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/repos/acme/api/issues/1482/comments'))
        ->map(fn (array $pair): string => $pair[0]['body'])->values()->all();
}

it('comments once on the merged pull request with the file, the error and the last valid version', function (): void {
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/api/issues/*/comments' => Http::response([], 201)]);
    $job = mediaBrokenConfig($this->repository);

    $job->handle(app(AppService::class));
    $job->handle(app(AppService::class));

    expect(mediaBrokenConfigComments())->toHaveCount(1)
        ->and(mediaBrokenConfigComments()[0])->toContain(
            '**This merge made `.yak/config.yml` invalid.**',
            'Yak keeps using the version from `a1b2c3d`',
            '- `review.approval.max_lines`: must be between 1 and 5000 \(got 8000\)',
            route('repos.edit', $this->repository),
        );
});

it('says stored settings are used when the file was never valid, and escapes a hostile error', function (): void {
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/api/issues/*/comments' => Http::response([], 201)]);

    mediaBrokenConfig($this->repository, ['valid_commit_sha' => null, 'error' => 'areas.0.name: bad <!-- x [link](http://evil) `tick`'])
        ->handle(app(AppService::class));

    expect(mediaBrokenConfigComments()[0])
        ->toContain('Yak uses its stored settings for this file until it is fixed.', '- `areas.0.name`: bad \<\!\-\- x \[link\]\(http://evil\) \`tick\`')
        ->not->toContain('keeps using')
        ->not->toContain('<!--');
});

it('posts nothing once the error is fixed or moved to another commit', function (array $overrides): void {
    mediaBrokenConfig($this->repository, $overrides)->handle(app(AppService::class));

    Http::assertNothingSent();
})->with([
    'fixed' => [['error' => null, 'error_commit_sha' => null, 'error_pull_request' => null]],
    'newer break' => [['error_commit_sha' => str_repeat('3', 40)]],
]);

it('retries after a failed post and stops once a post succeeds', function (): void {
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/api/issues/*/comments' => Http::sequence()->push([], 500)->push([], 201)]);
    $job = mediaBrokenConfig($this->repository);

    expect(fn () => $job->handle(app(AppService::class)))->toThrow(RuntimeException::class, 'rejected the broken-config comment');
    $job->handle(app(AppService::class));
    $job->handle(app(AppService::class));

    expect(mediaBrokenConfigComments())->toHaveCount(2);
});
