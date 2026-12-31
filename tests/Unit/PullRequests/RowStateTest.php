<?php

use App\Enums\RepositoryRole;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Models\ThreadRepository;
use Illuminate\Contracts\Queue\ShouldBeUnique;

it('calls a pull request open only in the open state, and ended when merged or closed', function (?string $state, bool $isOpen, bool $hasEnded) {
    $row = new ThreadRepository(['pull_request_state' => $state]);

    expect($row->hasOpenPullRequest())->toBe($isOpen)->and($row->hasEnded())->toBe($hasEnded);
})->with(['open' => ['open', true, false], 'merged' => ['merged', false, true], 'closed' => ['closed', false, true], 'none' => [null, false, false]]);

it('counts primary and changes rows as repositories with changes, and context rows not', function () {
    $isChanges = fn (RepositoryRole $role): bool => (new ThreadRepository(['role' => $role]))->isChangesRepo();

    expect($isChanges(RepositoryRole::Primary))->toBeTrue()
        ->and($isChanges(RepositoryRole::Changes))->toBeTrue()
        ->and($isChanges(RepositoryRole::Context))->toBeFalse();
});

it('keeps a CI retry unique per repository row for six hours', function () {
    $job = new RetryRepositoryCiJob(5);

    expect($job)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job->uniqueId())->toBe('5')
        ->and($job->uniqueFor())->toBe(21600)
        ->and((new RetryRepositoryCiJob(6))->uniqueId())->toBe('6');
});
