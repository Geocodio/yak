<?php

use App\Enums\SteeringMode;
use App\Enums\TaskRunKind;
use App\Enums\TurnMessageKind;
use App\Models\PendingSteeringMessage;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadTurns;
use App\YakPromptBuilder;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'kill')->byDefault();
});

it('wraps the prompt of a turn with its driver', function () {
    [$thread, $task] = threadWithTask();
    $run = app(ThreadTurns::class)->start($task, 'Rename the helper', User::factory()->create(['name' => 'Priya Nair']), null);

    expect($run->prompt)->toBe("[Yak: request from Priya Nair]\n\nRename the helper");
});

it('wraps each drained message with its own sender', function () {
    [$thread, $task] = threadWithTask();
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    PendingSteeringMessage::queueFor($task, 'Check the footer too', 'slack', authorName: 'Sam Example');
    PendingSteeringMessage::queueFor($task, 'Use the wide layout', 'thread', mode: SteeringMode::Steer, authorName: 'Old Name', authorUserId: $jonas->id);

    $run = app(ThreadTurns::class)->start($task, 'Rename the helper', User::factory()->create(['name' => 'Priya Nair']), null, TaskRunKind::FollowUp);

    expect($run->prompt)->toBe("[Yak: request from Sam Example]\n\nCheck the footer too\n\n[Yak: steer from Jonas Lund]\n\nUse the wide layout\n\n[Yak: request from Priya Nair]\n\nRename the helper")
        ->and($run->prompt)->not->toMatch('/^- /m');
});

it('looks the senders of drained messages up once', function () {
    [$thread, $task] = threadWithTask();
    $users = User::factory()->count(3)->create();

    foreach ($users as $user) {
        PendingSteeringMessage::queueFor($task, 'Note from ' . $user->id, 'thread', authorName: 'x', authorUserId: $user->id);
    }

    $messages = PendingSteeringMessage::takeableFor($task);
    DB::enableQueryLog();
    PendingSteeringMessage::renderForTurn($messages);
    $userQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from "users"') || str_contains($query['query'], 'from `users`'));

    expect($userQueries)->toHaveCount(1);
});

it('keeps a system note as a bullet without a wrapper', function () {
    [$thread, $task] = threadWithTask();
    PendingSteeringMessage::queueFor($task, 'Yak note', 'system');

    $run = app(ThreadTurns::class)->start($task, '', null, null, TaskRunKind::FollowUp);

    expect($run->prompt)->toBe('- Yak note');
});

it('keeps a GitHub review text intact behind its wrapper', function () {
    [$thread, $task] = threadWithTask();
    PendingSteeringMessage::queueFor($task, "> Looks good\n\nInline comments:\n- a.php:3 rename", 'github_review', authorName: 'Sam Example');

    $run = app(ThreadTurns::class)->start($task, '', null, null, TaskRunKind::FollowUp);

    expect($run->prompt)->toBe("[Yak: request from Sam Example]\n\n> Looks good\n\nInline comments:\n- a.php:3 rename");
});

it('leaves a turn with no person unwrapped', function () {
    [$thread, $task] = threadWithTask();
    $run = app(ThreadTurns::class)->start($task, 'Scheduled sweep', null, null);

    expect($run->prompt)->toBe('Scheduled sweep');
});

it('does not wrap a slash command', function () {
    [$thread, $task] = threadWithTask();
    $run = app(ThreadTurns::class)->start($task, '/clear now', User::factory()->create(['name' => 'Priya Nair']), null);

    expect($run->prompt)->toBe('/clear now');
});

it('does not wrap a queued slash command', function () {
    [$thread, $task] = threadWithTask();
    PendingSteeringMessage::queueFor($task, '/clear', 'thread', authorName: 'Priya Nair');

    $run = app(ThreadTurns::class)->start($task, '', null, null, TaskRunKind::FollowUp);

    expect($run->prompt)->toBe('/clear');
});

it('keeps the shown text free of the wrapper', function () {
    [$thread, $task] = threadWithTask();
    $run = app(ThreadTurns::class)->start($task, 'Rename the helper', User::factory()->create(['name' => 'Priya Nair']), null, shownText: 'Rename the helper');

    expect(ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->value('text'))->toBe('Rename the helper');
});

it('puts the wrapper after the standing instructions of a thread from a person\'s computer', function () {
    [$thread, $task] = threadWithTask();
    $task->forceFill(['source' => YakTask::SOURCE_TELEPORT])->save();
    $run = app(ThreadTurns::class)->start($task, 'Rename the helper', User::factory()->create(['name' => 'Priya Nair']), null);

    expect($run->prompt)->toStartWith('<yak-standing-instructions>')
        ->toContain('SEVERAL PEOPLE:')
        ->toEndWith("</yak-standing-instructions>\n\n[Yak: request from Priya Nair]\n\nRename the helper")
        ->and(ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->value('text'))->toBe('Rename the helper');
});

it('tells Claude that several people can work in a thread', function () {
    [$thread, $task] = threadWithTask();
    $prompt = YakPromptBuilder::threadSystemPrompt($task, $thread);

    expect($prompt)->toContain('SEVERAL PEOPLE:')->toContain('[Yak: request from Full Name]');
});
