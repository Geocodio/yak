<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\RepositoryPermission;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\CoOwnerResolver;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;

/** A linked person whose access Yak has already read: 'write', 'read' or 'error'. */
function resolverPerson(string $name, string $access = 'write'): User
{
    $user = User::factory()->withGitHub(crc32($name), $name)->create(['name' => $name]);
    $key = GitHubWriteAccess::readKey(test()->repository, $user);
    $access === 'error' ? RemoteRead::putFailure($key, 'GitHub did not answer.') : RemoteRead::put($key, $access);

    return $user;
}

function resolverFallback(User $user): void
{
    test()->repository->update(['default_responsible_user_id' => $user->id]);
}

function resolverReview(User $reviewer, CoOwnerRequestStatus $status = CoOwnerRequestStatus::ChangesRequested, int $minutesAgo = 0, ?YakTask $task = null): void
{
    CoOwnerRequest::factory()->create([
        'task_id' => ($task ?? test()->task)->id,
        'repository_id' => test()->repository->id,
        'status' => $status,
        'decided_by_user_id' => $reviewer->id,
        'decided_at' => now()->subMinutes($minutesAgo),
    ]);
}

/** @return array{asked: list<string>, attempts: list<array{entry: string, kind: string, outcome: string}>} */
function resolverAnswer(?YakTask $task = null): array
{
    $result = app(CoOwnerResolver::class)->resolve(test()->repository->fresh(), $task ?? test()->task->fresh());

    return ['asked' => array_map(fn (User $user): string => $user->name, $result['users']), 'attempts' => $result['attempts']];
}

/** @return array{entry: string, kind: string, outcome: string} */
function resolverAttempt(string $entry, string $kind, string $outcome = 'asked'): array
{
    return ['entry' => $entry, 'kind' => $kind, 'outcome' => $outcome];
}

beforeEach(function () {
    $this->repository = Repository::factory()->create(['github_full_name' => 'o/r']);
    $this->task = YakTask::factory()->create(['repo' => $this->repository->slug]);
});

it('asks the tagged person, then whoever requested changes last, then the fallback owner, and no administrator on top', function () {
    $this->task->update(['tagged_co_owner_user_id' => resolverPerson('tagged')->id]);
    resolverReview(resolverPerson('earlier'), minutesAgo: 5);
    resolverReview(resolverPerson('reviewer'));
    resolverReview(resolverPerson('rejecter'), CoOwnerRequestStatus::Rejected);
    resolverFallback(resolverPerson('owner'));
    letOpen($this->repository, RepositoryPermission::Admin, resolverPerson('admin'));
    $followUp = YakTask::factory()->create(['repo' => $this->repository->slug, 'parent_task_id' => $this->task->id]);

    expect(resolverAnswer($followUp))->toBe([
        'asked' => ['tagged', 'reviewer', 'owner'],
        'attempts' => [resolverAttempt('tagged', 'tagged'), resolverAttempt('reviewer', 'changes_requester'), resolverAttempt('owner', 'fallback')],
    ]);
});

it('records why each person cannot be asked and asks only people with write access', function () {
    $this->task->update(['tagged_co_owner_user_id' => resolverPerson('tagged', 'read')->id]);
    resolverReview(User::factory()->create(['name' => 'unlinked']));
    resolverFallback(resolverPerson('owner', 'error'));

    expect(resolverAnswer())->toBe([
        'asked' => [],
        'attempts' => [resolverAttempt('tagged', 'tagged', 'no_write_access'), resolverAttempt('unlinked', 'changes_requester', 'not_linked'), resolverAttempt('owner', 'fallback', 'error')],
    ]);
});

it('asks a person once when they are both tagged and the fallback owner', function () {
    $person = resolverPerson('both');
    $this->task->update(['tagged_co_owner_user_id' => $person->id]);
    resolverFallback($person);

    expect(resolverAnswer()['asked'])->toBe(['both']);
});

it('never asks the requester, whatever route would lead to them', function () {
    $requester = resolverPerson('requester');
    $this->task->update(['started_by_user_id' => $requester->id, 'tagged_co_owner_user_id' => $requester->id]);
    resolverReview($requester);
    resolverFallback($requester);
    letOpen($this->repository, RepositoryPermission::Admin, $requester);

    expect(resolverAnswer()['asked'])->toBe([]);
});

it('finds nobody and records no attempt when there is nobody to try', function () {
    expect(resolverAnswer())->toBe(['asked' => [], 'attempts' => []]);
});

it('falls back to at most three administrators, not mere writers, when nobody else can be asked', function () {
    letOpen($this->repository, RepositoryPermission::Write, resolverPerson('writer'));
    letOpen($this->repository, RepositoryPermission::Admin, resolverPerson('first'), resolverPerson('second', 'read'), resolverPerson('third'), resolverPerson('fourth'));
    resolverFallback(resolverPerson('owner', 'read'));

    expect(resolverAnswer())->toBe([
        'asked' => ['first', 'third'],
        'attempts' => [resolverAttempt('owner', 'fallback', 'no_write_access'), resolverAttempt('first', 'repository_admin'), resolverAttempt('second', 'repository_admin', 'no_write_access'), resolverAttempt('third', 'repository_admin')],
    ]);
});
