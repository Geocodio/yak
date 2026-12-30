<?php

use App\DataTransferObjects\SandboxWake;
use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\TurnSpeaker;
use App\Enums\MessageDelivery;
use App\Enums\RunnerState;
use App\Enums\StepHoldAnswer;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Http\Resources\ActionRunData;
use App\Http\Resources\ThreadSendRunData;
use App\Jobs\Threads\PrepareThreadTurnJob;
use App\Jobs\Threads\ResumeWaitingTurnJob;
use App\Models\ActionRun;
use App\Models\PendingSteeringMessage;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\PushHold;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\SteeringDelivery;
use App\Services\Threads\ThreadBlockClearer;
use App\Services\Threads\ThreadLiveQuestions;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../../Support/LiveQuestionHelpers.php';

beforeEach(function () {
    Queue::fake();
    $this->fakes = fakeTurnCollaborators();
});

function turnRewriteSend(Thread $thread, User $user, string $text): void
{
    app(ThreadMessageSender::class)->send($thread->refresh(), $user, new ThreadMessageInput($text, null, null, (string) Str::uuid(), MessageDelivery::Steer, null));
}

/** A turn that was sent from the thread page and waits for its job. */
function turnRewriteQueuedTurn(): array
{
    [$thread, $task] = threadWithTask();
    $run = app(ThreadTurns::class)->start($task, 'Cover the retry path', null, null, queuesAdvance: true);

    return [$thread, $run, Queue::pushed(PrepareThreadTurnJob::class)->sole(), ActionRun::query()->sole()];
}

it('records the message in the request and leaves the sandbox work to a job', function () {
    Http::preventStrayRequests();
    Process::preventStrayProcesses();
    $this->fakes['sandbox']->shouldNotReceive('ensureAwake');
    $this->fakes['commands']->shouldNotReceive('startRunner', 'turn');
    [$thread] = threadWithTask();

    $this->actingAs(User::factory()->create())
        ->postJson(route('threads.messages.store', $thread), ['message' => 'Cover the retry path', 'send_key' => (string) Str::uuid()])
        ->assertOk()->assertJson(['status' => 'sent']);

    $run = TaskRun::query()->where('thread_id', $thread->id)->sole();
    $actionRun = ActionRun::query()->sole();

    expect($run->turn_state)->toBe(TurnState::Pending)
        ->and($actionRun->status)->toBe('pending')
        ->and($actionRun->kind)->toBe(PrepareThreadTurnJob::kindFor($run->id));
    Queue::assertPushed(PrepareThreadTurnJob::class, fn (PrepareThreadTurnJob $job): bool => $job->taskRunId === $run->id && $job->actionRunId === $actionRun->id);
    Http::assertNothingSent();
});

it('wakes the sandbox and sends the turn in the job, reporting each step', function () {
    $this->fakes['commands']->shouldReceive('startRunner', 'setModel');
    $this->fakes['commands']->shouldReceive('turn')->once();
    [, $run, $job, $actionRun] = turnRewriteQueuedTurn();
    $steps = [];
    ActionRun::updated(function (ActionRun $updated) use (&$steps): void {
        $steps[] = $updated->message;
    });

    $job->handle(app(ThreadTurns::class));

    expect(array_values(array_unique(array_filter($steps))))->toBe([ThreadTurns::STEP_SANDBOX, ThreadTurns::STEP_TURN])
        ->and($run->refresh()->turn_state)->toBe(TurnState::Running)
        ->and($actionRun->refresh()->status)->toBe('done')
        ->and($actionRun->result)->toBe(['turnState' => 'running']);
});

it('says which step failed without the exception text and leaves the turn to be tried again', function (string $failing, string $message) {
    Exceptions::fake();
    $secret = new RuntimeException('Incus at 10.0.3.7 refused ghs_secrettoken123');
    $failing === 'sandbox'
        ? $this->fakes['sandbox']->shouldReceive('ensureAwake')->andThrow($secret)
        : $this->fakes['commands']->shouldReceive('startRunner')->andThrow($secret);
    $this->fakes['concurrency']->shouldReceive('release');
    [, $run, $job, $actionRun] = turnRewriteQueuedTurn();

    $job->handle(app(ThreadTurns::class));

    expect($actionRun->refresh())->status->toBe('failed')->message->toBe($message)
        ->and(json_encode([$actionRun->message, $actionRun->result]))->not->toContain('ghs_secrettoken123')
        ->and(json_encode([$actionRun->message, $actionRun->result]))->not->toContain('10.0.3.7')
        ->and($run->refresh()->turn_state)->toBe(TurnState::Pending);
})->with([
    'waking' => ['sandbox', 'Yak could not wake the sandbox for this thread.'],
    'after the wake' => ['runner', 'Yak could not start the turn.'],
]);

it('puts the turn back to waiting when the runner refuses the turn command', function () {
    $this->fakes['commands']->shouldReceive('startRunner', 'setModel');
    $this->fakes['commands']->shouldReceive('turn')->andThrow(new RuntimeException('No runner'));
    [, $run] = turnRewriteQueuedTurn();

    expect(fn () => app(ThreadTurns::class)->prepare($run))->toThrow(RuntimeException::class)
        ->and($run->refresh()->turn_state)->toBe(TurnState::Pending);
});

it('sends nothing for a turn that a person stopped while its sandbox woke', function () {
    [, $run] = turnRewriteQueuedTurn();
    $this->fakes['sandbox']->shouldReceive('ensureAwake')->andReturnUsing(function () use ($run) {
        TaskRun::query()->whereKey($run->id)->update(['turn_state' => TurnState::Interrupted]);

        return SandboxWake::ready();
    });
    $this->fakes['commands']->shouldReceive('startRunner', 'setModel');
    $this->fakes['commands']->shouldNotReceive('turn');

    app(ThreadTurns::class)->prepare($run);

    expect($run->refresh()->turn_state)->toBe(TurnState::Interrupted);
});

it('leaves a turn alone while another worker moves it on', function () {
    $this->fakes['sandbox']->shouldNotReceive('ensureAwake');
    [, $run] = turnRewriteQueuedTurn();
    Cache::lock("thread-turns:advance:{$run->id}", 60)->get();

    app(ThreadTurns::class)->prepare($run);

    expect($run->refresh()->turn_state)->toBe(TurnState::Pending);
});

it('records what a turn waits for when it cannot start', function (bool $slotFree, ?SandboxWake $wake, TurnState $state, ThreadBlockReason $reason) {
    $this->fakes = fakeTurnCollaborators($slotFree, $wake);
    $this->fakes['commands']->shouldNotReceive('startRunner', 'turn');
    [$thread, $task] = threadWithTask();

    $run = app(ThreadTurns::class)->start($task, 'go', null, null);

    expect($run->turn_state)->toBe($state)
        ->and($thread->refresh()->blocked_reason)->toBe($reason);
})->with([
    'no account slot' => [false, null, TurnState::WaitingForAccount, ThreadBlockReason::WaitingForAccount],
    'no sandbox place' => [true, SandboxWake::waitingForSlot(), TurnState::WaitingForSandbox, ThreadBlockReason::WaitingForSandbox],
    'restoring' => [true, SandboxWake::restoring(), TurnState::WaitingForSandbox, ThreadBlockReason::WaitingForSandbox],
]);

it('leaves a turn pending and frees its slot after a failed restore', function () {
    [$thread, $task] = threadWithTask();
    $thread->forceFill(['blocked_reason' => ThreadBlockReason::RestoreFailed])->save();
    $this->fakes['concurrency']->shouldReceive('acquire')->andReturnUsing(function ($account, TaskRun $run) {
        $run->forceFill(['account_slot_held_at' => now()])->save();

        return true;
    });
    $this->fakes['concurrency']->shouldReceive('releaseRun')->once();
    $this->fakes['commands']->shouldNotReceive('turn');

    $run = app(ThreadTurns::class)->start($task, 'go', null, null);

    expect($run->turn_state)->toBe(TurnState::Pending)
        ->and($thread->refresh()->blocked_reason)->toBe(ThreadBlockReason::RestoreFailed);
});

it('does not prepare a turn of a closed thread', function () {
    [$thread, $run] = turnRewriteQueuedTurn();
    $thread->forceFill(['status' => ThreadStatus::Closed])->save();
    $this->fakes['sandbox']->shouldNotReceive('ensureAwake');

    app(ThreadTurns::class)->prepare($run);

    expect($run->refresh()->turn_state)->toBe(TurnState::Pending);
});

it('queues another try for waiting turns, and for a pending one only after ten seconds on an unblocked open thread', function () {
    $waiting = fn (TurnState $state, array $thread = [], int $age = 10): int => TaskRun::factory()->create(['thread_id' => Thread::factory()->create($thread)->id, 'turn_state' => $state, 'started_at' => now()->subSeconds($age)])->id;
    $account = $waiting(TurnState::WaitingForAccount, age: 0);
    $pending = $waiting(TurnState::Pending);
    $waiting(TurnState::Pending, age: 9);
    $waiting(TurnState::Pending, ['blocked_reason' => ThreadBlockReason::UsageLimit]);
    $waiting(TurnState::WaitingForSandbox, ['status' => ThreadStatus::Closed]);
    $waiting(TurnState::Running);

    app(ThreadTurns::class)->resumeWaiting();

    expect(Queue::pushed(ResumeWaitingTurnJob::class)->map->taskRunId->all())->toBe([$account, $pending]);
});

it('fails a waiting turn after its fifth failed try and not before', function () {
    Exceptions::fake();
    $this->fakes['sandbox']->shouldReceive('ensureAwake')->andThrow(new RuntimeException('down'));
    $this->fakes['concurrency']->shouldReceive('release', 'releaseRun');
    [$thread, $run] = turnRewriteQueuedTurn();
    $this->travel(10)->seconds();

    foreach (range(1, 4) as $attempt) {
        app(ThreadTurns::class)->resume($run->id);
    }

    expect($run->refresh()->turn_state)->toBe(TurnState::Pending);

    app(ThreadTurns::class)->resume($run->id);

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($thread->refresh()->lock_turn_id)->toBeNull();
});

it('hands a message sent while the turn was prepared to that turn once, even with the cache lost', function () {
    $this->fakes['commands']->shouldReceive('startRunner')->andReturnUsing(fn (Thread $started) => $started->forceFill(['runner_state' => RunnerState::Idle]));
    $this->fakes['commands']->shouldReceive('turn', 'setModel');
    [$thread] = threadWithTask();
    $user = User::factory()->create();
    turnRewriteSend($thread, $user, 'Cover the retry path');
    turnRewriteSend($thread, $user, 'And add a test for it');
    turnRewriteSend($thread, $user, 'Then update the changelog');

    expect(Queue::pushed(PrepareThreadTurnJob::class))->toHaveCount(1)
        ->and(PendingSteeringMessage::query()->pluck('mode')->map->value->all())->toBe(['queue', 'queue']);

    Cache::flush();
    $steered = [];
    $this->fakes['commands']->shouldReceive('steer')->andReturnUsing(function ($thread, $uuid, $text) use (&$steered): void {
        $steered[] = $text;
    });
    Queue::pushed(PrepareThreadTurnJob::class)->sole()->handle(app(ThreadTurns::class));
    app(ThreadTurns::class)->prepare(TaskRun::query()->sole());

    expect($steered)->toHaveCount(2)
        ->and($steered[0])->toContain('And add a test for it')
        ->and($steered[1])->toContain('Then update the changelog')
        ->and(ThreadTurnMessage::query()->where('kind', TurnMessageKind::Steer)->count())->toBe(2);
});

it('retries a failed preparation with a new job, and takes the message back on edit', function () {
    $this->fakes['commands']->shouldReceive('interrupt');
    [$thread] = threadWithTask();
    $user = User::factory()->create();
    turnRewriteSend($thread, $user, 'Cover the retry path');
    ActionRun::query()->sole()->fail('Yak could not wake the sandbox for this thread.');

    $this->actingAs($user)->postJson(route('threads.messages.retry', $thread))->assertOk();

    expect(ActionRun::query()->count())->toBe(2);
    Queue::assertPushed(PrepareThreadTurnJob::class, 2);

    $this->postJson(route('threads.messages.discard', $thread))->assertOk()->assertJson(['text' => 'Cover the retry path']);

    expect(TaskRun::query()->sole()->turn_state)->toBe(TurnState::Interrupted);
    $this->postJson(route('threads.messages.retry', $thread))->assertStatus(422);
});

it('keeps the send pending while its job waits on a slow sandbox, and fails it once the job timeout passes', function () {
    [, , , $actionRun] = turnRewriteQueuedTurn();

    $this->travel(5)->minutes();

    expect(ActionRunData::for($actionRun->refresh())['status'])->toBe('pending');

    $this->travel(11)->minutes();

    expect(ActionRunData::for($actionRun->refresh())['status'])->toBe('failed');
});

it('reports the message sent after a stopped one with its own run', function () {
    $this->fakes['commands']->shouldReceive('interrupt');
    [$thread] = threadWithTask();
    $user = User::factory()->create();
    turnRewriteSend($thread, $user, 'First try');
    app(ThreadTurns::class)->stop($thread->refresh(), $user);
    $thread->refresh()->forceFill(['queue_paused_at' => null, 'queue_paused_reason' => null])->save();
    turnRewriteSend($thread, $user, 'Second try');

    [$stopped, $current] = TaskRun::query()->where('thread_id', $thread->id)->orderBy('id')->get()->all();
    [$stoppedRun, $currentRun] = ActionRun::query()->orderBy('id')->get()->all();

    expect($stoppedRun->kind)->toBe(PrepareThreadTurnJob::kindFor($stopped->id))
        ->and($currentRun->kind)->toBe(PrepareThreadTurnJob::kindFor($current->id));

    $stoppedRun->succeed();

    expect(ThreadSendRunData::for($thread->fresh())['id'])->toBe($currentRun->id);
});

it('sends the message of a usage-limited thread once when the limit resets', function () {
    $sent = [];
    $this->fakes['commands']->shouldReceive('startRunner', 'setModel');
    $this->fakes['commands']->shouldReceive('turn')->andReturnUsing(function ($thread, $uuid, $text) use (&$sent): void {
        $sent[] = $text;
    });
    [$thread, , $account] = threadWithTask();
    $thread->forceFill(['blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()])->save();
    $account->forceFill(['usage_limit_resets_at' => now()->addHour()])->save();
    turnRewriteSend($thread, User::factory()->create(), 'Use the staging bucket');

    expect($sent)->toBeEmpty()
        ->and(TaskRun::query()->sole()->turn_state)->toBe(TurnState::Pending);

    $this->travel(2)->hours();
    app(ThreadBlockClearer::class)->clearResolved();

    foreach ([1, 2] as $sweep) {
        app(ThreadTurns::class)->resume(TaskRun::query()->sole()->id);
    }

    expect($sent)->toHaveCount(1)
        ->and($sent[0])->toContain('Use the staging bucket');
});

it('queues a second person behind the turn of a Slack sender, leaving the open question and the model alone', function () {
    $this->fakes['commands']->shouldReceive('startRunner', 'turn', 'steer', 'setModel', 'setEffort');
    $this->fakes['commands']->shouldNotReceive('answerQuestion');
    [$thread, $task] = threadWithTask();
    app(ThreadTurns::class)->start($task, 'Fix it', null, null, speaker: TurnSpeaker::outside('Jonas Lund', 'slack'));
    $thread->refresh()->forceFill(['runner_state' => RunnerState::Busy, 'runner_generation' => 1])->save();
    turnRewriteSend($thread, User::factory()->create(), 'Keep the old column');
    questionLineFor($thread, [widthQuestion()]);
    $sam = User::factory()->create();

    turnRewriteSend($thread, $sam, 'Desktop');

    expect(ThreadLiveQuestions::isOpen($task->refresh()))->toBeTrue()
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('author_user_id')->all())->toBe([$sam->id]);
});

it('takes a message back only while its turn waits', function (?TurnState $state) {
    [$thread, $task] = threadWithTask();
    $state !== null && TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => $state, 'finished_at' => null]);

    $this->actingAs(User::factory()->create())->postJson(route('threads.messages.discard', $thread))->assertUnprocessable();

    expect(TaskRun::query()->pluck('turn_state')->all())->toBe($state === null ? [] : [$state]);
})->with(['no turn' => null, 'a running turn' => TurnState::Running]);

it('holds a message back while the sandbox tokens still push for others, unless it answers a held step', function (string $source, bool $isFromPerson, bool $isAnswer, bool $waits, bool $starts, bool $isSent) {
    [$thread, $run] = runningTurnFor();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $sender = $isFromPerson ? User::factory()->create(['github_id' => 801]) : null;
    $message = PendingSteeringMessage::queueFor($task, 'Go on', $source, authorName: $sender?->name, authorUserId: $sender?->id);
    $message->forceFill(['uuid' => (string) Str::uuid()])->save();

    if ($isAnswer) {
        StepHold::factory()->create(['thread_id' => $thread->id, 'answer' => StepHoldAnswer::AllowOnce, 'reply_message_uuid' => $message->uuid, 'answerable_by' => HoldAnswerers::DRIVERS, 'answerer_ids' => [$sender->id]]);
    }
    $this->fakes['commands']->shouldReceive('steer')->times((int) $isSent);
    $this->mock(PushHold::class)->shouldReceive(['waitsForTokens' => $waits, 'startsWith' => $starts]);

    expect(app(SteeringDelivery::class)->deliver($thread, $message))->toBe($isSent);
})->with([
    'a text no person wrote here' => ['ci', false, false, true, false, false],
    'a message of a person' => ['thread', true, false, false, true, false],
    'a note of Yak itself' => ['system', false, false, false, true, true],
    'the answer to a held step' => ['thread', true, true, true, true, true],
]);
