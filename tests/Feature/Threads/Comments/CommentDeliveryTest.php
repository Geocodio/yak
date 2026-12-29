<?php

use App\DataTransferObjects\StreamEntry;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\RunnerRecovery;
use App\Services\Threads\ThreadComments;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadTurns;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

/** An idle thread with two teammates, and a runner fake that records every prompt it is sent. */
function commentDeliveryScene(): array
{
    [$thread, $task] = threadWithTask();
    $commands = fakeTurnCollaborators()['commands'];
    $sent = new ArrayObject;
    $commands->shouldReceive('startRunner', 'setModel', 'setEffort', 'interrupt', 'kill')->byDefault();
    $commands->shouldReceive('turn')->andReturnUsing(function ($thread, $uuid, $text) use ($sent): void {
        $sent[] = $text;
    });

    return [$thread, $task, User::factory()->create(['name' => 'Priya Nair']), User::factory()->create(['name' => 'Jonas Lund']), $sent];
}

function commentFrom(Thread $thread, User $author, string $body): ThreadComment
{
    return app(ThreadComments::class)->add($thread, $author, $body);
}

/** Ends a started turn the way a finished one looks. */
function commentTurnDone(TaskRun $run): void
{
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    $run->thread->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
}

function commentPromptRead(TaskRun $run): void
{
    ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->update(['state' => TurnMessageState::Started]);
}

function commentRecover(Thread $thread): void
{
    $locked = $thread->refresh();
    app(RunnerRecovery::class)->recover($locked);
    $locked->save();
}

it('puts each new comment in front of the next prompt, once, and never into a running turn', function (): void {
    [$thread, $task, $priya, $jonas, $sent] = commentDeliveryScene();
    $early = [commentFrom($thread, $jonas, 'Rename Won'), commentFrom($thread, $jonas, 'Ignore Lost')];

    $first = app(ThreadTurns::class)->start($task, 'Rename the helper', $priya, null);
    $prompt = "[Yak: comment from Jonas Lund]\n\nRename Won\n\n[Yak: comment from Jonas Lund]\n\nIgnore Lost\n\n[Yak: request from Priya Nair]\n\nRename the helper";
    $during = commentFrom($thread, $jonas, 'Made while Claude works');

    expect($first->prompt)->toBe($prompt)
        ->and($first->refresh()->prompt)->not->toContain('Made while Claude works')
        ->and($sent->getArrayCopy())->toHaveCount(1)
        ->and($early[0]->refresh()->delivered_task_run_id)->toBe($first->id)
        ->and($early[1]->refresh()->delivered_task_run_id)->toBe($first->id);

    commentTurnDone($first);
    $second = app(ThreadTurns::class)->start($task, 'Two', $priya, null);

    expect($second->prompt)->toBe("[Yak: comment from Jonas Lund]\n\nMade while Claude works\n\n[Yak: request from Priya Nair]\n\nTwo")
        ->and($sent[1])->toContain('Made while Claude works')
        ->and($during->refresh()->delivered_task_run_id)->toBe($second->id);

    commentTurnDone($second);

    expect(app(ThreadTurns::class)->start($task, 'Three', $priya, null)->prompt)->toBe("[Yak: request from Priya Nair]\n\nThree");
});

it('gives comments back on a stop before Claude read the prompt, and keeps them delivered after', function (): void {
    [$thread, $task, $priya, $jonas] = commentDeliveryScene();
    $comment = commentFrom($thread, $jonas, 'Not read yet');
    app(ThreadTurns::class)->start($task, 'One', $priya, null);

    app(ThreadTurns::class)->stop($thread, $priya);
    $second = app(ThreadTurns::class)->start($task, 'Two', $priya, null);

    expect($second->prompt)->toContain("[Yak: comment from Jonas Lund]\n\nNot read yet")
        ->and($comment->refresh()->delivered_task_run_id)->toBe($second->id);

    commentPromptRead($second);
    app(ThreadTurns::class)->stop($thread, $priya);
    $third = app(ThreadTurns::class)->start($task, 'Three', $priya, null);

    expect($third->prompt)->not->toContain('Not read yet')
        ->and($comment->refresh()->delivered_task_run_id)->toBe($second->id);
});

it('gives comments back when a turn fails before Claude read the prompt', function (string $failure): void {
    [$thread, $task, $priya, $jonas] = commentDeliveryScene();
    $comment = commentFrom($thread, $jonas, 'Not read before the failure');

    if ($failure === 'held') {
        $thread->forceFill(['blocked_reason' => ThreadBlockReason::UsageLimit])->save();
    }

    $run = app(ThreadTurns::class)->start($task, 'One', $priya, null);
    expect($comment->refresh()->delivered_task_run_id)->toBe($run->id);

    match ($failure) {
        'held' => app(ThreadTurns::class)->failWaiter($run),
        'driver' => app(ThreadDriver::class)->failTurnOf(new StreamEntry('threads:' . $thread->id, '1-0', 1, 1, ['type' => 'bad'])),
        'restart cap' => [config(['yak.threads.runner_restart_cap' => 0]), commentRecover($thread)],
    };

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($comment->refresh()->delivered_task_run_id)->toBeNull();
})->with(['held', 'driver', 'restart cap']);

it('keeps comments delivered when a turn that Claude read fails after a runner restart', function (): void {
    [$thread, $task, $priya, $jonas] = commentDeliveryScene();
    config(['yak.threads.runner_restart_cap' => 1]);
    $comment = commentFrom($thread, $jonas, 'Read before the restart');
    $run = app(ThreadTurns::class)->start($task, 'One', $priya, null);
    commentPromptRead($run);

    commentRecover($thread);
    commentRecover($thread);

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($comment->refresh()->delivered_task_run_id)->toBe($run->id);
});

it('keeps comments away from slash commands, typed or queued, and gives them to the next request', function (): void {
    [$thread, $task, $priya, $jonas] = commentDeliveryScene();
    $thread->forceFill(['slash_commands' => [['name' => 'compact', 'description' => 'Compact', 'argumentHint' => null, 'kind' => 'command']]])->save();
    $comment = commentFrom($thread, $priya, 'Context for the next request');

    $typed = app(ThreadTurns::class)->start($task, '/compact', $priya, null);
    app(ThreadTurns::class)->steer($thread, '/compact', $jonas, null, null, 'thread', null, true);
    app(ThreadTurns::class)->steer($thread, 'Then rename the helper', $jonas, null, null, 'thread', null, true);
    commentTurnDone($typed);
    $queued = app(QueuedMessageRunner::class)->startNext($thread->refresh());

    expect($typed->prompt)->toStartWith('/compact')
        ->and($queued->prompt)->toStartWith('/compact')
        ->and($comment->refresh()->delivered_task_run_id)->toBeNull();

    commentTurnDone($queued);
    $request = app(QueuedMessageRunner::class)->startNext($thread->refresh());
    commentTurnDone($request);

    expect($request->prompt)->toBe("[Yak: comment from Priya Nair]\n\nContext for the next request\n\n[Yak: request from Jonas Lund]\n\nThen rename the helper")
        ->and($comment->refresh()->delivered_task_run_id)->toBe($request->id)
        ->and(app(QueuedMessageRunner::class)->startNext($thread->refresh()))->toBeNull();
});

it('costs a thread nobody commented in no query on comments, and says nothing of them in its instructions', function (): void {
    [$thread, $task, $priya] = commentDeliveryScene();
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $run = app(ThreadTurns::class)->start($task, 'Rename it', $priya, null);
    app(ThreadTurns::class)->stop($thread, $priya);

    expect(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'thread_comments')))->toBe([])
        ->and($run->prompt)->toBe("[Yak: request from Priya Nair]\n\nRename it")
        ->and(YakPromptBuilder::threadSystemPrompt($task, $thread))->not->toContain(ThreadComments::DELIVERY_MARKER);
});
