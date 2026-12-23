<?php

use App\Channels\GitHub\GitHubAsPerson;
use App\Exceptions\GitHubRequestFailed;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->jane = User::factory()->withGitHub()->create();
    $this->jane->forceFill(['github_access_token' => 'gho_token'])->save();
});

function listedRepository(int $id, array $permissions = ['pull' => true, 'admin' => true]): array
{
    return ['id' => $id, 'full_name' => "acme/repository-{$id}", 'name' => "repository-{$id}", 'permissions' => $permissions, 'pushed_at' => '2026-01-01T00:00:00Z'];
}

it('reads every page of the repositories of a person, and asks for each page once', function () {
    Http::fake(['api.github.com/user/installations/42/repositories*' => function (Request $request) {
        // A repeated page would otherwise loop until the memory runs out.
        expect((int) $request['page'])->toBeLessThanOrEqual(2);

        return Http::response(['repositories' => (int) $request['page'] === 1 ? array_map(fn (int $id): array => listedRepository($id), range(1, 100)) : [listedRepository(101), listedRepository(102, ['pull' => false])]]);
    }]);

    $repositories = app(GitHubAsPerson::class)->installationRepositories($this->jane, 42);

    expect($repositories)->toHaveCount(101)->and($repositories[0]['permission'])->toBe('admin');
    Http::assertSentCount(2);
});

it('tells an installation that the person cannot see from GitHub not answering', function () {
    Http::fake(['*' => Http::sequence()->push([], 404)->push([], 500)]);

    expect(app(GitHubAsPerson::class)->installationRepositories($this->jane, 42))->toBe([])
        ->and(fn () => app(GitHubAsPerson::class)->installationRepositories($this->jane, 42))->toThrow(GitHubRequestFailed::class);
});
