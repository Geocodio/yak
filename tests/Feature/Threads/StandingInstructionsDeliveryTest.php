<?php

use App\Enums\TaskRunKind;
use App\Enums\ThreadLockHolder;
use App\Http\Resources\ThreadMessagesData;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Threads\ThreadTurns;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

function startTurnAndCapturePrompt(YakTask $task, string $text, ?string $shownText = null): string
{
    $sent = null;
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel');
    $fakes['commands']->shouldReceive('turn')->andReturnUsing(function ($thread, $uuid, $prompt) use (&$sent) {
        $sent = $prompt;
    });

    $run = app(ThreadTurns::class)->start($task, $text, User::factory()->create(['name' => 'Priya Nair']), null, shownText: $shownText);

    // Frees the thread so the next start is not busy.
    Thread::query()->whereKey($run->thread_id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    TaskRun::query()->whereKey($run->id)->update(['turn_state' => 'completed']);

    return (string) $sent;
}

function threadStartedOnComputer(): array
{
    [$thread, $task] = threadWithTask();
    $task->forceFill(['source' => YakTask::SOURCE_TELEPORT])->save();
    $thread->forceFill(['append_system_prompt' => 'RULE FIVE: commits start with the task id.'])->save();

    return [$thread, $task];
}

it('puts the standing instructions in the first prompt of a teleported thread and keeps the shown text', function () {
    [$thread, $task] = threadStartedOnComputer();

    $prompt = startTurnAndCapturePrompt($task, 'continue with the cache tests', 'continue with the cache tests');

    expect($prompt)->toContain('<yak-standing-instructions>')
        ->and($prompt)->toContain('take precedence over earlier instructions')
        ->and($prompt)->toEndWith("</yak-standing-instructions>\n\n[Yak: request from Priya Nair]\n\ncontinue with the cache tests")
        ->and($thread->refresh()->standing_instructions_delivered_at)->not->toBeNull()
        ->and(ThreadMessagesData::for($thread)[0]['text'])->toBe('continue with the cache tests');
});

it('shows the person text when no shown text is given', function () {
    [$thread, $task] = threadStartedOnComputer();

    startTurnAndCapturePrompt($task, 'first message after the up');

    expect(ThreadMessagesData::for($thread)[0]['text'])->toBe('first message after the up');
});

it('keeps the prompt of a turn that an event on the pull request started out of the conversation', function () {
    [$thread, $task] = threadStartedOnComputer();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'turn');
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed']);

    $run = app(ThreadTurns::class)->start($task, 'This pull request has merge conflicts.', null, null, TaskRunKind::RepositoryEvent);

    expect($run->prompt)->toContain('<yak-standing-instructions>')->and(ThreadTurnMessage::query()->where('task_run_id', $run->id)->sole()->text)->toBeNull();
});

it('carries the block once: the next turn and a later up send the plain message', function () {
    [$thread, $task] = threadStartedOnComputer();

    $first = startTurnAndCapturePrompt($task, 'first message');
    $second = startTurnAndCapturePrompt($task, 'second message');

    expect($first)->toContain('<yak-standing-instructions>')
        ->and($second)->toBe("[Yak: request from Priya Nair]\n\nsecond message");
});

it('does not repeat the block when the thread was delivered before a down and an up', function () {
    [$thread, $task] = threadStartedOnComputer();
    $thread->forceFill(['standing_instructions_delivered_at' => now()->subDay()])->save();

    expect(startTurnAndCapturePrompt($task, 'after the second up'))->toBe("[Yak: request from Priya Nair]\n\nafter the second up");
});

it('leaves a thread started on Yak alone', function () {
    [$thread, $task] = threadWithTask();

    expect(startTurnAndCapturePrompt($task, 'build it'))->toBe("[Yak: request from Priya Nair]\n\nbuild it")
        ->and($thread->refresh()->standing_instructions_delivered_at)->toBeNull();
});

it('a data migration lets open threads receive the current standing instructions once more', function () {
    $open = Thread::factory()->create(['standing_instructions_delivered_at' => now()->subDay()]);
    $closed = Thread::factory()->closed()->create(['standing_instructions_delivered_at' => now()->subDay()]);

    (require database_path('migrations/2026_12_21_000006_redeliver_standing_instructions_to_open_threads.php'))->up();

    expect($open->refresh()->standing_instructions_delivered_at)->toBeNull()
        ->and($closed->refresh()->standing_instructions_delivered_at)->not->toBeNull();
});

it('gives open threads the standing instructions again once they name the comment rule', function () {
    $open = Thread::factory()->create(['standing_instructions_delivered_at' => now()->subDay()]);
    $closed = Thread::factory()->closed()->create(['standing_instructions_delivered_at' => now()->subDay()]);

    (require database_path('migrations/2026_12_24_000003_redeliver_comment_rule_to_open_threads.php'))->up();

    expect($open->refresh()->standing_instructions_delivered_at)->toBeNull()
        ->and($closed->refresh()->standing_instructions_delivered_at)->not->toBeNull();
});

it('gives open threads the standing instructions again once they name the note rule', function () {
    $open = Thread::factory()->create(['standing_instructions_delivered_at' => now()->subDay()]);
    $closed = Thread::factory()->closed()->create(['standing_instructions_delivered_at' => now()->subDay()]);

    (require database_path('migrations/2026_12_26_000004_redeliver_note_rule_to_open_threads.php'))->up();

    expect($open->refresh()->standing_instructions_delivered_at)->toBeNull()
        ->and($closed->refresh()->standing_instructions_delivered_at)->not->toBeNull();
});

it('redelivers the clash rule to open threads', function () {
    $open = Thread::factory()->create(['standing_instructions_delivered_at' => now()->subDay()]);
    $closed = Thread::factory()->closed()->create(['standing_instructions_delivered_at' => now()->subDay()]);

    (require database_path('migrations/2026_12_30_000003_redeliver_decision_rule_to_open_threads.php'))->up();

    expect($open->refresh()->standing_instructions_delivered_at)->toBeNull()
        ->and($closed->refresh()->standing_instructions_delivered_at)->not->toBeNull();
});

it('never puts a direct push permission into the block, even when everyone who asked has write access', function (string $access) {
    [$thread, $task] = threadStartedOnComputer();
    $thread->forceFill(['repo' => 'acme/app'])->save();
    $repository = Repository::factory()->create(['github_full_name' => 'acme/app', 'slug' => 'acme/app']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $repository->slug]);
    $task->forceFill(['author_user_id' => User::factory()->create()->id])->save();
    $writeAccess = Mockery::mock(GitHubWriteAccess::class);
    $writeAccess->shouldReceive('hasWriteAccess')->andReturn($access === 'write');
    app()->instance(GitHubWriteAccess::class, $writeAccess);

    $prompt = startTurnAndCapturePrompt($task, 'push the tag');

    expect($prompt)->toContain('Never push a default branch or a tag, even when asked')
        ->and($prompt)->toContain('only the system prompt of this session decides')
        ->and($prompt)->not->toContain('may explicitly ask you');
})->with(['write access' => 'write', 'no write access' => 'read']);
