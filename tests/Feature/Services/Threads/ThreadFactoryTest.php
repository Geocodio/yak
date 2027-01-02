<?php

use App\Enums\RepositoryRole;
use App\Enums\ThreadSessionKind;
use App\Enums\ThreadStatus;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\SessionStore\SessionSync;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadFactory;

beforeEach(function () {
    $this->mock(SessionSync::class)->shouldReceive('seedFromLegacyTranscript')->andReturn(false)->byDefault();
    $this->factory = app(ThreadFactory::class);
});

function sensitiveUseOf(Thread $thread): Connection
{
    $connection = Connection::factory()->sensitive()->create();
    ThreadConnectionUse::factory()->create(['root_thread_id' => $thread->id, 'connection_id' => $connection->id]);

    return $connection;
}

function readSensitiveData(Thread $thread, Connection $connection): bool
{
    return ThreadConnectionUse::query()->where(['root_thread_id' => $thread->id, 'connection_id' => $connection->id])->exists();
}

it('creates one thread per root task and puts follow-ups in it', function () {
    $user = User::factory()->create();
    $account = ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id]);
    $root = YakTask::factory()->create(['repo' => 'acme/web', 'started_by_user_id' => $user->id, 'thread_id' => null, 'session_id' => null]);

    $thread = $this->factory->forTask($root);
    $again = $this->factory->forTask(YakTask::query()->findOrFail($root->id)->forceFill(['thread_id' => null]));
    $followUp = YakTask::factory()->create(['parent_task_id' => $root->id, 'repo' => 'acme/web', 'thread_id' => null]);

    expect($again->id)->toBe($thread->id)
        ->and($this->factory->forTask($followUp)->id)->toBe($thread->id)
        ->and($followUp->refresh()->thread_id)->toBe($thread->id)
        ->and(Thread::query()->count())->toBe(1)
        ->and($thread->repo)->toBe('acme/web')
        ->and($thread->created_by_user_id)->toBe($user->id)
        ->and($thread->claude_account_id)->toBe($account->id)
        ->and($thread->repositories()->count())->toBe(1)
        ->and($thread->primaryRepository->role)->toBe(RepositoryRole::Primary)
        ->and($root->refresh()->thread_id)->toBe($thread->id);
});

it('continues a closed thread in a new one that is as private and remembers the sensitive data it read', function () {
    [$owner, $sharedWith, $outsider] = User::factory()->count(3)->create();
    $root = YakTask::factory()->create(['thread_id' => null, 'session_id' => null]);
    $old = $this->factory->forTask($root);
    $old->forceFill(['visibility' => 'private', 'owner_user_id' => $owner->id, 'status' => 'closed', 'closed_at' => now(), 'close_reason' => 'merged'])->save();
    ThreadShare::query()->create(['thread_id' => $old->id, 'user_id' => $sharedWith->id]);
    $connection = sensitiveUseOf($old);

    $new = $this->factory->forTask($root->refresh());

    $access = app(ThreadAccess::class);
    expect($new->id)->not->toBe($old->id)
        ->and($new->isOpen())->toBeTrue()
        ->and($new->sessions()->count())->toBe(0)
        ->and($new->continued_from_thread_id)->toBe($old->id)
        ->and($root->refresh()->thread_id)->toBe($new->id)
        ->and($new->effectiveVisibility()->value)->toBe('private')
        ->and($new->effectiveOwnerUserId())->toBe($owner->id)
        ->and($access->canSee($sharedWith, $new))->toBeTrue()
        ->and($access->canSee($outsider, $new))->toBeFalse()
        ->and(readSensitiveData($new, $connection))->toBeTrue();
});

it('seeds the main session from a legacy root', function () {
    $this->mock(SessionSync::class)->shouldReceive('seedFromLegacyTranscript')->andReturn(true);
    $root = YakTask::factory()->create(['thread_id' => null, 'session_id' => 'sess_legacy', 'branch_name' => 'yak/fix']);

    $thread = app(ThreadFactory::class)->forTask($root);

    expect($thread->activeSession()?->session_id)->toBe('sess_legacy')
        ->and($thread->activeSession()?->kind)->toBe(ThreadSessionKind::Main)
        ->and($thread->branch)->toBe('yak/fix');
});

it('starts a fresh session when the legacy transcript is missing', function () {
    $root = YakTask::factory()->create(['thread_id' => null, 'session_id' => 'sess_gone', 'branch_name' => 'yak/fix']);

    $thread = $this->factory->forTask($root);

    expect($thread->sessions()->count())->toBe(0)->and($thread->branch)->toBe('yak/fix');
});

it('continues a cleared thread on the same branch without a session', function () {
    $root = YakTask::factory()->create(['thread_id' => null, 'session_id' => null, 'branch_name' => 'yak/fix']);
    $previous = $this->factory->forTask($root);
    $previous->update(['branch' => 'yak/fix']);
    $connection = sensitiveUseOf($previous);

    $next = $this->factory->continuing($previous, $root);

    expect($next->id)->not->toBe($previous->id)
        ->and($next->continued_from_thread_id)->toBe($previous->id)
        ->and($next->branch)->toBe('yak/fix')
        ->and($next->sessions()->count())->toBe(0)
        ->and($root->refresh()->thread_id)->toBe($next->id)
        ->and(readSensitiveData($next, $connection))->toBeTrue();
});

it('remembers who handed the thread on when it goes on in a new one', function (Closure $goOn) {
    [$starter, $owner] = User::factory()->count(2)->create();
    $root = YakTask::factory()->create(['repo' => 'acme/web', 'thread_id' => null, 'session_id' => null, 'started_by_user_id' => $starter->id]);
    $previous = $this->factory->forTask($root);
    $previous->update(['owner_user_id' => $owner->id, 'former_owner_ids' => [$starter->id]]);

    $next = $goOn($this->factory, $previous, $root->refresh())->refresh();

    expect($next->id)->not->toBe($previous->id)
        ->and($next->owner_user_id)->toBe($owner->id)
        ->and($next->standInFor($starter->id))->toBe($owner->id);
})->with([
    'cleared' => [fn (ThreadFactory $factory, Thread $previous, YakTask $root): Thread => $factory->continuing($previous, $root)],
    'moved to another repository' => [fn (ThreadFactory $factory, Thread $previous, YakTask $root): Thread => $factory->moved($previous, $root, 'acme/api')],
    'closed and asked again' => [function (ThreadFactory $factory, Thread $previous, YakTask $root): Thread {
        $previous->update(['status' => ThreadStatus::Closed, 'closed_at' => now()]);

        return $factory->forTask($root);
    }],
]);
