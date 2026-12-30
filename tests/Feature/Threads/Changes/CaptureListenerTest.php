<?php

use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\ThreadDiffUpdated;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Jobs\Threads\FingerprintThreadCodeJob;
use App\Listeners\CaptureThreadDiff;
use App\Listeners\PublishDiffUpdated;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadDiff;
use App\Models\User;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ScriptedSandboxManager;

beforeEach(function () {
    ScriptedSandboxManager::repository();
    $this->thread = Thread::factory()->private(User::factory()->create())->create(['sandbox_state' => ThreadSandboxState::Running]);
    $this->run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);
});

it('captures when a turn completes or fails, also for a thread the signed-in person cannot see', function (string $handler, string $event) {
    Queue::fake();
    $this->actingAs(User::factory()->create());

    app(CaptureThreadDiff::class)->{$handler}(new $event($this->run));

    expect(ThreadDiff::query()->sole()->thread_id)->toBe($this->thread->id);
    Queue::assertNotPushed(FingerprintThreadCodeJob::class);
})->with([['handleCompleted', TurnCompleted::class], ['handleFailed', TurnFailed::class]]);

it('keeps the stored diff when there is nothing to read from', function (Closure $arrange) {
    $arrange->call($this);

    app(CaptureThreadDiff::class)->handleCompleted(new TurnCompleted($this->run));

    expect(ThreadDiff::query()->count())->toBe(0);
})->with([
    'a paused sandbox' => [fn () => $this->thread->update(['sandbox_state' => ThreadSandboxState::Paused])],
    'a stopped sandbox' => [fn () => $this->thread->update(['sandbox_state' => ThreadSandboxState::Stopped])],
    'a destroyed sandbox' => [fn () => $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed])],
    'another turn that is still running' => [fn () => TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Running])],
    'a run without a thread' => [fn () => $this->run->thread_id = null],
    'a thread that is gone' => [fn () => $this->run->thread_id = 999_999],
]);

it('takes a code fingerprint for a thread with API requests, and never fails the capture over it', function () {
    ThreadApiRequest::factory()->create(['thread_id' => $this->thread->id]);
    Queue::fake();

    app(CaptureThreadDiff::class)->handleCompleted(new TurnCompleted($this->run));

    Queue::assertPushed(FingerprintThreadCodeJob::class, fn (FingerprintThreadCodeJob $job): bool => $job->threadId === $this->thread->id);

    // The lookup of the API requests fails.
    DB::listen(fn (QueryExecuted $query) => str_contains($query->sql, 'thread_api_requests') ? throw new RuntimeException('Gone.') : null);
    app(CaptureThreadDiff::class)->handleCompleted(new TurnCompleted($this->run));

    expect(ThreadDiff::query()->count())->toBe(1);
});

it('runs queued, once per thread, when a turn ends', function () {
    $listener = app(CaptureThreadDiff::class);
    Event::fake();

    expect($listener)->toBeInstanceOf(ShouldQueue::class)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($listener->queue)->toBe('default')
        ->and($listener->uniqueId(new TurnCompleted($this->run)))->toBe("capture-thread-diff:{$this->thread->id}");

    Event::assertListening(TurnCompleted::class, [CaptureThreadDiff::class, 'handleCompleted']);
    Event::assertListening(TurnFailed::class, [CaptureThreadDiff::class, 'handleFailed']);
    Event::assertListening(ThreadDiffUpdated::class, PublishDiffUpdated::class);
});

it('tells open clients that the diff was replaced and only reports a failure to', function () {
    Exceptions::fake();
    $diff = ThreadDiff::factory()->for($this->thread)->create();
    $publisher = Mockery::mock(ThreadEventPublisher::class);
    $publisher->shouldReceive('append')->once()->with($this->thread->id, 'diff.updated', [])->andThrow(new RuntimeException('Redis is down.'));

    (new PublishDiffUpdated($publisher))->handle(new ThreadDiffUpdated($this->thread, $diff));

    Exceptions::assertReported(RuntimeException::class);
});
