<?php

use App\Enums\CoOwnerRequestStatus;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\Threads\OpenThreadPullRequestJob;
use App\Models\ActionRun;
use App\Models\CoOwnerRequest;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\PullRequests\PullRequestOpening;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadPublishGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    Queue::fake();
    $this->owner = User::factory()->create(['name' => 'Test person']);
    $this->thread = threadWithChanges($this->owner);
    $this->headers = phoneHeadersFor($this->owner);
    $this->path = appThreadPath($this->thread, '/pull-request');
});

/** Runs the queued opening job of a 202 answer and returns the run as it ended. */
function openedPullRequestRun($response): ActionRun
{
    $response->assertStatus(202)->assertJsonPath('status', 'opening');
    runPushedJobs(OpenThreadPullRequestJob::class);

    return ActionRun::query()->findOrFail($response->json('run.id'));
}

function pendingCoOwnerFor(Thread $thread): void
{
    $task = $thread->pullRequestTask();
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'root_task_id' => $task->rootTask()->id, 'status' => CoOwnerRequestStatus::Pending]);
}

function lastOpeningEvent(Thread $thread): ?string
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'thread')->latest('sequence')->firstOrFail()->payload['pullRequestOpening'];
}

it('opens a pull request once, in the background', function () {
    Http::preventStrayRequests();

    $first = $this->postJson($this->path, [], $this->headers)->assertStatus(202)->assertJsonPath('run.status', 'pending');
    Cache::flush();
    $this->postJson($this->path, [], $this->headers)->assertStatus(202)->assertJsonPath('run.id', $first->json('run.id'));
    Queue::assertNotPushed(CreatePullRequestJob::class);

    expect(openedPullRequestRun($first)->status)->toBe('done');
    openedPullRequestRun($this->postJson($this->path, [], $this->headers));

    Queue::assertPushed(CreatePullRequestJob::class, 1);
    expect(app(PullRequestOpening::class)->stateFor($this->thread)['state'])->toBe('opening')
        ->and(lastOpeningEvent($this->thread))->toBe('opening');
    ContractFixture::assertMatches('app', 'pull-request-opening', $first->json(), ['run.id', 'run.startedAt', 'run.finishedAt']);

    $this->thread->repositories()->where('repo', 'example/api')->update(['pull_request_number' => 41, 'pull_request_url' => 'https://github.com/example/api/pull/41']);
    $open = $this->postJson($this->path, [], $this->headers)->assertOk()->assertExactJson(['status' => 'open']);
    ContractFixture::assertMatches('app', 'pull-request-open', $open->json());
    Http::assertNothingSent();
});

it('claims an opening once, and again after a failure or a stale opening', function () {
    $opening = app(PullRequestOpening::class);
    $first = $this->thread->newQuery()->findOrFail($this->thread->id);
    $second = $this->thread->newQuery()->findOrFail($this->thread->id);

    expect($opening->claim($first))->toBeTrue()->and($opening->claim($second))->toBeFalse();

    foreach ([['failed', 30, true], ['opening', 601, true], ['opening', 599, false]] as [$state, $secondsAgo, $isClaimed]) {
        $this->thread->newQuery()->whereKey($this->thread->id)->update(['pull_request_opening_state' => $state, 'pull_request_opening_at' => now()->subSeconds($secondsAgo)]);

        expect($opening->claim($this->thread->fresh()))->toBe($isClaimed, "{$state} {$secondsAgo}");
    }
});

it('answers held while a co-owner decides', function () {
    pendingCoOwnerFor($this->thread);

    $response = $this->postJson($this->path, [], $this->headers)->assertOk()->assertExactJson(['status' => 'held']);

    Queue::assertNothingPushed();
    ContractFixture::assertMatches('app', 'pull-request-held', $response->json());
});

it('asks for the acknowledgement before it publishes a private thread', function () {
    $thread = threadWithChanges($this->owner, ['public_id' => 'a1b2c3d4', 'name' => 'private-work', 'visibility' => 'private']);
    $path = appThreadPath($thread, '/pull-request');

    $response = $this->postJson($path, [], $this->headers)->assertStatus(422)->assertJsonPath('error', 'validation_failed');
    expect($response->json('details.errors.acknowledged_private_publish'))->toContain(ThreadPublishGuard::MESSAGE);
    Queue::assertNothingPushed();
    ContractFixture::assertMatches('app', 'error-private-publish', $response->json());

    openedPullRequestRun($this->postJson($path, ['acknowledged_private_publish' => true], $this->headers));
    Queue::assertPushed(CreatePullRequestJob::class, 1);

    // Held and open answer without it.
    $held = threadWithChanges($this->owner, ['public_id' => 'e5f6a7b8', 'name' => 'held-work', 'visibility' => 'private']);
    pendingCoOwnerFor($held);
    $this->postJson(appThreadPath($held, '/pull-request'), [], $this->headers)->assertOk()->assertExactJson(['status' => 'held']);

    $thread->repositories()->where('repo', 'example/api')->update(['pull_request_number' => 41, 'pull_request_url' => 'https://github.com/example/api/pull/41']);
    $this->postJson($path, [], $this->headers)->assertOk()->assertExactJson(['status' => 'open']);
});

it('records the opening and its event together', function () {
    $this->mock(ThreadEventPublisher::class, fn ($mock) => $mock->shouldReceive('recordThreadState')->andThrow(new RuntimeException('event store down')));

    $run = openedPullRequestRun($this->postJson($this->path, [], $this->headers));

    expect($run->status)->toBe('failed')->and($run->message)->not->toContain('event store down')
        ->and(app(PullRequestOpening::class)->stateFor($this->thread))->toBeNull()
        ->and(ThreadEvent::query()->where('thread_id', $this->thread->id)->where('type', 'thread')->exists())->toBeFalse();
    Queue::assertNotPushed(CreatePullRequestJob::class);

    $this->app->singleton(ThreadEventPublisher::class);

    expect(openedPullRequestRun($this->postJson($this->path, [], $this->headers))->status)->toBe('done')
        ->and(lastOpeningEvent($this->thread))->toBe('opening');
    Queue::assertPushed(CreatePullRequestJob::class, 1);
});

it('releases the claim and fails the run when the job cannot be queued', function () {
    $first = $this->postJson($this->path, [], $this->headers)->assertStatus(202);
    $jobs = Queue::pushed(OpenThreadPullRequestJob::class);
    Queue::shouldReceive('push')->andThrow(new RuntimeException('redis down secret'));
    Queue::shouldReceive('connection')->andReturnSelf();
    $jobs->each->handle();

    $run = ActionRun::query()->findOrFail($first->json('run.id'));
    expect($run->status)->toBe('failed')->and($run->message)->not->toContain('redis down secret')
        ->and(app(PullRequestOpening::class)->stateFor($this->thread))->toBeNull()
        ->and(app(PullRequestOpening::class)->flag($this->thread->id))->toBeNull();

    Queue::clearResolvedInstances();
    Queue::fake();
    expect(openedPullRequestRun($this->postJson($this->path, [], $this->headers))->status)->toBe('done');
    Queue::assertPushed(CreatePullRequestJob::class, 1);
});

it('gives up when the thread row is locked', function () {
    $failingQuery = null;
    DB::beforeExecuting(function (string $query) use (&$failingQuery) {
        if ($failingQuery !== null && str_contains(str_replace(['"', '`'], '', $query), $failingQuery)) {
            throw lockWaitTimeout();
        }
    });

    foreach (['update threads set pull_request_opening_state', 'select event_sequence from threads'] as $locked) {
        $failingQuery = $locked;
        $run = openedPullRequestRun($this->postJson($this->path, [], $this->headers));

        expect($run->status)->toBe('failed', $locked)->and(app(PullRequestOpening::class)->stateFor($this->thread))->toBeNull();
    }

    Queue::assertNotPushed(CreatePullRequestJob::class);
});

it('refuses a thread with nothing to publish', function () {
    YakTask::query()->where('thread_id', $this->thread->id)->delete();

    $response = $this->postJson($this->path, [], $this->headers)->assertStatus(409)
        ->assertJsonPath('error', 'nothing_to_publish')
        ->assertJsonPath('message', 'This thread has no changes to publish yet.');
    ContractFixture::assertMatches('app', 'error-nothing-to-publish', $response->json());
});

it('clears the opening on success and keeps the reason on failure', function () {
    $task = $this->thread->pullRequestTask();
    $opening = app(PullRequestOpening::class);

    $opening->claim($this->thread);
    $opening->finish($task);
    expect($opening->stateFor($this->thread))->toBeNull()
        ->and(lastOpeningEvent($this->thread))->toBeNull();

    $opening->claim($this->thread);
    (new CreatePullRequestJob($task))->failed(new RuntimeException('GitHub PR creation failed: Validation Failed'));
    expect($opening->stateFor($this->thread))->toMatchArray(['state' => 'failed', 'error' => 'GitHub said: Validation Failed']);
});
