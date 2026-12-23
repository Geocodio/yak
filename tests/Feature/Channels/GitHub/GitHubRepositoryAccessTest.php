<?php

use App\Channels\GitHub\AllowedPeople;
use App\Enums\RepositoryPermission;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    askGitHubWhoOpensRepositories();
    config()->set('yak.channels.github.installation_id', 12345);
    GitHubInstallationToken::query()->firstOrCreate(['installation_id' => 12345], ['token' => 'ghs_fake', 'expires_at' => now()->addHour()]);
    $this->repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $this->jane = User::factory()->withGitHub(101, 'jane')->create();
    letOpen($this->repository, RepositoryPermission::Read, $this->jane);
});

it('lets a linked Yak user in for a repository that they can open', function () {
    Http::fake();

    expect(app(AllowedPeople::class)->permits('acme/api', ['login' => 'jane', 'id' => 101]))->toBeTrue();
    Http::assertNothingSent();
});

it('asks GitHub for a linked Yak user who cannot open the repository, and lets them in with write access', function (bool $hasWrite) {
    $repository = Repository::factory()->create(['slug' => 'acme/site', 'github_full_name' => 'acme/site']);
    letOpen($repository, RepositoryPermission::Write, User::factory()->withGitHub(102, 'priya')->create());
    Http::fake(['api.github.com/repos/acme/site/collaborators/jane/permission' => Http::response(['permission' => $hasWrite ? 'write' : 'read', 'user' => ['id' => 101, 'permissions' => ['push' => $hasWrite, 'pull' => true]]])]);

    expect(app(AllowedPeople::class)->permits('acme/site', ['login' => 'jane', 'id' => 101]))->toBe($hasWrite);
    Http::assertSentCount(1);
})->with([true, false]);
