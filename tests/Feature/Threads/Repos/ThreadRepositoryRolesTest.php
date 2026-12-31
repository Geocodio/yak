<?php

use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Events\ThreadRepositoryChanged;
use App\Exceptions\RepositoryRoleBlocked;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\Repos\ThreadRepositoryRoles;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    Repository::factory()->create(['slug' => 'acme/lib', 'github_full_name' => 'acme/lib', 'github_visibility' => 'private']);
    Event::fake([ThreadRepositoryChanged::class]);
    $this->thread = Thread::factory()->create(['branch' => 'yak/thread-x']);
    $this->roles = app(ThreadRepositoryRoles::class);
});

function extraRepositoryRow(Thread $thread, string $state, array $attributes = []): ThreadRepository
{
    return ThreadRepository::factory()->{$state}()->create(['thread_id' => $thread->id, 'repo' => 'acme/lib', ...$attributes]);
}

it('promotes a context repo to changes on the thread branch', function () {
    $repository = extraRepositoryRow($this->thread, 'context', ['is_context_by_person' => true]);

    $this->roles->promoteToChanges($repository);

    expect($repository->fresh()->role)->toBe(RepositoryRole::Changes)
        ->and($repository->fresh()->is_context_by_person)->toBeFalse()
        ->and($repository->fresh()->branch)->toBe('yak/thread-x');
    Event::assertDispatched(ThreadRepositoryChanged::class, fn ($event) => $event->repository->is($repository));
});

it('makes a changes repo context only when it has no pull request', function () {
    $repository = extraRepositoryRow($this->thread, 'changes', ['branch' => 'yak/thread-x', 'merge_position' => 2]);

    $this->roles->makeContextOnly($repository);

    $fresh = $repository->fresh();
    expect($fresh->role)->toBe(RepositoryRole::Context)->and($fresh->is_context_by_person)->toBeTrue()->and($fresh->branch)->toBeNull()->and($fresh->merge_position)->toBeNull();
    Event::assertDispatched(ThreadRepositoryChanged::class);
});

it('blocks context only while the pull request is open', function () {
    $url = 'https://github.com/acme/lib/pull/9';
    YakTask::factory()->create(['pr_url' => $url]);
    $repository = extraRepositoryRow($this->thread, 'changes', ['pull_request_url' => $url]);

    expect(fn () => $this->roles->makeContextOnly($repository))
        ->toThrow(RepositoryRoleBlocked::class, 'Close the pull request first, then make this repo context only.');

    expect($repository->fresh()->role)->toBe(RepositoryRole::Changes);
    Event::assertNotDispatched(ThreadRepositoryChanged::class);
});

it('allows context only once the pull request is merged', function () {
    $url = 'https://github.com/acme/lib/pull/10';
    YakTask::factory()->create(['pr_url' => $url, 'pr_merged_at' => now()]);
    $repository = extraRepositoryRow($this->thread, 'changes', ['pull_request_url' => $url]);

    $this->roles->makeContextOnly($repository);

    expect($repository->fresh()->role)->toBe(RepositoryRole::Context);
});

it('rejects role changes on the primary repository and no-op switches', function () {
    $primary = ThreadRepository::factory()->create(['thread_id' => $this->thread->id]);

    expect(fn () => $this->roles->promoteToChanges($primary))->toThrow(RepositoryRoleBlocked::class)
        ->and(fn () => $this->roles->makeContextOnly($primary))->toThrow(RepositoryRoleBlocked::class)
        ->and(fn () => $this->roles->promoteToChanges(extraRepositoryRow($this->thread, 'changes', ['repo' => 'acme/a'])))->toThrow(RepositoryRoleBlocked::class)
        ->and(fn () => $this->roles->makeContextOnly(extraRepositoryRow($this->thread, 'context', ['repo' => 'acme/b'])))->toThrow(RepositoryRoleBlocked::class);
});

it('never gives changes to a public repository or in an idea', function () {
    $public = extraRepositoryRow($this->thread, 'context');
    Repository::query()->where('slug', 'acme/lib')->update(['github_visibility' => 'public']);
    $inIdea = extraRepositoryRow(Thread::factory()->create(['is_idea' => true]), 'context', ['repo' => 'acme/docs']);
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs', 'github_visibility' => 'private']);

    expect(fn () => $this->roles->promoteToChanges($public))->toThrow(RepositoryRoleBlocked::class, RepositoryMix::publicChanges('acme/lib'))
        ->and(fn () => $this->roles->promoteToChanges($inIdea))->toThrow(RepositoryRoleBlocked::class, 'An idea only reads repositories.')
        ->and($public->fresh()->role)->toBe(RepositoryRole::Context)
        ->and($inIdea->fresh()->role)->toBe(RepositoryRole::Context);
});

it('marks what a person chose as context before the flag existed', function () {
    $chosen = extraRepositoryRow($this->thread, 'context', ['added_by' => 'start']);
    $byClaude = extraRepositoryRow($this->thread, 'context', ['repo' => 'acme/docs', 'added_by' => 'claude']);
    $research = extraRepositoryRow(YakTask::factory()->create(['mode' => TaskMode::Research, 'thread_id' => Thread::factory()])->thread, 'context', ['added_by' => 'start']);
    $migration = require database_path('migrations/2027_01_16_000001_add_context_chosen_by_person_to_thread_repositories.php');

    $migration->down();
    $migration->up();

    expect([$chosen->fresh()->is_context_by_person, $byClaude->fresh()->is_context_by_person, $research->fresh()->is_context_by_person])->toBe([true, false, false]);
});
