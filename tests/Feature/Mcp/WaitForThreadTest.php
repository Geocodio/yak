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

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ConnectionHelpers.php';

beforeEach(function () {
    Queue::fake();
    $this->ana = User::factory()->create();
    actAs($this->ana);
    [$this->waiter] = runningTurnFor();
    $this->target = Thread::factory()->create(['title' => 'Fix login bug', 'repo' => 'acme/widgets']);
    $this->run = TaskRun::factory()->create(['thread_id' => $this->target->id, 'turn_state' => TurnState::Running]);
});

/** Routes the call as the runner's call and returns the router's result. */
function waitCall(Thread $waiter, Thread $target, string $callId = '00000000-0000-4000-8000-000000000001'): YakToolResult
{
    DB::table('thread_tool_calls')->insertOrIgnore(['thread_id' => $waiter->id, 'call_id' => $callId, 'generation' => $waiter->runner_generation, 'tool' => 'wait_for_thread', 'created_at' => now(), 'updated_at' => now()]);

    return app(YakToolRouter::class)->handle($waiter, new YakToolCall($callId, 'wait_for_thread', ['thread' => $target->public_id]));
}

function markPending(Thread $waiter, string $callId = '00000000-0000-4000-8000-000000000001'): void
{
    DB::table('thread_tool_calls')->where('thread_id', $waiter->id)->where('call_id', $callId)->update(['pending_at' => now()]);
}

function waitAnswers(Thread $thread): array
{
    return array_values(array_filter(app(BrokerStreams::class)->commands('threads:' . $thread->id), fn (array $command): bool => $command['type'] === 'tool_result'));
}

function deviceWait(?User $person, Thread $target): array
{
    $response = app(WaitForThread::class)->handle(new Request(['thread' => $target->public_id]), new ToolCaller($person, null, ToolSource::Device));

    return [$response->isError(), (string) $response->content()];
}

it('stores the wait on the call of a thread and answers once the turn finishes', function () {
    expect(waitCall($this->waiter, $this->target)->isPending)->toBeTrue();
    markPending($this->waiter);
    $row = DB::table('thread_tool_calls')->where('thread_id', $this->waiter->id)->first();
    expect($row->waits_for_thread_id)->toBe($this->target->id)->and($row->wait_snapshot)->not->toBeNull()->and($row->wait_until)->not->toBeNull();

    app()->call([new AnswerThreadWaitsJob, 'handle']);
    expect(waitAnswers($this->waiter))->toBe([]);

    $this->run->update(['turn_state' => TurnState::Completed]);
    $this->target->update(['result_summary' => 'Fixed the login bug.']);
    app()->call([new AnswerThreadWaitsJob, 'handle']);
    app()->call([new AnswerThreadWaitsJob, 'handle']);

    $answers = waitAnswers($this->waiter);
    expect($answers)->toHaveCount(1)->and($answers[0]['content'] ?? json_encode($answers[0]))->toContain('finished a turn', 'Fixed the login bug.');
});

it('answers when the target opens a question', function () {
    waitCall($this->waiter, $this->target);
    markPending($this->waiter);
    $this->target->update(['open_questions' => [['questions' => [['text' => 'Which branch?', 'options' => []]]]]]);

    app()->call([new AnswerThreadWaitsJob, 'handle']);

    expect(json_encode(waitAnswers($this->waiter)))->toContain('asked a question', 'Which branch?');
});

it('answers that the thread is still running after the wait time', function () {
    waitCall($this->waiter, $this->target);
    markPending($this->waiter);

    $this->travel(91)->seconds();
    app()->call([new AnswerThreadWaitsJob, 'handle']);

    expect(json_encode(waitAnswers($this->waiter)))->toContain('Still running. Call wait_for_thread again');
});

it('answers the refusal of an unknown thread when the reader may no longer read the target', function () {
    waitCall($this->waiter, $this->target);
    markPending($this->waiter);
    $this->target->forceFill(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id])->save();
    $this->run->update(['turn_state' => TurnState::Completed]);

    app()->call([new AnswerThreadWaitsJob, 'handle']);

    expect(json_encode(waitAnswers($this->waiter)))->toContain('There is no thread with that id that you may read')->not->toContain('finished a turn');
});

it('refuses to wait for itself and for a thread that waits on the caller', function () {
    $self = waitCall($this->waiter, $this->waiter);
    expect($self->isError)->toBeTrue()->and($self->content)->toContain('cannot wait for itself');

    waitCall($this->waiter, $this->target);
    markPending($this->waiter);
    [$targetThread] = [$this->target];
    $mutual = waitCall($targetThread, $this->waiter, '00000000-0000-4000-8000-000000000002');

    expect($mutual->isError)->toBeTrue()->and($mutual->content)->toContain('would wait on each other');
});

it('refuses a thread the caller may not read, like an unknown thread', function () {
    $private = Thread::factory()->private(User::factory()->create())->create();

    $result = waitCall($this->waiter, $private);

    expect($result->content)->toContain('There is no thread with that id that you may read');
});

it('waits at most 10 seconds on a device wait for a thread that keeps running', function () {
    Sleep::fake(syncWithCarbon: true);

    $start = now();
    [$isError, $text] = deviceWait($this->ana, $this->target);

    expect($isError)->toBeFalse()->and($text)->toBe(WaitForThread::STILL_RUNNING)
        ->and($start->diffInSeconds(now()))->toBeGreaterThanOrEqual(10)->toBeLessThan(15);
});

it('lets a device wait end when the target changes during the wait', function () {
    Sleep::fake(syncWithCarbon: true);
    Sleep::whenFakingSleep(fn () => $this->run->update(['turn_state' => TurnState::Completed]));

    [, $text] = deviceWait($this->ana, $this->target);

    expect($text)->toContain('finished a turn');
});

it('does not let a stale wait of the target block a new wait', function () {
    waitCall($this->target, $this->waiter, '00000000-0000-4000-8000-0000000000aa');
    DB::table('thread_tool_calls')->where('call_id', '00000000-0000-4000-8000-0000000000aa')->update(['waits_for_thread_id' => $this->waiter->id, 'wait_snapshot' => 'x', 'wait_until' => now()->subMinute(), 'pending_at' => now()->subMinutes(3)]);

    expect(waitCall($this->waiter, $this->target)->isPending)->toBeTrue();
});

it('closes the wait of a thread that is gone or of an old generation once it expired, and scans it no more', function () {
    waitCall($this->waiter, $this->target);
    DB::table('thread_tool_calls')->where('thread_id', $this->waiter->id)->update(['pending_at' => now(), 'generation' => 99]);

    app()->call([new AnswerThreadWaitsJob, 'handle']);
    expect(DB::table('thread_tool_calls')->where('thread_id', $this->waiter->id)->whereNull('answered_at')->exists())->toBeTrue();

    $this->travel(91)->seconds();
    app()->call([new AnswerThreadWaitsJob, 'handle']);

    expect(DB::table('thread_tool_calls')->where('thread_id', $this->waiter->id)->whereNull('answered_at')->exists())->toBeFalse()
        ->and(waitAnswers($this->waiter))->toBe([]);
});

it('answers the later waits when answering an earlier one throws', function () {
    waitCall($this->waiter, $this->target, '00000000-0000-4000-8000-000000000001');
    waitCall($this->waiter, $this->target, '00000000-0000-4000-8000-000000000002');
    DB::table('thread_tool_calls')->where('thread_id', $this->waiter->id)->update(['pending_at' => now(), 'wait_until' => now()->subSecond()]);

    $answered = [];
    $answers = Mockery::mock(YakToolAnswers::class);
    $answers->shouldReceive('answer')->twice()->andReturnUsing(function (Thread $thread, string $callId) use (&$answered): void {
        $answered[] = $callId;

        if ($callId === '00000000-0000-4000-8000-000000000001') {
            throw new RuntimeException('The broker refused the channel.');
        }
    });

    (new AnswerThreadWaitsJob)->handle($answers, app(ActiveRequester::class));

    expect($answered)->toBe(['00000000-0000-4000-8000-000000000001', '00000000-0000-4000-8000-000000000002']);
});

it('answers a device wait at once when the target already finished a turn', function () {
    $this->run->update(['turn_state' => TurnState::Completed]);

    [$isError, $text] = deviceWait($this->ana, $this->target);

    expect($isError)->toBeFalse()->and($text)->toContain('finished a turn')->not->toBe(WaitForThread::STILL_RUNNING);
});

it('answers a thread wait at once when the target is idle, a question waits or it is closed', function () {
    $this->run->update(['turn_state' => TurnState::Completed]);

    $idle = waitCall($this->waiter, $this->target);

    expect($idle->isPending)->toBeFalse()->and($idle->content)->toContain('finished a turn');

    $this->run->update(['turn_state' => TurnState::Running]);
    YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);
    $asking = waitCall($this->waiter, $this->target, '00000000-0000-4000-8000-000000000002');

    expect($asking->isPending)->toBeFalse()->and($asking->content)->toContain('asked a question');
});

it('ends a wait when a clarification round opens on the target', function () {
    waitCall($this->waiter, $this->target);
    markPending($this->waiter);
    YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $this->target->id]);

    app()->call([new AnswerThreadWaitsJob, 'handle']);

    expect(json_encode(waitAnswers($this->waiter)))->toContain('asked a question')->toContain('Which scope?');
});

it('queues the next pass of the answering job five seconds later while waits are open, and never a second chain', function () {
    waitCall($this->waiter, $this->target);
    Queue::assertPushed(AnswerThreadWaitsJob::class, fn (AnswerThreadWaitsJob $job): bool => $job->queue === 'yak-interactive' && $job->delay !== null);

    // A worker releases the lock of a unique job when the job starts.
    $releaseLock = fn () => Cache::lock(UniqueLock::getKey(new AnswerThreadWaitsJob))->forceRelease();
    $releaseLock();
    markPending($this->waiter);
    app()->call([new AnswerThreadWaitsJob, 'handle']);
    Queue::assertPushed(AnswerThreadWaitsJob::class, 2);
    $releaseLock();

    $this->run->update(['turn_state' => TurnState::Completed]);
    app()->call([new AnswerThreadWaitsJob, 'handle']);
    Queue::assertPushed(AnswerThreadWaitsJob::class, 2);
    expect(new AnswerThreadWaitsJob)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class);
});

it('schedules the answering job once a minute and not every few seconds', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => $event->description === AnswerThreadWaitsJob::class || str_contains((string) $event->description, 'AnswerThreadWaitsJob'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('* * * * *')->and($events->first()->repeatSeconds)->toBeNull();
});
