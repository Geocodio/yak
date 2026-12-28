<?php

use App\Enums\CoOwnerRequestStatus;
use App\Events\ThreadEventBroadcast;
use App\Exceptions\PullRequestHasNoChanges;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\Threads\OpenThreadPullRequestJob;
use App\Models\CoOwnerRequest;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\PullRequests\PullRequestOpening;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
    Queue::fake();
    $this->thread = Thread::factory()->create();
    $this->task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'branch_name' => 'yak/work']);
});

function latestThreadState(Thread $thread): array
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'thread')->latest('sequence')->firstOrFail()->payload;
}

it('marks the pull request as opening when the person asks for it', function () {
    $this->actingAs(User::factory()->create())->post(route('threads.pull-request.store', $this->thread))->assertRedirect();
    runPushedJobs(OpenThreadPullRequestJob::class);

    Queue::assertPushed(CreatePullRequestJob::class);
    expect(latestThreadState($this->thread)['pullRequestOpening'])->toBe('opening');

    $this->get("/threads/{$this->thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('thread.pullRequestOpening.state', 'opening')
        ->where('thread.pullRequestOpening.error', null));
});

it('broadcasts every opening change to the open tabs', function (Closure $change, int $broadcasts) {
    Event::fake([ThreadEventBroadcast::class]);

    $change(app(PullRequestOpening::class), $this->thread, $this->task);

    Event::assertDispatchedTimes(ThreadEventBroadcast::class, $broadcasts);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $event): bool => $event->type === 'thread');
})->with([
    'claim' => [fn (PullRequestOpening $opening, Thread $thread) => $opening->claim($thread), 1],
    'release' => [function (PullRequestOpening $opening, Thread $thread) {
        $claimedAt = now()->startOfSecond();
        $opening->claim($thread, $claimedAt);
        $opening->release($thread, $claimedAt);
    }, 2],
    'finish' => [function (PullRequestOpening $opening, Thread $thread, YakTask $task) {
        $opening->claim($thread);
        $opening->finish($task, new RuntimeException('GitHub PR creation failed: Validation Failed'));
    }, 2],
]);

it('clears the opening once the job is done', function () {
    $opening = app(PullRequestOpening::class);
    $opening->claim($this->thread);

    $opening->finish($this->task);

    expect($opening->stateFor($this->thread))->toBeNull()
        ->and(latestThreadState($this->thread)['pullRequestOpening'])->toBeNull();
});

it('keeps GitHub\'s reason when the job gives up', function () {
    app(PullRequestOpening::class)->claim($this->thread);

    (new CreatePullRequestJob($this->task))->failed(new RuntimeException('GitHub PR creation failed: Validation Failed'));

    expect(app(PullRequestOpening::class)->stateFor($this->thread))->toMatchArray(['state' => 'failed', 'error' => 'GitHub said: Validation Failed'])
        ->and(latestThreadState($this->thread)['pullRequestOpening'])->toBe('failed');
});

it('hides other errors behind a plain reason', function () {
    app(PullRequestOpening::class)->claim($this->thread);

    app(PullRequestOpening::class)->finish($this->task, new RuntimeException('cURL error 28: timed out'));

    expect(app(PullRequestOpening::class)->stateFor($this->thread)['error'])->toBe('Yak could not reach GitHub. Try again in a moment.');
});

it('says that the branch has no changes and keeps that out of the error tracker', function () {
    app(PullRequestOpening::class)->claim($this->thread);
    $exception = PullRequestHasNoChanges::for('yak/work', 'main');

    (new CreatePullRequestJob($this->task))->failed($exception);

    expect(app(PullRequestOpening::class)->stateFor($this->thread))->toMatchArray(['state' => 'failed', 'error' => 'The branch yak/work has no changes against main, so there is nothing to open a pull request for.'])
        ->and(app(ExceptionHandler::class)->shouldReport($exception))->toBeFalse();
});

it('leaves a pull request nobody asked for from the page alone', function () {
    app(PullRequestOpening::class)->finish($this->task, new RuntimeException('GitHub PR creation failed: nope'));

    expect(app(PullRequestOpening::class)->stateFor($this->thread))->toBeNull()
        ->and(ThreadEvent::query()->where('thread_id', $this->thread->id)->where('type', 'thread')->exists())->toBeFalse();
});

it('reports a pull request held for a co-owner', function () {
    CoOwnerRequest::factory()->create(['task_id' => $this->task->id, 'root_task_id' => $this->task->id, 'status' => CoOwnerRequestStatus::Pending]);

    expect(app(PullRequestOpening::class)->stateFor($this->thread))->toBe(['state' => 'held', 'error' => null, 'at' => null]);
});
