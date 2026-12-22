<?php

use App\Models\Repository;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\RepositoryConfigCheck;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->repository = Repository::factory()->create(['github_full_name' => 'acme/api', 'default_branch' => 'main']);
    $this->mock(GitHubWriteAccess::class, function ($mock) {
        $mock->shouldReceive('check')->andReturnUsing(fn ($repository, User $user): string => $user->github_login === 'alice' ? 'write' : 'read');
        $mock->shouldReceive('hasWriteAccess')->andReturnUsing(fn ($repository, User $user): bool => $user->github_login === 'alice');
    });
});

/** @param  list<string>  $changed */
function fakeCoOwnerCheck(array $changed, string $mode = 'off'): void
{
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/api/pulls/7/files*' => Http::response(array_map(fn (string $name): array => ['filename' => $name], $changed)),
        'api.github.com/repos/acme/api/check-runs' => Http::response(['id' => 5], 201),
        'api.github.com/repos/acme/api/contents/.yak/config.yml*' => Http::response("version: 1\nco_owner_gate:\n  mode: {$mode}\n"),
        'api.github.com/repos/acme/api/contents/*' => Http::response(['message' => 'Not Found'], 404),
    ]);
}

it('warns when enforce has no fallback owner to ask', function () {
    fakeCoOwnerCheck(['.yak/config.yml'], 'enforce');

    $payload = app(RepositoryConfigCheck::class)->run($this->repository, 7, str_repeat('a', 40));

    expect($payload['conclusion'])->toBe('success')
        ->and($payload['output']['summary'])
        ->toContain('co_owner_gate.mode is enforce, but no fallback owner resolves, so held changes go to people who administer the repository.');
});

it('does not warn when a fallback owner resolves', function () {
    $this->repository->update(['default_responsible_user_id' => User::factory()->withGitHub(1, 'alice')->create()->id]);
    fakeCoOwnerCheck(['.yak/config.yml'], 'enforce');

    $payload = app(RepositoryConfigCheck::class)->run($this->repository, 7, str_repeat('a', 40));

    expect($payload['output']['summary'])->not->toContain('co_owner_gate.mode is enforce, but');
});

it('does not warn while the gate is off', function () {
    fakeCoOwnerCheck(['.yak/config.yml']);

    expect(app(RepositoryConfigCheck::class)->run($this->repository, 7, str_repeat('a', 40))['output']['summary'])->not->toContain('co_owner_gate.mode is enforce, but');
});

it('posts nothing for a pull request that touches no .yak file, CODEOWNERS included', function () {
    fakeCoOwnerCheck(['app/Foo.php', '.github/CODEOWNERS'], 'enforce');

    expect(app(RepositoryConfigCheck::class)->run($this->repository, 7, str_repeat('a', 40)))->toBeNull();
});
