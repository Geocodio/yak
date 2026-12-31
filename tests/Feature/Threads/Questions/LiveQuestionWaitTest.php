<?php

use App\Enums\QueuePauseReason;
use App\Enums\TaskStatus;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Http\Resources\ThreadQuestionData;
use App\Jobs\RunYakJob;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\NeedsYouCount;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\RunawayGuard;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadEventWindow;
use App\Services\Threads\ThreadLiveQuestions;
use App\Services\Threads\ThreadRequestStatus;
use App\Services\Threads\ThreadTurns;
use App\Services\Walkthroughs\WalkthroughTurn;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\InMemoryThreadEventWindow;

require_once __DIR__ . '/../../../Support/LiveQuestionHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/QuestionHelpers.php';

beforeEach(function () {
    Queue::fake();
    Event::fake([ThreadEventBroadcast::class]);
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    app()->forgetInstance(ThreadEventPublisher::class);
});

it('tells Claude to stop after 30 minutes, keeps the question open and declines another one until the next turn', function () {
    [$thread, $run, $task, $user] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);

    $this->travel(29)->minutes();
    app(ThreadDriver::class)->tick();

    expect(questionRunnerCommands($thread, 'decline_question'))->toBe([]);

    $this->travel(2)->minutes();
    app(ThreadDriver::class)->tick();
    $task->refresh();

    expect(questionRunnerCommands($thread, 'decline_question')[0]['message'])->toBe(ThreadLiveQuestions::TIMEOUT_MESSAGE)
        ->and($task->liveClarificationRound())->toBeNull()
        ->and($task->clarificationRounds()[0]['answers'])->toBeNull()
        ->and(ThreadLiveQuestions::isParkPending($task))->toBeTrue()
        ->and(ThreadQuestionData::for($thread))->not->toBeNull()
        ->and(NeedsYouCount::for($user))->toBe(1)
        ->and(ThreadRequestStatus::for($thread)['key'])->toBe('needs_you');

    $this->travel(220)->minutes();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Running)
        ->and(ThreadLiveQuestions::waitedSeconds($run, now()))->toBe(31 * 60);

    questionLineFor($thread, [colourQuestion()], 2, 'rq-2');

    expect(array_column(questionRunnerCommands($thread, 'decline_question'), 'id'))->toBe(['rq-1', 'rq-2'])
        ->and($task->refresh()->clarificationRoundCount())->toBe(1)
        ->and(ThreadLiveQuestions::isOpen($task))->toBeTrue();

    $run->update(['started_at' => now()->addSecond()]);
    $this->travel(2)->seconds();
    questionLineFor($thread, [colourQuestion()], 3, 'rq-3');

    expect($task->refresh()->liveClarificationRound()['runner_question_id'])->toBe('rq-3');
});

it('pauses the step and wall-clock guards while a question is open', function () {
    config(['yak.threads.question_wait_minutes' => 10_000]);
    [$thread, $run, $task, $user] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);

    $this->travel(241)->minutes();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Running);

    app(ClarificationAnswerSubmitter::class)->submit($task->refresh(), ['q1' => ['choices' => ['Desktop'], 'other' => null]], null, $user->name, 'dashboard', $user);
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Running)
        ->and(ThreadLiveQuestions::waitedSeconds($run, now()))->toBe(241 * 60);

    $this->travel(241)->minutes();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::StoppedByGuard);
});

it('still enforces the step limit while a question is open', function () {
    config(['yak.max_turns' => 300]);
    [$thread, $run] = threadWithRunningTurn();
    $run->update(['driver_user_id' => null, 'source' => 'sentry']);
    questionLineFor($thread, [widthQuestion()]);

    expect((new RunawayGuard)->check($run->refresh(), CarbonImmutable::now(), 299))->toBeNull()
        ->and((new RunawayGuard)->check($run, CarbonImmutable::now(), 300))->toBe(RunawayGuard::ASSISTANT_TURNS);
});

it('keeps the question open when its turn fails or the runner goes away', function (string $how) {
    [$thread, , $task] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);

    if ($how === 'runner exit with a newer task') {
        YakTask::factory()->create(['thread_id' => $thread->id, 'parent_task_id' => $task->id, 'status' => TaskStatus::Pending]);
    }

    $streams = app(BrokerStreams::class);
    $push = fn (array $line, bool $fromBroker = false) => $streams->pushOut('threads:' . $thread->id, 1, 2, $line, fromBroker: $fromBroker);

    if ($how === 'runner closed') {
        app(ThreadDriver::class)->handle($push(['type' => 'runner', 'event' => 'question_closed', 'id' => 'rq-1', 'reason' => 'aborted']));
    } elseif (str_starts_with($how, 'runner exit')) {
        app()->instance(ThreadCommands::class, Mockery::mock(ThreadCommands::class)->shouldIgnoreMissing());
        app(ThreadDriver::class)->handle($push(['type' => 'broker', 'event' => 'runner_exited', 'generation' => 1, 'exit_code' => 1], true));
    } else {
        app(ThreadDriver::class)->failTurnOf($push(['type' => 'runner', 'event' => 'error']));
    }

    expect($task->refresh()->liveClarificationRound())->toBeNull()
        ->and(ThreadLiveQuestions::isOpen($task))->toBeTrue();

    if ($how !== 'runner exit with a newer task') {
        expect(ThreadQuestionData::for($thread))->not->toBeNull();
    }
})->with(['runner closed', 'runner exit', 'turn failed', 'runner exit with a newer task']);

it('resumes a parked task with an answer given after the timeout, before or after its turn ends', function (bool $answersFirst) {
    [$thread, , $task, $user] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);
    $this->travel(31)->minutes();
    app(ThreadDriver::class)->tick();

    if ($answersFirst) {
        typeInComposer($thread, $user, 'laptop');
        $task->refresh();

        expect(ThreadQuestionData::for($thread))->toBeNull()
            ->and($task->clarificationAnswersAwaitingResume()['answers']['q1']['choices'])->toBe(['Laptop']);
        Queue::assertNotPushed(RunYakJob::class);
    }

    expect(finishTurnOfQuestion($task->refresh()))->toBeTrue();
    $task->refresh();

    if (! $answersFirst) {
        expect($task->status)->toBe(TaskStatus::AwaitingClarification)
            ->and(ThreadLiveQuestions::isParkPending($task))->toBeFalse();
        app(ClarificationAnswerSubmitter::class)->submit($task, ['q1' => ['choices' => ['Laptop'], 'other' => null]], null, $user->name, 'dashboard', $user);

        expect($task->refresh()->clarificationRounds()[0]['answers']['q1']['choices'])->toBe(['Laptop']);
    }

    expect($task->refresh()->status)->toBe(TaskStatus::Pending)
        ->and(ThreadLiveQuestions::hasParkMark($task))->toBeFalse()
        ->and(questionRunnerCommands($thread, 'answer_question'))->toBe([]);
    Queue::assertPushed(RunYakJob::class);
})->with(['answer then end' => true, 'end then answer' => false]);

it('queues the answer given after the timeout, with its card, when the turn does not complete', function () {
    [$thread, $run, $task, $user] = threadWithRunningTurn();
    questionLineFor($thread, [widthQuestion()]);
    $this->travel(31)->minutes();
    app(ThreadDriver::class)->tick();
    typeInComposer($thread, $user, 'laptop');

    app(ThreadLiveQuestions::class)->settleAtTurnEnd($run, TurnState::Failed);

    $queued = PendingSteeringMessage::query()->sole();

    expect($queued->text)->toContain('Laptop')
        ->and($queued->answered_questions['questions'][0]['options'][1])->toBe(['label' => 'Laptop', 'description' => null, 'chosen' => true])
        ->and($task->refresh()->clarificationAnswersAwaitingResume())->toBeNull();
});

it('sends an answer as a thread message when the finished turn of a done task cannot resume it', function () {
    [$thread, $run, $task, $user] = threadWithRunningTurn();
    $task->update(['status' => TaskStatus::Success]);
    questionLineFor($thread, [widthQuestion()]);
    $this->travel(31)->minutes();
    app(ThreadDriver::class)->tick();
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    $thread->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
    app(ThreadLiveQuestions::class)->settleAtTurnEnd($run->refresh(), TurnState::Completed);
    expectQueuedRunnerStart($thread);

    app(ClarificationAnswerSubmitter::class)->submit($task->refresh(), ['q1' => ['choices' => ['Laptop'], 'other' => null]], null, $user->name, 'dashboard', $user);

    $message = PendingSteeringMessage::query()->sole();
    $task->refresh();

    expect($message->text)->toContain('Laptop')
        ->and($message->author_name)->toBe('Test person')
        ->and($message->author_user_id)->toBe($user->id)
        ->and($message->answered_questions)->not->toBeNull()
        ->and($task->clarificationAnswersAwaitingResume())->toBeNull()
        ->and(ThreadLiveQuestions::isOpen($task))->toBeFalse()
        ->and($task->status)->toBe(TaskStatus::Success);
});

it('queues an answer given while the turn of a done task still ends, so the next turn carries it', function (bool $inWords) {
    [$thread, $run, $task, $user] = threadWithRunningTurn();
    $task->update(['status' => TaskStatus::Success]);
    questionLineFor($thread, $inWords ? [widthQuestion(), colourQuestion()] : [widthQuestion()]);
    $this->travel(31)->minutes();
    app(ThreadDriver::class)->tick();

    $inWords
        ? typeInComposer($thread, $user, 'Whatever fits the sidebar')
        : app(ClarificationAnswerSubmitter::class)->submit($task->refresh(), ['q1' => ['choices' => ['Laptop'], 'other' => null]], null, $user->name, 'dashboard', $user);

    $message = PendingSteeringMessage::query()->sole();

    expect($task->refresh()->clarificationAnswersAwaitingResume())->toBeNull()
        ->and(ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', 'steer')->exists())->toBeFalse();

    if ($inWords) {
        expect($message->text)->toBe('Whatever fits the sidebar')
            ->and($message->answered_questions)->toBeNull();
    } else {
        expect($message->text)->toContain('Laptop');
    }
})->with(['picked option' => false, 'reply in words' => true]);

it('starts a plain turn with the late answer, not an older request, while the queue is paused', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn');
    [$thread, $run, $task, $user] = threadWithRunningTurn();
    $teammate = User::factory()->create(['name' => 'Jonas Lund']);
    $older = app(ThreadTurns::class)->steer($thread, 'Rename the helper', $teammate, null, null, 'thread', null, true);
    questionLineFor($thread, [widthQuestion()]);
    endTurnLongAfterQuestion($thread, $run, QueuePauseReason::Failed);

    expect(ThreadQuestionData::for($thread))->not->toBeNull();

    app(ClarificationAnswerSubmitter::class)->submit($task->refresh(), ['q1' => ['choices' => ['Laptop'], 'other' => null]], null, $user->name, 'dashboard', $user);

    $started = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();

    expect($started->id)->not->toBe($run->id)
        ->and($started->prompt)->toContain('Laptop')->not->toContain('Rename the helper')
        ->and($started->driver_user_id)->toBe($user->id)
        ->and(app(WalkthroughTurn::class)->isRecordingTurn($started))->toBeFalse()
        ->and(promptIntentOf($started))->toBeNull()
        ->and(ThreadLiveQuestions::isOpen($task->refresh()))->toBeFalse()
        ->and($task->status)->toBe(TaskStatus::Running)
        ->and(PendingSteeringMessage::query()->whereKey($older->id)->exists())->toBeTrue();
});

it('carries a recording on, without its pull request step, when the person answers its question late', function () {
    [$thread, $started, $asking] = answerRecordingQuestionLate(cancel: false);

    expect($started->id)->not->toBe($asking->id)
        ->and($started->prompt)->toContain('Laptop')
        ->and(promptIntentOf($started))->toBe('record_walkthrough')
        ->and(app(WalkthroughTurn::class)->isRecordingTurn($started))->toBeTrue()
        ->and(app(WalkthroughTurn::class)->isRecording($started))->toBeFalse()
        ->and(collect(app(SandboxManager::class)->calls)->where('operation', 'pushRecorder')->where('threadId', $thread->id))->not->toBeEmpty();

    $thread->update(['steps' => [['title' => 'Film the walkthrough', 'state' => 'active']]]);
    $started->forceFill(['turn_state' => TurnState::Completed, 'last_result_event' => ['is_error' => false, 'result' => "Still broken.\n\nVisual capture: failed — the note is missing"]])->save();
    $thread->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();

    app(WalkthroughTurn::class)->afterTurn($thread->refresh(), $started->refresh());

    expect(WalkthroughTurn::hasFailedChecks($started->refresh()))->toBeTrue()
        ->and($thread->refresh()->steps)->toBeNull();
});

it('carries no recording on when its question is cancelled late', function () {
    [, $started, $asking] = answerRecordingQuestionLate(cancel: true);

    expect($started->id)->not->toBe($asking->id)
        ->and(app(WalkthroughTurn::class)->isRecordingTurn($started))->toBeFalse()
        ->and(promptIntentOf($started))->toBeNull();
});

function expectQueuedRunnerStart(Thread $thread): void
{
    $runner = Mockery::mock(QueuedMessageRunner::class);
    $runner->shouldReceive('startNext')->once()->withArgs(fn (Thread $started, bool $ignoresPause, ?int $requestId): bool => $started->is($thread) && $ignoresPause && $requestId === PendingSteeringMessage::query()->value('id'));
    app()->instance(QueuedMessageRunner::class, $runner);
}

function endTurnLongAfterQuestion(Thread $thread, TaskRun $run, ?QueuePauseReason $pause = null): void
{
    test()->travel(2)->days();
    app(ThreadDriver::class)->tick();
    $run->forceFill(['turn_state' => TurnState::Failed, 'finished_at' => now()])->save();
    $thread->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null, 'queue_paused_reason' => $pause])->save();
    app(ThreadLiveQuestions::class)->settleAtTurnEnd($run->refresh(), TurnState::Failed);
}

function promptIntentOf(TaskRun $run): ?string
{
    return ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->value('intent');
}

/**
 * A recording asks a question, nobody answers, the turn ends and the person answers or cancels later.
 *
 * @return array{0: Thread, 1: TaskRun, 2: TaskRun} the thread, the newest turn and the turn that asked
 */
function answerRecordingQuestionLate(bool $cancel): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn');
    [$thread, $run, $task, $user] = threadWithRunningTurn();
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Sent, 'intent' => 'record_walkthrough_and_open_pr']);
    questionLineFor($thread, [widthQuestion()]);
    endTurnLongAfterQuestion($thread, $run);

    $cancel
        ? app(ClarificationAnswerSubmitter::class)->cancel($task->refresh(), $user->name, 'dashboard', $user)
        : app(ClarificationAnswerSubmitter::class)->submit($task->refresh(), ['q1' => ['choices' => ['Laptop'], 'other' => null]], null, $user->name, 'dashboard', $user);

    return [$thread, TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first(), $run];
}
