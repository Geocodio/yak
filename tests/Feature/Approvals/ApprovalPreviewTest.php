<?php

use App\Ai\Agents\ConcernClassifier;
use App\Channels\GitHub\AppService;
use App\Enums\TaskMode;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Resources\ApprovalSettingsPageData;
use App\Jobs\CheckOpenPullRequestApprovalsJob;
use App\Jobs\CheckPullRequestApprovalJob;
use App\Jobs\Repositories\ReviewPullRequestJob;
use App\Jobs\RunYakReviewJob;
use App\Models\ActionRun;
use App\Models\ApprovalPreview;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ReviewApprovalPolicy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Ai;

function stackViewPullRequest(int $number = 7, string $sha = 'sha7', array $overrides = []): array
{
    return array_replace_recursive([
        'number' => $number, 'title' => "PR {$number}", 'html_url' => "https://github.com/acme/api/pull/{$number}",
        'state' => 'open', 'draft' => false, 'auto_merge' => null, 'changed_files' => 1, 'user' => ['login' => 'alice', 'id' => TEST_GITHUB_PERSON_ID],
        'head' => ['sha' => $sha, 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main', 'repo' => ['full_name' => 'acme/api']],
    ], $overrides);
}

function stackViewFiles(string ...$paths): array
{
    return array_map(fn (string $path): array => ['filename' => $path, 'status' => 'modified', 'patch' => '+x'], $paths ?: ['app/Thing.php']);
}

function stackViewReview(array $attributes = [], array $assessment = []): PrReview
{
    return PrReview::factory()->create($attributes + [
        'repo' => 'acme/api', 'pr_number' => 7, 'pr_url' => 'https://github.com/acme/api/pull/7',
        'commit_sha_reviewed' => 'sha7', 'verdict' => 'Approve', 'review_scope' => 'full',
        'risk_assessment' => $assessment,
    ]);
}

function stackViewClassification(string $kind = 'presentation_or_internal'): array
{
    return ['touched_concerns' => [], 'change_kind' => $kind, 'is_uncertain' => false, 'failure' => null];
}

beforeEach(function () {
    config(['ai.providers.anthropic.key' => 'sk-ant-test']);
    $this->repo = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'pr_review_enabled' => true, 'is_active' => true]);
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    $this->github = mock(AppService::class);
    $this->github->shouldReceive('appBotLogin')->andReturn('yak[bot]');
    $this->github->shouldReceive('hasRequiredStatusChecks')->andReturn(true)->byDefault();
    app()->instance(AppService::class, $this->github);
});

afterEach(function () {
    Http::assertNotSent(fn ($request) => in_array($request->method(), ['POST', 'PUT', 'PATCH'], true) && str_contains($request->url(), 'api.github.com'));
});

it('queues one check per open pull request and creates pending rows', function () {
    Queue::fake();
    $this->github->shouldReceive('listOpenPullRequests')->andReturn([stackViewPullRequest(7), stackViewPullRequest(8, 'sha8')]);

    (new CheckOpenPullRequestApprovalsJob($this->repo->id))->handle($this->github);

    expect(ApprovalPreview::where('repository_id', $this->repo->id)->pluck('status', 'pr_number')->all())->toBe([7 => 'pending', 8 => 'pending']);
    Queue::assertPushed(CheckPullRequestApprovalJob::class, 2);
});

it('does not recheck a pull request at an unchanged head and concerns version', function () {
    Queue::fake();
    $version = $this->repo->settings()->concernsVersion();
    $fingerprint = fn (int $number, string $sha): string => CheckOpenPullRequestApprovalsJob::fingerprint($this->repo, stackViewPullRequest($number, $sha), null, []);
    ApprovalPreview::factory()->done()->create(['repository_id' => $this->repo->id, 'pr_number' => 7, 'head_sha' => 'sha7', 'concerns_version' => $version, 'fingerprint' => $fingerprint(7, 'sha7')]);
    ApprovalPreview::factory()->done()->create(['repository_id' => $this->repo->id, 'pr_number' => 8, 'head_sha' => 'old', 'concerns_version' => $version, 'fingerprint' => $fingerprint(8, 'sha8')]);
    ApprovalPreview::factory()->done()->create(['repository_id' => $this->repo->id, 'pr_number' => 9, 'head_sha' => 'sha9', 'concerns_version' => 'older', 'fingerprint' => $fingerprint(9, 'sha9')]);
    $this->github->shouldReceive('listOpenPullRequests')->andReturn([stackViewPullRequest(7), stackViewPullRequest(8, 'sha8'), stackViewPullRequest(9, 'sha9')]);

    (new CheckOpenPullRequestApprovalsJob($this->repo->id))->handle($this->github);

    expect(ApprovalPreview::where('pr_number', 7)->value('status'))->toBe('done')
        ->and(ApprovalPreview::where('pr_number', 8)->value('status'))->toBe('pending')
        ->and(ApprovalPreview::where('pr_number', 9)->value('status'))->toBe('pending');
    Queue::assertPushed(CheckPullRequestApprovalJob::class, 2);
});

it('removes the row of a pull request that is no longer open', function () {
    Queue::fake();
    ApprovalPreview::factory()->done()->create(['repository_id' => $this->repo->id, 'pr_number' => 5]);
    $this->github->shouldReceive('listOpenPullRequests')->andReturn([]);

    (new CheckOpenPullRequestApprovalsJob($this->repo->id))->handle($this->github);

    expect(ApprovalPreview::count())->toBe(0);
});

it('keeps the good rows when GitHub cannot list pull requests', function () {
    Queue::fake();
    ApprovalPreview::factory()->done()->create(['repository_id' => $this->repo->id, 'pr_number' => 5]);
    $this->github->shouldReceive('listOpenPullRequests')->andThrow(new RuntimeException('500'));

    (new CheckOpenPullRequestApprovalsJob($this->repo->id))->handle($this->github);

    expect(ApprovalPreview::first()->status)->toBe('done');
});

it('exposes why the last listing failed and clears it on the next success', function () {
    Queue::fake();
    $user = User::factory()->create(['is_admin' => true]);
    $this->github->shouldReceive('listOpenPullRequests')->once()->andThrow(new RuntimeException('500'));
    (new CheckOpenPullRequestApprovalsJob($this->repo->id))->handle($this->github);

    $this->actingAs($user)->get(route('repos.approvals.show', $this->repo))
        ->assertInertia(fn ($page) => $page->where('openPullRequests.error', CheckOpenPullRequestApprovalsJob::LISTING_ERROR)->where('openPullRequests.checkedAt', null));

    $this->github->shouldReceive('listOpenPullRequests')->once()->andReturn([]);
    (new CheckOpenPullRequestApprovalsJob($this->repo->id))->handle($this->github);

    $this->actingAs($user)->get(route('repos.approvals.show', $this->repo))
        ->assertInertia(fn ($page) => $page->where('openPullRequests.error', null));
});

it('waits without a review at the head commit and never calls the classifier', function () {
    Ai::fakeAgent(ConcernClassifier::class, [stackViewClassification()]);
    stackViewReview(['commit_sha_reviewed' => 'other']);

    $latest = PrReview::where('commit_sha_reviewed', 'sha7')->first();
    $outcome = app(ReviewApprovalPolicy::class)->preview($this->repo, stackViewPullRequest(), stackViewFiles(), $latest, null);

    expect($outcome['waiting'])->toBeTrue()->and($outcome['holds'])->toBe([])->and($outcome['classification'])->toBeNull();
    ConcernClassifier::assertNeverPrompted();
});

it('writes no review rows', function () {
    Ai::fakeAgent(ConcernClassifier::class, [stackViewClassification(), stackViewClassification()]);
    $review = stackViewReview();
    PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'resolution_status' => 'fixed']);
    $counts = [PrReview::count(), PrReviewComment::count()];

    app(ReviewApprovalPolicy::class)->preview($this->repo, stackViewPullRequest(), stackViewFiles(), $review->load('comments'), null);

    expect([PrReview::count(), PrReviewComment::count()])->toBe($counts);
});

it('holds a migration file with the floor reason', function () {
    Ai::fakeAgent(ConcernClassifier::class, [stackViewClassification()]);

    $outcome = app(ReviewApprovalPolicy::class)->preview($this->repo, stackViewPullRequest(), stackViewFiles('database/migrations/2026_01_01_000000_x.php'), stackViewReview(), null);

    expect($outcome['holds'][0])->toBe('Always needs a human: database/migrations/2026_01_01_000000_x.php');
    ConcernClassifier::assertNeverPrompted();
});

it('holds draft, Yak-authored and findings without calling the classifier', function (array $pullRequest, ?string $findingSeverity, string $reason) {
    Ai::fakeAgent(ConcernClassifier::class, [stackViewClassification()]);
    $review = stackViewReview();
    if ($findingSeverity !== null) {
        PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'severity' => $findingSeverity, 'resolution_status' => 'fixed']);
    }

    $outcome = app(ReviewApprovalPolicy::class)->preview($this->repo, stackViewPullRequest(overrides: $pullRequest), stackViewFiles(), $review->load('comments'), null);

    expect($outcome['holds'])->toContain($reason);
    ConcernClassifier::assertNeverPrompted();
})->with([
    'draft' => [['draft' => true], null, 'Pull request is a draft.'],
    'yak' => [['user' => ['login' => 'yak[bot]']], null, 'Yak opened this pull request on its own.'],
    'findings' => [[], 'should_fix', 'The check has findings.'],
]);

it('holds a repository without required checks only as a repository hold and skips the classifier', function () {
    Ai::fakeAgent(ConcernClassifier::class, [stackViewClassification()]);
    $this->github->shouldReceive('hasRequiredStatusChecks')->andReturn(false);
    $policy = app(ReviewApprovalPolicy::class);

    $outcome = $policy->preview($this->repo, stackViewPullRequest(), stackViewFiles(), stackViewReview(), null);

    expect($outcome['holds'])->toBe([])->and($outcome['changeKind'])->toBeNull()
        ->and($policy->repositoryHolds($this->repo))->toBe(['Branch protection on main has no required status checks.']);
    ConcernClassifier::assertNeverPrompted();
});

it('asks the classifier twice when nothing else holds and reports the change kind', function () {
    $calls = 0;
    Ai::fakeAgent(ConcernClassifier::class, function () use (&$calls): array {
        $calls++;

        return ['touched_concerns' => [], 'change_kind' => 'behavior_change', 'is_uncertain' => false];
    });

    $outcome = app(ReviewApprovalPolicy::class)->preview($this->repo, stackViewPullRequest(), stackViewFiles(), stackViewReview(), null);

    expect($outcome['holds'])->toBe([])
        ->and($outcome['changeKind'])->toBe('behavior_change')
        ->and($outcome['classification']['change_kind'])->toBe('behavior_change')
        ->and($calls)->toBe(2);
});

it('reuses the stored classification at the same concerns version without calling the classifier', function () {
    Ai::fakeAgent(ConcernClassifier::class, [stackViewClassification('behavior_change')]);
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(stackViewPullRequest());
    $this->github->shouldReceive('listPullRequestFilesOrFail')->andReturn(stackViewFiles());
    stackViewReview(assessment: ['concerns_version' => $this->repo->settings()->concernsVersion(), 'classification' => stackViewClassification()]);
    $preview = ApprovalPreview::factory()->create(['repository_id' => $this->repo->id, 'pr_number' => 7, 'head_sha' => 'sha7']);

    (new CheckPullRequestApprovalJob($preview->id))->handle($this->github, app(ReviewApprovalPolicy::class));

    expect($preview->refresh()->status)->toBe('done')->and($preview->result['changeKind'])->toBe('presentation_or_internal')
        ->and($preview->result['waiting'])->toBeFalse();
    ConcernClassifier::assertNeverPrompted();
});

it('ignores a stored classification from another concerns version', function () {
    Ai::fakeAgent(ConcernClassifier::class, [stackViewClassification('behavior_change'), stackViewClassification('behavior_change')]);
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(stackViewPullRequest());
    $this->github->shouldReceive('listPullRequestFilesOrFail')->andReturn(stackViewFiles());
    stackViewReview(assessment: ['concerns_version' => 'stale', 'classification' => stackViewClassification()]);
    $preview = ApprovalPreview::factory()->create(['repository_id' => $this->repo->id, 'pr_number' => 7, 'head_sha' => 'sha7']);

    (new CheckPullRequestApprovalJob($preview->id))->handle($this->github, app(ReviewApprovalPolicy::class));

    expect($preview->refresh()->result['changeKind'])->toBe('behavior_change');
});

it('marks the row failed when GitHub errors', function () {
    $this->github->shouldReceive('getPullRequestOrFail')->andThrow(new RuntimeException('GitHub 500'));
    $preview = ApprovalPreview::factory()->create(['repository_id' => $this->repo->id, 'pr_number' => 7]);

    (new CheckPullRequestApprovalJob($preview->id))->handle($this->github, app(ReviewApprovalPolicy::class));

    expect($preview->refresh()->status)->toBe('failed')->and($preview->error)->toBe('GitHub 500');
});

it('shapes the open pull request prop and reloads it alone', function () {
    $user = User::factory()->create(['is_admin' => true]);
    $inertia = fn (?string $only = null): array => ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())]
        + ($only === null ? [] : ['X-Inertia-Partial-Component' => 'Repositories/Approvals', 'X-Inertia-Partial-Data' => $only]);

    $this->actingAs($user)->get(route('repos.approvals.show', $this->repo), $inertia())
        ->assertJsonPath('props.openPullRequests', ['checkedAt' => null, 'error' => null, 'isChecking' => false, 'pending' => 0, 'rows' => []])
        ->assertJsonPath('props.repositoryHolds.state', 'loading');

    ApprovalPreview::factory()->done()->create(['repository_id' => $this->repo->id, 'pr_number' => 7, 'head_sha' => 'sha7']);
    ApprovalPreview::factory()->create(['repository_id' => $this->repo->id, 'pr_number' => 8]);
    $this->actingAs($user)->get(route('repos.approvals.show', $this->repo), $inertia('openPullRequests'))
        ->assertJsonPath('props.openPullRequests.pending', 1)
        ->assertJsonPath('props.openPullRequests.rows.0.number', 7)
        ->assertJsonPath('props.openPullRequests.rows.0.status', 'done')
        ->assertJsonMissingPath('props.repositoryHolds');
});

it('dispatches the check once and reports a check that is already running', function () {
    Queue::fake();
    $user = User::factory()->create(['is_admin' => true]);

    $this->actingAs($user)->post(route('repos.approvals.check', $this->repo))->assertSessionHas('success');
    $this->actingAs($user)->post(route('repos.approvals.check', $this->repo))->assertSessionHas('error', 'A check is already running.');

    Queue::assertPushed(CheckOpenPullRequestApprovalsJob::class, 1);
});

it('clears the running flag when the listing fails', function () {
    Cache::put("approval-check-running:{$this->repo->id}", true, 300);
    $this->github->shouldReceive('listOpenPullRequests')->andThrow(new RuntimeException('500'));

    (new CheckOpenPullRequestApprovalsJob($this->repo->id))->handle($this->github);

    expect(Cache::has("approval-check-running:{$this->repo->id}"))->toBeFalse();
});

/**
 * Runs the queued review request as the worker would, and returns the latest run of that pull request.
 */
function stackViewRunQueuedReview(int $number): ActionRun
{
    Queue::pushed(ReviewPullRequestJob::class)->each(fn (ReviewPullRequestJob $job) => $job->handle());

    return ActionRun::where('kind', "review-pr:{$number}")->latest('id')->firstOrFail();
}

it('answers a review request at once and queues the job without calling GitHub', function () {
    Queue::fake();
    $this->github->shouldNotReceive('getPullRequestOrFail');

    $this->actingAs(User::factory()->admin()->create())->post(route('repos.approvals.review', [$this->repo, 7]))->assertRedirect();
    $this->post(route('repos.approvals.review', [$this->repo, 7]));

    Queue::assertPushed(ReviewPullRequestJob::class, 1);
    expect(ActionRun::where('kind', 'review-pr:7')->value('status'))->toBe('pending');
});

it('refuses to review a closed pull request', function () {
    Queue::fake();
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(['state' => 'closed']);

    $this->actingAs(User::factory()->create(['is_admin' => true]))->post(route('repos.approvals.review', [$this->repo, 7]));

    $run = stackViewRunQueuedReview(7);
    expect($run->status)->toBe('failed')->and($run->message)->toBe('Pull request #7 is not open for a check.');
});

it('fails the review request when GitHub cannot load the pull request', function () {
    Queue::fake();
    Exceptions::fake();
    $this->github->shouldReceive('getPullRequestOrFail')->andThrow(new RuntimeException('boom'));

    $this->actingAs(User::factory()->create(['is_admin' => true]))->post(route('repos.approvals.review', [$this->repo, 7]));

    expect(stackViewRunQueuedReview(7)->message)->toBe('Could not load the pull request from GitHub. Try again.');
});

it('requests a review through the same path as the review-open-prs action and dispatches it', function () {
    Queue::fake();
    linkGitHubPerson();
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(stackViewPullRequest(7, 'sha7', ['head' => ['ref' => 'feature'], 'base' => ['sha' => 'base'], 'html_url' => 'https://github.com/acme/api/pull/7']));
    $user = User::factory()->create(['is_admin' => true]);

    $this->actingAs($user)->post(route('repos.approvals.review', [$this->repo, 7]));
    $first = stackViewRunQueuedReview(7);
    $this->actingAs($user)->post(route('repos.approvals.review', [$this->repo, 7]));
    $second = stackViewRunQueuedReview(7);

    expect($first->status)->toBe('done')->and($first->result['message'])->toBe('Check of pull request #7 requested.')
        ->and($second->status)->toBe('failed')->and($second->message)->toBe('A check of pull request #7 is already queued for this commit.')
        ->and(YakTask::where('mode', TaskMode::Review)->count())->toBe(1);
    Queue::assertPushed(RunYakReviewJob::class, 1);
});

it('does not queue a review when the repository does not review pull requests', function () {
    Queue::fake();
    $this->repo->update(['pr_review_enabled' => false]);
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(stackViewPullRequest());

    $this->actingAs(User::factory()->create(['is_admin' => true]))->post(route('repos.approvals.review', [$this->repo, 7]));

    expect(stackViewRunQueuedReview(7)->status)->toBe('failed')
        ->and(YakTask::count())->toBe(0);
});

it('checks a waiting row again once the review has landed', function () {
    Queue::fake();
    $version = $this->repo->settings()->concernsVersion();
    $fingerprint = CheckOpenPullRequestApprovalsJob::fingerprint($this->repo, stackViewPullRequest(), null, []);
    ApprovalPreview::factory()->create(['repository_id' => $this->repo->id, 'pr_number' => 7, 'head_sha' => 'sha7', 'status' => 'done', 'concerns_version' => $version, 'fingerprint' => $fingerprint,
        'result' => ['holds' => [], 'changeKind' => null, 'hasTestChange' => false, 'waiting' => true, 'classification' => null]]);
    $this->github->shouldReceive('listOpenPullRequests')->andReturn([stackViewPullRequest()]);

    (new CheckOpenPullRequestApprovalsJob($this->repo->id))->handle($this->github);
    Queue::assertPushed(CheckPullRequestApprovalJob::class, 1);

    ApprovalPreview::where('pr_number', 7)->update(['status' => 'done', 'result' => ['holds' => [], 'changeKind' => 'no_runtime_change', 'hasTestChange' => false, 'waiting' => false, 'classification' => null]]);
    $review = stackViewReview();
    ApprovalPreview::where('pr_number', 7)->update(['fingerprint' => CheckOpenPullRequestApprovalsJob::fingerprint($this->repo, stackViewPullRequest(), null, [])]);

    (new CheckOpenPullRequestApprovalsJob($this->repo->id))->handle($this->github);

    expect(ApprovalPreview::where('pr_number', 7)->value('fingerprint'))->toBe(CheckOpenPullRequestApprovalsJob::fingerprint($this->repo, stackViewPullRequest(), $review->id, []));
    Queue::assertPushed(CheckPullRequestApprovalJob::class, 2);
});

it('checks a settled row again when the pull request is marked as a draft', function () {
    Queue::fake();
    $version = $this->repo->settings()->concernsVersion();
    ApprovalPreview::factory()->done()->create(['repository_id' => $this->repo->id, 'pr_number' => 7, 'head_sha' => 'sha7', 'concerns_version' => $version, 'fingerprint' => CheckOpenPullRequestApprovalsJob::fingerprint($this->repo, stackViewPullRequest(), null, [])]);
    $this->github->shouldReceive('listOpenPullRequests')->andReturn([stackViewPullRequest(overrides: ['draft' => true])]);

    (new CheckOpenPullRequestApprovalsJob($this->repo->id))->handle($this->github);

    Queue::assertPushed(CheckPullRequestApprovalJob::class, 1);
});

it('does not queue another check for a row that is already being checked', function () {
    Queue::fake();
    $version = $this->repo->settings()->concernsVersion();
    $fingerprint = CheckOpenPullRequestApprovalsJob::fingerprint($this->repo, stackViewPullRequest(), null, []);
    $row = ApprovalPreview::factory()->create(['repository_id' => $this->repo->id, 'pr_number' => 7, 'head_sha' => 'sha7', 'status' => 'pending', 'concerns_version' => $version, 'fingerprint' => $fingerprint]);
    $this->github->shouldReceive('listOpenPullRequests')->andReturn([stackViewPullRequest()]);

    (new CheckOpenPullRequestApprovalsJob($this->repo->id))->handle($this->github);
    Queue::assertNothingPushed();

    $this->travel(6)->minutes();
    (new CheckOpenPullRequestApprovalsJob($this->repo->id))->handle($this->github);
    Queue::assertPushed(CheckPullRequestApprovalJob::class, 1);
});

it('marks a row failed when its check job dies', function () {
    $row = ApprovalPreview::factory()->create(['repository_id' => $this->repo->id, 'pr_number' => 7]);

    (new CheckPullRequestApprovalJob($row->id))->failed(new RuntimeException('killed'));

    expect($row->refresh()->status)->toBe('failed')->and($row->error)->toBe('The check did not finish. Check again.');
});

it('shows a row that has been pending for too long as failed and not pending', function () {
    $row = ApprovalPreview::factory()->create(['repository_id' => $this->repo->id, 'pr_number' => 7]);
    $this->travel(6)->minutes();

    $data = ApprovalSettingsPageData::openPullRequests($this->repo);

    expect($data['pending'])->toBe(0)->and($data['rows'][0]['status'])->toBe('failed');
});

it('puts the protection holds of a non-default base branch on the row', function () {
    Ai::fakeAgent(ConcernClassifier::class, [stackViewClassification()]);
    $this->github->shouldReceive('hasRequiredStatusChecks')->with(Mockery::any(), 'acme/api', 'release/x')->andReturn(false);

    $outcome = app(ReviewApprovalPolicy::class)->preview($this->repo, stackViewPullRequest(overrides: ['base' => ['ref' => 'release/x']]), stackViewFiles(), stackViewReview(), null);

    expect($outcome['holds'])->toBe(['Branch protection on release/x has no required status checks.'])->and($outcome['changeKind'])->toBeNull();
    ConcernClassifier::assertNeverPrompted();
});

it('asks GitHub for the repository holds once and remembers them briefly', function () {
    $this->github->shouldReceive('hasRequiredStatusChecks')->once()->andReturn(false);
    $policy = app(ReviewApprovalPolicy::class);

    expect($policy->repositoryHolds($this->repo))->toBe(['Branch protection on main has no required status checks.'])
        ->and($policy->repositoryHolds($this->repo))->toBe(['Branch protection on main has no required status checks.']);
});

it('holds the repository with a distinct reason when branch protection cannot be read', function () {
    $this->github->shouldReceive('hasRequiredStatusChecks')->andThrow(new RuntimeException('403'));

    expect(app(ReviewApprovalPolicy::class)->repositoryHolds($this->repo))->toBe(['Could not read branch protection on main.']);
});

function stackViewWaitingRow(Repository $repository, int $number = 7, string $sha = 'sha7'): ApprovalPreview
{
    return ApprovalPreview::factory()->create([
        'repository_id' => $repository->id, 'pr_number' => $number, 'head_sha' => $sha, 'status' => 'done', 'url' => "https://github.com/acme/api/pull/{$number}",
        'result' => ['holds' => [], 'changeKind' => null, 'hasTestChange' => false, 'waiting' => true, 'classification' => null],
    ]);
}

function stackViewReviewTask(string $status, string $sha, int $number = 7): YakTask
{
    return YakTask::factory()->create([
        'mode' => TaskMode::Review, 'status' => $status, 'external_id' => "https://github.com/acme/api/pull/{$number}", 'context' => json_encode(['head_sha' => $sha]),
    ]);
}

it('marks a waiting row reviewing only while a review task runs at its head commit', function (string $status, string $sha, bool $expected) {
    stackViewWaitingRow($this->repo);
    stackViewReviewTask($status, $sha);

    expect(ApprovalSettingsPageData::openPullRequests($this->repo)['rows'][0])->toMatchArray(['waiting' => true, 'reviewing' => $expected]);
})->with([
    'pending at head' => ['pending', 'sha7', true],
    'running at head' => ['running', 'sha7', true],
    'older commit' => ['pending', 'old', false],
    'finished' => ['success', 'sha7', false],
]);

it('checks a waiting row again on its own once a review exists and only once', function () {
    Queue::fake();
    $row = stackViewWaitingRow($this->repo);
    stackViewReview();

    expect(ApprovalSettingsPageData::openPullRequests($this->repo)['rows'][0]['status'])->toBe('pending');
    ApprovalSettingsPageData::openPullRequests($this->repo);

    Queue::assertPushed(CheckPullRequestApprovalJob::class, 1);
    expect($row->refresh()->status)->toBe('pending');
});

it('leaves a waiting row without a review at its head alone', function () {
    Queue::fake();
    stackViewWaitingRow($this->repo);
    stackViewReview(['commit_sha_reviewed' => 'old']);

    expect(ApprovalSettingsPageData::openPullRequests($this->repo)['rows'][0]['status'])->toBe('done');
    Queue::assertNothingPushed();
});

it('holds while a deep review is pending or running, without calling the classifier', function (string $status) {
    Ai::fakeAgent(ConcernClassifier::class, [stackViewClassification()]);
    $review = stackViewReview(['deep_review' => ['status' => $status]]);

    $outcome = app(ReviewApprovalPolicy::class)->preview($this->repo, stackViewPullRequest(), stackViewFiles(), $review, null);

    expect($outcome['holds'])->toBe(['A deep check is still running.'])
        ->and($outcome['waiting'])->toBeFalse()
        ->and($outcome['changeKind'])->toBeNull();
    ConcernClassifier::assertNeverPrompted();
})->with(['pending', 'running']);

it('does not hold for a finished deep review', function () {
    Ai::fakeAgent(ConcernClassifier::class, [stackViewClassification(), stackViewClassification()]);
    $review = stackViewReview(['deep_review' => ['status' => 'done']]);

    $outcome = app(ReviewApprovalPolicy::class)->preview($this->repo, stackViewPullRequest(), stackViewFiles(), $review, null);

    expect($outcome['holds'])->not->toContain('A deep check is still running.');
});
