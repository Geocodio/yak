<?php

use App\Ai\Agents\ConcernClassifier;
use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\DeepReviewCandidate;
use App\DataTransferObjects\DeepReviewPlan;
use App\DataTransferObjects\DeepReviewResult;
use App\Enums\TaskMode;
use App\Facades\Telemetry;
use App\Jobs\AddReviewGraphicsJob;
use App\Jobs\DismissYakApprovalJob;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Models\Repository;
use App\Models\TelemetryEvent;
use App\Models\YakTask;
use App\Services\DeepReview\DeepReviewPublisher;
use App\Services\ReviewFindings\ReviewFindingRecorder;
use App\Services\ReviewGraphics\ReviewBodyComposer;
use App\Services\ReviewGraphics\ReviewBodyParts;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Ai;

const DEEP_FILE = 'app/Billing/Refunds.php';
const DEEP_HEAD = '1234567890abcdef1234567890abcdef12345678';

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function publisherCandidate(array $overrides = []): array
{
    return array_merge([
        'source' => 'specialist',
        'fast_finding' => null,
        'raised_by' => ['logic#1', 'security#1'],
        'file' => DEEP_FILE,
        'line' => 85,
        'severity' => 'should_fix',
        'category' => 'Correctness',
        'claim' => 'A second refund request pays out twice.',
        'failure_scenario' => 'Two requests arrive together.',
        'outcome' => 'reproduced',
        'evidence' => 'A test ends with two payout rows.',
        'proof_command' => 'php artisan test --filter=RefundTwiceTest',
        'proof_output' => 'FAILED: expected 1 payout, got 2',
        'suggestion' => null,
        'question' => null,
    ], $overrides);
}

/**
 * @param  list<array<string, mixed>>  $candidates
 */
function publisherResult(array $candidates): DeepReviewResult
{
    return new DeepReviewResult(
        'Looked at the refund flow.',
        [['name' => 'logic', 'run' => 1, 'candidates' => count($candidates), 'note' => '']],
        array_map(fn (array $raw, int $index): DeepReviewCandidate => DeepReviewCandidate::fromArray($raw, $index), $candidates, array_keys($candidates)),
    );
}

function publisherPlan(): DeepReviewPlan
{
    return new DeepReviewPlan(true, [['code' => 'billing', 'text' => 'the change touches billing code']], false, [
        ['name' => 'logic', 'model' => 'fable', 'runs' => 1, 'file_orders' => []],
    ], []);
}

/**
 * @param  list<array<string, mixed>>  $fastFindings
 */
function publisherReview(YakTask $task, array $fastFindings = []): PrReview
{
    return PrReview::factory()->create([
        'yak_task_id' => $task->id,
        'repo' => 'acme/widgets',
        'pr_number' => 42,
        'pr_url' => $task->pr_url,
        'github_review_id' => 1111,
        'verdict' => 'Approve',
        'risk_assessment' => ['event' => 'COMMENT', 'findings_count' => count($fastFindings)],
        'deep_review' => [
            'status' => 'running',
            'reasons' => [['code' => 'billing', 'text' => 'the change touches billing code']],
            'is_critical' => false,
            'fast' => ['findings' => $fastFindings, 'summary' => 'Fast summary.', 'decision' => ['event' => 'COMMENT']],
        ],
    ]);
}

/**
 * A first-pass finding with an inline comment row in the given review.
 *
 * @return array<string, mixed>
 */
function publisherFastFinding(PrReview $review, int $number, ?int $commentId = 900, string $severity = 'should_fix'): array
{
    if ($commentId !== null) {
        PrReviewComment::factory()->create([
            'pr_review_id' => $review->id, 'github_comment_id' => $commentId, 'file_path' => DEEP_FILE,
            'line_number' => 85, 'severity' => $severity, 'category' => 'Correctness',
        ]);
    }

    return ['number' => $number, 'file' => DEEP_FILE, 'line' => 85, 'severity' => $severity, 'category' => 'Correctness', 'body' => 'Fast claim.', 'comment_id' => $commentId];
}

/**
 * @return array<string, mixed>
 */
function publisherMetadata(): array
{
    return ['pr_number' => 42, 'head_sha' => DEEP_HEAD, 'base_sha' => 'base0000', 'base_ref' => 'main', 'author' => 'alice', 'review_scope' => 'full'];
}

function publisherPatch(): string
{
    return "@@ -80,3 +80,12 @@\n" . implode("\n", array_fill(0, 12, '+added line'));
}

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 12345);
    config()->set('yak.pr_review.max_findings_per_review', 10);
    fakeYakFiles([]);
    // The graphics job has its own tests; here it is only queued.
    Queue::fake([AddReviewGraphicsJob::class]);

    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'pr_review_enabled' => true, 'is_active' => true]);
    $this->task = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/widgets', 'pr_url' => 'https://github.com/acme/widgets/pull/42']);
    $this->posted = [];

    $this->github = mock(GitHubAppService::class);
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(['head' => ['sha' => DEEP_HEAD]])->byDefault();
    $this->github->shouldReceive('listPullRequestFilesOrFail')->andReturn([['filename' => DEEP_FILE, 'status' => 'modified', 'patch' => publisherPatch()]])->byDefault();
    $this->github->shouldReceive('createPullRequestReview')->andReturnUsing(function (...$arguments) {
        $this->posted[] = $arguments;

        return ['id' => 9000 + count($this->posted)];
    })->byDefault();
    $this->github->shouldReceive('listReviewComments')->andReturnUsing(function () {
        $comments = end($this->posted)[5];

        return array_map(fn (array $comment, int $index): array => ['id' => 5000 + $index, 'path' => $comment['path']], $comments, array_keys($comments));
    })->byDefault();
    $this->github->shouldReceive('resolveReviewThreadsOf')->byDefault();
    app()->instance(GitHubAppService::class, $this->github);

    $this->publish = function (PrReview $review, DeepReviewResult $result, array $metadata = [], ?DeepReviewPlan $plan = null): void {
        app(DeepReviewPublisher::class)->publish(
            $review, $this->repository, $this->task, $plan ?? publisherPlan(), $result,
            array_merge(publisherMetadata(), $metadata), fn (): ?string => null, '_Made an update?_',
        );
    };
});

it('posts a reproduced finding inline with its proof block and stores proof_status', function () {
    $review = publisherReview($this->task);

    ($this->publish)($review, publisherResult([publisherCandidate(['severity' => 'must_fix'])]));

    expect($this->posted)->toHaveCount(1);
    [$installationId, $repo, $prNumber, $body, $event, $comments, $headSha] = $this->posted[0];
    expect($installationId)->toBe(12345)->and($repo)->toBe('acme/widgets')->and($prNumber)->toBe(42)
        ->and($event)->toBe('COMMENT')->and($headSha)->toBe(DEEP_HEAD)
        ->and($comments)->toHaveCount(1)
        ->and($comments[0]['path'])->toBe(DEEP_FILE)->and($comments[0]['line'])->toBe(85)
        ->and($comments[0]['body'])->toStartWith('**[Correctness · MUST_FIX · reproduced]**')
        ->toContain('A second refund request pays out twice.')
        ->toContain('<details><summary>Proof</summary>')
        ->toContain('php artisan test --filter=RefundTwiceTest')
        ->toContain('Found by: logic, security.')
        ->and($body)->toStartWith('**Deep review.** It ran because the change touches billing code.');

    $comment = PrReviewComment::where('github_comment_id', 5000)->sole();
    expect($comment->pr_review_id)->toBe($review->id)->and($comment->proof_status)->toBe('reproduced')
        ->and($comment->severity)->toBe('must_fix');
});

it('posts every must_fix and caps the rest, saying how many were left out', function () {
    $candidates = [];
    foreach (range(1, 12) as $number) {
        $candidates[] = publisherCandidate(['claim' => "Issue {$number}.", 'line' => 80 + ($number % 10)]);
    }
    array_unshift($candidates, publisherCandidate(['claim' => 'Critical one.', 'severity' => 'must_fix']), publisherCandidate(['claim' => 'Critical two.', 'severity' => 'must_fix']));

    ($this->publish)(publisherReview($this->task), publisherResult($candidates));

    $comments = $this->posted[0][5];
    $claims = implode("\n", array_column($comments, 'body'));
    expect($comments)->toHaveCount(12)
        ->and($claims)->toContain('Critical one.')->toContain('Critical two.')->toContain('Issue 10.')->not->toContain('Issue 11.')->not->toContain('Issue 12.')
        ->and($this->posted[0][3])->toContain('2 more findings were left out');

    $review = PrReview::sole();
    expect($review->candidates()->where('placement', 'capped')->count())->toBe(2)
        ->and($review->candidates()->where('placement', 'inline')->count())->toBe(12)
        ->and($review->deep_review['left_out'])->toBe(2);
});

it('lists unproven candidates as questions in the body and never inline', function () {
    ($this->publish)(publisherReview($this->task), publisherResult([
        publisherCandidate(['outcome' => 'unproven', 'proof_command' => null, 'proof_output' => null, 'question' => 'Is the webhook retried?', 'line' => 86]),
    ]));

    $this->github->shouldNotHaveReceived('listReviewComments');
    expect($this->posted[0][5])->toBe([])
        ->and($this->posted[0][3])->toContain("#### Questions\n\n- `" . DEEP_FILE . ':86`: Is the webhook retried?')
        ->and(PrReview::sole()->candidates()->sole()->placement)->toBe('question');
});

it('a serious open question holds an approval', function (bool $hasOpenQuestion) {
    config(['ai.providers.anthropic.key' => 'sk-ant-test']);
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    $answer = ['touched_concerns' => [], 'change_kind' => 'presentation_or_internal', 'is_uncertain' => false];
    Ai::fakeAgent(ConcernClassifier::class, [$answer, $answer]);
    $this->repository->setApproval(3, 'enforce', null);

    $this->github->shouldReceive('appBotLogin')->andReturn('yak[bot]');
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn([
        'state' => 'open', 'draft' => false, 'auto_merge' => null, 'changed_files' => 1, 'commits' => 1,
        'head' => ['sha' => DEEP_HEAD, 'repo' => ['full_name' => 'acme/widgets']],
        'base' => ['ref' => 'main', 'repo' => ['full_name' => 'acme/widgets']], 'user' => ['login' => 'alice'],
    ]);
    $this->github->shouldReceive('hasRequiredStatusChecks')->andReturn(true);
    $this->github->shouldReceive('listPullRequestCommits')->andReturn([['author' => ['login' => 'alice'], 'commit' => ['author' => ['email' => 'alice@example.com'], 'committer' => ['email' => 'noreply@github.com'], 'message' => 'Split warnings']]]);

    $review = publisherReview($this->task);
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => [publisherFastFinding($review, 1, 900, 'consider')], 'summary' => 'x', 'decision' => []]]]);
    $candidates = [publisherCandidate(['source' => 'fast', 'fast_finding' => 1, 'outcome' => 'refuted', 'evidence' => 'Guarded earlier.', 'proof_command' => null, 'proof_output' => null])];
    if ($hasOpenQuestion) {
        $candidates[] = publisherCandidate(['outcome' => 'unproven', 'proof_command' => null, 'proof_output' => null, 'question' => 'Is the webhook retried?']);
    }
    $this->github->shouldReceive('replyToReviewComment')->andReturn(['id' => 777]);

    ($this->publish)($review->fresh(), publisherResult($candidates), ['pr_url' => $this->task->pr_url]);

    $risk = PrReview::sole()->risk_assessment;
    if ($hasOpenQuestion) {
        expect($this->posted[0][4])->toBe('COMMENT')->and($risk['candidate'])->toBe('COMMENT')
            ->and($risk['reasons'])->toContain('A question about a possible defect is open.');
    } else {
        expect($this->posted[0][4])->toBe('APPROVE')->and($risk['reasons'])->toBe([]);
    }
})->with([
    'with a serious open question' => [true],
    'without one' => [false],
]);

/**
 * Sets up an enforce-mode repository where a clean review is approved.
 */
function publisherApprovalSetup(): void
{
    config(['ai.providers.anthropic.key' => 'sk-ant-test']);
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    $answer = ['touched_concerns' => [], 'change_kind' => 'presentation_or_internal', 'is_uncertain' => false];
    Ai::fakeAgent(ConcernClassifier::class, [$answer, $answer]);
    test()->repository->setApproval(3, 'enforce', null);

    test()->github->shouldReceive('appBotLogin')->andReturn('yak[bot]');
    test()->github->shouldReceive('hasRequiredStatusChecks')->andReturn(true);
    test()->github->shouldReceive('listPullRequestCommits')->andReturn([['author' => ['login' => 'alice'], 'commit' => ['author' => ['email' => 'alice@example.com'], 'committer' => ['email' => 'noreply@github.com'], 'message' => 'Split warnings']]]);
}

/**
 * The pull request as GitHub returns it, with the given head.
 *
 * @return array<string, mixed>
 */
function publisherPullRequest(string $head = DEEP_HEAD): array
{
    return [
        'state' => 'open', 'draft' => false, 'auto_merge' => null, 'changed_files' => 1, 'commits' => 1,
        'head' => ['sha' => $head, 'repo' => ['full_name' => 'acme/widgets']],
        'base' => ['ref' => 'main', 'repo' => ['full_name' => 'acme/widgets']], 'user' => ['login' => 'alice'],
    ];
}

it('holds approval when the deep review withdraws a serious fast finding', function (string $severity) {
    publisherApprovalSetup();
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(publisherPullRequest());

    $review = publisherReview($this->task);
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => [publisherFastFinding($review, 1, 900, $severity)], 'summary' => 'x', 'decision' => []]]]);
    $candidates = [publisherCandidate(['source' => 'fast', 'fast_finding' => 1, 'outcome' => 'refuted', 'evidence' => 'Guarded earlier.', 'proof_command' => null, 'proof_output' => null])];
    $this->github->shouldReceive('replyToReviewComment')->once()->andReturn(['id' => 777]);

    ($this->publish)($review->fresh(), publisherResult($candidates), ['pr_url' => $this->task->pr_url]);

    $risk = PrReview::sole()->risk_assessment;
    expect($this->posted[0][4])->toBe('COMMENT')
        ->and($risk['candidate'])->toBe('COMMENT')
        ->and($risk['reasons'])->toContain('The deep review withdrew a finding from the first review. A person should confirm.')
        ->and(PrReviewComment::where('github_comment_id', 900)->value('resolution_status'))->toBe('withdrawn');
})->with(['must_fix' => ['must_fix'], 'should_fix' => ['should_fix']]);

it('does not hold approval when the deep review withdraws only a consider finding', function () {
    publisherApprovalSetup();
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(publisherPullRequest());

    $review = publisherReview($this->task);
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => [publisherFastFinding($review, 1, 900, 'consider')], 'summary' => 'x', 'decision' => []]]]);
    $this->github->shouldReceive('replyToReviewComment')->once()->andReturn(['id' => 777]);

    ($this->publish)($review->fresh(), publisherResult([publisherCandidate(['source' => 'fast', 'fast_finding' => 1, 'outcome' => 'refuted', 'evidence' => 'Guarded earlier.', 'proof_command' => null, 'proof_output' => null])]), ['pr_url' => $this->task->pr_url]);

    expect($this->posted[0][4])->toBe('APPROVE');
});

it('dismisses a deep approval when the head moved after it posted', function () {
    publisherApprovalSetup();
    $this->github->shouldReceive('getPullRequestOrFail')->andReturnUsing(
        fn (): array => publisherPullRequest($this->posted === [] ? DEEP_HEAD : 'ffffffffffffffffffffffffffffffffffffffff'),
    );
    $this->github->shouldReceive('dismissPullRequestReviewOrFail')->once()
        ->with(12345, 'acme/widgets', 42, 9001, 'New commits arrived while Yak was approving. Reviewing again.');
    Bus::fake();

    $review = publisherReview($this->task);
    ($this->publish)($review, publisherResult([]), ['pr_url' => $this->task->pr_url]);

    expect($this->posted[0][4])->toBe('APPROVE')
        ->and($review->fresh()->dismissed_at)->not->toBeNull()
        ->and($review->fresh()->deep_review['status'])->toBe('done');
    Bus::assertNotDispatched(DismissYakApprovalJob::class);
});

it('queues a retry when a stale deep approval cannot be dismissed', function () {
    publisherApprovalSetup();
    $this->github->shouldReceive('getPullRequestOrFail')->andReturnUsing(
        fn (): array => publisherPullRequest($this->posted === [] ? DEEP_HEAD : 'ffffffffffffffffffffffffffffffffffffffff'),
    );
    $this->github->shouldReceive('dismissPullRequestReviewOrFail')->once()->andThrow(new RuntimeException('GitHub is down'));
    Bus::fake();

    $review = publisherReview($this->task);
    ($this->publish)($review, publisherResult([]), ['pr_url' => $this->task->pr_url]);

    expect($review->fresh()->dismissed_at)->toBeNull()
        ->and($review->fresh()->deep_review['status'])->toBe('done');
    Bus::assertDispatched(DismissYakApprovalJob::class, fn (DismissYakApprovalJob $job): bool => $job->prReviewId === $review->id);
});

it('leaves a deep approval alone when the head did not move', function () {
    publisherApprovalSetup();
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(publisherPullRequest());
    $this->github->shouldNotReceive('dismissPullRequestReviewOrFail');

    $review = publisherReview($this->task);
    ($this->publish)($review, publisherResult([]), ['pr_url' => $this->task->pr_url]);

    expect($this->posted[0][4])->toBe('APPROVE')->and($review->fresh()->dismissed_at)->toBeNull();
});

const BLOCKING_SENTENCE = 'The first review requested changes for a finding that this review withdrew. A person should confirm and dismiss that review.';

/**
 * A review whose first pass requested changes for fast finding 1 (a must_fix) and 2 (a should_fix).
 */
function publisherBlockedReview(): PrReview
{
    $review = publisherReview(test()->task);
    $fast = [publisherFastFinding($review, 1, 900, 'must_fix'), publisherFastFinding($review, 2, 901, 'should_fix')];
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => $fast, 'summary' => 'x', 'decision' => ['event' => 'REQUEST_CHANGES']]]]);

    return $review->fresh();
}

function publisherRefutation(int $number): array
{
    return publisherCandidate(['source' => 'fast', 'fast_finding' => $number, 'outcome' => 'refuted', 'evidence' => 'Guarded earlier.', 'proof_command' => null, 'proof_output' => null]);
}

it('says a person should dismiss the first review when every fast must_fix was withdrawn, and never dismisses it', function () {
    $this->github->shouldReceive('replyToReviewComment')->andReturn(['id' => 777]);
    $this->github->shouldNotReceive('dismissPullRequestReviewOrFail');

    ($this->publish)(publisherBlockedReview(), publisherResult([publisherRefutation(1)]));

    expect($this->posted[0][3])->toContain(BLOCKING_SENTENCE)
        ->and(PrReview::sole()->deep_review['status'])->toBe('done');
});

it('leaves the sentence out when a fast must_fix still stands or the first review did not request changes', function (string $case) {
    $this->github->shouldReceive('replyToReviewComment')->andReturn(['id' => 777]);
    $this->github->shouldNotReceive('dismissPullRequestReviewOrFail');
    $review = publisherBlockedReview();
    $candidates = [publisherRefutation(2)];

    if ($case === 'comment review') {
        $review->update(['deep_review' => [...$review->deep_review, 'fast' => [...$review->deep_review['fast'], 'decision' => ['event' => 'COMMENT']]]]);
        $candidates = [publisherRefutation(1)];
    }

    ($this->publish)($review->fresh(), publisherResult($candidates));

    expect($this->posted[0][3])->not->toContain(BLOCKING_SENTENCE);
})->with(['the must_fix stands' => ['must_fix stands'], 'the first review only commented' => ['comment review']]);

it('marks the plan done as soon as the review posts, whatever fails afterwards', function () {
    $this->github->shouldReceive('listReviewComments')->andThrow(new RuntimeException('GitHub is down'));

    $review = publisherReview($this->task);
    ($this->publish)($review, publisherResult([publisherCandidate(['severity' => 'must_fix'])]));

    $review->refresh();
    expect($this->posted)->toHaveCount(1)
        ->and($review->deep_review['status'])->toBe('done')
        ->and($review->deep_review['github_review_id'])->toBe(9001)
        ->and($review->deep_review['fast_github_review_id'])->toBe(1111)
        ->and($review->github_review_id)->toBe(9001)
        ->and($review->verdict)->toBe('Request changes')
        ->and($review->risk_assessment)->toHaveKey('event');
});

it('keeps the plan done when a step after the post throws', function (string $step) {
    $review = publisherReview($this->task);
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => [publisherFastFinding($review, 1)], 'summary' => 'x', 'decision' => []]]]);

    match ($step) {
        'telemetry' => Telemetry::shouldReceive('record')->andThrow(new RuntimeException('telemetry down')),
        'reply' => $this->github->shouldReceive('replyToReviewComment')->andThrow(new RuntimeException('GitHub is down')),
        'comment rows' => $this->github->shouldReceive('listReviewComments')->andThrow(new RuntimeException('GitHub is down')),
    };

    ($this->publish)($review->fresh(), publisherResult([publisherCandidate(['severity' => 'must_fix']), publisherCandidate(['source' => 'fast', 'fast_finding' => 1])]));

    expect($this->posted)->toHaveCount(1)
        ->and(PrReview::sole()->deep_review['status'])->toBe('done');
})->with(['telemetry', 'reply', 'comment rows']);

it('posts a stale review against the live head', function () {
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(['head' => ['sha' => 'ffffffffffffffffffffffffffffffffffffffff']]);

    ($this->publish)(publisherReview($this->task), publisherResult([publisherCandidate(['severity' => 'must_fix'])]));

    expect($this->posted[0][6])->toBe('ffffffffffffffffffffffffffffffffffffffff')
        ->and($this->posted[0][3])->toContain('`' . substr(DEEP_HEAD, 0, 7) . '`');
});

it('posts a stale review without a commit id when the live head cannot be read', function () {
    $this->github->shouldReceive('getPullRequestOrFail')->andThrow(new RuntimeException('GitHub is down'));

    ($this->publish)(publisherReview($this->task), publisherResult([publisherCandidate(['severity' => 'must_fix'])]));

    expect($this->posted[0][6])->toBeNull()->and($this->posted[0][4])->toBe('COMMENT');
});

it('replies on a fast finding with the proof', function () {
    $review = publisherReview($this->task);
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => [publisherFastFinding($review, 1)], 'summary' => 'x', 'decision' => []]]]);
    $this->github->shouldReceive('replyToReviewComment')->once()
        ->withArgs(fn ($installationId, $repo, $prNumber, $commentId, $body) => $installationId === 12345 && $repo === 'acme/widgets' && $prNumber === 42
            && $commentId === 900 && str_starts_with($body, '**Reproduced.**') && str_contains($body, 'php artisan test --filter=RefundTwiceTest'))
        ->andReturn(['id' => 777]);

    ($this->publish)($review->fresh(), publisherResult([publisherCandidate(['source' => 'fast', 'fast_finding' => 1])]));

    $candidate = PrReview::sole()->candidates()->sole();
    expect($candidate->placement)->toBe('reply')
        ->and($candidate->pr_review_comment_id)->toBe(PrReviewComment::where('github_comment_id', 900)->sole()->id)
        ->and(PrReviewComment::where('github_comment_id', 900)->sole()->resolution_status)->toBeNull();
});

it('withdraws a refuted fast finding and resolves its thread', function () {
    $review = publisherReview($this->task);
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => [publisherFastFinding($review, 1)], 'summary' => 'x', 'decision' => []]]]);
    $this->github->shouldReceive('replyToReviewComment')->once()
        ->withArgs(fn ($installationId, $repo, $prNumber, $commentId, $body) => $commentId === 900 && str_starts_with($body, '**Withdrawn.** Guarded earlier.'))
        ->andReturn(['id' => 778]);
    $this->github->shouldReceive('resolveReviewThreadsOf')->once()->with(Mockery::any(), 'acme/widgets', 42, [900]);

    ($this->publish)($review->fresh(), publisherResult([publisherCandidate(['source' => 'fast', 'fast_finding' => 1, 'outcome' => 'refuted', 'evidence' => 'Guarded earlier.', 'proof_command' => null, 'proof_output' => null])]));

    $row = PrReviewComment::where('github_comment_id', 900)->sole();
    expect($row->resolution_status)->toBe('withdrawn')->and($row->resolution_reply_github_id)->toBe(778)
        ->and(PrReview::sole()->candidates()->sole()->placement)->toBe('reply');
});

/**
 * A review with one refuted fast finding and one deep finding, ready to publish.
 *
 * @return array{0: PrReview, 1: DeepReviewResult}
 */
function publisherRefutedScenario(): array
{
    $review = publisherReview(test()->task);
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => [publisherFastFinding($review, 1)], 'summary' => 'x', 'decision' => []]]]);
    $result = publisherResult([
        publisherCandidate(['source' => 'fast', 'fast_finding' => 1, 'outcome' => 'refuted', 'evidence' => 'Guarded earlier.', 'proof_command' => null, 'proof_output' => null]),
        publisherCandidate(['severity' => 'must_fix']),
    ]);

    return [$review->fresh(), $result];
}

it('restores a withdrawn fast comment when the review cannot be posted', function () {
    [$review, $result] = publisherRefutedScenario();
    $this->github->shouldReceive('createPullRequestReview')->andThrow(new RuntimeException('GitHub is down'));

    expect(fn () => ($this->publish)($review, $result))->toThrow(RuntimeException::class);

    $row = PrReviewComment::where('github_comment_id', 900)->sole();
    expect($row->resolution_status)->toBeNull()->and($row->resolution_reply_github_id)->toBeNull()
        ->and($review->fresh()->deep_review['status'])->toBe('running');
});

it('keeps the candidate rows when the review cannot be posted', function () {
    [$review, $result] = publisherRefutedScenario();
    $this->github->shouldReceive('createPullRequestReview')->andThrow(new RuntimeException('GitHub is down'));

    expect(fn () => ($this->publish)($review, $result))->toThrow(RuntimeException::class);

    expect($review->candidates()->count())->toBe(2);
});

it('does not duplicate candidate rows on a second publish', function () {
    [$review, $result] = publisherRefutedScenario();
    $this->github->shouldReceive('replyToReviewComment')->andReturn(['id' => 777]);
    $this->github->shouldReceive('createPullRequestReview')->andThrow(new RuntimeException('GitHub is down'));

    expect(fn () => ($this->publish)($review, $result))->toThrow(RuntimeException::class);
    expect(fn () => ($this->publish)($review->fresh(), $result))->toThrow(RuntimeException::class);

    expect($review->candidates()->count())->toBe(2);
});

it('keeps publishing when a fast reply fails', function () {
    $review = publisherReview($this->task);
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => [publisherFastFinding($review, 1)], 'summary' => 'x', 'decision' => []]]]);
    $this->github->shouldReceive('replyToReviewComment')->andThrow(new RuntimeException('GitHub is down'));

    ($this->publish)($review->fresh(), publisherResult([publisherCandidate(['source' => 'fast', 'fast_finding' => 1])]));

    expect(PrReview::sole()->deep_review['status'])->toBe('done')
        ->and(PrReview::sole()->candidates()->sole()->placement)->toBe('none')
        ->and($this->task->logs()->where('message', 'Failed to post deep review reply')->exists())->toBeTrue();
});

it('lists the outcome of a fast finding that had no inline comment in the body', function () {
    $review = publisherReview($this->task);
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => [publisherFastFinding($review, 1, null)], 'summary' => 'x', 'decision' => []]]]);

    ($this->publish)($review->fresh(), publisherResult([publisherCandidate(['source' => 'fast', 'fast_finding' => 1])]));

    $this->github->shouldNotHaveReceived('replyToReviewComment');
    expect($this->posted[0][3])->toContain('#### Earlier findings')->toContain('The deep review reproduced this.')
        ->and(PrReview::sole()->candidates()->sole()->placement)->toBe('body');
});

it('a fast candidate whose number does not exist is stored and skipped', function () {
    $review = publisherReview($this->task);

    ($this->publish)($review, publisherResult([publisherCandidate(['source' => 'fast', 'fast_finding' => 99])]));

    $this->github->shouldNotHaveReceived('replyToReviewComment');
    $candidate = PrReview::sole()->candidates()->sole();
    expect($candidate->placement)->toBe('none')->and($candidate->pr_review_comment_id)->toBeNull()
        ->and(PrReview::sole()->deep_review['status'])->toBe('done');
});

it('a finding outside the diff is folded into the body', function (int $line) {
    ($this->publish)(publisherReview($this->task), publisherResult([publisherCandidate(['severity' => 'must_fix', 'line' => $line])]));

    $this->github->shouldNotHaveReceived('listReviewComments');
    expect($this->posted[0][5])->toBe([])
        ->and($this->posted[0][3])->toContain('#### Findings')->toContain('**[Correctness · MUST_FIX · reproduced]** `' . DEEP_FILE . ":{$line}`")
        ->toContain('A second refund request pays out twice.')
        ->and(PrReview::sole()->candidates()->sole()->placement)->toBe('body');
})->with(['past the hunk' => [500], 'no line' => [0]]);

it('does not post a finding on an excluded path', function () {
    ($this->publish)(publisherReview($this->task), publisherResult([publisherCandidate(['file' => 'vendor/acme/lib/Thing.php'])]));

    expect($this->posted[0][5])->toBe([])->and($this->posted[0][3])->toContain('No further findings.')
        ->and(PrReview::sole()->candidates()->sole()->placement)->toBe('none');
});

it('a deep pass with no findings posts a one line review and still updates the row', function () {
    $review = publisherReview($this->task);

    ($this->publish)($review, publisherResult([]));

    expect($this->posted[0][3])->toStartWith("**Deep review.** It ran because the change touches billing code.\n\nNo further findings.")
        ->and($this->posted[0][4])->toBe('COMMENT')->and($this->posted[0][5])->toBe([]);

    $review->refresh();
    expect($review->github_review_id)->toBe(9001)->and($review->deep_review['status'])->toBe('done')
        ->and($review->deep_review['fast_github_review_id'])->toBe(1111);
});

it('falls back to a body-only comment when GitHub rejects the line comments', function () {
    $this->github->shouldReceive('createPullRequestReview')->twice()->andReturnUsing(function (...$arguments) {
        $this->posted[] = $arguments;
        if (count($this->posted) === 1) {
            throw new RuntimeException('Unprocessable');
        }

        return ['id' => 9002];
    });

    ($this->publish)(publisherReview($this->task), publisherResult([publisherCandidate(['severity' => 'must_fix'])]));

    $this->github->shouldNotHaveReceived('listReviewComments');
    expect($this->posted)->toHaveCount(2)
        ->and($this->posted[0][5])->toHaveCount(1)
        ->and($this->posted[1][5])->toBe([])->and($this->posted[1][4])->toBe('COMMENT')
        ->and($this->posted[1][3])->toContain('#### Findings')->toContain('A second refund request pays out twice.')->toContain('GitHub rejected the original review')
        ->and(PrReviewComment::count())->toBe(0)
        ->and(PrReview::sole()->candidates()->sole()->placement)->toBe('body')
        ->and(PrReview::sole()->github_review_id)->toBe(9002);
});

it('posts body-only as COMMENT when the head moved', function () {
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(['head' => ['sha' => 'ffffffffffffffffffffffffffffffffffffffff']]);
    $review = publisherReview($this->task);
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => [publisherFastFinding($review, 1)], 'summary' => 'x', 'decision' => []]]]);

    ($this->publish)($review->fresh(), publisherResult([
        publisherCandidate(['severity' => 'must_fix']),
        publisherCandidate(['source' => 'fast', 'fast_finding' => 1]),
    ]));

    $this->github->shouldNotHaveReceived('listReviewComments');
    $this->github->shouldNotHaveReceived('replyToReviewComment');
    expect($this->posted[0][5])->toBe([])->and($this->posted[0][4])->toBe('COMMENT')
        ->and($this->posted[0][3])->toContain('New commits arrived while this review ran')->toContain('A second refund request pays out twice.')
        ->and(PrReviewComment::where('pr_review_id', $review->id)->count())->toBe(1)
        ->and(PrReview::sole()->deep_review['stale'])->toBeTrue()
        ->and(PrReview::sole()->candidates()->where('source', 'specialist')->sole()->placement)->toBe('body');
});

it('updates the row: deep review id becomes github_review_id, the fast id is kept, risk_assessment and verdict are combined', function () {
    $review = publisherReview($this->task);
    $fast = [publisherFastFinding($review, 1, 900, 'should_fix'), publisherFastFinding($review, 2, 901, 'should_fix')];
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => $fast, 'summary' => 'x', 'decision' => ['event' => 'COMMENT']]]]);
    $this->github->shouldReceive('replyToReviewComment')->andReturn(['id' => 777]);

    ($this->publish)($review->fresh(), publisherResult([
        publisherCandidate(['source' => 'fast', 'fast_finding' => 2, 'outcome' => 'refuted', 'evidence' => 'Guarded earlier.', 'proof_command' => null, 'proof_output' => null]),
        publisherCandidate(['severity' => 'must_fix']),
    ]));

    $review->refresh();
    expect($review->github_review_id)->toBe(9001)
        ->and($review->verdict)->toBe('Request changes')
        ->and($review->risk_assessment)->toMatchArray(['head_sha' => DEEP_HEAD, 'base_sha' => 'base0000', 'findings_count' => 2, 'event' => 'COMMENT'])
        ->and($review->deep_review)->toMatchArray([
            'status' => 'done', 'github_review_id' => 9001, 'fast_github_review_id' => 1111, 'summary' => 'Looked at the refund flow.',
            'left_out' => 0, 'stale' => false, 'counts' => ['reproduced' => 1, 'traced' => 0, 'refuted' => 1, 'unproven' => 0],
        ])
        ->and($review->deep_review['specialists_run'])->toBe([['name' => 'logic', 'run' => 1, 'candidates' => 2, 'note' => '']]);
});

it('infers an approve verdict when nothing is left and approve with suggestions for a should_fix', function () {
    $review = publisherReview($this->task);
    ($this->publish)($review, publisherResult([publisherCandidate()]));

    expect($review->fresh()->verdict)->toBe('Approve with suggestions');

    $clean = publisherReview($this->task);
    ($this->publish)($clean, publisherResult([]));

    expect($clean->fresh()->verdict)->toBe('Approve');
});

it('stores one candidate row per candidate with its placement', function () {
    $review = publisherReview($this->task);
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => [publisherFastFinding($review, 1)], 'summary' => 'x', 'decision' => []]]]);
    $this->github->shouldReceive('replyToReviewComment')->andReturn(['id' => 777]);

    ($this->publish)($review->fresh(), publisherResult([
        publisherCandidate(['claim' => 'Inline.', 'proof_script' => ['path' => 'tests/RefundTest.php', 'content' => '<?php // test']]),
        publisherCandidate(['claim' => 'Folded.', 'line' => 500, 'outcome' => 'traced', 'proof_command' => null, 'proof_output' => null]),
        publisherCandidate(['claim' => 'A question.', 'outcome' => 'unproven', 'question' => 'Why?']),
        publisherCandidate(['claim' => 'Refuted.', 'outcome' => 'refuted', 'evidence' => 'Not reachable.']),
        publisherCandidate(['claim' => 'Fast one.', 'source' => 'fast', 'fast_finding' => 1, 'outcome' => 'traced']),
    ]));

    $candidates = PrReview::sole()->candidates()->orderBy('id')->get();
    expect($candidates->pluck('placement')->all())->toBe(['inline', 'body', 'question', 'none', 'reply'])
        ->and($candidates->pluck('yak_task_id')->unique()->all())->toBe([$this->task->id])
        ->and($candidates[0])->raised_by->toBe(['logic#1', 'security#1'])
        ->proof_script_path->toBe('tests/RefundTest.php')->proof_command->toBe('php artisan test --filter=RefundTwiceTest')
        ->file_path->toBe(DEEP_FILE)->line_number->toBe(85)->failure_scenario->toBe('Two requests arrive together.');
});

it('records review.deep_submitted', function () {
    $review = publisherReview($this->task);

    ($this->publish)($review, publisherResult([
        publisherCandidate(['severity' => 'must_fix']),
        publisherCandidate(['claim' => 'A question.', 'outcome' => 'unproven', 'question' => 'Why?']),
    ]));

    $event = TelemetryEvent::where('name', 'review.deep_submitted')->sole();
    expect($event->yak_task_id)->toBe($this->task->id)->and($event->subject_id)->toBe($review->id)
        ->and($event->properties)->toMatchArray([
            'reasons' => ['billing'], 'is_critical' => false, 'findings' => 1, 'inline' => 1, 'left_out' => 0,
            'github_event' => 'COMMENT', 'stale' => false, 'counts' => ['reproduced' => 1, 'traced' => 0, 'refuted' => 0, 'unproven' => 1],
        ]);
});

it('posts a plain inline comment, a verdict summary and no deep review label when the style is plain', function () {
    $this->repository->update(['pr_review_comment_style' => 'plain']);

    ($this->publish)(publisherReview($this->task), publisherResult([publisherCandidate(['severity' => 'must_fix'])]));

    [, , , $body, , $comments] = $this->posted[0];
    expect($comments[0]['body'])->toStartWith('**Blocks merge.** A second refund request pays out twice.')
        ->toContain('<details><summary>Reproduced in the sandbox</summary>')
        ->toEndWith('<sub>Correctness · found by logic and security</sub>')
        ->not->toContain('**[')
        ->and($body)->toStartWith('**1 problem blocks this merge.** The details are inline below, and each proven one shows how it was checked.')
        ->toContain('<details><summary>How this review was done</summary>')
        ->toContain('<details><summary>For the reviewer</summary>')
        ->not->toContain('**Deep review.**')
        ->and(PrReviewComment::where('github_comment_id', 5000)->sole()->proof_status)->toBe('reproduced');
});

it('posts an unproven candidate on a diff line as an inline question and lists it in the summary', function () {
    $this->repository->update(['pr_review_comment_style' => 'plain']);

    ($this->publish)($review = publisherReview($this->task), publisherResult([
        publisherCandidate(['outcome' => 'unproven', 'evidence' => null, 'proof_command' => null, 'proof_output' => null, 'question' => 'Is the webhook retried?', 'line' => 86, 'severity' => 'must_fix']),
    ]));

    [, , , $body, , $comments] = $this->posted[0];
    $row = PrReviewComment::where('pr_review_id', $review->id)->sole();
    $candidate = $review->candidates()->sole();

    expect($comments)->toHaveCount(1)
        ->and($comments[0]['line'])->toBe(86)
        ->and($comments[0]['body'])->toBe("**Question.** Is the webhook retried?\n\n<sub>Correctness · found by logic and security · the code alone does not answer this</sub>")
        ->and($row->severity)->toBe('consider')->and($row->proof_status)->toBe('unproven')->and($row->category)->toBe('Correctness')
        ->and($candidate->placement)->toBe('inline')->and($candidate->pr_review_comment_id)->toBe($row->id)
        ->and($body)->toStartWith('**No problems found.** 1 question needs an answer from a person. The details are inline below')
        ->toContain("**Questions**\n\n1. `" . DEEP_FILE . ':86` Is the webhook retried?');
});

it('lists a question outside the diff in the summary only', function () {
    $this->repository->update(['pr_review_comment_style' => 'plain']);

    ($this->publish)($review = publisherReview($this->task), publisherResult([
        publisherCandidate(['outcome' => 'unproven', 'proof_command' => null, 'proof_output' => null, 'question' => 'Is the webhook retried?', 'line' => 400]),
    ]));

    [, , , $body, , $comments] = $this->posted[0];

    expect($comments)->toBe([])
        ->and($body)->toContain("**Questions**\n\n1. `" . DEEP_FILE . ':400` Is the webhook retried?')
        ->and($body)->toStartWith('**No problems found.** 1 question needs an answer from a person.')
        ->not->toContain('The details are inline below')
        ->and($review->candidates()->sole()->placement)->toBe('question')
        ->and(PrReviewComment::count())->toBe(0);
});

it('posts no inline question on an excluded path', function () {
    $this->repository->update(['pr_review_comment_style' => 'plain', 'pr_review_path_excludes' => ['app/Billing/**']]);

    ($this->publish)(publisherReview($this->task), publisherResult([
        publisherCandidate(['outcome' => 'unproven', 'proof_command' => null, 'proof_output' => null, 'question' => 'Is the webhook retried?', 'line' => 86]),
    ]));

    expect($this->posted[0][5])->toBe([])->and($this->posted[0][3])->toContain('**Questions**');
});

it('leaves an unproven candidate out of the inline comments in labels style', function () {
    ($this->publish)(publisherReview($this->task), publisherResult([
        publisherCandidate(['outcome' => 'unproven', 'proof_command' => null, 'proof_output' => null, 'question' => 'Is the webhook retried?', 'line' => 86]),
    ]));

    expect($this->posted[0][5])->toBe([])->and(PrReviewComment::count())->toBe(0);
});

it('counts the verdict over the whole review and says what the first review did', function () {
    $this->repository->update(['pr_review_comment_style' => 'plain']);
    $review = publisherReview($this->task);
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => [
        publisherFastFinding($review, 1, 900, 'should_fix'),
        publisherFastFinding($review, 2, 901, 'must_fix'),
        publisherFastFinding($review, 3, null, 'consider'),
    ], 'summary' => 'x', 'decision' => ['event' => 'COMMENT']]]]);
    $this->github->shouldReceive('replyToReviewComment')->andReturn(['id' => 777]);

    ($this->publish)($review->fresh(), publisherResult([
        publisherCandidate(['source' => 'fast', 'fast_finding' => 1, 'outcome' => 'refuted', 'evidence' => 'Guarded earlier.', 'proof_command' => null, 'proof_output' => null]),
        publisherCandidate(['source' => 'fast', 'fast_finding' => 2, 'outcome' => 'reproduced']),
        publisherCandidate(['claim' => 'Another.', 'line' => 87]),
    ]));

    expect($this->posted[0][3])->toStartWith('**1 problem blocks this merge.** 1 more should be fixed.')
        ->toContain('From the first review: 1 finding confirmed, 1 withdrawn.')
        ->and($review->fresh()->deep_review['tally'])->toBe(['blocking' => 1, 'should_fix' => 1, 'questions' => 0, 'nits' => 1]);
});

it('replies on a first review thread in plain words', function () {
    $this->repository->update(['pr_review_comment_style' => 'plain']);
    $review = publisherReview($this->task);
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => [publisherFastFinding($review, 1, 900)], 'summary' => 'x', 'decision' => ['event' => 'COMMENT']]]]);
    $replies = [];
    $this->github->shouldReceive('replyToReviewComment')->andReturnUsing(function (...$arguments) use (&$replies) {
        $replies[] = $arguments;

        return ['id' => 777];
    });

    ($this->publish)($review->fresh(), publisherResult([publisherCandidate(['source' => 'fast', 'fast_finding' => 1, 'outcome' => 'reproduced'])]));

    expect($replies)->toHaveCount(1)
        ->and($replies[0][4])->toStartWith("**Confirmed.** Yak reproduced this in the sandbox.\n\n<details><summary>Reproduced in the sandbox</summary>");
});

/**
 * @return list<array<string, mixed>>
 */
function publisherNitsAndFixes(): array
{
    $candidates = [];
    foreach (range(1, 5) as $number) {
        $candidates[] = publisherCandidate(['severity' => 'consider', 'claim' => "nit: Nit {$number}.", 'line' => 80 + $number]);
    }
    $candidates[] = publisherCandidate(['claim' => 'Fix one.', 'line' => 86]);
    $candidates[] = publisherCandidate(['claim' => 'Fix two.', 'line' => 87]);

    return $candidates;
}

it('posts at most three nits and every should-fix, and says how many were left out', function () {
    $this->repository->update(['pr_review_comment_style' => 'plain']);

    ($this->publish)($review = publisherReview($this->task), publisherResult(publisherNitsAndFixes()));

    $bodies = implode("\n", array_column($this->posted[0][5], 'body'));
    expect($this->posted[0][5])->toHaveCount(5)
        ->and($bodies)->toContain('Fix one.')->toContain('Fix two.')->toContain('Nit 1.')->toContain('Nit 3.')->not->toContain('Nit 4.')
        ->and($this->posted[0][3])->toContain('2 more findings were left out')
        ->toStartWith('**Nothing blocks this merge.** 2 things should be fixed. There are also 3 nits.')
        ->and($review->candidates()->where('placement', 'capped')->count())->toBe(2)
        ->and($review->candidates()->where('placement', 'inline')->count())->toBe(5)
        ->and($review->fresh()->deep_review['tally']['nits'])->toBe(3);
});

it('applies the nit limit in the labels style too', function () {
    ($this->publish)($review = publisherReview($this->task), publisherResult(publisherNitsAndFixes()));

    expect($this->posted[0][5])->toHaveCount(5)->and($review->candidates()->where('placement', 'capped')->count())->toBe(2);
});

it('posts no nit when the nit limit is zero, and never limits a must-fix', function () {
    config()->set('yak.pr_review.deep.max_nits', 0);
    $candidates = [...publisherNitsAndFixes(), publisherCandidate(['severity' => 'must_fix', 'claim' => 'Blocker.', 'line' => 88])];

    ($this->publish)($review = publisherReview($this->task), publisherResult($candidates));

    $bodies = implode("\n", array_column($this->posted[0][5], 'body'));
    expect($this->posted[0][5])->toHaveCount(3)
        ->and($bodies)->toContain('Blocker.')->not->toContain('Nit 1.')
        ->and($review->candidates()->where('placement', 'capped')->count())->toBe(5);
});

/**
 * A first review with two standing findings, one withdrawn by the deep review, and its stored graphics.
 */
function publisherGraphicsReview(YakTask $task): PrReview
{
    $review = publisherReview($task);
    $review->update([
        'deep_review' => [...$review->deep_review, 'fast' => ['findings' => [
            publisherFastFinding($review, 1, 900, 'should_fix'),
            publisherFastFinding($review, 2, 901, 'must_fix'),
        ], 'summary' => 'x', 'decision' => ['event' => 'COMMENT']]],
        'graphics' => ['first' => ['is_final' => false, 'yak_opened' => false, 'details' => ['proof' => null, 'earlier' => '1 finding fixed', 'checked_by' => null]]],
    ]);

    return $review->fresh();
}

/**
 * Stores the deep review's graphics state that the publisher handed to the queued graphics job, as that job does.
 */
function publisherStoreDeepGraphics(PrReview $review): PrReview
{
    $job = Queue::pushed(AddReviewGraphicsJob::class, fn (AddReviewGraphicsJob $job): bool => $job->prReviewId === $review->id && $job->which === 'deep')->sole();
    $review->update(['graphics' => [...($review->graphics ?? []), 'deep' => $job->state]]);

    return $review->fresh();
}

/**
 * @return list<array<string, mixed>>
 */
function publisherGraphicsCandidates(): array
{
    return [
        publisherCandidate(['source' => 'fast', 'fast_finding' => 1, 'outcome' => 'refuted', 'evidence' => 'Guarded earlier.', 'proof_command' => null, 'proof_output' => null]),
        publisherCandidate(['source' => 'fast', 'fast_finding' => 2, 'outcome' => 'reproduced']),
        publisherCandidate(['claim' => 'Another.', 'line' => 87]),
        publisherCandidate(['claim' => 'Traced one.', 'line' => 88, 'outcome' => 'traced', 'proof_command' => null, 'proof_output' => null]),
        publisherCandidate(['outcome' => 'unproven', 'evidence' => null, 'proof_command' => null, 'proof_output' => null, 'question' => 'Is the webhook retried?', 'line' => 86]),
    ];
}

it('posts the plain deep review with the text table over what the verdict counts and stores its state', function () {
    $this->repository->update(['pr_review_comment_style' => 'plain']);
    $this->github->shouldReceive('replyToReviewComment')->andReturn(['id' => 777]);

    ($this->publish)($review = publisherGraphicsReview($this->task), publisherResult(publisherGraphicsCandidates()));

    $review = publisherStoreDeepGraphics($review);
    $deep = $review->graphics['deep'];
    $parts = ReviewBodyParts::fromArray($deep['parts']);

    expect($this->posted[0][3])->toBe($parts->text())
        ->and($parts->verdict)->toStartWith('**1 problem blocks this merge.** 2 more should be fixed, and 1 question needs an answer from a person.')
        ->and($parts->table)->toStartWith("| File | Findings |\n| --- | --- |\n| `" . DEEP_FILE . '` | [L85]')
        ->and(substr_count($parts->table, '](https://github.com/acme/widgets/pull/42/files#diff-'))->toBe(4)
        ->and($parts->after)->toStartWith('**Questions**')
        ->and($deep)->toMatchArray([
            'github_review_id' => 9001, 'is_final' => true, 'status_line' => '',
            'counts' => $review->deep_review['tally'],
            'has_inline_comments' => true, 'commit' => DEEP_HEAD, 'yak_opened' => false, 'applied' => null,
            'details' => ['proof' => '1 reproduced by running code, 1 traced', 'earlier' => '1 finding fixed', 'checked_by' => 'logic'],
        ])
        ->and($deep['items'])->toBe([
            ['file' => DEEP_FILE, 'line' => 85, 'kind' => 'blocks', 'comment_id' => 901],
            ['file' => DEEP_FILE, 'line' => 87, 'kind' => 'should_fix', 'comment_id' => 5000],
            ['file' => DEEP_FILE, 'line' => 88, 'kind' => 'should_fix', 'comment_id' => 5001],
            ['file' => DEEP_FILE, 'line' => 86, 'kind' => 'question', 'comment_id' => 5002],
        ])
        ->and($review->graphics['first']['is_final'])->toBeFalse();
});

it('stores the deep review items without its own comment ids when GitHub rejects the line comments', function () {
    $this->repository->update(['pr_review_comment_style' => 'plain']);
    $this->github->shouldReceive('replyToReviewComment')->andReturn(['id' => 777]);
    $this->github->shouldReceive('createPullRequestReview')->twice()->andReturnUsing(function (...$arguments) {
        $this->posted[] = $arguments;
        if (count($this->posted) === 1) {
            throw new RuntimeException('Unprocessable');
        }

        return ['id' => 9002];
    });

    ($this->publish)($review = publisherGraphicsReview($this->task), publisherResult(publisherGraphicsCandidates()));

    $review = publisherStoreDeepGraphics($review);
    $deep = $review->graphics['deep'];
    $parts = ReviewBodyParts::fromArray($deep['parts']);

    expect($this->posted[1][3])->toBe($parts->text())
        ->and($parts->table)->toContain('| `' . DEEP_FILE . '` |')
        ->and($parts->after)->toEndWith('GitHub rejected the original review; posted as a comment only.')
        ->and($deep['github_review_id'])->toBe(9002)
        ->and($deep['has_inline_comments'])->toBeFalse()
        ->and(array_column($deep['items'], 'comment_id'))->toBe([901, null, null, null])
        ->and(ReviewBodyComposer::compose($review, 'deep'))->toBe($this->posted[1][3]);
});

it('treats the pull request as opened by Yak when the first review stored no answer', function () {
    $this->repository->update(['pr_review_comment_style' => 'plain']);

    ($this->publish)($review = publisherReview($this->task), publisherResult([publisherCandidate()]));

    $review = publisherStoreDeepGraphics($review);

    expect($review->graphics)->toHaveKeys(['deep'])->not->toHaveKey('first')
        ->and($review->graphics['deep']['yak_opened'])->toBeTrue()
        ->and($review->graphics['deep']['details']['earlier'])->toBeNull();
});

it('stores no graphics for a labels deep review', function () {
    ($this->publish)($review = publisherReview($this->task), publisherResult([publisherCandidate()]));

    expect($review->fresh()->graphics)->toBeNull()->and($this->posted[0][3])->not->toContain('| File | Findings |');
    Queue::assertNotPushed(AddReviewGraphicsJob::class);
});

it('stores each deep finding as a row with its placement, proof and candidate', function () {
    $review = publisherReview($this->task);
    $result = publisherResult([
        publisherCandidate(['severity' => 'must_fix', 'claim' => 'Inline one.']),
        publisherCandidate(['severity' => 'should_fix', 'claim' => 'Outside the diff.', 'line' => 400]),
        publisherCandidate(['severity' => 'consider', 'claim' => 'A nit outside the diff.', 'line' => 401, 'outcome' => 'traced']),
        publisherCandidate(['claim' => 'Refuted one.', 'outcome' => 'refuted', 'line' => 90]),
        publisherCandidate(['claim' => 'Is this safe?', 'outcome' => 'unproven', 'line' => 402, 'question' => 'Is this safe?', 'proof_command' => null, 'proof_output' => null]),
    ]);

    ($this->publish)($review, $result);

    $findings = $review->findings()->orderBy('id')->get();
    $inline = $findings->firstWhere('placement', 'inline');

    expect($findings)->toHaveCount(4)
        ->and($findings->pluck('source')->unique()->all())->toBe(['deep'])
        ->and($findings->pluck('body')->all())->toBe(['Inline one.', 'Outside the diff.', 'A nit outside the diff.', 'Is this safe?'])
        ->and($findings->pluck('placement')->all())->toBe(['inline', 'body', 'nitpick', 'body'])
        ->and($findings->pluck('proof_status')->all())->toBe(['reproduced', 'reproduced', 'traced', 'unproven'])
        ->and($findings->pluck('is_question')->all())->toBe([false, false, false, true])
        ->and($findings->last()->severity)->toBe('consider')
        ->and($inline->pr_review_comment_id)->toBe(PrReviewComment::where('github_comment_id', 5000)->sole()->id)
        ->and($inline->pr_review_candidate_id)->toBe($review->candidates()->where('claim', 'Inline one.')->sole()->id)
        ->and($findings->pluck('round')->unique()->all())->toBe([1]);
});

it('stores a finding the cap cut as capped, never posted', function () {
    config()->set('yak.pr_review.max_findings_per_review', 1);
    $review = publisherReview($this->task);

    ($this->publish)($review, publisherResult([
        publisherCandidate(['claim' => 'Kept.']),
        publisherCandidate(['claim' => 'Cut.', 'line' => 86]),
    ]));

    $capped = $review->findings()->where('placement', 'capped')->sole();
    expect($capped->body)->toBe('Cut.')->and($capped->pr_review_comment_id)->toBeNull()
        ->and($this->posted[0][5])->toHaveCount(1);
});

it('withdraws the finding rows of a refuted first-review finding, folded into the body or inline', function () {
    $review = publisherReview($this->task);
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => [publisherFastFinding($review, 1), publisherFastFinding($review, 2, null)], 'summary' => 'x', 'decision' => []]]]);
    $inlineFinding = PrReviewFinding::factory()->for($review, 'review')->create(['pr_url' => $review->pr_url, 'finding_number' => 1, 'source' => 'fast', 'pr_review_comment_id' => PrReviewComment::where('github_comment_id', 900)->value('id')]);
    $bodyFinding = PrReviewFinding::factory()->for($review, 'review')->create(['pr_url' => $review->pr_url, 'finding_number' => 2, 'source' => 'fast', 'placement' => 'body']);
    $this->github->shouldReceive('replyToReviewComment')->andReturn(['id' => 778]);

    ($this->publish)($review->fresh(), publisherResult([
        publisherCandidate(['source' => 'fast', 'fast_finding' => 1, 'outcome' => 'refuted', 'evidence' => 'Guarded earlier.', 'proof_command' => null, 'proof_output' => null]),
        publisherCandidate(['source' => 'fast', 'fast_finding' => 2, 'outcome' => 'refuted', 'evidence' => 'Also guarded.', 'proof_command' => null, 'proof_output' => null]),
    ]));

    expect($inlineFinding->fresh()->resolution_status)->toBe('withdrawn')
        ->and($bodyFinding->fresh()->resolution_status)->toBe('withdrawn')
        ->and($review->findings()->where('source', 'deep')->count())->toBe(0);
});

it('withdraws the finding rows of a refuted first-review finding on a stale review, as the verdict drops it', function () {
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(['head' => ['sha' => 'ffffffffffffffffffffffffffffffffffffffff']]);
    $review = publisherReview($this->task);
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => [publisherFastFinding($review, 1, null)], 'summary' => 'x', 'decision' => []]]]);
    $bodyFinding = PrReviewFinding::factory()->for($review, 'review')->create(['pr_url' => $review->pr_url, 'finding_number' => 1, 'source' => 'fast', 'placement' => 'body']);

    ($this->publish)($review->fresh(), publisherResult([
        publisherCandidate(['source' => 'fast', 'fast_finding' => 1, 'outcome' => 'refuted', 'evidence' => 'Guarded earlier.', 'proof_command' => null, 'proof_output' => null]),
    ]));

    expect($bodyFinding->fresh()->resolution_status)->toBe('withdrawn');
});

it('does not duplicate the finding rows on a second publish', function () {
    $review = publisherReview($this->task);
    $result = publisherResult([publisherCandidate()]);

    ($this->publish)($review, $result);
    ($this->publish)($review->fresh(), $result);

    expect($review->findings()->count())->toBe(1);
});

it('keeps the deep review recorded as done when its findings cannot be stored', function () {
    $review = publisherReview($this->task);
    $recorder = mock(ReviewFindingRecorder::class);
    $recorder->shouldReceive('recordDeep')->andThrow(new RuntimeException('disk full'));
    app()->instance(ReviewFindingRecorder::class, $recorder);

    ($this->publish)($review, publisherResult([publisherCandidate()]));

    expect($review->fresh()->deep_review['status'])->toBe('done');
});

it('keeps the risk of the first review when the deep review rewrites the assessment', function () {
    $review = publisherReview($this->task);
    $review->update(['risk_assessment' => [...$review->risk_assessment, 'risk' => 'low']]);

    ($this->publish)($review->fresh(), publisherResult([publisherCandidate()]));

    expect($review->fresh()->risk_assessment['risk'])->toBe('low');
});
