<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\TaskStatus;
use App\Models\Artifact;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__ . '/RecapHelpers.php';

/**
 * Priya's first request is done. Her second request runs, and Jonas asked while it ran, so his request waits. With
 * `$isRunning` false Priya then stops her turn: the queue is paused and Jonas's request still waits, with no turn
 * running. Sam has not acted yet.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: User}
 */
function decisionWorld(bool $isRunning = true): array
{
    [$thread, $priya, $jonas] = recapWorld();
    $sam = User::factory()->create(['name' => 'Sam Example']);
    YakTask::query()->whereKey($thread->headTask()?->id)->update(['status' => TaskStatus::Success->value]);

    $send = fn (User $person, string $text) => app(ThreadMessageSender::class)->send($thread->refresh(), $person, new ThreadMessageInput($text, null, null, (string) Str::uuid(), MessageDelivery::Steer, null));
    $send($priya, 'Group the board by stage');
    $run = decisionRunningTurn($thread);
    $send($jonas, 'Group the board by owner');

    if (! $isRunning) {
        test()->actingAs($priya)->post(route('threads.stop', $thread))->assertRedirect();
    }

    expect($run->refresh()->thread_id)->toBe($thread->id);

    return [$thread->refresh(), $priya, $jonas, $sam];
}

/**
 * The only waiting request of the thread.
 */
function heldDecisionRequest(Thread $thread): PendingSteeringMessage
{
    return PendingSteeringMessage::queuedRequestsFor($thread)->firstOrFail();
}

/**
 * The turn that runs now.
 */
function decisionRunningTurn(Thread $thread): TaskRun
{
    return TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
}

/**
 * A person raises a decision on a waiting request, through the route the queue row posts to.
 */
function raiseByHand(Thread $thread, User $person, PendingSteeringMessage $request, string $reason = 'Both change how the board is grouped.')
{
    return test()->actingAs($person)->postJson(route('threads.decisions.store', $thread), ['request_id' => $request->id, 'reason' => $reason]);
}

/**
 * A person answers a decision, through the route the card posts to.
 */
function chooseDecision(Thread $thread, User $person, ThreadDecision $decision, string $choice)
{
    return test()->actingAs($person)->postJson(route('threads.decisions.choose', [$thread, $decision]), ['choice' => $choice]);
}

/**
 * Jonas's request is the only one that ran for anybody: Sam's request waits behind it, Jonas stopped his turn, and
 * nothing was ever completed. Nobody else has a request to weigh Sam's against.
 *
 * @return array{0: Thread, 1: User, 2: User}
 */
function decisionWorldWithoutCounterpart(): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'steer', 'interrupt')->byDefault();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0)->byDefault();
    [$thread, $task] = threadWithTask();
    YakTask::query()->whereKey($task->id)->update(['status' => TaskStatus::Success->value]);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $sam = User::factory()->create(['name' => 'Sam Example']);
    $thread->forceFill(['visibility' => 'team', 'created_by_user_id' => $jonas->id, 'owner_user_id' => $jonas->id])->save();
    app(ThreadTurns::class)->start($task, 'Group the board by owner', $jonas, 'sonnet');
    app(ThreadMessageSender::class)->send($thread->refresh(), $sam, new ThreadMessageInput('Group the board by stage', null, null, (string) Str::uuid(), MessageDelivery::Steer, null));
    test()->actingAs($jonas)->post(route('threads.stop', $thread))->assertRedirect();

    return [$thread->refresh(), $jonas, $sam];
}

/**
 * Priya's first request is done and Jonas's request runs now: the turn Claude can raise a decision on. Sam has not acted.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: User, 4: TaskRun}
 */
function decisionWorldRunningJonas(string $text = 'Group the board by owner'): array
{
    [$thread, $priya, $jonas] = recapWorld();
    $sam = User::factory()->create(['name' => 'Sam Example']);
    YakTask::query()->whereKey($thread->headTask()?->id)->update(['status' => TaskStatus::Success->value]);
    app(ThreadMessageSender::class)->send($thread->refresh(), $jonas, new ThreadMessageInput($text, null, null, (string) Str::uuid(), MessageDelivery::Steer, null));
    $run = startRecapTurn($thread, decisionRunningTurn($thread));

    return [$thread->refresh(), $priya, $jonas, $sam, $run];
}

/**
 * Claude calls `raise_decision` the way the runner does: a `yak.tool_call` line through the driver. Returns the text
 * the driver answered the call with.
 *
 * @param  array<string, mixed>  $input
 */
function raiseThroughClaude(Thread $thread, ?array $input = null): string
{
    $input ??= ['first_request' => 'Rename the Won column', 'second_request' => 'Group the board by owner', 'reason' => 'Both change the board.'];
    $answer = null;
    app(ThreadCommands::class)->shouldReceive('toolResult')->once()->andReturnUsing(function (Thread $thread, string $callId, bool $isError, string $content) use (&$answer): void {
        $answer = $content;
    });
    pushRecapLine($thread, ['type' => 'yak.tool_call', 'call_id' => (string) Str::uuid(), 'tool' => 'raise_decision', 'input' => $input]);

    return (string) $answer;
}

/**
 * The runs the thread has after `$run`.
 *
 * @return list<TaskRun>
 */
function runsAfter(Thread $thread, TaskRun $run): array
{
    return TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->orderBy('id')->get()->all();
}

/**
 * Priya's first request is done and wrote the shared file `board.html` (the deal board fixture); Jonas's request runs
 * now, which is the turn Claude can raise a decision on. Sam has not acted. The last element is Jonas's running turn.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: User, 4: Artifact, 5: TaskRun}
 */
function decisionWorldWithSharedFile(): array
{
    require_once __DIR__ . '/../Feature/Threads/Notes/NoteTestHelpers.php';

    Storage::fake('artifacts');
    [$thread, $priya, $jonas, $sam, $running] = decisionWorldRunningJonas();
    $first = TaskRun::query()->where('thread_id', $thread->id)->where('id', '<', $running->id)->latest('id')->firstOrFail();
    $file = collectSharedHtml($thread, (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html')), 'board.html', $first);

    return [$thread->refresh(), $priya, $jonas, $sam, $file, $running];
}

/**
 * Claude raised a decision on Jonas's request in a thread where Priya's finished request wrote `board.html`, and the
 * raising turn ended.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: User, 4: ThreadDecision, 5: TaskRun}
 */
function openSharedFileDecision(): array
{
    [$thread, $priya, $jonas, $sam, , $running] = decisionWorldWithSharedFile();
    raiseThroughClaude($thread);
    finishRecapTurn($thread, $running, 'Raised a decision.');

    return [$thread->refresh(), $priya, $jonas, $sam, ThreadDecision::query()->sole(), $running->refresh()];
}

/**
 * The two variants the build turn wrote, collected the way any shared file is.
 *
 * @return array<string, Artifact>
 */
function collectVariants(Thread $thread, TaskRun $build, array $names = ['board.variant-a.html', 'board.variant-b.html']): array
{
    $html = (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html'));

    return collectSharedFiles($thread, array_fill_keys($names, $html), $build);
}

/**
 * A person says which variant they prefer, through the route the Preview posts to. `null` takes it back.
 */
function preferVariant(Thread $thread, User $person, ThreadDecision $decision, ?string $variant)
{
    return test()->actingAs($person)->putJson(route('threads.decisions.prefer', [$thread, $decision]), ['variant' => $variant]);
}

/**
 * A person settles the variants, through the route the variants card posts to.
 */
function pickVariant(Thread $thread, User $person, ThreadDecision $decision, string $pick, ?string $text = null)
{
    return test()->actingAs($person)->postJson(route('threads.decisions.pick', [$thread, $decision]), array_filter(['pick' => $pick, 'text' => $text], fn (?string $value): bool => $value !== null));
}

/**
 * The team chose Build both and the build turn wrote both variant files.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: User, 4: ThreadDecision, 5: TaskRun}
 */
function decisionWithVariants(bool $bothFiles = true): array
{
    [$thread, $priya, $jonas, $sam, $decision, $raising] = openSharedFileDecision();
    chooseDecision($thread, $sam, $decision, 'both')->assertOk();
    $build = runsAfter($thread, $raising)[0];
    collectVariants($thread, $build, $bothFiles ? ['board.variant-a.html', 'board.variant-b.html'] : ['board.variant-a.html']);
    finishRecapTurn($thread, $build, 'Built both.');

    return [$thread->refresh(), $priya, $jonas, $sam, $decision->refresh(), $build->refresh()];
}

/**
 * Priya alone: her turn runs and a second request of hers waits behind it, queued with the composer's own call.
 *
 * @return array{0: Thread, 1: User, 2: PendingSteeringMessage}
 */
function soloWorldWithWaitingRequest(): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'steer', 'interrupt')->byDefault();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0)->byDefault();
    [$thread, $task] = threadWithTask();
    YakTask::query()->whereKey($task->id)->update(['status' => TaskStatus::Success->value]);
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $thread->forceFill(['visibility' => 'team', 'created_by_user_id' => $priya->id, 'owner_user_id' => $priya->id])->save();
    app(ThreadTurns::class)->start($task, 'Group the board by stage', $priya, 'sonnet');
    app(ThreadMessageSender::class)->send($thread->refresh(), $priya, new ThreadMessageInput('Also sort each stage by value', null, null, (string) Str::uuid(), MessageDelivery::AfterTurn, null));

    return [$thread->refresh(), $priya, PendingSteeringMessage::query()->latest('id')->firstOrFail()];
}
