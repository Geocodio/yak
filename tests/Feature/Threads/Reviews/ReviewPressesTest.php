<?php

use App\Actions\EnqueuePrReview;
use App\Channels\GitHub\AppService;
use App\Enums\ReviewFailureKind;
use App\Enums\ReviewSkipCode;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadVisibility;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadReviewsData;
use App\Jobs\RunYakReviewJob;
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Jobs\Threads\MergePullRequestJob;
use App\Jobs\Threads\ResumeDeepReviewJob;
use App\Jobs\Threads\ReviewPullRequestOnceJob;
use App\Jobs\Threads\StartReviewOfHeadJob;
use App\Models\ActionRun;
use App\Models\PrReviewSkip;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\PullRequests\ThreadPullRequestsPanel;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\Reviews\ReviewFixTurn;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\Reviews\ReviewLoopActions;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadEventWindow;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryThreadEventWindow;

require_once __DIR__ . '/../../../Support/ReviewLoopCaseHelpers.php';

beforeEach(function (): void {
    // A page request publishes the change of the thread; its window lives in Redis.
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    app()->forgetInstance(ThreadEventPublisher::class);
});

it('presses Fix everything, Continue and Review again only when they can do something', function (): void {
    Queue::fake();
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = loopCaseScenario();
    $finding = addressFinding($this->review, 'must_fix');
    $press = fn (string $action) => app(ReviewLoopActions::class)->run($this->thread->fresh(), loopCaseRow(), $action, $this->jane);
    $refusal = function (string $action, ?Closure $before = null) use ($press): ?string {
        return loopCaseProbe(function () use ($action, $before, $press): ?string {
            $before?->__invoke();
            $rows = [loopCaseRow()->getAttributes(), ReviewAddressItem::query()->count()];

            try {
                $press($action);
            } catch (ThreadActionRefused $refused) {
                expect([loopCaseRow()->getAttributes(), ReviewAddressItem::query()->count()])->toBe($rows);

                return $refused->getMessage();
            }

            return null;
        });
    };
    $limit = fn () => loopCaseReviewTask(TaskStatus::Failed, ['failure_kind' => ReviewFailureKind::UsageLimit, 'resets_at' => now()->addHour()]);
    $running = fn (TaskStatus $status) => fn () => loopCaseReviewTask($status);

    expect($refusal('continue'))->toBe('Yak is not stopped.')
        ->and($refusal('continue', $limit))->toBe('Claude is at its usage limit until ' . now()->addHour()->toDayDateTimeString() . ' UTC. Continue then.')
        ->and($refusal('continue', fn () => [$limit(), $this->travel(60)->minutes()]))->toBeNull()
        ->and($refusal('continue', fn () => [loopCaseRow()->update(['review_stopped_for' => 'usage_limit']), $this->thread->fresh()->update(['blocked_reason' => ThreadBlockReason::UsageLimit])]))->toBe('Claude is still at its usage limit. Continue after the reset.')
        ->and($refusal('review', fn () => loopCaseRow()->update(['review_fix_run_id' => loopCaseTurn($this->thread)->id])))->toBe('Yak is fixing. The next review starts when it is done.')
        ->and($refusal('review', fn () => ThreadTurnMessage::factory()->create(['task_run_id' => loopCaseTurn($this->thread, 'running')->id, 'kind' => TurnMessageKind::Prompt, 'source' => ReviewFixTurn::SOURCE, 'intent' => ReviewAddressFlow::INTENT_ADDRESS])))->toBe('Yak is fixing. The next review starts when it is done.')
        ->and($refusal('review', fn () => [$this->review->fresh()->delete(), YakTask::query()->where('mode', 'review')->delete(), Repository::query()->update(['pr_review_enabled' => true])]))->toBeNull()
        ->and($refusal('review', $running(TaskStatus::Pending)))->toBe('A review of this pull request is already running.')
        ->and($refusal('review', $running(TaskStatus::Running)))->toBe('A review of this pull request is already running.')
        ->and($refusal('review', fn () => $this->review->fresh()->update(['deep_review' => ['status' => 'running']])))->toBe('A review of this pull request is already running.');

    $state = fn (): array => [loopCaseRow()->review_stopped_for, loopCaseRow()->review_rounds];
    loopCaseRow()->update(['review_stopped_for' => 'failed', 'review_rounds' => 3]);
    Queue::fake();
    $press('review');
    expect($state())->toBe([null, 3]);
    Queue::assertPushed(StartReviewOfHeadJob::class, fn (StartReviewOfHeadJob $job): bool => $job->pullRequestUrl === LOOP_CASE_URL);
    Queue::assertNotPushed(AdvanceReviewLoopJob::class);

    // Fix everything asks for the finding that came back, and for no other one.
    loopCaseReturned($this->thread, $finding);
    addressFinding($this->review, 'should_fix');
    loopCaseRow()->update(['review_stopped_for' => 'returned', 'review_rounds' => 3]);
    $press('fix_all');
    expect($state())->toBe([null, null])
        ->and(ReviewAddressItem::query()->whereNotNull('request')->pluck('item_key')->all())->toBe(["finding:{$finding->id}"]);
    Queue::assertPushed(AdvanceReviewLoopJob::class);

    $this->actingAs(User::factory()->create())->postJson(route('threads.review-loop', $this->thread), ['repo' => 'acme/app', 'number' => 214, 'action' => 'review'])->assertRedirect();
    $this->thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->jane->id])->save();
    $this->actingAs(User::factory()->create())->postJson(route('threads.review-loop', $this->thread), ['repo' => 'acme/app', 'number' => 214, 'action' => 'fix_all'])->assertNotFound();
});

/** A scenario whose deep review is held until the usage limit resets. */
function loopCaseHeld(object $test): void
{
    ['thread' => $test->thread, 'jane' => $test->jane, 'review' => $test->review] = addressScenario();
    $test->review->update(['deep_review' => ['status' => 'pending', 'held' => ['account' => 'Shared', 'percent' => 91, 'until' => now()->addHour()->toIso8601String()]]]);
    YakTask::query()->whereKey($test->review->yak_task_id)->update(['status' => TaskStatus::Pending]);
    $test->task = YakTask::query()->findOrFail($test->review->yak_task_id);
}

it('queues the resume of a held deep review once, only for someone who drives the thread, and calls nobody', function (): void {
    Queue::fake();
    loopCaseHeld($this);
    $post = fn (User $person, int $number = 214) => $this->actingAs($person)->post(route('threads.reviews.resume-deep', [$this->thread, $number]), ['repo' => 'acme/app']);
    $shown = fn (User $viewer): array => ThreadReviewsData::for($this->thread, $viewer)['pullRequests'][0];
    $stranger = User::factory()->create();

    expect($shown($this->jane))->toMatchArray(['state' => 'deep_held', 'canResumeDeep' => true, 'resumeDeep' => null]);
    $this->thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->jane->id])->save();
    expect($shown($stranger)['canResumeDeep'])->toBeFalse();
    expect($post($stranger)->status())->toBe(404);
    Queue::assertNothingPushed();

    $post($this->jane)->assertRedirect();
    $post($this->jane);
    $post($this->jane, 999)->assertNotFound();
    Queue::assertPushed(ResumeDeepReviewJob::class, 1);
    Queue::assertNotPushed(RunYakReviewJob::class);
    expect(ActionRun::query()->where('kind', 'resume-deep:acme/app#214')->value('status'))->toBe('pending');

    ThreadRepository::query()->update(['pull_request_state' => 'merged']);
    expect($shown($this->jane)['canResumeDeep'])->toBeFalse();
    $this->review->update(['deep_review' => ['status' => 'running']]);
    $post($this->jane)->assertNotFound();
});

it('resumes with a one-shot override of the usage cap, past the lock of the waiting job, and only while still held', function (): void {
    Bus::fake();
    loopCaseHeld($this);
    $resume = function (): ActionRun {
        $run = ActionRuns::start($this->thread, 'resume-deep:acme/app#214', $this->jane);
        app()->call([new ResumeDeepReviewJob($run->id, 'acme/app', 214), 'handle']);

        return $run->refresh();
    };
    $lock = new UniqueLock(Cache::driver());
    expect($lock->acquire(new RunYakReviewJob($this->task)))->toBeTrue();

    expect($resume()->status)->toBe('done')
        ->and($this->review->refresh()->deep_review)->toMatchArray(['status' => 'pending', 'held' => null, 'usage_override' => true]);
    Bus::assertDispatched(RunYakReviewJob::class, fn (RunYakReviewJob $job): bool => $job->task->is($this->task));

    expect($resume())->status->toBe('failed')->message->toBe('The deep review is no longer held.');
    $this->review->update(['deep_review' => ['status' => 'pending', 'held' => ['percent' => 91]]]);
    $this->task->forceFill(['status' => TaskStatus::Success])->saveQuietly();
    expect($resume()->message)->toBe('The deep review is no longer held.');
    Bus::assertDispatchedTimes(RunYakReviewJob::class, 1);
});

it('reviews a pull request once, ignoring one reason and no other, for a person with write access', function (): void {
    ['thread' => $this->thread, 'jane' => $this->jane] = addressScenario(['pr_review_enabled' => false]);
    $this->jane->update(['github_id' => 501]);
    $repository = Repository::query()->where('slug', 'acme/app')->firstOrFail();
    YakTask::query()->where('mode', 'review')->delete();
    $this->pullRequest = [];
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('getPullRequest')->andReturnUsing(function ($installation, string $name): array {
        expect($name)->toBe('acme-org/app');

        return $this->pullRequest === null ? [] : array_replace_recursive([
            'number' => 214, 'html_url' => LOOP_CASE_URL, 'title' => 'Export', 'body' => '', 'draft' => false, 'user' => ['login' => 'jane', 'id' => 501, 'type' => 'User'],
            'head' => ['ref' => 'export', 'sha' => 'a41c9e2', 'repo' => ['full_name' => 'acme-org/app']], 'base' => ['ref' => 'main', 'sha' => 'b'],
        ], $this->pullRequest);
    });
    app()->instance(AppService::class, $github);
    $repository->update(['github_full_name' => 'acme-org/app']);
    $post = fn (User $person, int $number = 214) => $this->actingAs($person)->post(route('threads.reviews.once', [$this->thread, $number]), ['repo' => 'acme/app']);

    Queue::fake();
    $post($this->jane)->assertRedirect();
    $post($this->jane);
    $post($this->jane, 999)->assertNotFound();
    Queue::assertPushed(ReviewPullRequestOnceJob::class, 1);
    expect(ActionRun::query()->sole())->kind->toBe('review-once:acme/app#214')->status->toBe('pending');
    $this->thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->jane->id])->save();
    expect($post(User::factory()->create())->status())->toBe(404);
    Queue::assertPushed(ReviewPullRequestOnceJob::class, 1);
    Bus::fake();

    $once = function (array $pullRequest = [], string $access = 'write', ?Closure $before = null) use ($repository): array {
        return loopCaseProbe(function () use ($pullRequest, $access, $before, $repository): array {
            Cache::flush();
            $this->pullRequest = isset($pullRequest['nothing']) ? null : $pullRequest;
            $before?->__invoke();
            RemoteRead::put(GitHubWriteAccess::readKey($repository->fresh(), $this->jane), $access);
            $run = ActionRuns::start($this->thread, 'review-once:acme/app#214', $this->jane);
            app()->call([new ReviewPullRequestOnceJob($run->id, $this->jane->id, 'acme/app', 214), 'handle']);
            $context = YakTask::query()->where('mode', 'review')->value('context');

            return [$run->refresh()->message, $context === null ? null : json_decode((string) $context, true)['skip_bypass'], PrReviewSkip::query()->count()];
        });
    };
    $enabled = fn () => Repository::query()->update(['pr_review_enabled' => true]);
    $fork = ['head' => ['repo' => ['full_name' => 'outsider/app']]];
    $skipped = fn () => [$enabled(), PrReviewSkip::factory()->create(['pr_url' => LOOP_CASE_URL, 'code' => 'fork'])];
    $refused = fn (string $why): array => ["Yak will not review this pull request: {$why}.", null, 0];

    expect(loopCaseProbe(function () use ($repository): bool {
        RemoteRead::put(GitHubWriteAccess::readKey($repository->fresh(), $this->jane), 'write');
        $run = ActionRuns::start($this->thread, 'review-once:acme/app#214', $this->jane);
        $before = (int) $this->thread->fresh()->page_revision;
        app()->call([new ReviewPullRequestOnceJob($run->id, $this->jane->id, 'acme/app', 214), 'handle']);

        return (int) $this->thread->fresh()->page_revision > $before;
    }))->toBeTrue();

    expect($once())->toBe([null, 'review_disabled', 0])
        ->and($repository->fresh()->pr_review_enabled)->toBeFalse()
        ->and($once($fork, before: $skipped))->toBe([null, 'fork', 0])
        ->and($once($fork, 'read', $enabled))->toBe(['Only people with write access to the repository can start this review.', null, 0])
        ->and($once($fork))->toBe($refused('pull requests from forks are not reviewed'))
        ->and($once(['draft' => true]))->toBe($refused('draft PR'))
        ->and($once([...$fork, 'user' => ['login' => 'outsider', 'id' => 9]], before: $enabled))->toBe($refused('the author is not a linked Yak user and has no write access'))
        ->and($once(before: fn () => Repository::query()->update(['is_active' => false]))[0])->toStartWith('Yak will not review this pull request: ')
        ->and($once(['nothing' => true])[0])->toBe("GitHub didn't send the pull request.")
        ->and($once(before: fn () => Repository::query()->where('slug', 'acme/app')->update(['slug' => 'acme/renamed']))[0])->toBe('Yak does not know this repository.')
        ->and($once(before: fn () => app(EnqueuePrReview::class)->dispatch($repository->fresh(), app(AppService::class)->getPullRequest(42, 'acme-org/app', 214), 'full', null, ReviewSkipCode::ReviewDisabled))[0])->toBe('A review of this pull request is already queued.');

    $this->pullRequest = [...$fork, 'user' => ['login' => 'outsider', 'id' => 9]];
    $enabled();
    $pullRequest = app(AppService::class)->getPullRequest(42, 'acme-org/app', 214);
    $enqueue = app(EnqueuePrReview::class);
    expect($enqueue->skipCodes($repository->fresh(), $pullRequest))->toBe([ReviewSkipCode::Fork, ReviewSkipCode::AuthorNotAllowed])
        ->and($enqueue->dispatch($repository->fresh(), $pullRequest, 'full', null, ReviewSkipCode::Fork))->toBeNull()
        ->and(YakTask::query()->where('mode', 'review')->count())->toBe(0);
});

it('stops a running fix turn once GitHub has merged, and the loop stays stopped for that person', function (): void {
    Queue::fake();
    ['thread' => $thread, 'jane' => $jane, 'review' => $review] = loopCaseScenario();
    addressFinding($review, 'must_fix');
    loopCaseGitHub();
    app(ReviewLoop::class)->advance(LOOP_CASE_URL);
    $fixTurn = TaskRun::query()->sole();
    $row = loopCaseRow();
    $jane->forceFill([...User::factory()->withGitHub()->raw(), 'name' => 'Jane Cooper', 'email' => $jane->email, 'github_access_token' => 'gho_jane', 'github_access_token_expires_at' => null])->save();
    RemoteRead::put('merge-settings:acme/app', ['squash' => true, 'merge' => true, 'rebase' => false, 'deletesBranchOnMerge' => true]);
    expect(app(ThreadPullRequestsPanel::class)->build($thread->refresh(), $jane)['afterMerge']['staysOpenBecause'])->toBeNull();
    $turnWhenMerged = null;
    Http::fake([
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['viewerPermission' => 'WRITE', 'pullRequest' => ['id' => 'PR_214', 'state' => 'OPEN', 'isDraft' => false, 'headRefOid' => LOOP_CASE_SHA, 'mergeStateStatus' => 'CLEAN', 'reviewDecision' => null, 'viewerCanMergeAsAdmin' => false, 'baseRef' => ['branchProtectionRule' => null], 'latestOpinionatedReviews' => ['nodes' => []], 'comments' => ['nodes' => []], 'reviews' => ['nodes' => []], 'commits' => ['nodes' => []]]]]]),
        'api.github.com/repos/acme/app/pulls/214/merge' => function () use (&$turnWhenMerged, $fixTurn) {
            $turnWhenMerged = $fixTurn->fresh()->turn_state;

            return Http::response(['merged' => true]);
        },
    ]);

    $run = ActionRuns::start($thread, MergePullRequestJob::kindFor($row->id), $jane);
    (new MergePullRequestJob($run->id, $jane->id, $row->id, LOOP_CASE_SHA, null, false))->handle();

    expect($run->refresh()->result)->toMatchArray(['outcome' => 'merged', 'closesThread' => true])
        ->and($turnWhenMerged)->toBe(TurnState::Running)
        ->and($fixTurn->refresh())->turn_state->toBe(TurnState::Interrupted)->stopped_by_user_id->toBe($jane->id);
});
