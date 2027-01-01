<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\Repositories\RerunPullRequestReviewJob;
use App\Models\ActionRun;
use App\Models\BranchDeployment;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    config()->set('yak.channels.github.installation_id', 12345);
    linkGitHubPerson();
});

/** What GitHub answers for the pull request of a re-run; `$head` is the repository the branch is in. */
function reviewsG3GitHubPull(array $answer): void
{
    test()->mock(GitHubAppService::class)->shouldReceive('getPullRequest')->andReturn($answer);
}

test('the runs of a pull request come newest first with their status, error and rights', function () {
    $oldest = seedReviewRun(['status' => TaskStatus::Success, 'created_at' => now()->subDays(2), 'started_at' => now()->subDays(2), 'cost_usd' => 0.57, 'duration_ms' => 120000, 'num_turns' => 21]);
    PrReview::factory()->create(['yak_task_id' => $oldest->id, 'repo' => 'acme/api', 'pr_number' => 50, 'commit_sha_reviewed' => 'c80be55aaaa']);
    $failed = seedReviewRun(['status' => TaskStatus::Failed, 'created_at' => now()->subDay(), 'started_at' => now()->subDay(), 'error_log' => 'GitHub returned 404 for the diff', 'cost_usd' => 0.02, 'duration_ms' => 20000, 'num_turns' => 3]);
    $newest = seedReviewRun(['status' => TaskStatus::Success, 'created_at' => now(), 'started_at' => now(), 'cost_usd' => 0.64, 'duration_ms' => 125000, 'num_turns' => 24]);
    $review = PrReview::factory()->incremental()->create(['yak_task_id' => $newest->id, 'repo' => 'acme/api', 'pr_number' => 50, 'commit_sha_reviewed' => '9f3c2abbbbb', 'summary' => 'The **move** is consistent.']);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'severity' => 'should_fix']);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'severity' => 'consider']);

    $this->get(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('PrReviews/ForPr')
            ->has('runs', 3)
            ->where('runs.0.id', $newest->public_id)
            ->where('runs.0.status', 'reviewed')
            ->where('runs.0.scope', 'incremental')
            ->where('runs.0.commit', '9f3c2ab')
            ->where('runs.0.stepCount', 24)
            ->where('runs.0.durationSeconds', 125)
            ->where('runs.0.costUsd', 0.64)
            ->where('runs.0.counts', ['mustFix' => 0, 'shouldFix' => 1, 'consider' => 1])
            ->where('runs.0.verdict', fn ($html) => str_contains($html, '<strong>move</strong>'))
            ->has('runs.0.findings.comments', 2)
            ->where('runs.0.canRerun', true)
            ->where('runs.0.isLive', false)
            ->where('runs.0.pipeline', null)
            ->where('runs.0.logUrl', route('pr-reviews.for-pr.runs.log', ['repoSlug' => 'acme/api', 'prNumber' => 50, 'task' => $newest->public_id]))
            ->where('runs.1.id', $failed->public_id)
            ->where('runs.1.status', 'failed')
            ->where('runs.1.error', 'GitHub returned 404 for the diff')
            ->where('runs.1.findings', null)
            ->where('runs.2.id', $oldest->public_id)
            ->where('pullRequest.runCount', 3)
            ->where('pullRequest.failedCount', 1)
            ->where('pullRequest.totalCostUsd', 1.23)
            ->where('pr.repoSlug', 'acme/api')
            ->where('pr.number', 50)
            ->where('pr.url', 'https://github.com/acme/api/pull/50')
            ->where('pr.title', 'Sort by due date')
            ->where('pullRequest.state', 'open')
            ->where('pullRequest.author', 'imliam')
            ->where('pullRequest.branch', 'feature/billing'));
});

test('a queued or reviewing run is live and shows its latest activity', function () {
    seedReviewRun(['status' => TaskStatus::Pending]);
    $running = seedReviewRun(['status' => TaskStatus::Running, 'started_at' => now()]);
    TaskLog::create(['yak_task_id' => $running->id, 'level' => 'info', 'message' => 'Reading the diff']);

    $this->get(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('runs', 2)
            ->where('runs.0.isLive', true)
            ->where('runs.0.canRerun', false)
            ->where('runs.1.isLive', true)
            ->where('runs.1.status', fn ($status) => in_array($status, ['queued', 'reviewing']))
            ->where('runs.0.latestActivity', fn ($line) => $line === null || str_contains((string) $line, 'Reading the diff')));
});

test('a pull request with no runs of its own shows an empty page', function () {
    seedReviewRun([], 51);
    seedReviewRun([], 50, 'acme/other');

    $this->get(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('PrReviews/ForPr')->has('runs', 0)->where('pullRequest.runCount', 0)->where('description', null));
});

test('the related thread is named only to a viewer who can see it', function () {
    $visible = Thread::factory()->create(['title' => 'Bill owned prices', 'source_url' => 'https://linear.app/x/issue/ENG-1', 'source_reference' => 'ENG-1', 'source' => 'linear']);
    YakTask::factory()->success()->create(['thread_id' => $visible->id, 'repo' => 'acme/api', 'pr_url' => 'https://github.com/acme/api/pull/50']);
    seedReviewRun();

    $this->get(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('pullRequest.thread.title', 'Bill owned prices')
            ->where('pullRequest.thread.id', $visible->public_id)
            ->where('pullRequest.source.url', 'https://linear.app/x/issue/ENG-1'));

    $visible->forceFill(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id])->save();

    $this->get(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertInertia(fn (Assert $page) => $page->where('pullRequest.thread', null)->where('pullRequest.source', null));
});

test('the run log answers with the entries of the run', function () {
    $task = seedReviewRun(['status' => TaskStatus::Success]);
    TaskLog::create(['yak_task_id' => $task->id, 'level' => 'info', 'message' => 'Reading the diff']);

    $this->getJson(route('pr-reviews.for-pr.runs.log', ['repoSlug' => 'acme/api', 'prNumber' => 50, 'task' => $task->public_id]))
        ->assertOk()
        ->assertJsonPath('entries.0.text', 'Reading the diff')
        ->assertJsonPath('nextCursor', null);
});

test('a person who cannot open the repository sees no run, reads no log and starts no check', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/api']);
    $task = seedReviewRun(['status' => TaskStatus::Failed, 'error_log' => 'boom']);
    askGitHubWhoOpensRepositories();

    $this->get(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertInertia(fn (Assert $page) => $page->has('runs', 0)->where('description', null)->where('pr.repositoryId', null));
    $this->getJson(route('pr-reviews.for-pr.runs.log', ['repoSlug' => 'acme/api', 'prNumber' => 50, 'task' => $task->public_id]))->assertNotFound();
    $this->post(route('pr-reviews.for-pr.runs.rerun', ['repoSlug' => 'acme/api', 'prNumber' => 50, 'task' => $task->public_id]))->assertNotFound();
    $this->post(route('pr-reviews.for-pr.rerun', ['repoSlug' => 'acme/api', 'prNumber' => 50]))->assertSessionHas('error', 'Repository not found.');

    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
    Queue::assertNothingPushed();
});

test('re-running a run starts that review again', function () {
    Queue::fake();
    $task = seedReviewRun(['status' => TaskStatus::Failed, 'error_log' => 'boom']);
    $github = mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->andReturn(['head' => ['sha' => 'abc', 'ref' => 'feature/billing'], 'base' => ['sha' => 'b', 'ref' => 'main'], 'title' => 'Bill', 'body' => '', 'user' => ['login' => 'imliam'], 'number' => 50, 'html_url' => 'https://github.com/acme/api/pull/50']);
    app()->instance(GitHubAppService::class, $github);

    $this->post(route('pr-reviews.for-pr.runs.rerun', ['repoSlug' => 'acme/api', 'prNumber' => 50, 'task' => $task->public_id]))
        ->assertRedirect(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertSessionHas('success');

    expect($task->fresh()->status)->toBe(TaskStatus::Pending);
});

test('a refused re-run shows its message', function () {
    $task = seedReviewRun(['status' => TaskStatus::Running]);

    $this->post(route('pr-reviews.for-pr.runs.rerun', ['repoSlug' => 'acme/api', 'prNumber' => 50, 'task' => $task->public_id]))
        ->assertRedirect(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertSessionHas('error', 'A check is already queued for this PR.');
});

test('a guest cannot read or re-run a run', function () {
    $task = seedReviewRun();
    auth()->logout();

    $this->getJson(route('pr-reviews.for-pr.runs.log', ['repoSlug' => 'acme/api', 'prNumber' => 50, 'task' => $task->public_id]))->assertUnauthorized();
    $this->post(route('pr-reviews.for-pr.runs.rerun', ['repoSlug' => 'acme/api', 'prNumber' => 50, 'task' => $task->public_id]))->assertRedirect(route('login'));
});

test('the log and the re-run answer 404 for a task that is not a review of this pull request', function (Closure $task) {
    $task = $task();

    $this->getJson(route('pr-reviews.for-pr.runs.log', ['repoSlug' => 'acme/api', 'prNumber' => 50, 'task' => $task->public_id]))->assertNotFound();
    $this->post(route('pr-reviews.for-pr.runs.rerun', ['repoSlug' => 'acme/api', 'prNumber' => 50, 'task' => $task->public_id]))->assertNotFound();
})->with([
    'another pull request' => [fn () => seedReviewRun([], 51)],
    'another repository' => [fn () => seedReviewRun([], 50, 'acme/other')],
    'not a review' => [fn () => YakTask::factory()->success()->create(['repo' => 'acme/api', 'pr_url' => 'https://github.com/acme/api/pull/50'])],
]);

test('a run of a private thread of someone else cannot be re-run or read', function () {
    $thread = Thread::factory()->private()->create();
    $task = seedReviewRun(['thread_id' => $thread->id]);

    $this->getJson(route('pr-reviews.for-pr.runs.log', ['repoSlug' => 'acme/api', 'prNumber' => 50, 'task' => $task->public_id]))->assertNotFound();
    $this->post(route('pr-reviews.for-pr.runs.rerun', ['repoSlug' => 'acme/api', 'prNumber' => 50, 'task' => $task->public_id]))->assertNotFound();
});

test('a long error is cut at 600 characters with whitespace collapsed and the whole text is sent separately', function () {
    $long = "Line one\n\n   " . str_repeat('x', 900);
    seedReviewRun(['status' => TaskStatus::Failed, 'error_log' => $long]);
    seedReviewRun(['status' => TaskStatus::Failed, 'error_log' => "short\nreason", 'created_at' => now()->subDay()]);

    $this->get(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('runs.0.errorIsTruncated', true)
            ->where('runs.0.error', fn ($error) => mb_strlen($error) === 601 && str_starts_with($error, 'Line one xxx'))
            ->where('runs.0.errorDetails', $long)
            ->where('runs.1.error', 'short reason')
            ->where('runs.1.errorIsTruncated', false)
            ->where('runs.1.errorDetails', null));
});

test('the preview of the branch is named with its readable status', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/api']);
    BranchDeployment::factory()->create(['repository_id' => $repository->id, 'branch_name' => 'feature/billing', 'status' => 'starting']);
    seedReviewRun();

    $this->get(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertInertia(fn (Assert $page) => $page->where('pullRequest.preview.statusLabel', 'Starting')->has('modelLabels'));
});

test('the description comes from the newest run that has one, with uploaded images on the dashboard proxy', function () {
    $assetId = '11111111-2222-3333-4444-555555555555';
    $context = fn (?string $body): string => json_encode(['pr_number' => 50, 'author' => 'imliam', 'body' => $body]);
    seedReviewRun(['created_at' => now()->subDays(2), 'context' => $context('Old **description**')]);
    $withBody = seedReviewRun(['created_at' => now()->subDay(), 'context' => $context("Moves billing.\n\n![shot](https://github.com/user-attachments/assets/{$assetId})")]);
    seedReviewRun(['created_at' => now(), 'context' => $context(null)]);

    $this->get(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('description', fn ($html) => str_contains($html, 'Moves billing.')
                && str_contains($html, route('tasks.pr-images.show', [$withBody, $assetId]))
                && ! str_contains($html, 'github.com/user-attachments')));
});

test('show exposes the posted event separately from the model verdict and shadow recommendation', function () {
    $task = seedReviewRun(['status' => 'success']);
    PrReview::factory()->create([
        'yak_task_id' => $task->id,
        'repo' => 'acme/api', 'pr_number' => 50, 'verdict' => 'Approve',
        'risk_assessment' => [
            'event' => 'COMMENT', 'candidate' => 'APPROVE', 'mode' => 'shadow',
            'risk_score' => 25, 'model_confidence' => 90,
        ],
    ]);

    $this->get(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('runs.0.findings.verdict', 'Approve')
            ->where('runs.0.findings.riskAssessment.event', 'COMMENT')
            ->where('runs.0.findings.riskAssessment.candidate', 'APPROVE')
            ->where('runs.0.findings.riskAssessment.risk_score', 25));
});

test('rerun answers at once and queues the job without calling GitHub', function () {
    Queue::fake();
    Http::preventStrayRequests();
    Repository::factory()->create(['slug' => 'acme/api']);

    $this->post(route('pr-reviews.for-pr.rerun', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertRedirect(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]));
    $this->post(route('pr-reviews.for-pr.rerun', ['repoSlug' => 'acme/api', 'prNumber' => 50]));

    Queue::assertPushed(RerunPullRequestReviewJob::class, 1);
    Http::assertNothingSent();
    $this->get(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertInertia(fn ($page) => $page->where('actionRun.status', 'pending')->where('pr.repositoryId', Repository::where('slug', 'acme/api')->value('id')));
});

test('rerun enqueues a review task', function () {
    Bus::fake()->except(RerunPullRequestReviewJob::class);
    Repository::factory()->create(['slug' => 'acme/api']);

    reviewsG3GitHubPull([
        'number' => 50, 'html_url' => 'https://github.com/acme/api/pull/50',
        'title' => 'Fix the thing', 'body' => '', 'draft' => false, 'user' => ['login' => 'm', 'id' => TEST_GITHUB_PERSON_ID],
        'head' => ['ref' => 'h', 'sha' => 's', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
    ]);

    $this->post(route('pr-reviews.for-pr.rerun', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertRedirect(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]));

    expect(ActionRun::where('kind', 'rerun-review:50')->value('result'))->toBe(['number' => 50, 'message' => 'Re-running check for this PR.']);

    expect(YakTask::where('mode', TaskMode::Review)->count())->toBe(1);
});

test('rerun reports an error when the PR cannot be fetched from github', function () {
    Repository::factory()->create(['slug' => 'acme/api']);

    reviewsG3GitHubPull([]);

    $this->post(route('pr-reviews.for-pr.rerun', ['repoSlug' => 'acme/api', 'prNumber' => 50]))
        ->assertRedirect(route('pr-reviews.for-pr', ['repoSlug' => 'acme/api', 'prNumber' => 50]));

    $run = ActionRun::where('kind', 'rerun-review:50')->firstOrFail();
    expect($run->status)->toBe('failed')->and($run->message)->toBe('Failed to fetch PR from GitHub.');

    expect(YakTask::where('mode', TaskMode::Review)->count())->toBe(0);
});

test('rerun tells the person that a pull request from a fork is not reviewed', function () {
    Repository::factory()->create(['slug' => 'acme/api']);

    reviewsG3GitHubPull([
        'number' => 50, 'html_url' => 'https://github.com/acme/api/pull/50',
        'title' => 'Fix the thing', 'body' => '', 'draft' => false, 'user' => ['login' => 'm', 'id' => TEST_GITHUB_PERSON_ID],
        'head' => ['ref' => 'h', 'sha' => 's', 'repo' => ['full_name' => 'someone/api']], 'base' => ['ref' => 'main', 'sha' => 'b'],
    ]);

    $this->post(route('pr-reviews.for-pr.rerun', ['repoSlug' => 'acme/api', 'prNumber' => 50]));

    expect(ActionRun::where('kind', 'rerun-review:50')->value('message'))->toBe('Yak will not check this pull request: pull requests from forks are not checked.');

    expect(YakTask::where('mode', TaskMode::Review)->count())->toBe(0);
});
