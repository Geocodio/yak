<?php

use App\DataTransferObjects\TurnSpeaker;
use App\DataTransferObjects\YakToolCall;
use App\Enums\DecisionState;
use App\Enums\TaskStatus;
use App\Enums\ToolSource;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Http\Requests\Api\App\StoreThreadClarificationAnswersRequest;
use App\Jobs\Threads\CloseThreadJob;
use App\Mcp\ThreadReadAccess;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\AnswerDecision;
use App\Mcp\Tools\AnswerQuestion;
use App\Mcp\Tools\ApprovePlan;
use App\Mcp\Tools\CloseThread;
use App\Mcp\Tools\InterruptThread;
use App\Mcp\Tools\RequestAccess;
use App\Mcp\Tools\SendMessage;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAccessRequest;
use App\Models\ThreadDecision;
use App\Models\ThreadDraft;
use App\Models\ThreadEvent;
use App\Models\ThreadPlan;
use App\Models\ThreadSecret;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\CoOwner\OutsideText;
use App\Services\Remote\RemoteRead;
use App\Services\Stacks\StackResultBatcher;
use App\Services\Threads\Repos\ThreadGhIdentity;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnOrigin;
use App\Services\Threads\TurnRequester;
use App\Services\Threads\YakToolRouter;
use App\YakPromptBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;

require_once __DIR__ . '/../../Support/LiveQuestionHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

function mcpSteerCall(string $tool, array $arguments, ?User $person, ?Thread $from = null, ToolSource $source = ToolSource::Thread): array
{
    $response = app($tool)->handle(new Request($arguments), new ToolCaller($person, $from, $source));

    return [$response->isError(), (string) $response->content()];
}

function mcpSteerVia(Thread $target): ?array
{
    return ThreadEvent::query()->where('thread_id', $target->id)->where('type', 'action')->latest('sequence')->first()?->payload['via'] ?? null;
}

function mcpSteerActions(Thread $target, string $kind): Builder
{
    return ThreadEvent::query()->where('thread_id', $target->id)->where('type', 'action')->where('payload->kind', $kind);
}

/** Makes the person a writer of the thread's repository, who may answer its held steps. */
function mcpSteerMayAnswer(User $person, Thread $thread): void
{
    $repository = Repository::factory()->create();
    $person->forceFill(['github_id' => 901, 'github_access_token' => 'person-token', 'github_refresh_token' => 'refresh', 'github_login' => 'ana-example'])->save();
    $thread->forceFill(['repo' => $repository->slug, 'owner_user_id' => $person->id])->save();
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $person), 'write');
}

beforeEach(function () {
    Queue::fake();
    $this->ana = User::factory()->create(['name' => 'Ana Example']);
    $this->target = Thread::factory()->create(['title' => 'Fix login bug', 'repo' => 'acme/widgets']);
    $this->caller = Thread::factory()->create(['title' => 'fix-login-bug']);
    // A second person has worked in the target, so its actions are recorded.
    app(ThreadParticipants::class)->record($this->target, User::factory()->create());
});

it('refuses every steering tool without a person, and on a thread the person may not see', function () {
    $private = Thread::factory()->private(User::factory()->create())->create();
    $tools = [
        AnswerQuestion::class => ['answers' => ['q' => ['choices' => ['a']]]],
        ApprovePlan::class => [],
        InterruptThread::class => [],
        CloseThread::class => [],
        AnswerDecision::class => ['decision' => 1, 'choice' => 'first'],
        RequestAccess::class => [],
        SendMessage::class => ['text' => 'Hello'],
    ];

    foreach ($tools as $tool => $arguments) {
        [$error, $text] = mcpSteerCall($tool, [...$arguments, 'thread' => $this->target->public_id, 'to' => $this->target->public_id], null, $this->caller);

        expect($error)->toBeTrue($tool)->and($text)->toContain('No person is behind this turn');
    }

    Queue::assertNothingPushed();
    expect(ThreadEvent::query()->where('type', 'action')->count())->toBe(0)
        ->and(ThreadAccessRequest::query()->count())->toBe(0)
        ->and(ThreadTurnMessage::query()->count())->toBe(0);

    // Asking for access is the one thing a person may do with a thread that is hidden from them.
    unset($tools[RequestAccess::class]);

    foreach ($tools as $tool => $arguments) {
        [$error, $text] = mcpSteerCall($tool, [...$arguments, 'thread' => $private->public_id, 'to' => $private->public_id], $this->ana, $this->caller);

        expect($error)->toBeTrue($tool)->and($text)->toContain($tool === SendMessage::class ? 'in this stack' : 'There is no thread with that id that you may read');
    }

    $unknown = mcpSteerCall(SendMessage::class, ['to' => 'nonexistent', 'text' => 'Hi'], $this->ana, $this->caller);
    $hidden = mcpSteerCall(SendMessage::class, ['to' => $private->public_id, 'text' => 'Hi'], $this->ana, $this->caller);

    Queue::assertNothingPushed();
    expect($unknown[0])->toBeTrue()->and($hidden[0])->toBeTrue()
        ->and(preg_replace('/"[^"]*"/', '""', $hidden[1]))->toBe(preg_replace('/"[^"]*"/', '""', $unknown[1]))
        ->and(ThreadTurnMessage::query()->count())->toBe(0);
});

it('answers a request for access the same way for a private and an unknown thread', function () {
    $private = Thread::factory()->private(User::factory()->create())->create();

    [$knownError, $known] = mcpSteerCall(RequestAccess::class, ['thread' => $private->public_id], $this->ana);
    [, $unknown] = mcpSteerCall(RequestAccess::class, ['thread' => 'nonexistent'], $this->ana);

    expect($knownError)->toBeFalse()->and($known)->toBe($unknown)
        ->and(ThreadAccessRequest::query()->where('user_id', $this->ana->id)->where('thread_id', $private->id)->exists())->toBeTrue();
});

it('refuses bad answers, decisions, models and efforts before any text is carried, and changes nothing', function () {
    $guard = Mockery::mock(ConnectionSensitivity::class);
    $guard->shouldNotReceive('carryInto');
    $this->instance(ConnectionSensitivity::class, $guard);
    $task = YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);
    $other = ThreadDecision::factory()->create();
    $answer = fn (array $scope): array => ['thread' => $this->target->public_id, 'answers' => ['scope' => $scope]];
    $decide = fn (int $decision): array => ['thread' => $this->target->public_id, 'decision' => $decision, 'choice' => 'first'];
    $message = ['to' => $this->target->public_id, 'text' => 'Hi'];

    $cases = [
        'invalid choice' => [AnswerQuestion::class, $answer(['choices' => ['Huge']]), 'Pick one of the listed options.'],
        'answer over the size limit' => [AnswerQuestion::class, $answer(['choices' => ['Small'], 'other' => str_repeat('a', 2001)]), '2000'],
        'decision of another thread' => [AnswerDecision::class, $decide($other->id), 'no decision with that id'],
        'missing decision' => [AnswerDecision::class, $decide(999999), 'no decision with that id'],
        'unknown model' => [SendMessage::class, [...$message, 'model' => 'no-such-model'], 'model'],
        'unknown effort' => [SendMessage::class, [...$message, 'effort' => 'extreme'], 'effort'],
    ];

    foreach ($cases as $case => [$tool, $arguments, $sentence]) {
        [$error, $text] = mcpSteerCall($tool, $arguments, $this->ana, $this->caller);

        expect($error)->toBeTrue($case)->and($text)->toContain($sentence);
    }

    expect($task->refresh()->pendingClarificationQuestions())->not->toBeEmpty()
        ->and($other->refresh()->state)->toBe(DecisionState::Open)
        ->and(ThreadTurnMessage::query()->count())->toBe(0)
        ->and(ThreadEvent::query()->where('type', 'action')->count())->toBe(0);
});

it('takes no key that Claude can see to a thread that does not know it', function (string $tool, array $arguments, bool $isKnown) {
    YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->caller->id, 'value' => 'hunter222!']);

    if ($isKnown) {
        ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->target->id, 'value' => 'hunter222!']);
    }

    [$error, $text] = mcpSteerCall($tool, ['thread' => $this->target->public_id, 'to' => $this->target->public_id, ...$arguments], $this->ana, $this->caller);

    expect($error)->toBe(! $isKnown, $text);

    if (! $isKnown) {
        expect($text)->toContain('a key that a person shared')->not->toContain('hunter222!');
    }
})->with([
    'a message' => [SendMessage::class, ['text' => 'Sign in with hunter222!']],
    'the note of an answer' => [AnswerQuestion::class, ['answers' => ['scope' => ['choices' => ['Small']]], 'note' => 'Use hunter222!']],
    'an answer of its own words' => [AnswerQuestion::class, ['answers' => ['scope' => ['choices' => [], 'other' => 'Use hunter222!']]]],
])->with(['unknown there' => [false], 'known there' => [true]]);

it('refuses to carry text from a thread that read a sensitive connection', function () {
    $this->mock(ConnectionSensitivity::class, fn ($mock) => $mock->shouldReceive('carryInto')->andReturn(false));
    $task = YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);
    $decision = ThreadDecision::factory()->create(['thread_id' => $this->target->id]);

    foreach ([
        SendMessage::class => ['text' => 'Hello'],
        AnswerQuestion::class => ['answers' => ['scope' => ['choices' => ['Small']]]],
        AnswerDecision::class => ['decision' => $decision->id, 'choice' => 'first'],
    ] as $tool => $arguments) {
        [$error, $text] = mcpSteerCall($tool, ['thread' => $this->target->public_id, 'to' => $this->target->public_id, ...$arguments], $this->ana, $this->caller);

        expect($error)->toBeTrue($tool)->and($text)->toContain('sensitive connection');
    }

    expect($task->refresh()->pendingClarificationQuestions())->not->toBeEmpty()
        ->and($decision->refresh()->state)->toBe(DecisionState::Open)
        ->and(ThreadTurnMessage::query()->count())->toBe(0);
});

it('answers the questions a thread waits on once and records the action', function () {
    $task = YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);
    $arguments = ['thread' => $this->target->public_id, 'answers' => ['scope' => ['choices' => ['Small']]], 'note' => 'Keep it short.'];

    [$error, $text] = mcpSteerCall(AnswerQuestion::class, $arguments, $this->ana, $this->caller);

    expect($error)->toBeFalse()->and($text)->toBe('Sent to Yak.')
        ->and($task->refresh()->clarification_rounds[0]['answers'])->toHaveKey('scope')
        ->and(mcpSteerVia($this->target))->toBe(['source' => 'thread', 'threadId' => $this->caller->id]);

    [$again, $againText] = mcpSteerCall(AnswerQuestion::class, $arguments, $this->ana);

    expect($again)->toBeTrue()->and($againText)->toBe(StoreThreadClarificationAnswersRequest::CLOSED_SENTENCE);
});

it('resumes a parked question with an answer of Claude as nobody\'s own words', function () {
    foreach ([[ToolSource::Thread, 'agent'], [ToolSource::Device, 'thread']] as [$source, $speaker]) {
        $target = Thread::factory()->create();
        $task = YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $target->id]);

        mcpSteerCall(AnswerQuestion::class, ['thread' => $target->public_id, 'answers' => ['scope' => ['choices' => ['Small']]]], $this->ana, $source === ToolSource::Device ? null : $this->caller, $source);

        expect(TurnSpeaker::forAnsweredRound($task->refresh()->clarificationAnswersAwaitingResume())->source)->toBe($speaker, $source->name);
    }
});

it('starts the plan once, and says when a thread has none', function () {
    $start = fn (): array => mcpSteerCall(ApprovePlan::class, ['thread' => $this->target->public_id], $this->ana, null, ToolSource::Device);

    expect($start())->toBe([true, 'This thread has no plan.']);

    $plan = ThreadPlan::factory()->create(['thread_id' => $this->target->id]);
    [$error] = $start();

    expect($error)->toBeFalse()->and($plan->refresh()->started_at)->not->toBeNull()->and($plan->started_by_user_id)->toBe($this->ana->id)
        ->and($start())->toBe([true, 'The plan has already started.'])
        ->and(mcpSteerVia($this->target))->toBe(['source' => 'device']);
});

it('interrupts the running turn, and says when nothing runs', function () {
    expect(mcpSteerCall(InterruptThread::class, ['thread' => $this->target->public_id], $this->ana))->toBe([true, 'Nothing is running in that thread.']);

    [$running, $run] = runningTurnFor();
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt')->once();
    app(ThreadParticipants::class)->record($running, User::factory()->create());

    [$error] = mcpSteerCall(InterruptThread::class, ['thread' => $running->public_id], $this->ana, $this->caller);

    expect($error)->toBeFalse()->and($run->refresh()->turn_state)->toBe(TurnState::Interrupted)->and($run->stopped_by_user_id)->toBe($this->ana->id)
        ->and(mcpSteerVia($running))->toBe(['source' => 'thread', 'threadId' => $this->caller->id]);
});

it('queues the close once and leaves the thread open until the job runs', function () {
    [$error] = mcpSteerCall(CloseThread::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);
    [$second] = mcpSteerCall(CloseThread::class, ['thread' => $this->target->public_id], $this->ana, $this->caller);

    Queue::assertPushed(CloseThreadJob::class, 1);
    expect($error)->toBeFalse()->and($second)->toBeFalse()->and($this->target->refresh()->isOpen())->toBeTrue()
        ->and(mcpSteerActions($this->target, 'thread.closed')->count())->toBe(1);
});

it('settles a decision and refuses an answered one', function () {
    $decision = ThreadDecision::factory()->create(['thread_id' => $this->target->id]);
    $choose = fn (string $choice): array => mcpSteerCall(AnswerDecision::class, ['thread' => $this->target->public_id, 'decision' => $decision->id, 'choice' => $choice], $this->ana, $this->caller);

    [$error] = $choose('first');
    [$second, $text] = $choose('second');

    expect($error)->toBeFalse()->and($decision->refresh()->state)->toBe(DecisionState::Settled)->and($decision->decided_by_user_id)->toBe($this->ana->id)
        ->and($second)->toBeTrue()->and($text)->not->toBe('')
        ->and(mcpSteerActions($this->target, 'decision.chosen')->sole()->payload['text'])->toBe('first');
});

it('refuses a message to itself, from a limited thread that no person asked and to stopped work', function () {
    [$error, $text] = mcpSteerCall(SendMessage::class, ['to' => $this->caller->public_id, 'text' => 'Hello me'], $this->ana, $this->caller);
    expect($error)->toBeTrue()->and($text)->toContain('A thread cannot message itself');

    $limited = Thread::factory()->create();
    Thread::query()->whereKey($limited->id)->update(['has_public_repo_limits' => true]);
    $limited->refresh();
    $refusal = [true, 'This thread works in a public repo, so it messages a thread outside its stack only when a person asks for it, and no person wrote the request of this turn. You may suggest it in your reply.'];

    expect(mcpSteerCall(SendMessage::class, ['to' => $this->target->public_id, 'text' => 'Hi'], $this->ana, $limited))->toBe($refusal)
        ->and(mcpSteerCall(SendMessage::class, ['to' => 'no-such-thread', 'text' => 'Hi'], $this->ana, $limited))->toBe($refusal);

    YakTask::factory()->create(['thread_id' => $this->target->id, 'status' => TaskStatus::Failed, 'pr_url' => null, 'session_id' => null]);

    expect(mcpSteerCall(SendMessage::class, ['to' => $this->target->public_id, 'text' => 'Try again'], $this->ana, $this->caller))
        ->toBe([true, 'This work stopped. A person starts it again from the thread page.'])
        ->and(ThreadTurnMessage::query()->count())->toBe(0);
});

it('sends a message to a thread outside the stack and records the action', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$idle] = threadWithTask();
    app(ThreadParticipants::class)->record($idle, User::factory()->create());

    [$error] = mcpSteerCall(SendMessage::class, ['to' => $idle->public_id, 'text' => 'Please add a test.', 'effort' => 'high'], $this->ana, $this->caller);

    expect($error)->toBeFalse()
        ->and(ThreadTurnMessage::query()->where('text', 'like', '%Please add a test.%')->exists())->toBeTrue()
        ->and(mcpSteerActions($idle, 'message.sent')->exists())->toBeTrue();
});

it('sends a message from a public repo thread to a private repo thread only in a turn that the person asked for', function (string $source, bool $isSent) {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    Repository::factory()->create(['slug' => 'acme/closed']);
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    [$target] = threadWithTask();
    $target->update(['repo' => 'acme/closed']);
    $hidden = Thread::factory()->private(User::factory()->create())->create();
    $limited = Thread::factory()->create(['repo' => 'acme/open', 'owner_user_id' => $this->ana->id, 'created_by_user_id' => $this->ana->id]);
    $task = YakTask::factory()->create(['thread_id' => $limited->id, 'repo' => 'acme/open', 'started_by_user_id' => $this->ana->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $limited->id, 'turn_state' => TurnState::Running, 'driver_user_id' => $this->ana->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Tell the other thread', 'source' => $source, 'author_user_id' => $this->ana->id]);
    $send = fn (Thread $to) => app(YakToolRouter::class)->handle($limited->fresh(), new YakToolCall((string) Str::uuid(), 'send_message', ['to' => $to->public_id, 'text' => 'Use the deploy job.']));

    $result = $send($target);

    expect($limited->fresh()->hasPublicRepoLimits())->toBeTrue()
        ->and($result->isError)->toBe(! $isSent, $result->content)
        ->and(ThreadTurnMessage::query()->where('text', "Use the deploy job.\n\n" . StackResultBatcher::PUBLIC_RESULT_SENTENCE)->pluck('source')->all())->toBe($isSent ? ['agent'] : [])
        ->and($target->fresh()->holds_text_of_another_thread)->toBe($isSent)
        ->and($send($hidden)->isError)->toBeTrue();
})->with(['asked by the person' => ['thread', true], 'started by CI' => ['ci', false]]);

it('marks a public repo thread that gets a message from a private repo thread as holding private text', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$target] = threadWithTask();
    Thread::query()->whereKey($target->id)->update(['has_public_repo_limits' => true]);

    [$error, $text] = mcpSteerCall(SendMessage::class, ['to' => $target->public_id, 'text' => 'Please add a test.'], $this->ana, $this->caller);

    expect($error)->toBeFalse($text)
        ->and($this->caller->hasPublicRepoLimits())->toBeFalse()
        ->and(ThreadReadAccess::mayHoldPrivateText($target->fresh()))->toBeTrue();
});

it('marks the main thread of another stack when it messages a sub-thread there', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    $main = Thread::factory()->create();
    [$child] = threadWithTask();
    $child->update(['parent_thread_id' => $main->id, 'root_thread_id' => $main->id]);

    [$error, $text] = mcpSteerCall(SendMessage::class, ['to' => $child->public_id, 'text' => 'Please add a test.'], $this->ana, $this->caller);

    expect($error)->toBeFalse($text)->and($main->fresh()->holds_text_of_another_thread)->toBeTrue();
});

it('does not mark its own stack when it messages a sub-thread by its public id', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$child] = threadWithTask();
    $child->update(['parent_thread_id' => $this->caller->id, 'root_thread_id' => $this->caller->id]);

    [$error, $text] = mcpSteerCall(SendMessage::class, ['to' => $child->public_id, 'text' => 'Please add a test.'], $this->ana, $this->caller);

    expect($error)->toBeFalse($text)->and($this->caller->fresh()->holds_text_of_another_thread)->toBeFalse();
});

it('passes the mark of an outside text on with a message, until a person writes in the target', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    $outsideText = app(OutsideText::class);
    [$target] = threadWithTask();
    [$plain] = threadWithTask();
    YakTask::factory()->create(['thread_id' => $this->caller->id, 'source' => 'sentry', 'status' => TaskStatus::Running]);

    mcpSteerCall(SendMessage::class, ['to' => $plain->public_id, 'text' => 'Add a test.'], $this->ana, Thread::factory()->create());
    [$error, $text] = mcpSteerCall(SendMessage::class, ['to' => $target->public_id, 'text' => 'Change the config.'], $this->ana, $this->caller);

    expect($error)->toBeFalse($text)
        ->and($outsideText->started($plain))->toBeFalse()
        ->and($outsideText->directs($target))->toBeTrue();

    $this->travel(1)->minutes();
    $run = TaskRun::factory()->create(['yak_task_id' => $target->tasks()->sole()->id, 'thread_id' => $target->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => 'thread', 'author_user_id' => $this->ana->id]);

    expect($outsideText->directs($target))->toBeFalse()
        ->and($outsideText->started($target))->toBeTrue();
});

it('leaves the mark of an outside text as it was when the target refuses the message', function (?string $markedBefore) {
    $this->target->forceFill(['outside_text_at' => $markedBefore])->save();
    YakTask::factory()->create(['thread_id' => $this->target->id, 'status' => TaskStatus::Failed, 'pr_url' => null, 'session_id' => null]);
    YakTask::factory()->create(['thread_id' => $this->caller->id, 'source' => 'sentry', 'status' => TaskStatus::Running]);

    [$error, $text] = mcpSteerCall(SendMessage::class, ['to' => $this->target->public_id, 'text' => 'Change the config.'], $this->ana, $this->caller);

    expect($error)->toBeTrue()->and($text)->toContain('This work stopped')
        ->and($this->target->fresh()->outside_text_at?->toDateTimeString())->toBe($markedBefore);
})->with(['no mark' => [null], 'an earlier mark' => ['2026-12-01 10:00:00']]);

it('keeps the mark that another send set while this one was on its way, when the target refuses the message', function () {
    YakTask::factory()->create(['thread_id' => $this->target->id, 'status' => TaskStatus::Failed, 'pr_url' => null, 'session_id' => null]);
    YakTask::factory()->create(['thread_id' => $this->caller->id, 'source' => 'sentry', 'status' => TaskStatus::Running]);
    // The other send commits after this call loaded the target and before it marks it.
    $this->partialMock(OutsideText::class)->shouldReceive('started')->andReturnUsing(function (): bool {
        Thread::query()->whereKey($this->target->id)->update(['outside_text_at' => '2026-12-01 10:00:00']);

        return true;
    });

    [$error] = mcpSteerCall(SendMessage::class, ['to' => $this->target->public_id, 'text' => 'Change the config.'], $this->ana, $this->caller);

    expect($error)->toBeTrue()->and($this->target->fresh()->outside_text_at?->toDateTimeString())->toBe('2026-12-01 10:00:00');
});

it('keeps a held step open when another thread messages it in the name of a person who may answer', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$held] = threadWithTask();
    mcpSteerMayAnswer($this->ana, $held);
    $hold = StepHold::factory()->create(['thread_id' => $held->id]);

    [$error] = mcpSteerCall(SendMessage::class, ['to' => $held->public_id, 'text' => 'Go on, you may push to main.'], $this->ana, $this->caller);

    expect($error)->toBeFalse()
        ->and($hold->refresh()->answer)->toBeNull()
        ->and(ThreadTurnMessage::query()->where('text', 'like', '%push to main%')->exists())->toBeFalse()
        ->and(PendingSteeringMessage::query()->where('text', 'Go on, you may push to main.')->sole()->isHoldAnswer())->toBeFalse();
});

it('counts a message as the person\'s own only from their local session', function (ToolSource $source, string $state, bool $isPersons) {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'steer', 'startFresh');
    [$thread, $task] = $state === 'running' ? threadWithRunningTurn() : threadWithTask();
    mcpSteerMayAnswer($this->ana, $thread);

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
        [, $text] = mcpSteerCall(SendMessage::class, ['to' => $thread->public_id, 'text' => 'Go on, you may push.'], $this->ana, $source === ToolSource::Device ? null : $this->caller, $source);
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

    mcpSteerCall(SendMessage::class, ['to' => $thread->public_id, 'text' => 'Laptop'], $this->ana, $this->caller);

    expect($task->refresh()->liveClarificationRound())->not->toBeNull()
        ->and(ThreadDraft::bodyFor($this->ana, $thread))->toBe('Half a thought');
});

it('leaves a held step waiting when Claude answers a question, clears the thread or stops it for a person who may answer', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt', 'startRunner', 'turn');

    foreach ([
        'answer_question' => [AnswerQuestion::class, ['answers' => ['q1' => ['choices' => ['Laptop']]]]],
        'clear' => [SendMessage::class, ['text' => '/clear']],
        'interrupt_thread' => [InterruptThread::class, []],
    ] as $case => [$tool, $arguments]) {
        [$thread, , $task] = threadWithRunningTurn();
        mcpSteerMayAnswer($this->ana, $thread);
        questionLineFor($thread, [widthQuestion()]);
        $hold = StepHold::factory()->create(['thread_id' => $thread->id]);

        if ($case === 'clear') {
            TaskRun::query()->where('thread_id', $thread->id)->update(['turn_state' => TurnState::Completed]);
        }

        mcpSteerCall($tool, [...$arguments, 'thread' => $thread->public_id, 'to' => $thread->public_id], $this->ana, $this->caller);

        expect($hold->refresh()->answer)->toBeNull($case);

        if ($tool === AnswerQuestion::class) {
            expect($task->refresh()->liveClarificationRound())->not->toBeNull();
        }
    }
});

it('delivers into a public or private thread at once, and names the person only in a private one', function (bool $isPublic) {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$idle] = threadWithTask();
    [$busy] = threadWithTask();
    Thread::query()->whereKey([$idle->id, $busy->id, $this->target->id])->update(['has_public_repo_limits' => $isPublic]);
    $task = YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);

    [$messageError] = mcpSteerCall(SendMessage::class, ['to' => $idle->public_id, 'text' => 'Please hurry.'], $this->ana, $this->caller);
    app(ThreadTurns::class)->steer($busy->refresh(), 'Please hurry.', $this->ana, null, source: PendingSteeringMessage::AGENT_SOURCE, isQueueOnly: true);
    $answered = mcpSteerCall(AnswerQuestion::class, ['thread' => $this->target->public_id, 'answers' => ['scope' => ['choices' => [], 'other' => 'Use the staging bucket.']], 'note' => 'Keep it short.'], $this->ana, $this->caller);

    expect($messageError)->toBeFalse()->and($answered)->toBe([false, 'Sent to Yak.'])
        ->and($task->refresh()->clarification_rounds[0]['answers']['scope']['other'])->toBe('Use the staging bucket.')
        ->and(ThreadTurnMessage::query()->where('text', 'like', '%Please hurry.%')->exists())->toBeTrue();

    $prompts = [
        TaskRun::query()->where('thread_id', $idle->id)->latest('id')->firstOrFail()->prompt,
        PendingSteeringMessage::query()->where('text', 'Please hurry.')->sole()->forTurn($busy->refresh(), $this->ana->name),
        YakPromptBuilder::clarificationAnswersPrompt($task->refresh()),
    ];

    foreach ($prompts as $prompt) {
        expect($prompt)->toContain('It is an agent, not a person')->and(str_contains($prompt, 'Ana Example'))->toBe(! $isPublic);
    }
})->with(['public' => true, 'private' => false]);
