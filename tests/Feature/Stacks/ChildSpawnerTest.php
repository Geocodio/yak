<?php

use App\Enums\RepositoryRole;
use App\Enums\ThreadKind;
use App\Enums\ThreadVisibility;
use App\Exceptions\StackRuleViolation;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\ChildSpawner;

function stackParent(array $attributes = []): Thread
{
    Repository::query()->firstOrCreate(['slug' => 'acme/widgets'], Repository::factory()->make(['slug' => 'acme/widgets'])->getAttributes());
    $parent = Thread::factory()->create([
        'repo' => 'acme/widgets',
        'branch' => 'yak/parent-work',
        'claude_account_id' => ClaudeAccount::factory()->create()->id,
        ...$attributes,
    ]);
    ThreadRepository::factory()->create(['thread_id' => $parent->id, 'repo' => 'acme/widgets', 'role' => RepositoryRole::Primary]);

    return $parent;
}

it('copies account, visibility and owner from a private root', function () {
    $owner = User::factory()->create();
    $parent = stackParent(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);

    $child = app(ChildSpawner::class)->spawn($parent, 'Look Up Docs', 'Find the docs.', ThreadKind::Research, null);

    expect($child->visibility)->toBe(ThreadVisibility::Private)
        ->and($child->owner_user_id)->toBe($owner->id)
        ->and($child->claude_account_id)->toBe($parent->claude_account_id)
        ->and($child->parent_thread_id)->toBe($parent->id)
        ->and($child->root_thread_id)->toBe($parent->id)
        ->and($child->repo)->toBe('acme/widgets')
        ->and($child->name)->toBe('look-up-docs')
        ->and($child->kind)->toBe(ThreadKind::Research)
        ->and($child->brief)->toBe('Find the docs.')
        ->and($child->branch)->toBeNull()
        ->and($child->primaryRepository?->repo)->toBe('acme/widgets');
});

it('gives a child of the same repository the parent settings baseline with its content', function () {
    $parent = stackParent(['settings_baseline' => ['project' => hash('sha256', '{}')], 'settings_baseline_content' => '{}', 'settings_baseline_commit' => str_repeat('c', 40)]);

    $child = app(ChildSpawner::class)->spawn($parent, 'helper', 'Do the thing.', ThreadKind::General, null)->fresh();

    expect($child->settings_baseline)->toBe(['project' => hash('sha256', '{}')])
        ->and($child->settings_baseline_content)->toBe('{}');
});

it('builds the child branch from the parent branch and name', function () {
    $parent = stackParent();

    $child = app(ChildSpawner::class)->spawn($parent, 'api-client', 'Build it.', ThreadKind::Implement, 'opus');

    expect($child->branch)->toBe('yak/yak/parent-work/api-client')
        ->and($child->model)->toBe('opus');
});

it('suffixes a clashing name', function () {
    $parent = stackParent();
    $spawner = app(ChildSpawner::class);

    $first = $spawner->spawn($parent, 'worker', 'One.', ThreadKind::Implement, null);
    $second = $spawner->spawn($parent, 'worker', 'Two.', ThreadKind::Implement, null);

    expect($first->name)->toBe('worker')->and($second->name)->toBe('worker-2');
});

it('creates a stack task for the turn machinery', function () {
    $driver = User::factory()->create();
    $parent = stackParent();
    $run = TaskRun::factory()->create(['thread_id' => $parent->id, 'driver_user_id' => $driver->id]);

    $child = app(ChildSpawner::class)->spawn($parent, 'helper', 'Do the thing.', ThreadKind::General, null, $run, requester: $driver);
    $task = YakTask::query()->where('thread_id', $child->id)->sole();

    expect($task->source)->toBe(YakTask::SOURCE_STACK)
        ->and($task->external_id)->toStartWith('STACK-')
        ->and($task->description)->toBe('Do the thing.')
        ->and($task->started_by_user_id)->toBe($driver->id)
        ->and($child->spawned_by_task_run_id)->toBe($run->id);
});

it('refuses a child as spawner and a root kind', function () {
    $parent = stackParent();
    $child = Thread::factory()->child($parent)->create();

    expect(fn () => app(ChildSpawner::class)->spawn($child, 'x', 'y', ThreadKind::Implement, null))
        ->toThrow(StackRuleViolation::class)
        ->and(fn () => app(ChildSpawner::class)->spawn($parent, 'x', 'y', ThreadKind::Root, null))
        ->toThrow(StackRuleViolation::class)
        ->and(Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $parent->id)->count())->toBe(1);
});

it('refuses a model outside the configured list', function () {
    $parent = stackParent();

    expect(fn () => app(ChildSpawner::class)->spawn($parent, 'worker', 'Do it.', ThreadKind::Implement, 'gpt-9'))
        ->toThrow(StackRuleViolation::class, 'Unknown model');
    expect(Thread::query()->where('parent_thread_id', $parent->id)->exists())->toBeFalse();
});

it('defaults the child model to the configured default', function () {
    $child = app(ChildSpawner::class)->spawn(stackParent(), 'worker', 'Do it.', ThreadKind::Implement, null);

    expect($child->model)->toBe(config('yak.sandbox.default_child_model'))->toBe('sonnet');
});

it('records the human actor as creator and first-turn driver', function () {
    $owner = User::factory()->create();
    $actor = User::factory()->create();
    $parent = stackParent(['visibility' => ThreadVisibility::Team, 'owner_user_id' => $owner->id]);

    $child = app(ChildSpawner::class)->spawn($parent, 'helper', 'Do it.', ThreadKind::General, null, null, actor: $actor);
    $task = YakTask::query()->where('thread_id', $child->id)->sole();

    expect($child->created_by_user_id)->toBe($actor->id)
        ->and($child->owner_user_id)->toBe($owner->id)
        ->and($task->started_by_user_id)->toBe($actor->id)
        ->and($child->claude_account_id)->toBe($parent->claude_account_id);
});

it('keeps the root owner as creator for agent spawns, and works for nobody without a requester', function () {
    $owner = User::factory()->create();
    $driver = User::factory()->create();
    $parent = stackParent(['owner_user_id' => $owner->id]);
    $run = TaskRun::factory()->create(['thread_id' => $parent->id, 'driver_user_id' => $driver->id]);

    $child = app(ChildSpawner::class)->spawn($parent, 'helper', 'Do it.', ThreadKind::General, null, $run);

    // Who drove the turn says nothing about who wrote its text, so without a requester the sub-thread works for nobody.
    expect($child->created_by_user_id)->toBe($owner->id)
        ->and($child->spawned_by_task_run_id)->toBe($run->id)
        ->and(YakTask::query()->where('thread_id', $child->id)->sole()->started_by_user_id)->toBeNull();
});
