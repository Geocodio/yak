<?php

use App\Enums\RunnerState;
use App\Enums\TurnState;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadAllowance;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\ThreadSession;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ThreadConnections;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Threads\Holds\EndedAllowances;
use App\Services\Threads\ThreadRetryReset;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/**
 * Binds the fakes and records the runner commands as [command, text], where the text of start_runner is the session it resumes.
 *
 * @param  ArrayObject<int, array{0: string, 1: ?string}>  $sent
 */
function threadTurnsRecordCommands(ArrayObject $sent): void
{
    $commands = fakeTurnCollaborators()['commands'];
    $commands->shouldReceive('kill')->andReturnUsing(function () use ($sent): void {
        $sent[] = ['kill', null];
    });
    $commands->shouldReceive('startRunner')->andReturnUsing(function ($thread, $account, $session) use ($sent): void {
        $sent[] = ['startRunner', $session];
    });
    $commands->shouldReceive('turn')->andReturnUsing(function () use ($sent): void {
        $sent[] = ['turn', null];
    });
}

/**
 * @param  array<string, mixed>  $attributes  of the thread
 * @return array{0: Thread, 1: TaskRun, 2: ArrayObject<int, array{0: string, 1: ?string}>} a thread with a session and a turn to send
 */
function threadTurnsSessionThread(array $attributes = []): array
{
    [$thread, $task] = threadWithTask();
    ThreadSession::factory()->create(['thread_id' => $thread->id, 'session_id' => 'old-session']);
    $thread->forceFill($attributes)->save();
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'claude_account_id' => $thread->claude_account_id, 'turn_state' => TurnState::Pending, 'prompt_uuid' => (string) Str::uuid(), 'prompt' => 'go']);
    $sent = new ArrayObject;
    threadTurnsRecordCommands($sent);

    return [$thread, $run, $sent];
}

it('starts, resumes or replaces the runner as the session asks for', function (): void {
    $idle = ['runner_state' => RunnerState::Idle, 'runner_model' => 'sonnet'];
    $restart = [['kill', null], ['startRunner', 'old-session'], ['turn', null]];
    $cases = [
        'no runner' => [[], [['startRunner', 'old-session'], ['turn', null]]],
        'fresh session pending' => [['fresh_session_pending' => true], [['startRunner', null], ['turn', null]]],
        'idle runner with a fresh session pending' => [['fresh_session_pending' => true, ...$idle], [['kill', null], ['startRunner', null], ['turn', null]]],
        'runner without proof that it holds steps' => [['runner_generation' => 3, 'runner_holds_generation' => null, ...$idle], $restart],
        'proof of an earlier runner' => [['runner_generation' => 3, 'runner_holds_generation' => 2, ...$idle], $restart],
    ];

    foreach ($cases as $case => [$attributes, $expected]) {
        [$thread, $run, $sent] = threadTurnsSessionThread($attributes);

        app(ThreadTurns::class)->dispatchTurn($thread, $run);

        expect($sent->getArrayCopy())->toBe($expected, $case)
            ->and($thread->refresh()->fresh_session_pending)->toBeFalse($case);
    }
});

it('ends the active allowances only when the runner starts without a session', function (): void {
    [$kept, $keptRun] = threadTurnsSessionThread();
    ThreadAllowance::factory()->create(['thread_id' => $kept->id]);

    app(ThreadTurns::class)->dispatchTurn($kept, $keptRun);

    [$fresh, $freshRun] = threadTurnsSessionThread(['fresh_session_pending' => true]);
    $active = ThreadAllowance::factory()->count(2)->create(['thread_id' => $fresh->id]);
    ThreadAllowance::factory()->create(['thread_id' => $fresh->id, 'removed_at' => now()]);

    app(ThreadTurns::class)->dispatchTurn($fresh, $freshRun);

    expect(ThreadAllowance::query()->where('thread_id', $kept->id)->active()->count())->toBe(1)
        ->and(ThreadEvent::query()->where('thread_id', $kept->id)->where('type', 'allowances.ended')->exists())->toBeFalse()
        ->and(ThreadAllowance::query()->where('thread_id', $fresh->id)->active()->count())->toBe(0)
        ->and(ThreadAllowance::query()->where('thread_id', $fresh->id)->whereNotNull('ended_at')->count())->toBe(2)
        ->and(ThreadEvent::query()->where('thread_id', $fresh->id)->where('type', 'allowances.ended')->get()->map->payload->all())->toBe([['count' => 2, 'ids' => $active->pluck('public_id')->all()]]);
});

it('ends the open held steps with the allowances, and when a retry starts over', function (): void {
    [$thread, $task] = threadWithTask();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);

    app(EndedAllowances::class)->endFor($thread);

    expect($hold->refresh()->answer?->value)->toBe('ended');

    $second = StepHold::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id]);
    app(ThreadRetryReset::class)->prepare($task);

    expect($second->refresh()->answer?->value)->toBe('ended')
        ->and($thread->refresh()->fresh_session_pending)->toBeTrue();
});

/**
 * A thread with a live idle runner that started with `$startedWith` as its repositories open to direct pushes, and
 * one person who asked. `$access` is what GitHub says about that person: 'write', 'read' or 'error'.
 *
 * @param  list<string>  $startedWith
 * @return array{0: YakTask, 1: ArrayObject<int, array{0: string, 1: ?string}>} the sent commands, with the system prompt of start_runner
 */
function threadTurnsLiveRunner(Repository $repository, array $startedWith, string $access, bool $isSubThread): array
{
    $account = ClaudeAccount::factory()->create();
    $parent = Thread::factory()->create(['claude_account_id' => $account->id, 'model' => 'sonnet', 'repo' => $repository->slug]);
    $thread = $isSubThread ? Thread::factory()->child($parent)->create(['claude_account_id' => $account->id, 'model' => 'sonnet']) : $parent;
    $user = User::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'author_user_id' => $user->id, 'started_by_user_id' => $user->id, 'source' => 'dashboard']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $repository->slug]);

    if ($isSubThread) {
        TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Completed]);
    }

    $thread->forceFill(['runner_state' => RunnerState::Idle, 'runner_model' => 'sonnet', 'runner_pushable_repositories' => $startedWith, 'append_system_prompt' => 'old prompt'])->save();

    $writeAccess = Mockery::mock(GitHubWriteAccess::class);
    $writeAccess->shouldReceive('hasWriteAccess')->andReturnUsing(fn (): bool => $access === 'error' ? throw new RuntimeException('GitHub is down') : $access === 'write');
    app()->instance(GitHubWriteAccess::class, $writeAccess);

    $sent = new ArrayObject;
    $commands = fakeTurnCollaborators()['commands'];
    $commands->shouldReceive('kill')->andReturnUsing(function () use ($sent): void {
        $sent[] = ['kill', null];
    });
    $commands->shouldReceive('startRunner')->andReturnUsing(function ($thread, $account, $session, string $prompt) use ($sent): void {
        $sent[] = ['startRunner', $prompt];
    });
    $commands->shouldReceive('turn')->andReturnUsing(function () use ($sent): void {
        $sent[] = ['turn', null];
    });

    return [$task, $sent];
}

it('restarts the live runner when the right to push the default branch changed', function (bool $isSubThread): void {
    $repository = Repository::factory()->create(['github_full_name' => 'acme/app', 'slug' => 'acme/app']);
    $forbidden = 'Never push a default branch or a tag, even when asked';
    $allowed = 'may explicitly ask you to push the default branch or a new tag of acme/app';

    $offered = 'may explicitly ask you';

    foreach (['lost' => [['acme/app'], 'read', $forbidden, $offered], 'check failed' => [['acme/app'], 'error', $forbidden, $offered], 'gained' => [[], 'write', $allowed, $forbidden]] as $case => [$startedWith, $access, $said, $unsaid]) {
        [$task, $sent] = threadTurnsLiveRunner($repository, $startedWith, $access, $isSubThread);

        $run = app(ThreadTurns::class)->start($task, 'next', null, null);

        expect(array_column($sent->getArrayCopy(), 0))->toBe(['kill', 'startRunner', 'turn'], $case)
            ->and($sent[1][1])->toContain($said)->not->toContain($unsaid)
            ->and($run->turn_state)->toBe(TurnState::Running, $case);
    }

    [$task, $sent] = threadTurnsLiveRunner($repository, ['acme/app'], 'write', $isSubThread);

    app(ThreadTurns::class)->start($task, 'next', null, null);

    expect(array_column($sent->getArrayCopy(), 0))->toBe(['turn'], 'unchanged');
})->with(['thread' => false, 'sub-thread' => true]);

it('restarts the live runner when its connection tools changed, unless agents work or it has no fingerprint', function (): void {
    $connection = Connection::factory()->create(['slug' => 'chat', 'allowed_tools' => ['read_messages'], 'tools' => [
        ['name' => 'read_messages', 'description' => 'Reads.', 'inputSchema' => ['type' => 'object']],
        ['name' => 'send_message', 'description' => 'Sends.', 'inputSchema' => ['type' => 'object']],
    ]]);
    $original = $connection->only(['allowed_tools', 'is_active', 'description']);
    $restart = ['kill', 'startRunner', 'turn'];
    $cases = [
        'a tool was allowed' => [['allowed_tools' => ['read_messages', 'send_message']], $restart],
        'the connection was turned off' => [['is_active' => false], $restart],
        'the same tools are offered' => [['allowed_tools' => ['read_*'], 'description' => 'Other words.'], ['turn']],
        'background agents work' => [['allowed_tools' => null], ['turn']],
        'no fingerprint' => [['allowed_tools' => null], ['turn']],
    ];

    foreach ($cases as $case => [$change, $expected]) {
        $connection->update($original);
        [$thread, $task] = threadWithTask();
        $thread->forceFill([
            'runner_state' => RunnerState::Idle,
            'runner_model' => 'sonnet',
            'runner_pushable_repositories' => [],
            'runner_connections_fingerprint' => $case === 'no fingerprint' ? null : app(ThreadConnections::class)->fingerprint($thread),
        ])->save();

        if ($case === 'background agents work') {
            ThreadAgent::factory()->create(['thread_id' => $thread->id]);
        }

        $sent = new ArrayObject;
        threadTurnsRecordCommands($sent);
        $connection->update($change);

        app(ThreadTurns::class)->start($task, 'next', null, null);

        expect(array_column($sent->getArrayCopy(), 0))->toBe($expected, $case);
    }
});
