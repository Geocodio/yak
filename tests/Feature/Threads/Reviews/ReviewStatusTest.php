<?php

use App\Channels\GitHub\AppService;
use App\Enums\ConflictFixState;
use App\Enums\ReviewFailureKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Http\Resources\ReviewStatusData;
use App\Http\Resources\ThreadReviewsData;
use App\Jobs\Threads\UpdateReviewCheckJob;
use App\Models\CiFailureClaim;
use App\Models\ClaudeAccount;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\PrReviewSkip;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\ReviewQuestionCard;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\PullRequests\PullRequestFacts;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Support\ReviewWording;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    fakeTurnCollaborators();
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
    $this->thread->update(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet']);
    $this->url = 'https://github.com/acme/app/pull/214';
    $this->row = fn (): ThreadRepository => ThreadRepository::query()->where('pull_request_url', $this->url)->firstOrFail();
    $this->status = fn (): array => ReviewStatusData::for(($this->row)());
    $this->review->update(['verdict' => 'Approve']);
});

it('says merged and closed before anything else', function (string $state): void {
    ($this->row)()->update(['pull_request_state' => $state]);

    expect(($this->status)())->toMatchArray(['key' => $state, 'tone' => 'idle']);
})->with(['merged', 'closed']);

it('says not reviewed when reviews are off, skipped or not started', function (): void {
    $repository = Repository::query()->where('slug', 'acme/app')->first();
    PrReview::query()->delete();
    $repository->update(['pr_review_enabled' => false]);
    expect(($this->status)()['key'])->toBe('off');

    $repository->update(['pr_review_enabled' => true]);
    expect(($this->status)()['key'])->toBe('not_reviewed');

    PrReviewSkip::query()->create(['pr_url' => $this->url, 'repo' => 'acme/app', 'pr_number' => 214, 'code' => 'draft', 'reason' => 'It is a draft', 'skipped_at' => now()->addMinute()]);
    expect(($this->status)())->toMatchArray(['key' => 'skipped', 'reason' => 'It is a draft']);
});

it('says reviewing while a review task runs', function (): void {
    YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/app', 'pr_url' => $this->url, 'status' => TaskStatus::Running]);

    expect(($this->status)())->toMatchArray(['key' => 'reviewing', 'tone' => 'work']);
});

it('says fixing while a fix turn is about to start, and keeps an open question beside it', function (): void {
    $asked = addressFinding($this->review, 'should_fix', ['is_question' => true]);
    addressFinding($this->review, 'must_fix');
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);
    ReviewQuestionCard::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $run->id, 'state' => 'open', 'steps' => [reviewStep("finding:{$asked->id}")]]);

    $status = ($this->status)();

    expect($status)->toMatchArray(['key' => 'fixing', 'tone' => 'work', 'hasOpenQuestion' => true])
        ->and($status['counts'])->toMatchArray(['questions' => 1, 'toFix' => 1, 'total' => 1]);
});

it('shows one status in every thread that holds the pull request, that of the thread that fixes it', function (): void {
    YakTask::query()->where('mode', '!=', TaskMode::Review)->update(['pr_url' => null]);
    addressFinding($this->review, 'must_fix');
    $other = addressPullRequest(Thread::factory()->create(['repo' => 'acme/app']), 214);

    expect(($this->status)()['key'])->toBe('fixing')
        ->and(ReviewStatusData::for($other))->toMatchArray(['key' => 'fixing', 'reason' => 'In another thread']);

    $this->thread->update(['open_questions' => ['Which format?']]);

    expect(($this->status)())->toMatchArray(['key' => 'blocked', 'reason' => 'The thread waits for an answer'])
        ->and(ReviewStatusData::for($other))->toMatchArray(['key' => 'blocked', 'reason' => 'In another thread'])
        ->and(ReviewStatusData::for($other)['counts']['toFix'])->toBe(1)
        ->and(app(ReviewLoop::class)->isActive($other->thread))->toBeFalse();
});

it('lists a teammate comment in every thread, and lets only the owner wait for the next review', function (): void {
    YakTask::query()->where('mode', '!=', TaskMode::Review)->update(['pr_url' => null]);
    $other = addressPullRequest(Thread::factory()->create(['repo' => 'acme/app']), 214);
    PrTeammateReviewThread::factory()->create(['pr_url' => $this->url, 'repo' => 'acme/app', 'pr_number' => 214, 'author_github_id' => 7001, 'author_permitted' => true]);
    $listed = fn (Thread $thread): array => array_column(ThreadReviewsData::for($thread, $this->jane)['tabs'][0]['items'], 'source');

    expect($listed($this->thread))->toBe(['teammate'])->and($listed($other->thread))->toBe(['teammate']);

    PrTeammateReviewThread::query()->delete();
    ThreadRepository::query()->update(['pull_request_head_sha' => str_repeat('b', 40), 'pull_request_head_moved_at' => now()->subHour()]);

    expect(app(ReviewLoop::class)->isActive($this->thread))->toBeTrue()
        ->and(app(ReviewLoop::class)->isActive($other->thread))->toBeFalse();
});

it('says in another thread when a stopped review waits in the thread that owns the pull request', function (ReviewFailureKind $kind, string $key): void {
    YakTask::query()->where('mode', '!=', TaskMode::Review)->update(['pr_url' => null]);
    $other = addressPullRequest(Thread::factory()->create(['repo' => 'acme/app']), 214);
    $child = addressPullRequest(Thread::factory()->create(['repo' => 'acme/app', 'parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id]), 214);
    YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/app', 'pr_url' => $this->url, 'status' => TaskStatus::Failed, 'failure_kind' => $kind, 'resets_at' => now()->addHour()]);

    expect(ReviewStatusData::for($other))->toMatchArray(['key' => $key, 'reason' => 'In another thread'])
        ->and(ReviewStatusData::for($child))->toMatchArray(['key' => $key, 'reason' => null]);
})->with([[ReviewFailureKind::UsageLimit, 'paused'], [ReviewFailureKind::Timeout, 'failed']]);

it('names what blocks a reviewed pull request in every thread that holds it', function (): void {
    YakTask::query()->where('mode', '!=', TaskMode::Review)->update(['pr_url' => null]);
    $other = addressPullRequest(Thread::factory()->create(['repo' => 'acme/app']), 214);
    ($this->row)()->update(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'blocked', 'pull_request_review_decision' => 'review_required', 'pull_request_required_approvals' => 1]);

    expect(ReviewStatusData::for($other->fresh()))->toMatchArray(['key' => 'reviewed', 'tone' => 'you', 'reason' => null, 'blockers' => [['kind' => 'approval', 'name' => null]]]);
});

it('says resolving while Yak fixes a merge conflict', function (): void {
    ($this->row)()->update(['conflict_fix_state' => ConflictFixState::Noticed]);

    expect(($this->status)()['key'])->toBe('resolving');
});

it('says checking the fixes until the server has finished the fix turn', function (): void {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);
    ($this->row)()->update(['review_fix_run_id' => $run->id]);

    expect(($this->status)()['key'])->toBe('checking');
});

it('says needs_you with both counts for a question and a stuck item', function (): void {
    $asked = addressFinding($this->review, 'should_fix', ['is_question' => true]);
    $held = addressFinding($this->review, 'must_fix');
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);
    ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $run->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => "finding:{$held->id}", 'status' => 'held']);
    ReviewQuestionCard::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $run->id, 'state' => 'open', 'steps' => [reviewStep("finding:{$asked->id}")]]);

    expect(($this->status)())->toMatchArray(['key' => 'needs_you', 'tone' => 'you'])
        ->and(($this->status)()['counts'])->toMatchArray(['questions' => 1, 'stuck' => 1]);
});

it('counts a question only while its finding is open, and gives the real number of the review', function (): void {
    $fixed = addressFinding($this->review, 'must_fix', ['resolution_status' => 'fixed']);
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);
    ReviewQuestionCard::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $run->id, 'state' => 'open', 'steps' => [reviewStep("finding:{$fixed->id}")]]);
    $this->review->update(['dismissed_at' => now()]);
    addressReview(214, ['verdict' => 'Approve']);
    ($this->row)()->update(['review_rounds' => 0]);

    expect(($this->status)()['counts'])->toMatchArray(['questions' => 0, 'round' => 2]);
});

it('says needs_you at the round limit, with the open items as stuck', function (): void {
    addressFinding($this->review, 'must_fix');
    ($this->row)()->update(['review_rounds' => 8, 'review_stopped_for' => 'rounds']);

    expect(($this->status)())->toMatchArray(['key' => 'needs_you', 'stop' => ['reason' => 'rounds', 'count' => 1, 'rounds' => 8]])
        ->and(($this->status)()['counts']['stuck'])->toBe(1);
});

it('counts a finding that raises an asked one again as waiting for the answer', function (): void {
    $asked = addressFinding($this->review, 'should_fix', ['resolution_status' => 'still_outstanding']);
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);
    ReviewQuestionCard::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $run->id, 'state' => 'open', 'steps' => [reviewStep("finding:{$asked->id}")]]);
    $second = addressFinding($this->review, 'should_fix', ['repeats_finding_id' => $asked->id]);
    addressFinding($this->review, 'should_fix', ['repeats_finding_id' => $second->id]);
    ($this->row)()->update(['review_rounds' => 8, 'review_stopped_for' => 'rounds']);

    expect(($this->status)())->toMatchArray(['key' => 'needs_you', 'stop' => null])
        ->and(($this->status)()['counts'])->toMatchArray(['questions' => 1, 'stuck' => 0]);
});

it('leaves what a running turn has taken up out of the count, and counts a problem once', function (): void {
    $first = addressFinding($this->review, 'must_fix', ['resolution_status' => 'still_outstanding']);
    $again = addressFinding($this->review, 'must_fix', ['repeats_finding_id' => $first->id]);
    $other = addressFinding($this->review, 'must_fix');
    ($this->row)()->update(['review_rounds' => 8, 'review_stopped_for' => 'rounds']);

    expect(($this->status)()['stop']['count'])->toBe(2)
        ->and(($this->status)()['counts']['stuck'])->toBe(2);

    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Running]);
    $takeUp = fn (PrReviewFinding $finding) => ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $run->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => "finding:{$finding->id}", 'status' => 'fixing']);
    $takeUp($again);

    expect(($this->status)())->toMatchArray(['key' => 'needs_you', 'stop' => ['reason' => 'rounds', 'count' => 1, 'rounds' => 8]]);

    $takeUp($other);

    expect(($this->status)()['key'])->toBe('fixing');
});

it('says blocked when a person stopped the loop', function (): void {
    addressFinding($this->review, 'must_fix');
    ($this->row)()->update(['review_stopped_for' => 'person']);

    expect(($this->status)())->toMatchArray(['key' => 'blocked', 'reason' => 'Stopped by a person']);
});

it('says paused at a usage limit and failed otherwise', function (): void {
    $task = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/app', 'pr_url' => $this->url, 'status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::UsageLimit, 'resets_at' => now()->addHour()]);

    expect(($this->status)())->toMatchArray(['key' => 'paused', 'tone' => 'you'])
        ->and(($this->status)()['at'])->not->toBeNull();

    $task->update(['failure_kind' => ReviewFailureKind::Timeout, 'resets_at' => null]);

    expect(($this->status)()['key'])->toBe('failed');
});

it('says reply when a won\'t fix reply waits for a person', function (): void {
    ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => 'thread:9', 'kind' => 'teammate_thread', 'source' => 'teammate', 'status' => 'wont_fix', 'reply_status' => 'ready', 'reply_body' => 'It stays.']);

    expect(($this->status)())->toMatchArray(['key' => 'reply'])
        ->and(($this->status)()['counts']['replies'])->toBe(1);
});

it('says unreviewed commits with the time of the next review when the head moved', function (): void {
    ($this->row)()->update(['pull_request_head_sha' => str_repeat('b', 40), 'pull_request_head_moved_at' => now()]);

    expect(($this->status)())->toMatchArray(['key' => 'unreviewed_commits', 'tone' => 'idle'])
        ->and(($this->status)()['at'])->not->toBeNull()
        ->and(($this->status)()['counts']['newCommits'])->toBe(1);
});

it('keeps fixing when new commits arrive during a fix turn', function (): void {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);
    ($this->row)()->update(['review_fix_run_id' => $run->id, 'pull_request_head_sha' => str_repeat('b', 40)]);

    expect(($this->status)()['key'])->toBe('checking');
});

it('says ready when nothing is open and everything is in, and reviewed with the first thing missing', function (): void {
    ($this->row)()->update(['ci_status' => 'passing']);
    expect(($this->status)())->toMatchArray(['key' => 'ready', 'tone' => 'good', 'blockers' => []]);

    ($this->row)()->update(['ci_status' => 'failing']);
    expect(($this->status)())->toMatchArray(['key' => 'reviewed', 'blockers' => [['kind' => 'checks', 'name' => null]]]);

    ($this->row)()->update(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'dirty']);
    expect(($this->status)()['blockers'])->toBe([['kind' => 'conflict', 'name' => null]]);

    ($this->row)()->update(['pull_request_mergeable_state' => 'blocked']);
    expect(($this->status)()['blockers'])->toBe([['kind' => 'approval', 'name' => null]]);
});

it('names each failed check with its page on GitHub, and leaves out the checks that passed and the review of Yak itself', function (): void {
    ($this->row)()->update(['ci_status' => 'failing', 'ci_checks' => [
        ['name' => 'tests', 'state' => 'failing', 'url' => 'https://github.com/acme/app/actions/runs/1/job/2'],
        ['name' => 'lint', 'state' => 'passing', 'url' => 'https://github.com/acme/app/actions/runs/1/job/3'],
        ['name' => ReviewWording::CHECK_NAME, 'state' => 'failing', 'url' => null],
        ['name' => 'phpstan', 'state' => 'failing'],
    ]]);

    expect(($this->status)()['blockers'])->toBe([
        ['kind' => 'checks', 'name' => 'tests', 'url' => 'https://github.com/acme/app/actions/runs/1/job/2'],
        ['kind' => 'checks', 'name' => 'phpstan', 'url' => "{$this->url}/checks"],
    ]);
});

it('names the fix of a failed check in another thread, and links its thread only for a viewer who can open it', function (): void {
    $fix = YakTask::factory()->running()->create(['repo' => 'acme/app', 'source' => 'ci-failure', 'thread_id' => Thread::factory()->create(['repo' => 'acme/app'])]);
    CiFailureClaim::factory()->create(['repo' => 'acme/app', 'job_name' => 'audit', 'yak_task_id' => $fix->id]);
    ($this->row)()->update(['ci_status' => 'failing', 'ci_checks' => [['name' => 'audit', 'state' => 'failing', 'testClasses' => []]]]);
    $this->actingAs($this->jane);
    $fixShown = fn (): ?array => ($this->status)()['blockers'][0]['fix'] ?? null;

    expect($fixShown())->toMatchArray(['state' => 'working', 'number' => null, 'isAwaited' => false])
        ->and($fixShown()['url'])->toContain($fix->thread->public_id);

    $fix->thread->update(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id]);
    expect($fixShown())->toMatchArray(['state' => 'working', 'url' => null]);

    $fix->update(['pr_url' => 'https://github.com/acme/app/pull/9', 'pr_number' => 9]);
    expect($fixShown())->toMatchArray(['state' => 'open', 'number' => 9, 'url' => 'https://github.com/acme/app/pull/9'])
        ->and(($this->status)()['tone'])->toBe('you');

    ($this->row)()->forceFill(['waiting_on_default_branch_at' => now(), 'awaited_fix_task_ids' => [$fix->id]])->save();
    $fix->update(['pr_merged_at' => now()]);
    expect($fixShown())->toMatchArray(['state' => 'merged', 'isAwaited' => true])
        ->and(($this->status)()['tone'])->toBe('work');
});

it('reads the link of one fix once, however many checks it covers', function (): void {
    $fix = YakTask::factory()->running()->create(['repo' => 'acme/app', 'source' => 'ci-failure', 'thread_id' => Thread::factory()->create(['repo' => 'acme/app'])]);
    CiFailureClaim::factory()->count(5)->sequence(fn ($sequence): array => ['job_name' => "shard {$sequence->index}"])->create(['repo' => 'acme/app', 'yak_task_id' => $fix->id]);
    $this->actingAs($this->jane);
    $queries = function (int $shards): int {
        ($this->row)()->update(['ci_status' => 'failing', 'ci_checks' => array_map(fn (int $shard): array => ['name' => "shard {$shard}", 'state' => 'failing', 'testClasses' => []], range(0, $shards - 1))]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        expect(array_filter(array_column(($this->status)()['blockers'], 'fix')))->toHaveCount($shards);

        return count(DB::getQueryLog());
    };

    expect($queries(5))->toBe($queries(1));
});

it('stays reviewed while CI runs, and names CI after what a person must fix', function (): void {
    ($this->row)()->update(['ci_status' => 'running']);
    expect(($this->status)())->toMatchArray(['key' => 'reviewed', 'blockers' => [['kind' => 'checks_running', 'name' => null]]]);

    ($this->row)()->update(['pull_request_mergeable_state' => 'dirty']);
    expect(array_column(($this->status)()['blockers'], 'kind'))->toBe(['conflict', 'checks_running']);
});

it('stays reviewed with a teammate blocker while a teammate has not answered', function (): void {
    ($this->row)()->update(['ci_status' => 'passing', 'pull_request_requested_reviewers' => ['priya']]);

    expect(($this->status)())->toMatchArray(['key' => 'reviewed', 'blockers' => [['kind' => 'teammate', 'name' => 'priya']]]);
});

it('puts the status on every pull request and every tab without an outside call', function (): void {
    Http::preventStrayRequests();
    addressFinding($this->review, 'must_fix');

    $reviews = ThreadReviewsData::for($this->thread, $this->jane);

    expect($reviews['pullRequests'][0]['status']['key'])->toBe('fixing')
        ->and($reviews['tabs'][0]['status'])->toBe($reviews['pullRequests'][0]['status']);
});

it('offers a review again when the thread has a pull request task', function (): void {
    YakTask::query()->where('thread_id', $this->thread->id)->update(['pr_url' => null, 'pr_number' => null]);
    ($this->row)()->update(['role' => 'primary']);
    expect(ThreadReviewsData::for($this->thread, $this->jane)['pullRequests'][0]['canRequestReview'])->toBeTrue();
});

it('words the check without a failure, counts or times', function (string $key, string $status, ?string $conclusion): void {
    $check = ReviewWording::checkFor($key);

    expect($check)->toMatchArray(['status' => $status, 'conclusion' => $conclusion])
        ->and($check['title'] . $check['summary'])->not->toMatch('/\d/');
})->with([
    ['reviewing', 'in_progress', null],
    ['fixing', 'in_progress', null],
    ['ready', 'completed', 'success'],
    ['reviewed', 'completed', 'success'],
    ['needs_you', 'completed', 'neutral'],
    ['reply', 'completed', 'neutral'],
    ['blocked', 'completed', 'neutral'],
    ['failed', 'completed', 'neutral'],
    ['paused', 'completed', 'neutral'],
]);

it('queues the check job only when the status key or the head changed, with the deep review off', function (): void {
    ($this->row)()->update(['ci_status' => 'passing']);
    UpdateReviewCheckJob::dispatchWhenChanged(($this->row)());
    Queue::assertPushed(UpdateReviewCheckJob::class, 1);

    useGitHubAppKey();
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/check-runs' => Http::response(['id' => 77])]);
    (new UpdateReviewCheckJob($this->url))->handle(app(AppService::class), app(ReviewLoop::class));

    Http::assertSent(fn ($request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/check-runs') && $request->data()['name'] === 'Yak check' && $request['conclusion'] === 'success' && $request['head_sha'] === 'a41c9e2000000000000000000000000000000000');

    UpdateReviewCheckJob::dispatchWhenChanged(($this->row)());
    Queue::assertPushed(UpdateReviewCheckJob::class, 1);

    ($this->row)()->update(['pull_request_head_sha' => str_repeat('b', 40)]);
    UpdateReviewCheckJob::dispatchWhenChanged(($this->row)());
    Queue::assertPushed(UpdateReviewCheckJob::class, 1);
});

it('updates the same check run when the status changes on the same head', function (): void {
    ($this->row)()->update(['ci_status' => 'passing']);
    useGitHubAppKey();
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/check-runs' => Http::response(['id' => 77]), 'api.github.com/repos/acme/app/check-runs/77' => Http::response([])]);
    (new UpdateReviewCheckJob($this->url))->handle(app(AppService::class), app(ReviewLoop::class));

    addressFinding($this->review, 'must_fix');
    (new UpdateReviewCheckJob($this->url))->handle(app(AppService::class), app(ReviewLoop::class));

    Http::assertSent(fn ($request): bool => $request->method() === 'PATCH' && str_ends_with($request->url(), '/check-runs/77') && $request['status'] === 'in_progress' && $request['name'] === 'Yak check');
});

it('queues the check again when only its conclusion changed', function (): void {
    ($this->row)()->update(['ci_status' => 'passing']);
    $this->review->update(['deep_review' => ['status' => 'failed']]);
    useGitHubAppKey();
    Http::fake([...gitHubTokenFake(), 'api.github.com/*' => Http::response(['id' => 77])]);
    $key = ReviewStatusData::for(($this->row)())['key'];
    (new UpdateReviewCheckJob($this->url))->handle(app(AppService::class), app(ReviewLoop::class));
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'check-runs') && $request->data()['conclusion'] === 'neutral');

    $this->review->update(['deep_review' => null]);

    expect(ReviewStatusData::for(($this->row)())['key'])->toBe($key);
    UpdateReviewCheckJob::dispatchWhenChanged(($this->row)());
    Queue::assertPushed(UpdateReviewCheckJob::class, 1);
});

it('posts no check for a head nobody reviewed, even when the loop stopped', function (): void {
    ($this->row)()->update(['review_rounds' => 8, 'review_stopped_for' => 'rounds', 'pull_request_head_sha' => str_repeat('b', 40)]);
    addressFinding($this->review, 'must_fix');
    useGitHubAppKey();
    Http::fake([...gitHubTokenFake(), 'api.github.com/*' => Http::response(['id' => 1])]);

    UpdateReviewCheckJob::dispatchWhenChanged(($this->row)());
    Queue::assertNotPushed(UpdateReviewCheckJob::class);
    (new UpdateReviewCheckJob($this->url))->handle(app(AppService::class), app(ReviewLoop::class));

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'check-runs'));
});

it('passes the check only for a clean review', function (): void {
    $check = ReviewWording::checkFor('reviewed', false);

    expect($check['conclusion'])->toBe('neutral')
        ->and(ReviewWording::checkFor('ready', true)['conclusion'])->toBe('success');

    ($this->row)()->update(['ci_status' => 'passing']);
    addressFinding($this->review, 'should_fix');
    ($this->row)()->update(['review_rounds' => 8, 'review_stopped_for' => 'rounds']);
    $this->review->update(['deep_review' => ['status' => 'failed']]);
    useGitHubAppKey();
    Http::fake([...gitHubTokenFake(), 'api.github.com/*' => Http::response(['id' => 1])]);
    (new UpdateReviewCheckJob($this->url))->handle(app(AppService::class), app(ReviewLoop::class));

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'check-runs') && $request->data()['conclusion'] === 'neutral');
});

it('reads the status from the row of the thread that holds the pull request', function (): void {
    $other = Thread::factory()->create(['repo' => 'acme/app', 'visibility' => 'private']);
    ($this->row)()->newQuery()->whereKey(($this->row)()->id)->update(['id' => 99]);
    ThreadRepository::factory()->for($other)->changes()->withPullRequest(214)->create(['repo' => 'acme/app', 'pull_request_url' => $this->url, 'review_stopped_for' => 'rounds', 'pull_request_head_sha' => 'a41c9e2000000000000000000000000000000000']);
    addressFinding($this->review, 'must_fix');

    $reviews = ThreadReviewsData::for($this->thread, $this->jane);

    expect($reviews['pullRequests'][0]['status']['key'])->toBe('fixing')
        ->and($reviews['tabs'][0]['status']['key'])->toBe('fixing');
});

it('counts an item as stuck only while its last word is held', function (Closure $settle): void {
    $finding = addressFinding($this->review, 'must_fix');
    $plan = fn (string $status) => ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed])->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => "finding:{$finding->id}", 'status' => $status]);
    $plan('held');
    expect(($this->status)()['counts']['stuck'])->toBe(1);

    $settle($plan, $finding);

    expect(($this->status)()['counts']['stuck'])->toBe(0);
})->with([
    'dismissed' => [fn (Closure $plan, $finding) => $plan('wont_fix')],
    'found fixed later' => [fn (Closure $plan, $finding) => $finding->update(['resolution_status' => 'fixed'])],
]);

it('offers the start on a pull request from before the loop that Yak did not open', function (): void {
    addressFinding($this->review, 'must_fix');
    ($this->row)()->forceFill(['pull_request_opened_by_yak' => false, 'pull_request_head_moved_at' => null])->saveQuietly();

    expect(($this->status)())->toMatchArray(['key' => 'blocked', 'reason' => null]);

    ($this->row)()->update(['review_acted_at' => now()]);
    expect(($this->status)()['key'])->toBe('fixing');
});

it('counts only a reply that a person can post, and names who it is to', function (): void {
    $attributes = ['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'reply_status' => 'ready', 'reply_body' => 'Fixed in b9dcb8d.'];
    User::factory()->create(['name' => 'Priya Shah', 'github_login' => 'Priya-Shah']);
    $finding = addressFinding($this->review, 'should_fix', ['resolution_status' => 'fixed']);
    ReviewAddressItem::factory()->create([...$attributes, 'item_key' => "finding:{$finding->id}", 'status' => 'handled']);
    ($this->row)()->update(['ci_status' => 'passing']);

    expect(($this->status)())->toMatchArray(['key' => 'ready'])
        ->and(($this->status)()['counts']['replies'])->toBe(0);

    $teammate = [...$attributes, 'item_key' => 'thread:9', 'kind' => 'teammate_thread', 'source' => 'teammate', 'author_login' => 'priya-shah'];
    ReviewAddressItem::factory()->create([...$teammate, 'status' => 'wont_fix']);

    expect(($this->status)())->toMatchArray(['key' => 'reply', 'tone' => 'you'])
        ->and(($this->status)()['people'])->toMatchArray(['replyTo' => ['Priya'], 'isDecline' => true]);

    ReviewAddressItem::factory()->create([...$teammate, 'status' => 'fixed', 'reply_status' => 'posted']);
    expect(($this->status)()['key'])->toBe('ready');
});

it('is ready when Yak settled a finding that a later review still lists as open', function (): void {
    $finding = addressFinding($this->review, 'should_fix', ['resolution_status' => 'still_outstanding']);
    ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => "finding:{$finding->id}", 'status' => 'handled']);

    expect(($this->status)())->toMatchArray(['key' => 'ready', 'blockers' => []]);
});

it('is ready when only nits are open and Yak settled an item', function (): void {
    $nit = addressFinding($this->review, 'consider');
    ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => "finding:{$nit->id}", 'status' => 'handled']);

    expect(($this->status)())->toMatchArray(['key' => 'ready', 'blockers' => []]);
});

it('is not ready when no thread of Yak\'s works on the open findings', function (): void {
    addressFinding($this->review, 'must_fix');
    YakTask::query()->where('thread_id', $this->thread->id)->update(['targets_external_pr' => true]);

    expect(($this->status)())->toMatchArray(['key' => 'reviewed', 'blockers' => [['kind' => 'findings', 'name' => null]]]);
});

it('asks for a reviewer when GitHub wants an approval, also while CI runs', function (): void {
    ($this->row)()->update(['ci_status' => 'running', 'pull_request_mergeable_state' => 'blocked', 'pull_request_review_decision' => 'review_required', 'pull_request_required_approvals' => 1]);

    expect(($this->status)())->toMatchArray(['key' => 'reviewed', 'tone' => 'you'])
        ->and(array_column(($this->status)()['blockers'], 'kind'))->toBe(['approval', 'checks_running'])
        ->and(($this->status)()['people'])->toMatchArray(['canAssign' => false, 'approvalsNeeded' => 1]);

    $priya = User::factory()->create(['name' => 'Priya Shah', 'github_login' => 'Priya-Shah']);
    expect(($this->status)()['people']['canAssign'])->toBeTrue();

    ($this->row)()->update(['pull_request_author_login' => 'priya-shah']);
    expect(($this->status)()['people']['canAssign'])->toBeFalse();
});

it('waits for the person who was asked, by first name, until they approve', function (): void {
    User::factory()->create(['name' => 'Priya Shah', 'github_login' => 'Priya-Shah']);
    ($this->row)()->update(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'blocked', 'pull_request_review_decision' => 'review_required']);
    app(PullRequestFacts::class)->recordReviewRequest('acme/app', 214, 'Priya-Shah', true);

    expect(($this->status)())->toMatchArray(['key' => 'reviewed', 'tone' => 'idle', 'blockers' => [['kind' => 'teammate', 'name' => 'Priya']]])
        ->and(($this->status)()['people'])->toMatchArray(['isAsked' => true])
        ->and(($this->status)()['people']['askedAt'])->not->toBeNull();

    app(PullRequestFacts::class)->recordReview(['user' => ['login' => 'Priya-Shah'], 'state' => 'approved', 'commit_id' => 'a41c9e2'], 'submitted', 'acme/app', 214);
    ($this->row)()->update(['pull_request_mergeable_state' => 'clean', 'pull_request_review_decision' => 'approved']);

    expect(($this->status)())->toMatchArray(['key' => 'ready', 'tone' => 'good'])
        ->and(($this->status)()['people'])->toMatchArray(['approvedBy' => ['Priya'], 'isAsked' => false, 'canAssign' => false]);
});

it('offers a reviewer on a ready pull request that nobody looked at', function (): void {
    User::factory()->create(['github_login' => 'priya-shah']);
    ($this->row)()->update(['ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean', 'pull_request_review_decision' => 'none']);

    expect(($this->status)())->toMatchArray(['key' => 'ready'])
        ->and(($this->status)()['people'])->toMatchArray(['canAssign' => true]);
});

it('names what else stands before the merge', function (array $facts, string $kind, string $tone): void {
    ($this->row)()->update(['ci_status' => 'passing', 'pull_request_review_decision' => 'none', ...$facts]);

    expect(($this->status)())->toMatchArray(['key' => 'reviewed', 'tone' => $tone])
        ->and(($this->status)()['blockers'][0]['kind'])->toBe($kind);
})->with([
    'a rule Yak does not know' => [['pull_request_mergeable_state' => 'blocked'], 'github', 'you'],
    'a required check that has not started' => [['pull_request_mergeable_state' => 'blocked', 'ci_status' => null, 'base_has_required_checks' => true], 'checks_running', 'idle'],
    'a branch behind its base' => [['pull_request_mergeable_state' => 'behind'], 'behind', 'you'],
    'a draft' => [['pull_request_is_draft' => true, 'pull_request_review_decision' => 'review_required'], 'draft', 'you'],
]);

it('keeps what an earlier round found in the Review tab, with the right round', function (): void {
    $this->review->update(['dismissed_at' => now()]);
    $fixed = addressFinding($this->review, 'should_fix', ['resolution_status' => 'fixed']);
    addressReview(214, ['verdict' => 'Approve', 'summary' => 'All good.']);
    $tab = ThreadReviewsData::for($this->thread, $this->jane)['tabs'][0];

    expect(array_column($tab['items'], 'key'))->toBe(["finding:{$fixed->id}"])
        ->and($tab['items'][0])->toMatchArray(['state' => 'confirmed', 'foundIn' => ['kind' => 'round', 'round' => 1]])
        ->and(array_column($tab['rounds'], 'number'))->toBe([1, 2]);
});
