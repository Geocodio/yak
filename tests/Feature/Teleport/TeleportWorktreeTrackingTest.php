<?php

use App\Models\Repository;
use App\Models\Thread;
use App\Services\Teleport\TeleportWorktrees;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;

it('does not keep worktrees for a thread without a repository', function () {
    $thread = Thread::factory()->make(['repo' => Repository::WORKSPACE_SLUG]);

    TeleportWorktrees::track($thread, ['agents' => [['id' => 'a1', 'restart' => true]]]);

    expect($thread->moved_worktrees)->toBeNull();
});

it('leaves the worktrees of a thread that never moved a subagent alone', function () {
    $sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandboxes);
    $thread = Thread::factory()->make(['moved_worktrees' => null]);

    expect(app(TeleportWorktrees::class)->save($thread))->toBeFalse()
        ->and(app(TeleportWorktrees::class)->restore($thread))->toBe([])
        ->and($sandboxes->calls)->toBe([]);
});
