<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ToolSource;
use App\Enums\TurnState;
use App\Jobs\AnswerThreadWaitsJob;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\WaitForThread;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\YakToolAnswers;
use App\Services\Threads\YakToolRouter;
use Illuminate\Bus\UniqueLock;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Laravel\Mcp\Request;
use Ramsey\Uuid\Uuid;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ConnectionHelpers.php';

/** @return array{0: Thread, 1: TaskRun} a team thread with a running turn */
function mcpWaitTarget(): array
{
    $target = Thread::factory()->create(['title' => 'Fix login bug', 'repo' => 'acme/widgets']);

    return [$target, TaskRun::factory()->create(['thread_id' => $target->id, 'turn_state' => TurnState::Running])];
}

/** The call id column is a UUID on MariaDB, so each readable name stands for one. */
function mcpWaitCallId(string $name): string
{
    return Uuid::uuid5(Uuid::NAMESPACE_OID, $name)->toString();
}

/** Routes the call as the runner's call and marks it pending, as the runner does with a pending result. */
function mcpWaitCall(Thread $waiter, Thread $target, string $callId = 'call-1', bool $isMarkedPending = true): YakToolResult
{
    $callId = mcpWaitCallId($callId);
    DB::table('thread_tool_calls')->insertOrIgnore(['thread_id' => $waiter->id, 'call_id' => $callId, 'generation' => $waiter->runner_generation, 'tool' => 'wait_for_thread', 'created_at' => now(), 'updated_at' => now()]);

    $result = app(YakToolRouter::class)->handle($waiter, new YakToolCall($callId, 'wait_for_thread', ['thread' => $target->public_id]));

    if ($isMarkedPending && $result->isPending) {
        DB::table('thread_tool_calls')->where('thread_id', $waiter->id)->where('call_id', $callId)->update(['pending_at' => now()]);
    }

    return $result;
}

/** @return array<string, list<string>> the contents sent to the runner, by call id */
function mcpWaitAnswers(Thread $thread): array
{
    $answers = [];

    foreach (app(BrokerStreams::class)->commands('threads:' . $thread->id) as $command) {
        if ($command['type'] === 'tool_result') {
            $answers[$command['call_id']][] = $command['content'];
        }
    }

    return $answers;
}

/** @return array{0: bool, 1: string} */
function mcpWaitFromDevice(User $person, Thread $target): array
{
    $response = app(WaitForThread::class)->handle(new Request(['thread' => $target->public_id]), new ToolCaller($person, null, ToolSource::Device));

    return [$response->isError(), (string) $response->content()];
}

beforeEach(function () {
    Queue::fake();
    $this->ana = User::factory()->create();
    actAs($this->ana);
});

it('stores the wait of a thread, keeps one job chain going and answers once when the turn finishes', function () {
    $this->freezeSecond();
    [$waiter] = runningTurnFor();
    [$target, $run] = mcpWaitTarget();
    // A worker releases the lock of a unique job when the job starts.
    $pass = function (): void {
        Cache::lock(UniqueLock::getKey(new AnswerThreadWaitsJob))->forceRelease();
        app()->call([new AnswerThreadWaitsJob, 'handle']);
    };

    expect(mcpWaitCall($waiter, $target)->isPending)->toBeTrue()
        ->and(new AnswerThreadWaitsJob)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class);
    $row = DB::table('thread_tool_calls')->where('thread_id', $waiter->id)->sole();
    expect($row->waits_for_thread_id)->toBe($target->id)->and($row->wait_snapshot)->not->toBeNull()
        ->and($row->wait_until)->toBe(now()->addSeconds(90)->toDateTimeString());
    Queue::assertPushed(AnswerThreadWaitsJob::class, fn (AnswerThreadWaitsJob $job): bool => $job->queue === 'yak-interactive' && $job->delay !== null);

    $pass();
    expect(mcpWaitAnswers($waiter))->toBe([]);
    Queue::assertPushed(AnswerThreadWaitsJob::class, 2);

    $run->update(['turn_state' => TurnState::Completed]);
    $target->update(['result_summary' => 'Fixed the login bug.']);
    $pass();
    $pass();

    $answers = mcpWaitAnswers($waiter)[mcpWaitCallId('call-1')];
    expect($answers)->toHaveCount(1)->and($answers[0])->toContain('finished a turn', 'Fixed the login bug.');
    Queue::assertPushed(AnswerThreadWaitsJob::class, 2);
});

it('answers each open wait for its own reason: a question, a clarification round, lost access or the time limit', function () {
    [$waiter] = runningTurnFor();
    [$asking] = mcpWaitTarget();
    [$clarifying] = mcpWaitTarget();
    [$hidden, $hiddenRun] = mcpWaitTarget();
    [$busy] = mcpWaitTarget();
    foreach (['question' => $asking, 'round' => $clarifying, 'hidden' => $hidden, 'busy' => $busy] as $callId => $target) {
        mcpWaitCall($waiter, $target, $callId);
    }

    $asking->update(['open_questions' => [['questions' => [['text' => 'Which branch?', 'options' => []]]]]]);
    YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $clarifying->id]);
    $hidden->forceFill(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id])->save();
    $hiddenRun->update(['turn_state' => TurnState::Completed]);
    app()->call([new AnswerThreadWaitsJob, 'handle']);

    $answers = mcpWaitAnswers($waiter);
    expect(array_keys($answers))->toEqualCanonicalizing(array_map(mcpWaitCallId(...), ['question', 'round', 'hidden']))
        ->and($answers[mcpWaitCallId('question')][0])->toContain('asked a question', 'Which branch?')
        ->and($answers[mcpWaitCallId('round')][0])->toContain('asked a question', 'Which scope?')
        ->and($answers[mcpWaitCallId('hidden')][0])->toContain('There is no thread with that id that you may read')->not->toContain('finished a turn');

    $this->travel(91)->seconds();
    app()->call([new AnswerThreadWaitsJob, 'handle']);

    expect(mcpWaitAnswers($waiter)[mcpWaitCallId('busy')][0])->toContain('Still running. Call wait_for_thread again');
});

it('refuses to wait for itself, for a thread that waits on the caller and for a thread the caller may not read', function () {
    [$waiter] = runningTurnFor();
    [$target] = mcpWaitTarget();
    $private = Thread::factory()->private(User::factory()->create())->create();

    $self = mcpWaitCall($waiter, $waiter, 'self');
    expect($self->isError)->toBeTrue()->and($self->content)->toContain('cannot wait for itself')
        ->and(mcpWaitCall($waiter, $private, 'private')->content)->toContain('There is no thread with that id that you may read');

    // A wait of the target that ran out long ago does not block a new one the other way.
    mcpWaitCall($target, $waiter, 'stale', isMarkedPending: false);
    DB::table('thread_tool_calls')->where('call_id', mcpWaitCallId('stale'))->update(['waits_for_thread_id' => $waiter->id, 'wait_snapshot' => 'x', 'wait_until' => now()->subMinute(), 'pending_at' => now()->subMinutes(3)]);
    expect(mcpWaitCall($waiter, $target)->isPending)->toBeTrue();

    $mutual = mcpWaitCall($target, $waiter, 'mutual');
    expect($mutual->isError)->toBeTrue()->and($mutual->content)->toContain('would wait on each other');
});

it('answers a thread wait at once when the target is idle, asks a question or is closed', function () {
    [$waiter] = runningTurnFor();
    [$target, $run] = mcpWaitTarget();
    $expectAtOnce = function (string $callId, string $sentence) use ($waiter, $target): void {
        $result = mcpWaitCall($waiter, $target, $callId);

        expect($result->isPending)->toBeFalse($callId)->and($result->content)->toContain($sentence);
    };

    $run->update(['turn_state' => TurnState::Completed]);
    $expectAtOnce('idle', 'finished a turn');

    $run->update(['turn_state' => TurnState::Running]);
    YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $target->id]);
    $expectAtOnce('asking', 'asked a question');

    $target->update(Thread::factory()->closed()->make()->only(['status', 'closed_at', 'close_reason']));
    $expectAtOnce('closed', 'was closed');
});

it('waits at most 10 seconds from a device, and ends as soon as the target has something to say', function () {
    Sleep::fake(syncWithCarbon: true);
    [$target, $run] = mcpWaitTarget();

    $start = now();
    expect(mcpWaitFromDevice($this->ana, $target))->toBe([false, WaitForThread::STILL_RUNNING])
        ->and($start->diffInSeconds(now()))->toBeGreaterThanOrEqual(10)->toBeLessThan(15);

    Sleep::whenFakingSleep(fn () => $run->update(['turn_state' => TurnState::Completed]));
    expect(mcpWaitFromDevice($this->ana, $target)[1])->toContain('finished a turn');

    $start = now();
    [$isError, $text] = mcpWaitFromDevice($this->ana, $target);
    expect($isError)->toBeFalse()->and($text)->toContain('finished a turn')->not->toBe(WaitForThread::STILL_RUNNING)
        ->and($start->diffInSeconds(now()))->toBeLessThan(1);
});

it('closes the wait of an old generation once it expired, and sends no answer', function () {
    [$waiter] = runningTurnFor();
    [$target] = mcpWaitTarget();
    mcpWaitCall($waiter, $target);
    DB::table('thread_tool_calls')->where('thread_id', $waiter->id)->update(['generation' => 99]);
    $isOpen = fn (): bool => DB::table('thread_tool_calls')->where('thread_id', $waiter->id)->whereNull('answered_at')->exists();

    app()->call([new AnswerThreadWaitsJob, 'handle']);
    expect($isOpen())->toBeTrue();

    $this->travel(91)->seconds();
    app()->call([new AnswerThreadWaitsJob, 'handle']);

    expect($isOpen())->toBeFalse()->and(mcpWaitAnswers($waiter))->toBe([]);
});

it('answers the later waits when answering an earlier one throws', function () {
    [$waiter] = runningTurnFor();
    [$target] = mcpWaitTarget();
    mcpWaitCall($waiter, $target, 'first');
    mcpWaitCall($waiter, $target, 'second');
    DB::table('thread_tool_calls')->where('thread_id', $waiter->id)->update(['wait_until' => now()->subSecond()]);

    $answered = [];
    $answers = Mockery::mock(YakToolAnswers::class);
    $answers->shouldReceive('answer')->twice()->andReturnUsing(function (Thread $thread, string $callId) use (&$answered): void {
        $answered[] = $callId;

        if ($callId === mcpWaitCallId('first')) {
            throw new RuntimeException('The broker refused the channel.');
        }
    });

    (new AnswerThreadWaitsJob)->handle($answers, app(ActiveRequester::class));

    expect($answered)->toBe([mcpWaitCallId('first'), mcpWaitCallId('second')]);
});

it('schedules the answering job once a minute and not every few seconds', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains((string) $event->description, 'AnswerThreadWaitsJob'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('* * * * *')->and($events->first()->repeatSeconds)->toBeNull();
});
