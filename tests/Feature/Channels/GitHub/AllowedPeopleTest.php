<?php

use App\Channels\GitHub\AllowedPeople;
use App\Enums\RepositoryEntry;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config()->set('yak.channels.github.installation_id', 99);
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 't', 'expires_at' => now()->addHour()]);
});

const ALLOWED_PERSON = ['login' => 'sam', 'id' => 4004, 'type' => 'User'];

const PERMISSION_URL = 'api.github.com/repos/acme/web/collaborators/sam/permission';

it('lets in who has write access to the repository', function (int $status, array $answer, bool $isAllowed) {
    Exceptions::fake();
    Http::fake([PERMISSION_URL => Http::response($answer, $status)]);

    expect(app(AllowedPeople::class)->permits('acme/web', ALLOWED_PERSON))->toBe($isAllowed);
})->with([
    'write' => [200, ['role_name' => 'write', 'user' => ['id' => 4004]], true],
    'admin, answer without an id' => [200, ['role_name' => 'admin'], true],
    'a custom role that may push' => [200, ['role_name' => 'release', 'user' => ['permissions' => ['push' => true]]], true],
    'read' => [200, ['role_name' => 'read', 'user' => ['id' => 4004, 'permissions' => ['push' => false]]], false],
    'the login belongs to another account now' => [200, ['role_name' => 'write', 'user' => ['id' => 7007]], false],
    'not a collaborator' => [404, [], false],
    'GitHub fails' => [500, [], false],
]);

it('says no without asking GitHub about a bot or a payload that names nobody', function (array $user) {
    // A linked account, so only the guard itself can say no.
    linkGitHubPerson(4004);

    expect(app(AllowedPeople::class)->permits('acme/web', $user))->toBeFalse();
    Http::assertNothingSent();
})->with([
    'a bot' => [['login' => 'dependabot', 'id' => 4004, 'type' => 'Bot']],
    'no login' => [['login' => '', 'id' => 4004]],
    'no user id' => [['login' => 'sam']],
]);

it('says no when Yak has no installation to ask through', function () {
    config()->set('yak.channels.github.installation_id', 0);

    expect(app(AllowedPeople::class)->permits('acme/web', ALLOWED_PERSON))->toBeFalse();
    Http::assertNothingSent();
});

it('lets in a linked Yak user who can open the repository without asking GitHub', function () {
    linkGitHubPerson(4004);

    expect(app(AllowedPeople::class)->knownToPermit('acme/web', ALLOWED_PERSON))->toBeTrue();
    Http::assertNothingSent();
});

it('asks GitHub about a linked Yak user who cannot open the repository in Yak', function () {
    $user = linkGitHubPerson(4004);
    Repository::factory()->create(['slug' => 'web', 'github_full_name' => 'acme/web']);
    $this->mock(RepositoryPeople::class)->shouldReceive('entry')
        ->withArgs(fn (User $asked, string $slug): bool => $asked->is($user) && $slug === 'web')
        ->andReturn(RepositoryEntry::Closed);
    Http::fake([PERMISSION_URL => Http::response(['role_name' => 'read'])]);

    expect(app(AllowedPeople::class)->knownToPermit('acme/web', ALLOWED_PERSON))->toBeNull()
        ->and(app(AllowedPeople::class)->permits('acme/web', ALLOWED_PERSON))->toBeFalse();
});

it('keeps a verdict for five minutes, for that account and that repository only', function () {
    Http::fake([
        PERMISSION_URL => Http::sequence()->push(['role_name' => 'write'])->push(['role_name' => 'read'])->push(['role_name' => 'read']),
        'api.github.com/repos/acme/api/collaborators/sam/permission' => Http::response(['role_name' => 'read']),
    ]);
    $people = app(AllowedPeople::class);

    expect($people->permits('acme/web', ALLOWED_PERSON))->toBeTrue()
        ->and($people->permits('acme/web', ALLOWED_PERSON))->toBeTrue()
        ->and($people->knownToPermit('acme/web', ALLOWED_PERSON))->toBeTrue();
    Http::assertSentCount(1);

    expect($people->permits('acme/api', ALLOWED_PERSON))->toBeFalse()
        ->and($people->permits('acme/web', [...ALLOWED_PERSON, 'id' => 5005]))->toBeFalse();

    $this->travel(6)->minutes();

    expect($people->permits('acme/web', ALLOWED_PERSON))->toBeFalse();
    Http::assertSentCount(4);
});

it('asks again after a lookup that failed', function () {
    Exceptions::fake();
    Http::fake([PERMISSION_URL => Http::sequence()->push([], 500)->push(['role_name' => 'write'])]);

    expect(app(AllowedPeople::class)->permits('acme/web', ALLOWED_PERSON))->toBeFalse()
        ->and(app(AllowedPeople::class)->permits('acme/web', ALLOWED_PERSON))->toBeTrue();
});
