<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Enums\CoOwnerRequestStatus;
use App\Events\ThreadEventBroadcast;
use App\Exceptions\PullRequestHasNoChanges;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
use App\Jobs\Threads\OpenThreadPullRequestJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\PullRequests\PullRequestOpening;
use App\Services\Threads\PullRequests\ThreadRepositoryPullRequests;
use Illuminate\Bus\Batch;
use Illuminate\Bus\PendingBatch;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';
require_once __DIR__ . '/../../../Support/RepositoryPublishHelpers.php';

beforeEach(function () {
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 0);
});

/** @return array{0: Thread, 1: ThreadRepository, 2: YakTask} the primary has `$primaryFiles` changed files, acme/web is pushed */
function threadWithPushedExtra(int $primaryFiles = 0, array $web = []): array
{
    fakeAfterTurnCollaborators();
    scriptedGitSandbox();
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'default_branch' => 'main']);
    $thread = Thread::factory()->create(['repo' => 'acme/api', 'branch' => 'yak/rename', 'sandbox_state' => 'running']);
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/api', 'branch' => 'yak/rename']);
    $web = ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'branch' => 'yak/rename', 'last_pushed_sha' => PUBLISHED_SHA, ...$web]);
    ThreadDiff::factory()->for($thread)->create(['files_count' => $primaryFiles]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'branch_name' => 'yak/rename']);

    return [$thread, $web, $task];
}

function openByClick(Thread $thread): string
{
    return app(OpenPullRequest::class)->open($thread, User::factory()->create(), true);
}

it('opens the pull requests of the extra repositories in one batch when the primary has no changes', function (bool $hasBranch, ?string $ciStatus) {
    [$thread, $web, $task] = threadWithPushedExtra(web: ['ci_status' => $ciStatus]);

    if (! $hasBranch) {
        $task->update(['branch_name' => null]);
        $thread->repositories()->where('repo', 'acme/api')->update(['branch' => null]);
        $thread->update(['branch' => null]);
    }

    expect(openByClick($thread->refresh()))->toBe('opening')
        ->and(app(PullRequestOpening::class)->flag($thread->id))->toBe('opening');
    Bus::assertBatchCount(1);
    Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->map->threadRepositoryId->all() === [$web->id]);
    Queue::assertNotPushed(CreatePullRequestJob::class);
    Queue::assertNotPushed(OpenRepositoryPullRequestJob::class);
})->with([
    'a thread with a branch' => [true, null],
    'a thread without a branch' => [false, null],
    'an extra that already passed CI' => [true, 'passing'],
]);

it('still opens the pull request of a primary with changes', function () {
    [$thread] = threadWithPushedExtra(primaryFiles: 2);

    openByClick($thread);

    Queue::assertPushed(CreatePullRequestJob::class);
    Bus::assertNothingBatched();
});

it('says so when neither the primary nor an extra repository has something to publish', function () {
    [$thread] = threadWithPushedExtra(web: ['last_pushed_sha' => null]);
    scriptedGitSandbox(['rev-list' => '0']);

    expect(fn () => openByClick($thread))->toThrow(ThreadActionRefused::class, 'This thread has no changes to publish yet.')
        ->and(app(PullRequestOpening::class)->flag($thread->id))->toBeNull();
    Queue::assertNotPushed(CreatePullRequestJob::class);
});

it('gives the opening back when the jobs of the extra repositories cannot be queued', function () {
    [$thread] = threadWithPushedExtra();
    Bus::shouldReceive('batch')->andThrow(new RuntimeException('Redis is away'));

    expect(fn () => openByClick($thread))->toThrow(HttpException::class)
        ->and(app(PullRequestOpening::class)->flag($thread->id))->toBeNull();
});

it('keeps the failure of one extra repository on the thread after the others are done', function () {
    [$thread] = threadWithPushedExtra();
    app(PullRequestOpening::class)->claim($thread);
    app(ThreadRepositoryPullRequests::class)->openRequested($thread);

    Bus::assertBatched(function (PendingBatch $batch): bool {
        $batch->catchCallbacks()[0](Mockery::mock(Batch::class), new RuntimeException('GitHub PR creation failed: nope'));
        $batch->finallyCallbacks()[0]();

        return $batch->allowsFailures();
    });
    expect(app(PullRequestOpening::class)->stateFor($thread))->state->toBe('failed')->error->toBe('GitHub said: nope');
});

it('ends the opening once every extra repository has its pull request', function () {
    [$thread, $web] = threadWithPushedExtra();
    $github = Mockery::mock(GitHubAppService::class)->shouldIgnoreMissing();
    $github->shouldReceive('findOpenPullRequestForBranch')->andReturn(['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9', 'title' => 'Change']);
    app()->instance(GitHubAppService::class, $github);
    Queue::fake()->except(OpenRepositoryPullRequestJob::class);
    Bus::swap(Bus::getFacadeRoot()->dispatcher);
    app(PullRequestOpening::class)->claim($thread);

    app(ThreadRepositoryPullRequests::class)->openRequested($thread);

    expect($web->refresh()->pull_request_number)->toBe(9)->and(app(PullRequestOpening::class)->flag($thread->id))->toBeNull();
});

it('opens after a recovered push only the pull request that a failed push held back', function () {
    $thread = Thread::factory()->create(['branch' => 'yak/rename', 'unpushed_commits_error' => 'Could not push acme/web: timeout']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'branch_name' => 'yak/rename']);
    $pushed = $this->mock(EnsurePushedBranch::class);
    $pushed->shouldReceive('primaryHasCommitsAhead')->andReturn(true);
    $pushed->shouldReceive('otherBranchesInPrimary')->andReturn([]);
    $pushed->shouldReceive('pushPrimaryIfBehind')->andReturn(false);
    $opener = app(OpenPullRequest::class);

    $thread->unpushed_commits_error = null;
    $opener->openAfterRecoveredPush($thread);
    Queue::assertNotPushed(CreatePullRequestJob::class);

    $thread->unpushed_commits_error = 'Could not push acme/web: timeout';
    $opener->openAfterTurn($thread);
    $opener->openAfterRecoveredPush($thread);
    Queue::assertNotPushed(CreatePullRequestJob::class);

    $thread->unpushed_commits_error = null;
    $thread->save();
    $opener->openAfterRecoveredPush($thread);
    Queue::assertPushed(CreatePullRequestJob::class, 1);
});

/** @return array{0: Thread, 1: YakTask} */
function threadWithWork(): array
{
    $thread = Thread::factory()->create();

    return [$thread, YakTask::factory()->create(['thread_id' => $thread->id, 'branch_name' => 'yak/work'])];
}

function latestOpeningPayload(Thread $thread): ?string
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'thread')->latest('sequence')->firstOrFail()->payload['pullRequestOpening'];
}

it('marks the pull request as opening when the person asks for it', function () {
    $this->withoutVite();
    [$thread] = threadWithWork();

    $this->actingAs(User::factory()->create())->post(route('threads.pull-request.store', $thread))->assertRedirect();
    runPushedJobs(OpenThreadPullRequestJob::class);

    Queue::assertPushed(CreatePullRequestJob::class);
    expect(latestOpeningPayload($thread))->toBe('opening');
    $this->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('thread.pullRequestOpening.state', 'opening')
        ->where('thread.pullRequestOpening.error', null));
});

it('keeps the reason when the opening fails, and tells every open tab', function (string $message, string $shown) {
    Event::fake([ThreadEventBroadcast::class]);
    [$thread, $task] = threadWithWork();
    app(PullRequestOpening::class)->claim($thread);

    (new CreatePullRequestJob($task))->failed(new RuntimeException($message));

    expect(app(PullRequestOpening::class)->stateFor($thread))->toMatchArray(['state' => 'failed', 'error' => $shown])
        ->and(latestOpeningPayload($thread))->toBe('failed');
    Event::assertDispatchedTimes(ThreadEventBroadcast::class, 2);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $event): bool => $event->type === 'thread');
})->with([
    'GitHub refused' => ['GitHub PR creation failed: Validation Failed', 'GitHub said: Validation Failed'],
    'anything else stays private' => ['cURL error 28: timed out', 'Yak could not reach GitHub. Try again in a moment.'],
]);

it('says that the branch has no changes and keeps that out of the error tracker', function () {
    [$thread, $task] = threadWithWork();
    app(PullRequestOpening::class)->claim($thread);
    $exception = PullRequestHasNoChanges::for('yak/work', 'main');

    (new CreatePullRequestJob($task))->failed($exception);

    expect(app(PullRequestOpening::class)->stateFor($thread))->toMatchArray(['state' => 'failed', 'error' => 'The branch yak/work has no changes against main, so there is nothing to open a pull request for.'])
        ->and(app(ExceptionHandler::class)->shouldReport($exception))->toBeFalse();
});

it('clears a finished or released opening, and tells every open tab', function (bool $isRelease) {
    Event::fake([ThreadEventBroadcast::class]);
    [$thread, $task] = threadWithWork();
    $opening = app(PullRequestOpening::class);
    $claimedAt = now()->startOfSecond();
    $opening->claim($thread, $claimedAt);

    $isRelease ? $opening->release($thread, $claimedAt) : $opening->finish($task);

    expect($opening->stateFor($thread))->toBeNull()->and(latestOpeningPayload($thread))->toBeNull();
    Event::assertDispatchedTimes(ThreadEventBroadcast::class, 2);
})->with(['finished' => false, 'released' => true]);

it('lets one click at a time claim the opening, until the claim is older than ten minutes', function () {
    [$thread] = threadWithWork();
    $opening = app(PullRequestOpening::class);
    $first = now()->startOfSecond();

    expect($opening->claim($thread, $first))->toBeTrue()->and($opening->claim($thread))->toBeFalse();

    $this->travelTo($first->copy()->addSeconds(600));
    expect($opening->claim($thread))->toBeFalse()->and($opening->flag($thread->id))->toBe('opening');

    $this->travelTo($first->copy()->addSeconds(601));
    expect($opening->flag($thread->id))->toBeNull()->and($opening->claim($thread))->toBeTrue();

    $opening->release($thread, $first);
    expect($opening->flag($thread->id))->toBe('opening');
});

it('shows a failure for an hour and allows another try at once', function () {
    [$thread, $task] = threadWithWork();
    $opening = app(PullRequestOpening::class);
    $this->travelTo(now()->startOfSecond());
    $opening->claim($thread);
    $opening->finish($task, new RuntimeException('nope'));

    $this->travel(3600)->seconds();
    expect($opening->flag($thread->id))->toBe('failed');
    $this->travel(1)->seconds();
    expect($opening->flag($thread->id))->toBeNull()->and($opening->claim($thread))->toBeTrue();
});

it('leaves a pull request nobody asked for from the page alone', function () {
    [$thread, $task] = threadWithWork();

    app(PullRequestOpening::class)->finish($task, new RuntimeException('GitHub PR creation failed: nope'));

    expect(app(PullRequestOpening::class)->stateFor($thread))->toBeNull()
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'thread')->exists())->toBeFalse();
});

it('reports a pull request held for a co-owner', function () {
    [$thread, $task] = threadWithWork();
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'root_task_id' => $task->id, 'status' => CoOwnerRequestStatus::Pending]);

    expect(app(PullRequestOpening::class)->stateFor($thread))->toBe(['state' => 'held', 'error' => null, 'at' => null]);
});
