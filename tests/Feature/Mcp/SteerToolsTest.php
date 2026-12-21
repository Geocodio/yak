<?php

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\DecisionState;
use App\Enums\PublicTextCheckKind;
use App\Enums\PublicTextCheckState;
use App\Enums\TaskStatus;
use App\Enums\ToolSource;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Http\Requests\Api\App\StoreThreadClarificationAnswersRequest;
use App\Jobs\Threads\CloseThreadJob;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\AnswerDecision;
use App\Mcp\Tools\AnswerQuestion;
use App\Mcp\Tools\ApprovePlan;
use App\Mcp\Tools\CloseThread;
use App\Mcp\Tools\InterruptThread;
use App\Mcp\Tools\RequestAccess;
use App\Mcp\Tools\SendMessage;
use App\Models\PendingSteeringMessage;
use App\Models\PublicTextCheck;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAccessRequest;
use App\Models\ThreadDecision;
use App\Models\ThreadDraft;
use App\Models\ThreadEvent;
use App\Models\ThreadPlan;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Stacks\PublicTextChecks;
use App\Services\Threads\Repos\ThreadGhIdentity;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnOrigin;
use App\Services\Threads\TurnRequester;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;

require_once __DIR__ . '/../../Support/LiveQuestionHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

function steer(string $tool, array $arguments, ?User $person, ?Thread $from = null, ToolSource $source = ToolSource::Thread): array
{
    $response = app($tool)->handle(new Request($arguments), new ToolCaller($person, $from, $source));

    return [$response->isError(), (string) $response->content()];
}

function actionVia(Thread $target): ?array
{
    return ThreadEvent::query()->where('thread_id', $target->id)->where('type', 'action')->latest('sequence')->first()?->payload['via'] ?? null;
}

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    $this->ana = User::factory()->create(['name' => 'Ana Example']);
    $this->target = Thread::factory()->create(['title' => 'Fix login bug', 'repo' => 'acme/widgets']);
    $this->caller = Thread::factory()->create(['title' => 'fix-login-bug']);
    // A second person has worked in the target, so its actions are recorded.
    app(ThreadParticipants::class)->record($this->target, User::factory()->create());
});

it('refuses every steering tool when no person is behind the turn, and when the person may not see the thread', function (string $tool, array $arguments) {
    $arguments['thread'] ??= null;
    $private = Thread::factory()->private(User::factory()->create())->create();

    [$noPersonError, $noPersonText] = steer($tool, [...$arguments, 'thread' => $this->target->public_id, 'to' => $this->target->public_id], null, $this->caller);
    [$hiddenError, $hiddenText] = steer($tool, [...$arguments, 'thread' => $private->public_id, 'to' => $private->public_id], $this->ana, $this->caller);

    expect($noPersonError)->toBeTrue()->and($noPersonText)->toContain('No person is behind this turn');

    if ($tool !== RequestAccess::class) {
        expect($hiddenError)->toBeTrue()->and($hiddenText)->toContain($tool === SendMessage::class ? 'in this stack' : 'There is no thread with that id that you may read');
    }
})->with([
    'answer_question' => [AnswerQuestion::class, ['answers' => ['q' => ['choices' => ['a']]]]],
    'approve_plan' => [ApprovePlan::class, []],
    'interrupt_thread' => [InterruptThread::class, []],
    'close_thread' => [CloseThread::class, []],
    'answer_decision' => [AnswerDecision::class, ['decision' => 1, 'choice' => 'first']],
    'request_access' => [RequestAccess::class, []],
    'send_message' => [SendMessage::class, ['text' => 'Hello']],
]);

it('answers a request for access the same way for an unknown thread', function () {
    $owner = User::factory()->create();
    $private = Thread::factory()->private($owner)->create();
    [$knownError, $known] = steer(RequestAccess::class, ['thread' => $private->public_id], $this->ana);
    [$unknownError, $unknown] = steer(RequestAccess::class, ['thread' => 'nonexistent'], $this->ana);

    expect($knownError)->toBeFalse()->and($known)->toBe($unknown)
        ->and(ThreadAccessRequest::query()->where('user_id', $this->ana->id)->where('thread_id', $private->id)->exists())->toBeTrue();
});

it('answers the questions a thread waits on and records the action', function () {
    YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);

    [$error, $text] = steer(AnswerQuestion::class, ['thread' => $this->target->public_id, 'answers' => ['scope' => ['choices' => ['Small']]], 'note' => 'Keep it short.'], $this->ana, $this->caller);

    $round = $this->target->headTask()->refresh()->clarification_rounds[0];
    expect($error)->toBeFalse()->and($text)->toBe('Sent to Yak.')
        ->and($round['answers'])->toHaveKey('scope')
        ->and(actionVia($this->target))->toBe(['source' => 'thread', 'threadId' => $this->caller->id]);
});

it('refuses answers that match no question, and questions already answered', function () {
    YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);

    [$error, $text] = steer(AnswerQuestion::class, ['thread' => $this->target->public_id, 'answers' => ['scope' => ['choices' => ['Huge']]]], $this->ana);
    expect($error)->toBeTrue()->and($text)->toContain('Pick one of the listed options.');

    steer(AnswerQuestion::class, ['thread' => $this->target->public_id, 'answers' => ['scope' => ['choices' => ['Small']]]], $this->ana);
    [$again, $againText] = steer(AnswerQuestion::class, ['thread' => $this->target->public_id, 'answers' => ['scope' => ['choices' => ['Small']]]], $this->ana);
    expect($again)->toBeTrue()->and($againText)->toBe(StoreThreadClarificationAnswersRequest::CLOSED_SENTENCE);
});

it('starts the plan once', function () {
    $plan = ThreadPlan::factory()->create(['thread_id' => $this->target->id]);

    [$error, $text] = steer(ApprovePlan::class, ['thread' => $this->target->public_id], $this->ana, null, ToolSource::Device);
    [$secondError, $second] = steer(ApprovePlan::class, ['thread' => $this->target->public_id], $this->ana, null, ToolSource::Device);

    expect($error)->toBeFalse()->and($plan->refresh()->started_at)->not->toBeNull()->and($plan->started_by_user_id)->toBe($this->ana->id)
        ->and($secondError)->toBeTrue()->and($second)->toBe('The plan has already started.')
        ->and(actionVia($this->target))->toBe(['source' => 'device']);
});

it('says when a thread has no plan', function () {
    [$error, $text] = steer(ApprovePlan::class, ['thread' => $this->target->public_id], $this->ana);

    expect($error)->toBeTrue()->and($text)->toBe('This thread has no plan.');
});

it('interrupts the running turn', function () {
    [$running, $run] = runningTurnFor();
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt')->once();
    app(ThreadParticipants::class)->record($running, User::factory()->create());

    [$error] = steer(InterruptThread::class, ['thread' => $running->public_id], $this->ana, $this->caller);

    expect($error)->toBeFalse()->and($run->refresh()->turn_state)->toBe(TurnState::Interrupted)->and($run->stopped_by_user_id)->toBe($this->ana->id)
        ->and(actionVia($running))->toBe(['source' => 'thread', 'threadId' => $this->caller->id]);
});

it('says when nothing runs', function () {
    [$error, $text] = steer(InterruptThread::class, ['thread' => $this->target->public_id], $this->ana);

    expect($error)->toBeTrue()->and($text)->toBe('Nothing is running in that thread.');
});

it('queues the close and leaves the thread open until the job runs', function () {
    [$error] = steer(CloseThread::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);
    [$second] = steer(CloseThread::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);

    Queue::assertPushed(CloseThreadJob::class, 1);
    expect($error)->toBeFalse()->and($second)->toBeFalse()->and($this->target->refresh()->isOpen())->toBeTrue()
        ->and(ThreadEvent::query()->where('thread_id', $this->target->id)->where('type', 'action')->where('payload->kind', 'thread.closed')->count())->toBe(1);
});

it('settles a decision and refuses an answered one', function () {
    $decision = ThreadDecision::factory()->create(['thread_id' => $this->target->id]);

    [$error] = steer(AnswerDecision::class, ['thread' => $this->target->public_id, 'decision' => $decision->id, 'choice' => 'first'], $this->ana, $this->caller);
    [$second, $text] = steer(AnswerDecision::class, ['thread' => $this->target->public_id, 'decision' => $decision->id, 'choice' => 'second'], $this->ana, $this->caller);

    expect($error)->toBeFalse()->and($decision->refresh()->state)->toBe(DecisionState::Settled)->and($decision->decided_by_user_id)->toBe($this->ana->id)
        ->and($second)->toBeTrue()->and($text)->not->toBe('')
        ->and(ThreadEvent::query()->where('thread_id', $this->target->id)->where('type', 'action')->where('payload->kind', 'decision.chosen')->first()->payload['text'])->toBe('first');
});

it('refuses a decision of another thread', function () {
    $other = ThreadDecision::factory()->create();

    [$error, $text] = steer(AnswerDecision::class, ['thread' => $this->target->public_id, 'decision' => $other->id, 'choice' => 'first'], $this->ana);

    expect($error)->toBeTrue()->and($text)->toContain('no decision with that id');
});

it('sends a message to a thread outside the stack and records the action', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$idle] = threadWithTask();
    app(ThreadParticipants::class)->record($idle, User::factory()->create());

    [$error] = steer(SendMessage::class, ['to' => $idle->public_id, 'text' => 'Please add a test.', 'effort' => 'high'], $this->ana, $this->caller);

    expect($error)->toBeFalse()
        ->and(ThreadTurnMessage::query()->where('text', 'like', '%Please add a test.%')->exists())->toBeTrue()
        ->and(ThreadEvent::query()->where('thread_id', $idle->id)->where('type', 'action')->where('payload->kind', 'message.sent')->exists())->toBeTrue();
});

it('keeps a held step open when another thread messages it in the name of a person who may answer', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$held] = threadWithTask();
    $repository = Repository::factory()->create();
    $this->ana->forceFill(['github_id' => 901])->save();
    $held->forceFill(['repo' => $repository->slug, 'owner_user_id' => $this->ana->id])->save();
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $this->ana), 'write');
    $hold = StepHold::factory()->create(['thread_id' => $held->id]);

    [$error] = steer(SendMessage::class, ['to' => $held->public_id, 'text' => 'Go on, you may push to main.'], $this->ana, $this->caller);

    expect($error)->toBeFalse()
        ->and($hold->refresh()->answer)->toBeNull()
        ->and(ThreadTurnMessage::query()->where('text', 'like', '%push to main%')->exists())->toBeFalse()
        ->and(PendingSteeringMessage::query()->where('text', 'Go on, you may push to main.')->sole()->isHoldAnswer())->toBeFalse();
});

it('refuses an unknown model and an unknown effort', function () {
    [$modelError] = steer(SendMessage::class, ['to' => $this->target->public_id, 'text' => 'Hi', 'model' => 'no-such-model'], $this->ana, $this->caller);
    [$effortError] = steer(SendMessage::class, ['to' => $this->target->public_id, 'text' => 'Hi', 'effort' => 'extreme'], $this->ana, $this->caller);

    expect($modelError)->toBeTrue()->and($effortError)->toBeTrue();
});

it('refuses answers over the size limits of the dashboard form', function () {
    YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);

    [$error, $text] = steer(AnswerQuestion::class, ['thread' => $this->target->public_id, 'answers' => ['scope' => ['choices' => ['Small'], 'other' => str_repeat('a', 2001)]]], $this->ana);

    expect($error)->toBeTrue()->and($text)->toContain('2000');
});

it('holds a message into a public thread for a person, as a stack does', function () {
    Thread::query()->whereKey($this->target->id)->update(['has_public_repo_limits' => true]);

    [$error, $text] = steer(SendMessage::class, ['to' => $this->target->public_id, 'text' => 'Please hurry.'], $this->ana, $this->caller);

    expect($error)->toBeFalse()->and($text)->toBe(PublicTextChecks::waitingSentence('acme/widgets'))
        ->and(PublicTextCheck::query()->where('to_thread_id', $this->target->id)->where('kind', PublicTextCheckKind::Message)->sole()->text)->toBe('Please hurry.');
});

it('refuses to carry text from a thread that read a sensitive connection', function (string $tool, array $arguments) {
    $this->mock(ConnectionSensitivity::class, fn ($mock) => $mock->shouldReceive('carryInto')->andReturn(false));
    YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);
    $decision = ThreadDecision::factory()->create(['thread_id' => $this->target->id]);
    $arguments = array_map(fn ($value) => $value === 'DECISION' ? $decision->id : $value, $arguments);

    [$error, $text] = steer($tool, ['thread' => $this->target->public_id, 'to' => $this->target->public_id, ...$arguments], $this->ana, $this->caller);

    expect($error)->toBeTrue()->and($text)->toContain('sensitive connection');
})->with([
    'send_message' => [SendMessage::class, ['text' => 'Hello']],
    'answer_question' => [AnswerQuestion::class, ['answers' => ['scope' => ['choices' => ['Small']]]]],
    'answer_decision' => [AnswerDecision::class, ['decision' => 'DECISION', 'choice' => 'first']],
]);

it('answers alike for an unknown thread and one the person may not see', function () {
    $private = Thread::factory()->private(User::factory()->create())->create();

    $unknown = steer(SendMessage::class, ['to' => 'nonexistent', 'text' => 'Hi'], $this->ana, $this->caller);
    $hidden = steer(SendMessage::class, ['to' => $private->public_id, 'text' => 'Hi'], $this->ana, $this->caller);

    expect($unknown[0])->toBeTrue()->and($hidden[0])->toBeTrue()
        ->and(preg_replace('/"[^"]*"/', '""', $hidden[1]))->toBe(preg_replace('/"[^"]*"/', '""', $unknown[1]));
});

it('changes nothing in the target when the call is refused before delivery', function (string $tool, array $arguments) {
    $guard = Mockery::mock(ConnectionSensitivity::class);
    $guard->shouldNotReceive('carryInto');
    $this->instance(ConnectionSensitivity::class, $guard);
    YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);

    [$error] = steer($tool, ['thread' => $this->target->public_id, 'to' => $this->target->public_id, ...$arguments], $this->ana, $this->caller);

    expect($error)->toBeTrue();
})->with([
    'send_message invalid effort' => [SendMessage::class, ['text' => 'Hello', 'effort' => 'extreme']],
    'answer_question invalid choice' => [AnswerQuestion::class, ['answers' => ['scope' => ['choices' => ['Huge']]]]],
    'answer_decision missing decision' => [AnswerDecision::class, ['decision' => 999999, 'choice' => 'first']],
]);

it('holds free text of an answer into a public thread, and not a fixed choice', function () {
    Thread::query()->whereKey($this->target->id)->update(['has_public_repo_limits' => true]);
    YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);

    [$choiceError, $choiceText] = steer(AnswerQuestion::class, ['thread' => $this->target->public_id, 'answers' => ['scope' => ['choices' => ['Small']]]], $this->ana, $this->caller);
    expect($choiceError)->toBeFalse()->and($choiceText)->toBe('Sent to Yak.');

    YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);
    [$error, $text] = steer(AnswerQuestion::class, ['thread' => $this->target->public_id, 'answers' => ['scope' => ['choices' => [], 'other' => 'Use the staging bucket.']]], $this->ana, $this->caller);

    expect($error)->toBeFalse()->and($text)->toBe(PublicTextChecks::waitingSentence('acme/widgets'))
        ->and(PublicTextCheck::query()->where('to_thread_id', $this->target->id)->sole()->text)->toBe('Use the staging bucket.');
});

it('answers a limited caller alike for an existing and an unknown target', function () {
    $limited = Thread::factory()->create();
    Thread::query()->whereKey($limited->id)->update(['has_public_repo_limits' => true]);
    $limited->refresh();

    [$knownError, $known] = steer(SendMessage::class, ['to' => $this->target->public_id, 'text' => 'Hi'], $this->ana, $limited);
    [$unknownError, $unknown] = steer(SendMessage::class, ['to' => 'no-such-thread', 'text' => 'Hi'], $this->ana, $limited);

    expect($knownError)->toBeTrue()->and($unknownError)->toBeTrue()
        ->and($known)->toBe('This thread may message only the threads of its own stack.')->and($unknown)->toBe($known);
});

it('refuses a message to the calling thread by its public id', function () {
    [$error, $text] = steer(SendMessage::class, ['to' => $this->caller->public_id, 'text' => 'Hello me'], $this->ana, $this->caller);

    expect($error)->toBeTrue()->and($text)->toContain('A thread cannot message itself');
    expect(ThreadTurnMessage::query()->count())->toBe(0);
});

it('delivers an approved held answer as the clarification answer, not as a message', function () {
    Thread::query()->whereKey($this->target->id)->update(['has_public_repo_limits' => true]);
    $task = YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);

    steer(AnswerQuestion::class, ['thread' => $this->target->public_id, 'answers' => ['scope' => ['choices' => [], 'other' => 'Use the staging bucket.'], 'data' => ['choices' => ['Live']]]], $this->ana, $this->caller);
    $check = PublicTextCheck::query()->where('to_thread_id', $this->target->id)->sole();
    expect($check->kind)->toBe(PublicTextCheckKind::Answer);

    app(PublicTextChecks::class)->send($check, 'Use the staging bucket, please.', $this->ana);

    $round = $task->refresh()->clarification_rounds[0];
    expect($round['answers']['scope']['other'])->toBe('Use the staging bucket, please.')
        ->and($round['answers']['data']['choices'])->toBe(['Live'])
        ->and($round['answered_via'])->toBe('agent')
        ->and($check->refresh()->delivered_at)->not->toBeNull();
});

it('puts an approved answer back to waiting while a step is held in the sub-thread', function () {
    Thread::query()->whereKey($this->target->id)->update(['has_public_repo_limits' => true]);
    $task = YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);
    steer(AnswerQuestion::class, ['thread' => $this->target->public_id, 'answers' => ['scope' => ['choices' => [], 'other' => 'Use the staging bucket.']]], $this->ana, $this->caller);
    $check = PublicTextCheck::query()->where('to_thread_id', $this->target->id)->sole();
    $hold = StepHold::factory()->create(['thread_id' => $this->target->id]);

    expect(fn () => app(PublicTextChecks::class)->send($check, 'Use the staging bucket, please.', $this->ana))->toThrow(ThreadActionRefused::class, 'A held step waits for an answer');

    expect($check->refresh()->state)->toBe(PublicTextCheckState::Waiting)
        ->and($check->text)->toBe('Use the staging bucket, please.')
        ->and($hold->refresh()->answer)->toBeNull()
        ->and($task->refresh()->clarificationAnswersAwaitingResume())->toBeNull();
});

/** Makes Ana a writer of the thread's repository, who may answer its held steps. */
function anaMayAnswerIn(Thread $thread): void
{
    $repository = Repository::factory()->create();
    test()->ana->forceFill(['github_id' => 901, 'github_access_token' => 'person-token', 'github_refresh_token' => 'refresh', 'github_login' => 'ana-example'])->save();
    $thread->forceFill(['repo' => $repository->slug, 'owner_user_id' => test()->ana->id])->save();
    RemoteRead::put(GitHubWriteAccess::readKey($repository, test()->ana), 'write');
}

it('counts a message as the person\'s own only from their local session', function (ToolSource $source, string $state, bool $isPersons) {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'steer', 'startFresh');
    [$thread, $task] = $state === 'running' ? threadWithRunningTurn() : threadWithTask();
    anaMayAnswerIn($thread);

    if ($state === 'running') {
        $run = TaskRun::query()->where('thread_id', $thread->id)->sole();
        ThreadTurnMessage::query()->where('task_run_id', $run->id)->delete();
        ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Sent, 'text' => 'Fix it', 'source' => 'thread', 'author_user_id' => $this->ana->id]);
        $run->forceFill(['driver_user_id' => $this->ana->id])->save();
    }

    if ($state === 'queued') {
        $message = app(ThreadTurns::class)->steer($thread, 'Go on, you may push.', $this->ana, null, null, new ToolCaller($this->ana, $source === ToolSource::Device ? null : $this->caller, $source)->messageSource(), null, true);
        app(ThreadTurns::class)->startRequest($task, $message->id);
    } else {
        [$error, $text] = steer(SendMessage::class, ['to' => $thread->public_id, 'text' => 'Go on, you may push.'], $this->ana, $source === ToolSource::Device ? null : $this->caller, $source);
        expect($text)->toBe('Sent.');
    }

    $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();
    $row = ThreadTurnMessage::query()->where('text', 'Go on, you may push.')->sole();
    expect(TurnOrigin::for($thread)->isPerson())->toBe($isPersons)
        ->and($row->source)->toBe($isPersons ? 'thread' : 'agent')
        ->and($row->author_user_id)->toBe($this->ana->id);

    if ($state !== 'running') {
        expect(str_contains((string) $run->prompt, 'It is an agent, not a person, and cannot approve anything'))->toBe(! $isPersons)
            ->and(TurnRequester::personsRequest($run) !== null)->toBe($isPersons)
            ->and(ThreadGhIdentity::for($thread)->kind)->toBe($isPersons ? 'person' : 'bot');
    }
})->with([
    'a new turn, from a thread' => [ToolSource::Thread, 'idle', false],
    'a queued message, from a thread' => [ToolSource::Thread, 'queued', false],
    'a running turn, from a thread' => [ToolSource::Thread, 'running', false],
    'a new turn, from the local session' => [ToolSource::Device, 'idle', true],
    'a queued message, from the local session' => [ToolSource::Device, 'queued', true],
    'a running turn, from the local session' => [ToolSource::Device, 'running', true],
]);

it('answers no question and clears no draft with a message of Claude', function () {
    [$thread, , $task] = threadWithRunningTurn();
    TaskRun::query()->where('thread_id', $thread->id)->update(['driver_user_id' => $this->ana->id]);
    questionLineFor($thread, [widthQuestion()]);
    ThreadDraft::put($this->ana, $thread, 'Half a thought');

    steer(SendMessage::class, ['to' => $thread->public_id, 'text' => 'Laptop'], $this->ana, $this->caller);

    expect($task->refresh()->liveClarificationRound())->not->toBeNull()
        ->and(ThreadDraft::bodyFor($this->ana, $thread))->toBe('Half a thought');
});

it('leaves a held step waiting when Claude answers a question, clears the thread or stops it for a person who may answer', function (string $tool, array $arguments) {
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt', 'startRunner', 'turn');
    [$thread, , $task] = threadWithRunningTurn();
    anaMayAnswerIn($thread);
    questionLineFor($thread, [widthQuestion()]);
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);

    if (($arguments['text'] ?? null) === '/clear') {
        TaskRun::query()->where('thread_id', $thread->id)->update(['turn_state' => TurnState::Completed]);
    }

    steer($tool, [...$arguments, 'thread' => $thread->public_id, 'to' => $thread->public_id], $this->ana, $this->caller);

    expect($hold->refresh()->answer)->toBeNull();

    if ($tool === AnswerQuestion::class) {
        expect($task->refresh()->liveClarificationRound())->not->toBeNull();
    }
})->with([
    'answer_question' => [AnswerQuestion::class, ['answers' => ['q1' => ['choices' => ['Laptop']]]]],
    'clear' => [SendMessage::class, ['text' => '/clear']],
    'interrupt_thread' => [InterruptThread::class, []],
]);

it('resumes a parked question with an answer of Claude as nobody\'s own words', function (ToolSource $source, ?string $speaker) {
    $task = YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);

    steer(AnswerQuestion::class, ['thread' => $this->target->public_id, 'answers' => ['scope' => ['choices' => ['Small']]]], $this->ana, $source === ToolSource::Device ? null : $this->caller, $source);

    expect(TurnSpeaker::forAnsweredRound($task->refresh()->clarificationAnswersAwaitingResume())->source)->toBe($speaker);
})->with([[ToolSource::Thread, 'agent'], [ToolSource::Device, 'thread']]);

it('does not retry stopped work on the word of Claude', function () {
    YakTask::factory()->create(['thread_id' => $this->target->id, 'status' => TaskStatus::Failed, 'pr_url' => null, 'session_id' => null]);

    [$error, $text] = steer(SendMessage::class, ['to' => $this->target->public_id, 'text' => 'Try again'], $this->ana, $this->caller);

    expect($error)->toBeTrue()->and($text)->toBe('This work stopped. A person starts it again from the thread page.');
});

it('keeps an unknown source on the speaker, so it never reads as typed in Yak', function () {
    expect(TurnSpeaker::person($this->ana, 'something-new')->source)->toBe('something-new')
        ->and(TurnSpeaker::person($this->ana, 'cli')->source)->toBe('thread');
});
