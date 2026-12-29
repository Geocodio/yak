<?php

use App\Enums\RepositoryRole;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSessionKind;
use App\Enums\ThreadVisibility;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadSession;
use App\Models\YakTask;

it('reads its active session, primary repository and related rows', function (): void {
    $thread = Thread::factory()->create();
    expect($thread->activeSession())->toBeNull();

    $first = ThreadSession::factory()->create(['thread_id' => $thread->id]);
    ThreadSession::factory()->fork($first->session_id)->create(['thread_id' => $thread->id]);
    $latest = ThreadSession::factory()->create(['thread_id' => $thread->id]);
    ThreadRepository::factory()->role(RepositoryRole::Context)->create(['thread_id' => $thread->id, 'repo' => 'acme/docs']);
    $primary = ThreadRepository::factory()->create(['thread_id' => $thread->id]);
    $child = Thread::factory()->child($thread)->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);

    expect($thread->activeSession()?->is($latest))->toBeTrue()
        ->and($latest->kind)->toBe(ThreadSessionKind::Main)
        ->and($thread->primaryRepository?->is($primary))->toBeTrue()
        ->and($thread->repositories)->toHaveCount(2)
        ->and($thread->tasks->modelKeys())->toBe([$task->id])
        ->and($thread->runs->modelKeys())->toBe([$run->id])
        ->and($child->parent?->is($thread))->toBeTrue()
        ->and($thread->children->modelKeys())->toBe([$child->id])
        ->and($task->thread?->is($thread))->toBeTrue()
        ->and($run->thread?->is($thread))->toBeTrue();
});

it('lets a sub-thread take visibility and owner from its root', function (): void {
    $root = Thread::factory()->private()->create();
    $child = Thread::factory()->child($root)->create();
    $grandchild = Thread::factory()->child($child)->create();

    // A stale copy on the child never overrides the root.
    $grandchild->forceFill(['visibility' => ThreadVisibility::Team, 'owner_user_id' => null]);

    expect($grandchild->root_thread_id)->toBe($root->id)
        ->and($grandchild->effectiveVisibility())->toBe(ThreadVisibility::Private)
        ->and($grandchild->effectiveOwnerUserId())->toBe($root->owner_user_id)
        ->and($grandchild->isPrivate())->toBeTrue()
        ->and($root->isRoot())->toBeTrue()
        ->and($child->isRoot())->toBeFalse();

    $team = Thread::factory()->create();
    expect($team->effectiveVisibility())->toBe(ThreadVisibility::Team)
        ->and($team->effectiveOwnerUserId())->toBeNull()
        ->and($team->isPrivate())->toBeFalse();
});

it('builds the lifecycle factory states and never serializes a Claude account secret', function (): void {
    expect(Thread::factory()->paused()->create()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and(Thread::factory()->stopped()->create()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and(Thread::factory()->destroyed()->create()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and(Thread::factory()->closed()->create()->isOpen())->toBeFalse()
        ->and(Thread::factory()->ownedByDevice()->create()->owner_side)->toBe(ThreadOwnerSide::Device);

    $account = ClaudeAccount::factory()->create();
    expect($account->toArray())->not->toHaveKey('secret')
        ->and($account->secret)->toStartWith('sk-ant-oat01-')
        ->and($account->getRawOriginal('secret'))->not->toStartWith('sk-ant-');
});
