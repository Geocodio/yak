<?php

use App\Enums\RepositoryRole;
use App\Models\ThreadRepository;
use App\Services\Threads\ExistingWork\ExistingWorkResolver;

it('places a repository in the sandbox', function (string $slug, RepositoryRole $role, array $taken, string $path) {
    expect(ThreadRepository::sandboxPathFor($slug, $role, $taken))->toBe($path);
})->with([
    'primary' => ['acme/app', RepositoryRole::Primary, [], '/workspace'],
    'changes' => ['acme/lib', RepositoryRole::Changes, [], '/home/yak/extras/lib'],
    'context' => ['acme/lib', RepositoryRole::Context, [], '/home/yak/extras/lib'],
    'short name taken' => ['other/lib', RepositoryRole::Changes, ['/home/yak/extras/lib'], '/home/yak/extras/other-lib'],
]);

it('gives a pull request to every role but context', function (RepositoryRole $role, bool $gets) {
    expect((new ThreadRepository(['role' => $role]))->getsPullRequest())->toBe($gets);
})->with([[RepositoryRole::Primary, true], [RepositoryRole::Changes, true], [RepositoryRole::Context, false]]);

it('lets only a branch name that is safe in a shell command through', function (string $branch, bool $isSafe) {
    expect(ExistingWorkResolver::isSafeBranch($branch))->toBe($isSafe);
})->with([
    ['try/new-footer_1.2', true],
    ['a;curl$(x)', false],
    ['bad name', false],
    ['-leading-dash', false],
    ['a/../b', false],
    ["main\n", false],
]);
