<?php

use App\Enums\RunnerState;
use App\Enums\TurnState;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Threads\ThreadTurns;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

/**
 * A thread with a live idle runner that started with `$startedWith` as its list of repositories open to direct
 * pushes, and one person who asked. `$access` is what GitHub says about that person: 'write', 'read' or 'error'.
 *
 * @param  list<string>  $startedWith
 * @return array{0: Thread, 1: YakTask, 2: array<string, mixed>, 3: ArrayObject<int, array{0: string, 1: string}>}
 */
function threadWithLiveRunner(array $startedWith, string $access, bool $isSubThread): array
{
    $account = ClaudeAccount::factory()->create();
    $parent = Thread::factory()->create(['claude_account_id' => $account->id, 'model' => 'sonnet', 'repo' => 'acme/app']);
    $thread = $isSubThread ? Thread::factory()->child($parent)->create(['claude_account_id' => $account->id, 'model' => 'sonnet']) : $parent;
    $user = User::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'author_user_id' => $user->id, 'started_by_user_id' => $user->id, 'source' => 'dashboard']);
    $repository = Repository::factory()->create(['github_full_name' => 'acme/app', 'slug' => 'acme/app']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $repository->slug]);
    if ($isSubThread) {
        TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Completed]);
    }

    $thread->forceFill(['runner_state' => RunnerState::Idle, 'runner_model' => 'sonnet', 'runner_pushable_repositories' => $startedWith, 'append_system_prompt' => 'old prompt'])->save();

    $writeAccess = Mockery::mock(GitHubWriteAccess::class);
    $writeAccess->shouldReceive('hasWriteAccess')->andReturnUsing(fn () => $access === 'error' ? throw new RuntimeException('GitHub is down') : $access === 'write');
    app()->instance(GitHubWriteAccess::class, $writeAccess);

    $sent = new ArrayObject;
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('kill')->andReturnUsing(function () use ($sent): void {
        $sent[] = ['kill', ''];
    });
    $fakes['commands']->shouldReceive('startRunner')->andReturnUsing(function ($thread, $account, $session, $prompt) use ($sent): void {
        $sent[] = ['startRunner', $prompt];
    });
    $fakes['commands']->shouldReceive('turn')->andReturnUsing(function ($thread, $uuid, $text) use ($sent): void {
        $sent[] = ['turn', $text];
    });

    return [$thread, $task, $fakes, $sent];
}

it('restarts the runner with the ban when write access was lost before the next turn', function (bool $isSubThread) {
    [$thread, $task, , $sent] = threadWithLiveRunner(['acme/app'], 'read', $isSubThread);

    $run = app(ThreadTurns::class)->start($task, 'next', null, null);

    expect(array_column($sent->getArrayCopy(), 0))->toBe(['kill', 'startRunner', 'turn'])
        ->and($sent[1][1])->toContain('Never push a default branch or a tag, even when asked')->not->toContain('may explicitly ask you')
        ->and($run->turn_state)->toBe(TurnState::Running);
})->with(['thread' => false, 'sub-thread' => true]);

it('restarts the runner with the exception when write access was gained before the next turn', function (bool $isSubThread) {
    [, $task, , $sent] = threadWithLiveRunner([], 'write', $isSubThread);

    app(ThreadTurns::class)->start($task, 'next', null, null);

    expect(array_column($sent->getArrayCopy(), 0))->toBe(['kill', 'startRunner', 'turn'])
        ->and($sent[1][1])->toContain('may explicitly ask you to push the default branch or a new tag of acme/app');
})->with(['thread' => false, 'sub-thread' => true]);

it('keeps the live runner when the list of repositories is unchanged', function (bool $isSubThread) {
    [, $task, , $sent] = threadWithLiveRunner(['acme/app'], 'write', $isSubThread);

    app(ThreadTurns::class)->start($task, 'next', null, null);

    expect(array_column($sent->getArrayCopy(), 0))->toBe(['turn']);
})->with(['thread' => false, 'sub-thread' => true]);

it('treats a failed access check as no access and still runs the turn', function (bool $isSubThread) {
    [, $task, , $sent] = threadWithLiveRunner(['acme/app'], 'error', $isSubThread);

    $run = app(ThreadTurns::class)->start($task, 'next', null, null);

    expect(array_column($sent->getArrayCopy(), 0))->toBe(['kill', 'startRunner', 'turn'])
        ->and($sent[1][1])->toContain('even when asked')
        ->and($run->turn_state)->toBe(TurnState::Running);
})->with(['thread' => false, 'sub-thread' => true]);
