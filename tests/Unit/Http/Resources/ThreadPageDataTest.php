<?php

use App\Enums\RepositoryRole;
use App\Http\Resources\ThreadPageData;
use App\Models\Thread;
use App\Models\ThreadRepository;
use Illuminate\Database\Eloquent\Collection;

/** @param  list<array<string, mixed>>  $rows */
function threadWithUnsavedRepositories(array $rows): Thread
{
    return (new Thread)->setRelation('repositories', new Collection(array_map(
        fn (array $row): ThreadRepository => (new ThreadRepository)->forceFill(['role' => RepositoryRole::Primary, ...$row]),
        $rows,
    )));
}

it('takes the pull request of the first repository that Yak changes and shows its state', function (?string $stored, string $shown): void {
    $thread = threadWithUnsavedRepositories([
        ['role' => RepositoryRole::Context, 'pull_request_url' => 'https://example.test/pull/1', 'pull_request_number' => 1],
        ['pull_request_url' => null, 'pull_request_number' => 2],
        ['pull_request_url' => 'https://example.test/pull/3', 'pull_request_number' => 3, 'pull_request_state' => $stored],
    ]);

    expect(ThreadPageData::pullRequest($thread))->toBe(['number' => 3, 'url' => 'https://example.test/pull/3'])
        ->and(ThreadPageData::webPullRequest($thread))->toBe(['number' => 3, 'url' => 'https://example.test/pull/3', 'state' => $shown]);
})->with([
    'merged' => ['merged', 'merged'],
    'closed' => ['closed', 'closed'],
    'open' => ['open', 'open'],
    'unknown yet' => [null, 'open'],
]);

it('has no pull request when only a context repository has one', function (): void {
    $thread = threadWithUnsavedRepositories([
        ['role' => RepositoryRole::Context, 'pull_request_url' => 'https://example.test/pull/1', 'pull_request_number' => 1],
    ]);

    expect(ThreadPageData::pullRequest($thread))->toBeNull()
        ->and(ThreadPageData::webPullRequest($thread))->toBeNull();
});
