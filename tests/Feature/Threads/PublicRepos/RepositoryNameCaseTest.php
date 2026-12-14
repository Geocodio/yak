<?php

use App\Enums\RepositoryRole;
use App\Enums\ThreadSandboxState;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\Repos\AddRepository;
use App\Services\Threads\ThreadPublishGuard;

beforeEach(function () {
    Repository::factory()->public()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open']);
    Repository::factory()->create(['slug' => 'acme/closed', 'github_full_name' => 'acme/closed']);
});

it('counts a public repo as public however its name is spelled, and returns the names as given', function (): void {
    expect(app(RepositoryMix::class)->publicOf(['Acme/Open', 'ACME/CLOSED', 'acme/open']))->toBe(['Acme/Open', 'acme/open'])
        ->and(app(RepositoryMix::class)->isPublic('ACME/OPEN'))->toBeTrue()
        ->and(app(RepositoryMix::class)->isPublic('Acme/Closed'))->toBeFalse()
        ->and(Repository::publicAmongSlugs(['Acme/Open', 'acme/closed']))->toBe(['Acme/Open'])
        ->and(Repository::isPublicByName('ACME/OPEN'))->toBeTrue()
        ->and(Repository::isPublicByName('Acme/Closed'))->toBeFalse();
});

it('counts a name without a repository as public only where the thread does not work with it', function (): void {
    expect(app(RepositoryMix::class)->isPublic('acme/ghost'))->toBeFalse()
        ->and(Repository::publicAmongSlugs(['acme/ghost', 'acme/closed']))->toBe(['acme/ghost'])
        ->and(app(RepositoryMix::class)->publicOf([Repository::WORKSPACE_SLUG]))->toBe([]);
});

function caseThread(): Thread
{
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/closed', 'branch' => 'yak/thread-branch']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/closed']);

    return $thread;
}

it('refuses role changes for a public repo whatever the spelling an agent gives', function (string $spelling): void {
    $outcome = app(AddRepository::class)->add(caseThread(), $spelling, RepositoryRole::Changes, '');

    expect($outcome->status)->toBe('invalid')->and($outcome->message)->toBe(RepositoryMix::publicChanges('acme/open'));
})->with(['acme/open', 'Acme/Open', 'ACME/OPEN']);

it('takes the stored name of the repo for the duplicate check and the new row', function (): void {
    $thread = caseThread();
    ThreadRepository::factory()->context()->create(['thread_id' => $thread->id, 'repo' => 'acme/open']);

    $outcome = app(AddRepository::class)->add($thread, 'Acme/Open', RepositoryRole::Context, '');

    expect($outcome->status)->toBe('duplicate')->and($thread->repositories()->count())->toBe(2);
});

it('does not take a pull request of the own repo for another repo because of the spelling', function (): void {
    $published = false;
    $thread = Thread::factory()->create(['repo' => 'acme/open']);

    $result = ThreadPublishGuard::publish($thread, function () use (&$published): void {
        $published = true;
    }, 'Acme/Open');

    expect($result)->toBeTrue()->and($published)->toBeTrue();
});

it('does not call a sub-thread refused because its parent repo is spelled differently', function (): void {
    $parent = Thread::factory()->create(['repo' => 'Acme/Open']);
    Thread::query()->withoutGlobalScopes()->whereKey($parent->id)->update(['has_public_repo_limits' => true]);
    $child = Thread::factory()->child($parent->fresh())->create(['repo' => 'acme/open']);
    Thread::query()->withoutGlobalScopes()->whereKey($child->id)->update(['has_public_repo_limits' => true]);

    expect(RepositoryMix::isRefusedSubThread($child->fresh()))->toBeFalse();
});
