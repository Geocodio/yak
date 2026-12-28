<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\RepositoryPermission;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\CoOwnerResolver;
use App\Services\CoOwner\GitHubWriteAccess;

beforeEach(function () {
    configureFakeGitHubApp();
    $this->repository = Repository::factory()->create(['github_full_name' => 'o/r']);
    $this->task = YakTask::factory()->create(['repo' => $this->repository->slug, 'started_by_user_id' => null]);
    $GLOBALS['coOwnerAccess'] = [];
    $this->mock(GitHubWriteAccess::class, function ($mock) {
        $mock->shouldReceive('check')->andReturnUsing(fn ($repository, User $user): string => $GLOBALS['coOwnerAccess'][$user->github_login] ?? 'read');
    });
});

function coOwnerUser(int $id, string $login, string $access = 'write'): User
{
    $GLOBALS['coOwnerAccess'][$login] = $access;

    return User::factory()->withGitHub($id, $login)->create();
}

function coOwnerLogins(array $result): array
{
    return array_map(fn (User $user): string => $user->github_login, $result['users']);
}

function coOwnerFallback(User $user): void
{
    test()->repository->update(['default_responsible_user_id' => $user->id]);
}

function requestChanges(User $reviewer): void
{
    CoOwnerRequest::factory()->create([
        'task_id' => test()->task->id,
        'repository_id' => test()->repository->id,
        'status' => CoOwnerRequestStatus::ChangesRequested,
        'decided_by_user_id' => $reviewer->id,
        'decided_at' => now(),
    ]);
}

function resolveCoOwners(?YakTask $task = null): array
{
    return app(CoOwnerResolver::class)->resolve(test()->repository->fresh(), $task ?? test()->task->fresh());
}

it('asks the person who requested changes last first', function () {
    requestChanges(coOwnerUser(1, 'reviewer'));
    coOwnerFallback(coOwnerUser(2, 'owner'));

    $result = resolveCoOwners();

    expect(coOwnerLogins($result))->toBe(['reviewer', 'owner'])
        ->and($result['attempts'][0]['kind'])->toBe('changes_requester');
});

it('skips people without write access', function () {
    $this->task->update(['tagged_co_owner_user_id' => coOwnerUser(1, 'reader', 'read')->id]);
    coOwnerFallback(coOwnerUser(2, 'broken', 'error'));

    $result = resolveCoOwners();

    expect($result['users'])->toBe([])
        ->and(array_column($result['attempts'], 'outcome'))->toBe(['no_write_access', 'error']);
});

it('returns nobody when nobody is tagged, nobody requested changes and there is no fallback owner', function () {
    $result = resolveCoOwners();

    expect($result['users'])->toBe([])->and($result['attempts'])->toBe([]);
});

it('never asks the requester', function () {
    $requester = coOwnerUser(1, 'requester');
    $this->task->update(['started_by_user_id' => $requester->id]);
    coOwnerFallback($requester);

    expect(resolveCoOwners()['users'])->toBe([]);
});

it('asks the tagged co-owner first', function () {
    $this->task->update(['tagged_co_owner_user_id' => coOwnerUser(1, 'tagged')->id]);
    requestChanges(coOwnerUser(2, 'reviewer'));
    coOwnerFallback(coOwnerUser(3, 'owner'));

    $result = resolveCoOwners();

    expect(coOwnerLogins($result))->toBe(['tagged', 'reviewer', 'owner'])
        ->and($result['attempts'][0]['kind'])->toBe('tagged');
});

it('skips a tagged co-owner without write access and asks the fallback owner', function () {
    $tagged = coOwnerUser(1, 'tagged', 'read');
    $this->task->update(['tagged_co_owner_user_id' => $tagged->id]);
    coOwnerFallback(coOwnerUser(2, 'owner'));

    $result = resolveCoOwners();

    expect(coOwnerLogins($result))->toBe(['owner'])
        ->and($result['attempts'][0])->toBe(['entry' => $tagged->name, 'kind' => 'tagged', 'outcome' => 'no_write_access']);
});

it('asks a tagged co-owner who is also the fallback owner once', function () {
    $tagged = coOwnerUser(1, 'tagged');
    coOwnerFallback($tagged);
    $this->task->update(['tagged_co_owner_user_id' => $tagged->id]);

    expect(coOwnerLogins(resolveCoOwners()))->toBe(['tagged']);
});

it('never asks the requester they tagged', function () {
    $tagged = coOwnerUser(1, 'tagged');
    $this->task->update(['tagged_co_owner_user_id' => $tagged->id, 'started_by_user_id' => $tagged->id]);

    expect(coOwnerLogins(resolveCoOwners()))->toBe([]);
});

it('applies the tag on the conversation root to a follow-up', function () {
    $this->task->update(['tagged_co_owner_user_id' => coOwnerUser(1, 'tagged')->id]);
    $followUp = YakTask::factory()->create(['repo' => $this->repository->slug, 'parent_task_id' => $this->task->id, 'started_by_user_id' => null]);

    expect(coOwnerLogins(resolveCoOwners($followUp)))->toBe(['tagged']);
});

it('asks people who administer the repository when nobody else can be asked', function () {
    letOpen($this->repository, RepositoryPermission::Admin, coOwnerUser(1, 'admin'));
    letOpen($this->repository, RepositoryPermission::Write, coOwnerUser(2, 'writer'));

    expect(coOwnerLogins(resolveCoOwners()))->toBe(['admin']);

    coOwnerFallback(coOwnerUser(3, 'owner'));

    expect(coOwnerLogins(resolveCoOwners()))->toBe(['owner']);
});

it('never asks the requester, also when they administer the repository', function () {
    $requester = coOwnerUser(1, 'admin');
    letOpen($this->repository, RepositoryPermission::Admin, $requester);
    $this->task->update(['started_by_user_id' => $requester->id]);

    expect(resolveCoOwners()['users'])->toBe([]);
});
