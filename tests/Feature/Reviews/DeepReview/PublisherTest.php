<?php

use App\Ai\Agents\ConcernClassifier;
use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\DeepReviewCandidate;
use App\DataTransferObjects\DeepReviewPlan;
use App\DataTransferObjects\DeepReviewResult;
use App\Enums\TaskMode;
use App\Exceptions\PullRequestReviewRejected;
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

const REVIEWS_G2_FILE = 'app/Billing/Refunds.php';
const REVIEWS_G2_HEAD = '1234567890abcdef1234567890abcdef12345678';

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function reviewsG2PublisherCandidate(array $overrides = []): array
{
    return array_merge([
        'source' => 'specialist',
        'fast_finding' => null,
        'raised_by' => ['logic#1', 'security#1'],
        'file' => REVIEWS_G2_FILE,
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
function reviewsG2PublisherResult(array $candidates): DeepReviewResult
{
    return new DeepReviewResult(
        'Looked at the refund flow.',
        [['name' => 'logic', 'run' => 1, 'candidates' => count($candidates), 'note' => '']],
        array_map(fn (array $raw, int $index): DeepReviewCandidate => DeepReviewCandidate::fromArray($raw, $index), $candidates, array_keys($candidates)),
    );
}

function reviewsG2PublisherPlan(): DeepReviewPlan
{
    return new DeepReviewPlan(true, [['code' => 'billing', 'text' => 'the change touches billing code']], false, [
        ['name' => 'logic', 'model' => 'fable', 'runs' => 1, 'file_orders' => []],
    ], []);
}

/**
 * @param  list<array<string, mixed>>  $fastFindings
 */
function reviewsG2PublisherReview(YakTask $task, array $fastFindings = []): PrReview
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
function reviewsG2PublisherFastFinding(PrReview $review, int $number, ?int $commentId = 900, string $severity = 'should_fix'): array
{
    if ($commentId !== null) {
        PrReviewComment::factory()->create([
            'pr_review_id' => $review->id, 'github_comment_id' => $commentId, 'file_path' => REVIEWS_G2_FILE,
            'line_number' => 85, 'severity' => $severity, 'category' => 'Correctness',
        ]);
    }

    return ['number' => $number, 'file' => REVIEWS_G2_FILE, 'line' => 85, 'severity' => $severity, 'category' => 'Correctness', 'body' => 'Fast claim.', 'comment_id' => $commentId];
}

/**
 * @return array<string, mixed>
 */
function reviewsG2PublisherMetadata(): array
{
    return ['pr_number' => 42, 'head_sha' => REVIEWS_G2_HEAD, 'base_sha' => 'base0000', 'base_ref' => 'main', 'author' => 'alice', 'review_scope' => 'full'];
}

function reviewsG2PublisherPatch(): string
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
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(['head' => ['sha' => REVIEWS_G2_HEAD]])->byDefault();
    $this->github->shouldReceive('listPullRequestFilesOrFail')->andReturn([['filename' => REVIEWS_G2_FILE, 'status' => 'modified', 'patch' => reviewsG2PublisherPatch()]])->byDefault();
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
            $review, $this->repository, $this->task, $plan ?? reviewsG2PublisherPlan(), $result,
            array_merge(reviewsG2PublisherMetadata(), $metadata), fn (): ?string => null, '_Made an update?_',
        );
    };
});

const REVIEWS_G2_NEWER = 'ffffffffffffffffffffffffffffffffffffffff';

const REVIEWS_G2_BLOCKING = 'The first check requested changes for a finding that this check withdrew. A person should confirm and dismiss that request.';

/** A candidate with nothing run. */
function reviewsG2Unrun(array $with = []): array
{
    return reviewsG2PublisherCandidate($with + ['proof_command' => null, 'proof_output' => null]);
}

function reviewsG2Question(array $with = []): array
{
    return reviewsG2Unrun($with + ['outcome' => 'unproven', 'question' => 'Is the webhook retried?', 'line' => 86]);
}

function reviewsG2Refuted(int $number = 1): array
{
    return reviewsG2Unrun(['source' => 'fast', 'fast_finding' => $number, 'outcome' => 'refuted', 'evidence' => 'Guarded earlier.']);
}

function reviewsG2Proven(int $number = 1, array $with = []): array
{
    return reviewsG2PublisherCandidate($with + ['source' => 'fast', 'fast_finding' => $number]);
}

/**
 * A review whose first check left these findings: [severity, comment id or null] for each.
 *
 * @param  list<array{string, ?int}>  $findings
 */
function reviewsG2WithFast(array $findings = [['should_fix', 900]], string $event = 'COMMENT'): PrReview
{
    $review = reviewsG2PublisherReview(test()->task);
    $fast = array_map(fn (array $finding, int $index): array => reviewsG2PublisherFastFinding($review, $index + 1, $finding[1], $finding[0]), $findings, array_keys($findings));
    $review->update(['deep_review' => [...$review->deep_review, 'fast' => ['findings' => $fast, 'summary' => 'x', 'decision' => ['event' => $event]]]]);

    return $review->fresh();
}

/** GitHub refuses the first review it is sent, which holds the line comments. */
function reviewsG2RejectLineComments(): void
{
    test()->github->shouldReceive('createPullRequestReview')->twice()->andReturnUsing(function (...$arguments) {
        test()->posted = [...test()->posted, $arguments];
        if (count(test()->posted) === 1) {
            throw new PullRequestReviewRejected('Unprocessable');
        }

        return ['id' => 9002];
    });
}

function reviewsG2Placements(PrReview $review): array
{
    return $review->candidates()->orderBy('id')->pluck('placement')->all();
}

/**
 * Sets up an enforce-mode repository where a clean review is approved.
 */
function reviewsG2PublisherApprovalSetup(): void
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
function reviewsG2PublisherPullRequest(string $head = REVIEWS_G2_HEAD): array
{
    return [
        'state' => 'open', 'draft' => false, 'auto_merge' => null, 'changed_files' => 1, 'commits' => 1,
        'head' => ['sha' => $head, 'repo' => ['full_name' => 'acme/widgets']],
        'base' => ['ref' => 'main', 'repo' => ['full_name' => 'acme/widgets']], 'user' => ['login' => 'alice'],
    ];
}

it('posts a reproduced finding inline with its proof, and records the review, the comment and the telemetry', function () {
    $review = reviewsG2PublisherReview($this->task);
    $review->update(['risk_assessment' => [...$review->risk_assessment, 'risk' => 'low']]);
    $review = $review->fresh();

    ($this->publish)($review, reviewsG2PublisherResult([reviewsG2PublisherCandidate(['severity' => 'must_fix']), reviewsG2Question(['severity' => 'consider', 'line' => 90])]));

    expect($this->posted)->toHaveCount(1);
    [$installationId, $repo, $prNumber, $body, $event, $comments, $headSha] = $this->posted[0];
    expect([$installationId, $repo, $prNumber, $event, $headSha])->toBe([12345, 'acme/widgets', 42, 'COMMENT', REVIEWS_G2_HEAD])
        ->and($comments)->toHaveCount(1)
        ->and($comments[0])->path->toBe(REVIEWS_G2_FILE)->line->toBe(85)
        ->and($comments[0]['body'])->toStartWith('**[Correctness · MUST_FIX · reproduced]**')->toContain('A second refund request pays out twice.')
        ->toContain('<details><summary>Proof</summary>')->toContain('php artisan test --filter=RefundTwiceTest')->toContain('Found by: logic, security.')
        ->and($body)->toStartWith('**Deep check.** It ran because the change touches billing code.')->not->toContain('| File | Findings |');

    $comment = PrReviewComment::where('github_comment_id', 5000)->sole();
    expect($comment)->pr_review_id->toBe($review->id)->proof_status->toBe('reproduced')->severity->toBe('must_fix');

    $review->refresh();
    expect($review)->github_review_id->toBe(9001)->verdict->toBe('Request changes')->graphics->toBeNull()
        ->and($review->risk_assessment)->toMatchArray(['head_sha' => REVIEWS_G2_HEAD, 'base_sha' => 'base0000', 'findings_count' => 1, 'event' => 'COMMENT', 'risk' => 'low'])
        ->and($review->deep_review)->toMatchArray([
            'status' => 'done', 'github_review_id' => 9001, 'fast_github_review_id' => 1111, 'summary' => 'Looked at the refund flow.',
            'left_out' => 0, 'stale' => false, 'counts' => ['reproduced' => 1, 'traced' => 0, 'refuted' => 0, 'unproven' => 1],
            'specialists_run' => [['name' => 'logic', 'run' => 1, 'candidates' => 2, 'note' => '']],
        ]);
    Queue::assertNotPushed(AddReviewGraphicsJob::class);

    $event = TelemetryEvent::where('name', 'review.deep_submitted')->sole();
    expect($event)->yak_task_id->toBe($this->task->id)->subject_id->toBe($review->id)
        ->and($event->properties)->toMatchArray(['reasons' => ['billing'], 'is_critical' => false, 'findings' => 1, 'inline' => 1, 'left_out' => 0,
            'github_event' => 'COMMENT', 'stale' => false, 'pr_number' => 42, 'counts' => ['reproduced' => 1, 'traced' => 0, 'refuted' => 0, 'unproven' => 1]]);
});

it('posts every must_fix and caps the rest by severity, proof and how many runs raised each', function () {
    config()->set('yak.pr_review.max_findings_per_review', 3);
    $traced = fn (array $with): array => reviewsG2Unrun($with + ['outcome' => 'traced']);
    $review = reviewsG2PublisherReview($this->task);

    ($this->publish)($review, reviewsG2PublisherResult([
        reviewsG2PublisherCandidate(['claim' => 'Nit.', 'severity' => 'consider']),
        $traced(['claim' => 'Traced thrice.', 'raised_by' => ['a#1', 'b#1', 'c#1']]),
        reviewsG2PublisherCandidate(['claim' => 'Run by one.', 'raised_by' => ['a#1']]),
        reviewsG2PublisherCandidate(['claim' => 'Run by two.', 'raised_by' => ['a#1', 'b#1']]),
        $traced(['claim' => 'Traced once.', 'raised_by' => ['a#1']]),
        reviewsG2PublisherCandidate(['claim' => 'Critical one.', 'severity' => 'must_fix']),
        reviewsG2PublisherCandidate(['claim' => 'Critical two.', 'severity' => 'must_fix']),
    ]));

    $claims = array_map(fn (array $comment): string => explode("\n\n", $comment['body'])[1], $this->posted[0][5]);
    expect($claims)->toBe(['Critical one.', 'Critical two.', 'Run by two.', 'Run by one.', 'Traced thrice.'])
        ->and($this->posted[0][3])->toContain('2 more findings were left out')
        ->and($review->candidates()->where('placement', 'capped')->pluck('claim')->sort()->values()->all())->toBe(['Nit.', 'Traced once.'])
        ->and($review->fresh()->deep_review['left_out'])->toBe(2)
        ->and($review->findings()->where('placement', 'capped')->pluck('pr_review_comment_id')->all())->toBe([null, null]);
});

it('posts at most three nits and every should_fix, never limiting a must_fix', function (string $style, int $maxNits, array $posted, int $leftOut) {
    $this->repository->update(['pr_review_comment_style' => $style]);
    config()->set('yak.pr_review.deep.max_nits', $maxNits);
    $candidates = array_map(fn (int $number): array => reviewsG2PublisherCandidate(['severity' => 'consider', 'claim' => "nit: Nit {$number}.", 'line' => 80 + $number]), range(1, 5));
    $candidates[] = reviewsG2PublisherCandidate(['claim' => 'Fix one.', 'line' => 86]);
    $candidates[] = reviewsG2PublisherCandidate(['claim' => 'Fix two.', 'line' => 87]);
    $candidates[] = reviewsG2PublisherCandidate(['severity' => 'must_fix', 'claim' => 'Blocker.', 'line' => 88]);

    ($this->publish)($review = reviewsG2PublisherReview($this->task), reviewsG2PublisherResult($candidates));

    $bodies = implode("\n", array_column($this->posted[0][5], 'body'));
    foreach (['Blocker.', 'Fix one.', 'Fix two.', 'Nit 1.', 'Nit 2.', 'Nit 3.', 'Nit 4.', 'Nit 5.'] as $claim) {
        expect(str_contains($bodies, $claim))->toBe(in_array($claim, $posted, true), $claim);
    }
    expect($this->posted[0][3])->toContain("{$leftOut} more findings were left out")
        ->and($review->candidates()->where('placement', 'capped')->count())->toBe($leftOut);

    if ($style === 'plain') {
        expect($this->posted[0][3])->toStartWith('**1 problem blocks this merge.** 2 more should be fixed. There are also 3 nits.')
            ->and($review->fresh()->deep_review['tally']['nits'])->toBe(3);
    }
})->with([
    'plain' => ['plain', 3, ['Blocker.', 'Fix one.', 'Fix two.', 'Nit 1.', 'Nit 2.', 'Nit 3.'], 2],
    'labels' => ['labels', 3, ['Blocker.', 'Fix one.', 'Fix two.', 'Nit 1.', 'Nit 2.', 'Nit 3.'], 2],
    'no nits' => ['labels', 0, ['Blocker.', 'Fix one.', 'Fix two.'], 5],
]);

it('folds into the body what it cannot put on a line, and never inline or posted otherwise', function () {
    $review = reviewsG2PublisherReview($this->task);

    ($this->publish)($review, reviewsG2PublisherResult([
        reviewsG2PublisherCandidate(['severity' => 'must_fix', 'line' => 500, 'claim' => 'Past the hunk.']),
        reviewsG2PublisherCandidate(['severity' => 'must_fix', 'line' => 0, 'claim' => 'No line.']),
        reviewsG2PublisherCandidate(['file' => 'vendor/acme/lib/Thing.php', 'claim' => 'Excluded.']),
        reviewsG2Question(),
    ]));

    $this->github->shouldNotHaveReceived('listReviewComments');
    expect($this->posted[0][5])->toBe([])
        ->and($this->posted[0][3])->toContain('#### Findings')->toContain('**[Correctness · MUST_FIX · reproduced]** `' . REVIEWS_G2_FILE . ':500`')
        ->toContain('Past the hunk.')->toContain(':0`')->toContain('No line.')->not->toContain('Excluded.')
        ->toContain("#### Questions\n\n- `" . REVIEWS_G2_FILE . ':86`: Is the webhook retried?')
        ->and(reviewsG2Placements($review))->toBe(['body', 'body', 'none', 'question'])
        ->and(PrReviewComment::count())->toBe(0);
});

it('posts a one line review when there is nothing, and calls it approved', function () {
    ($this->publish)($review = reviewsG2PublisherReview($this->task), reviewsG2PublisherResult([]));

    expect($this->posted[0][3])->toStartWith("**Deep check.** It ran because the change touches billing code.\n\nNo further findings.")
        ->and($this->posted[0][4])->toBe('COMMENT')->and($this->posted[0][5])->toBe([])
        ->and($review->fresh())->verdict->toBe('Approve')->github_review_id->toBe(9001)
        ->and($review->fresh()->deep_review)->toMatchArray(['status' => 'done', 'fast_github_review_id' => 1111]);

    ($this->publish)($second = reviewsG2PublisherReview($this->task), reviewsG2PublisherResult([reviewsG2PublisherCandidate()]));

    expect($second->fresh()->verdict)->toBe('Approve with suggestions');
});

it('approves a clean change in enforce mode unless a question is open or a serious finding was withdrawn', function (string $severity, bool $hasQuestion, ?string $reason) {
    reviewsG2PublisherApprovalSetup();
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(reviewsG2PublisherPullRequest());
    $this->github->shouldReceive('replyToReviewComment')->once()->andReturn(['id' => 777]);
    $this->github->shouldNotReceive('dismissPullRequestReviewOrFail');
    $review = reviewsG2WithFast([[$severity, 900]]);

    ($this->publish)($review, reviewsG2PublisherResult([reviewsG2Refuted(), ...($hasQuestion ? [reviewsG2Question()] : [])]), ['pr_url' => $this->task->pr_url]);

    $risk = $review->fresh()->risk_assessment;
    expect($this->posted[0][4])->toBe($reason === null ? 'APPROVE' : 'COMMENT')
        ->and($risk['candidate'])->toBe($reason === null ? 'APPROVE' : 'COMMENT')
        ->and($review->fresh()->dismissed_at)->toBeNull()
        ->and(PrReviewComment::where('github_comment_id', 900)->value('resolution_status'))->toBe('withdrawn')
        ->and($this->posted[0][3])->toContain("<details><summary>Yak check policy</summary>\n\nMode: enforce. DEFCON 3. Decision: {$risk['candidate']}.\n\n")
        ->toContain("\n\nApproval is not merge authorization. A human still merges.\n</details>");

    if ($reason === null) {
        expect($risk['reasons'])->toBe([]);
    } else {
        expect($risk['reasons'])->toContain($reason)->and($this->posted[0][3])->toContain("- {$reason}");
    }
})->with([
    'only a nit withdrawn' => ['consider', false, null],
    'a serious question' => ['consider', true, 'A question about a possible defect is open.'],
    'a must_fix withdrawn' => ['must_fix', false, 'The deep check withdrew a finding from the first check. A person should confirm.'],
    'a should_fix withdrawn' => ['should_fix', false, 'The deep check withdrew a finding from the first check. A person should confirm.'],
]);

it('dismisses its approval when the head moved while it posted, or queues a retry', function (bool $canDismiss) {
    reviewsG2PublisherApprovalSetup();
    $this->github->shouldReceive('getPullRequestOrFail')->andReturnUsing(fn (): array => reviewsG2PublisherPullRequest($this->posted === [] ? REVIEWS_G2_HEAD : REVIEWS_G2_NEWER));
    $dismiss = $this->github->shouldReceive('dismissPullRequestReviewOrFail')->once()->with(12345, 'acme/widgets', 42, 9001, 'New commits arrived while Yak was approving. Checking again.');
    $canDismiss ?: $dismiss->andThrow(new RuntimeException('GitHub is down'));
    Bus::fake();

    ($this->publish)($review = reviewsG2PublisherReview($this->task), reviewsG2PublisherResult([]), ['pr_url' => $this->task->pr_url]);

    expect($this->posted[0][4])->toBe('APPROVE')
        ->and($review->fresh()->dismissed_at === null)->toBe(! $canDismiss)
        ->and($review->fresh()->deep_review['status'])->toBe('done');

    $canDismiss
        ? Bus::assertNotDispatched(DismissYakApprovalJob::class)
        : Bus::assertDispatched(DismissYakApprovalJob::class, fn (DismissYakApprovalJob $job): bool => $job->prReviewId === $review->id && $job->delay->equalTo(now()->addSeconds(30)));
})->with(['dismissed' => [true], 'GitHub refuses' => [false]]);

it('asks a person to dismiss the first review only when every must_fix behind it was withdrawn', function (string $event, int $refuted, bool $asks) {
    $this->github->shouldReceive('replyToReviewComment')->andReturn(['id' => 777]);
    $this->github->shouldNotReceive('dismissPullRequestReviewOrFail');

    ($this->publish)(reviewsG2WithFast([['must_fix', 900], ['should_fix', 901]], $event), reviewsG2PublisherResult([reviewsG2Refuted($refuted)]));

    expect(str_contains($this->posted[0][3], REVIEWS_G2_BLOCKING))->toBe($asks);
})->with([
    'withdrawn' => ['REQUEST_CHANGES', 1, true],
    'the must_fix stands' => ['REQUEST_CHANGES', 2, false],
    'the first check only commented' => ['COMMENT', 1, false],
]);

it('posts a stale review as a comment on the live head, with no line comment and no reply', function () {
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(['head' => ['sha' => REVIEWS_G2_NEWER]]);
    $review = reviewsG2WithFast([['should_fix', 900], ['consider', null]]);
    $rows = [1 => 'inline', 2 => 'body'];
    foreach ($rows as $number => $placement) {
        PrReviewFinding::factory()->for($review, 'review')->create(['pr_url' => $review->pr_url, 'finding_number' => $number, 'source' => 'fast', 'placement' => $placement]);
    }

    ($this->publish)($review, reviewsG2PublisherResult([reviewsG2PublisherCandidate(['severity' => 'must_fix']), reviewsG2Proven(1), reviewsG2Refuted(2)]));

    $this->github->shouldNotHaveReceived('listReviewComments');
    $this->github->shouldNotHaveReceived('replyToReviewComment');
    expect($this->posted[0][5])->toBe([])->and($this->posted[0][4])->toBe('COMMENT')->and($this->posted[0][6])->toBe(REVIEWS_G2_NEWER)
        ->and($this->posted[0][3])->toContain('New commits arrived while this check ran')->toContain('`1234567`')->toContain('A second refund request pays out twice.')
        ->and(PrReviewComment::where('pr_review_id', $review->id)->count())->toBe(1)
        ->and($review->fresh()->deep_review['stale'])->toBeTrue()
        ->and($review->candidates()->where('source', 'specialist')->sole()->placement)->toBe('body')
        // The verdict drops a refuted finding, so its row is withdrawn all the same.
        ->and($review->findings()->where('source', 'fast')->where('finding_number', 2)->sole()->resolution_status)->toBe('withdrawn');
});

it('only comments on a stale change it would have asked to change', function () {
    reviewsG2PublisherApprovalSetup();
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(reviewsG2PublisherPullRequest(REVIEWS_G2_NEWER));

    ($this->publish)($review = reviewsG2PublisherReview($this->task), reviewsG2PublisherResult([reviewsG2PublisherCandidate(['severity' => 'must_fix'])]), ['pr_url' => $this->task->pr_url]);

    expect($this->posted[0][4])->toBe('COMMENT')
        ->and($review->fresh()->risk_assessment)->toMatchArray(['candidate' => 'REQUEST_CHANGES', 'event' => 'COMMENT']);
});

it('posts a stale review without a commit id when the live head cannot be read', function () {
    $this->github->shouldReceive('getPullRequestOrFail')->andThrow(new RuntimeException('GitHub is down'));

    ($this->publish)(reviewsG2PublisherReview($this->task), reviewsG2PublisherResult([reviewsG2PublisherCandidate(['severity' => 'must_fix'])]));

    expect($this->posted[0][6])->toBeNull()->and($this->posted[0][4])->toBe('COMMENT');
});

it('replies on the first review\'s threads: proof on a confirmed finding, withdrawal on a refuted one', function () {
    $replies = [];
    $this->github->shouldReceive('replyToReviewComment')->twice()->andReturnUsing(function (...$arguments) use (&$replies) {
        $replies[$arguments[3]] = $arguments;

        return ['id' => 700 + count($replies)];
    });
    $this->github->shouldReceive('resolveReviewThreadsOf')->once()->with(Mockery::any(), 'acme/widgets', 42, [901]);
    $review = reviewsG2WithFast([['should_fix', 900], ['should_fix', 901], ['consider', null]]);
    $inline = PrReviewFinding::factory()->for($review, 'review')->create(['pr_url' => $review->pr_url, 'finding_number' => 2, 'source' => 'fast', 'pr_review_comment_id' => PrReviewComment::where('github_comment_id', 901)->value('id')]);
    $folded = PrReviewFinding::factory()->for($review, 'review')->create(['pr_url' => $review->pr_url, 'finding_number' => 3, 'source' => 'fast', 'placement' => 'body']);

    ($this->publish)($review, reviewsG2PublisherResult([reviewsG2Proven(1), reviewsG2Refuted(2), reviewsG2Refuted(3), reviewsG2Proven(99)]));

    expect(array_slice($replies[900], 0, 3))->toBe([12345, 'acme/widgets', 42])
        ->and($replies[900][4])->toStartWith('**Reproduced.**')->toContain('php artisan test --filter=RefundTwiceTest')
        ->and($replies[901][4])->toStartWith('**Withdrawn.** Guarded earlier.')
        ->and($this->posted[0][3])->toContain('#### Earlier findings')->toContain('The deep check withdrew this: Guarded earlier.')
        ->and(reviewsG2Placements($review))->toBe(['reply', 'reply', 'body', 'none']);

    $confirmed = PrReviewComment::where('github_comment_id', 900)->sole();
    $withdrawn = PrReviewComment::where('github_comment_id', 901)->sole();
    expect($confirmed->resolution_status)->toBeNull()
        ->and($withdrawn)->resolution_status->toBe('withdrawn')->resolution_reply_github_id->toBe(702)
        ->and($review->candidates()->orderBy('id')->pluck('pr_review_comment_id')->all())->toBe([$confirmed->id, $withdrawn->id, null, null])
        ->and($inline->fresh()->resolution_status)->toBe('withdrawn')
        ->and($folded->fresh()->resolution_status)->toBe('withdrawn')
        ->and($review->findings()->where('source', 'deep')->count())->toBe(0);
});

it('keeps a withdrawal that GitHub refused for the next review', function () {
    $this->github->shouldReceive('replyToReviewComment')->andThrow(new RuntimeException('GitHub is down'));

    ($this->publish)(reviewsG2WithFast([['must_fix', 900]]), reviewsG2PublisherResult([reviewsG2Refuted()]));

    expect(PrReviewComment::where('github_comment_id', 900)->sole())->resolution_status->toBe('withdrawn')->resolution_reply_github_id->toBeNull()
        ->pending_reply->toStartWith('**Withdrawn.**');
});

it('keeps the review done when a step after the post fails', function (string $step) {
    $review = reviewsG2WithFast();

    match ($step) {
        'telemetry' => Telemetry::shouldReceive('record')->andThrow(new RuntimeException('telemetry down')),
        'reply' => $this->github->shouldReceive('replyToReviewComment')->andThrow(new RuntimeException('GitHub is down')),
        'comment rows' => $this->github->shouldReceive('listReviewComments')->andThrow(new RuntimeException('GitHub is down')),
        'findings' => app()->instance(ReviewFindingRecorder::class, tap(mock(ReviewFindingRecorder::class), fn ($recorder) => $recorder->shouldReceive('recordDeep')->andThrow(new RuntimeException('disk full')))),
    };
    $step === 'reply' ?: $this->github->shouldReceive('replyToReviewComment')->andReturn(['id' => 777]);

    ($this->publish)($review, reviewsG2PublisherResult([reviewsG2PublisherCandidate(['severity' => 'must_fix']), reviewsG2Proven(1)]));

    expect($this->posted)->toHaveCount(1)
        ->and($review->fresh())->github_review_id->toBe(9001)->verdict->toBe('Request changes')
        ->and($review->fresh()->deep_review)->toMatchArray(['status' => 'done', 'github_review_id' => 9001, 'fast_github_review_id' => 1111]);

    if ($step === 'reply') {
        expect(reviewsG2Placements($review))->toBe(['inline', 'none'])
            ->and($this->task->logs()->where('message', 'Failed to post deep check reply')->exists())->toBeTrue();
    }
})->with(['telemetry', 'reply', 'comment rows', 'findings']);

it('leaves the first review as it was when it cannot post, and does not double rows on a retry', function () {
    $review = reviewsG2WithFast();
    $result = reviewsG2PublisherResult([reviewsG2Refuted(), reviewsG2PublisherCandidate(['severity' => 'must_fix'])]);
    $this->github->shouldReceive('createPullRequestReview')->twice()->andThrow(new RuntimeException('GitHub is down'));

    expect(fn () => ($this->publish)($review, $result))->toThrow(RuntimeException::class);
    expect(fn () => ($this->publish)($review->fresh(), $result))->toThrow(RuntimeException::class);

    expect(PrReviewComment::where('github_comment_id', 900)->sole())->resolution_status->toBeNull()->resolution_reply_github_id->toBeNull()
        ->and($review->fresh()->deep_review['status'])->toBe('running')
        ->and($review->candidates()->count())->toBe(2);
});

it('does not double the finding rows on a second publish', function () {
    $result = reviewsG2PublisherResult([reviewsG2PublisherCandidate()]);
    ($this->publish)($review = reviewsG2PublisherReview($this->task), $result);
    ($this->publish)($review->fresh(), $result);

    expect($review->findings()->count())->toBe(1);
});

it('posts a body-only comment when GitHub rejects the line comments', function () {
    // The rejected submission asks for changes, which the retry must not repeat.
    reviewsG2PublisherApprovalSetup();
    $this->github->shouldReceive('getPullRequestOrFail')->andReturn(reviewsG2PublisherPullRequest());
    reviewsG2RejectLineComments();

    ($this->publish)($review = reviewsG2PublisherReview($this->task), reviewsG2PublisherResult([reviewsG2PublisherCandidate(['severity' => 'must_fix'])]));

    $this->github->shouldNotHaveReceived('listReviewComments');
    expect($this->posted)->toHaveCount(2)
        ->and($this->posted[0][5])->toHaveCount(1)->and($this->posted[0][4])->toBe('REQUEST_CHANGES')
        ->and($review->fresh()->risk_assessment['event'])->toBe('COMMENT')
        ->and($this->posted[1][5])->toBe([])->and($this->posted[1][4])->toBe('COMMENT')
        ->and($this->posted[1][3])->toContain('#### Findings')->toContain('A second refund request pays out twice.')->toContain('GitHub rejected the original comments')
        ->and(PrReviewComment::count())->toBe(0)
        ->and(reviewsG2Placements($review))->toBe(['body'])
        ->and($review->fresh()->github_review_id)->toBe(9002);
});

it('stores a row for each candidate and a finding for each raised one, with placement and proof', function () {
    config()->set('yak.pr_review.max_findings_per_review', 10);
    $this->github->shouldReceive('replyToReviewComment')->andReturn(['id' => 777]);

    ($this->publish)($review = reviewsG2WithFast(), reviewsG2PublisherResult([
        reviewsG2PublisherCandidate(['severity' => 'must_fix', 'claim' => 'Inline.', 'proof_script' => ['path' => 'tests/RefundTest.php', 'content' => '<?php // test']]),
        reviewsG2Unrun(['claim' => 'Folded.', 'line' => 500, 'outcome' => 'traced']),
        reviewsG2Unrun(['claim' => 'A nit outside the diff.', 'severity' => 'consider', 'line' => 401, 'outcome' => 'traced']),
        reviewsG2Question(['claim' => 'A question.', 'line' => 402]),
        reviewsG2PublisherCandidate(['claim' => 'Refuted.', 'outcome' => 'refuted', 'evidence' => 'Not reachable.', 'line' => 90]),
        reviewsG2Unrun(['claim' => 'Fast one.', 'source' => 'fast', 'fast_finding' => 1, 'outcome' => 'traced']),
    ]));

    $candidates = $review->candidates()->orderBy('id')->get();
    expect($candidates->pluck('placement')->all())->toBe(['inline', 'body', 'body', 'question', 'none', 'reply'])
        ->and($candidates->pluck('yak_task_id')->unique()->all())->toBe([$this->task->id])
        ->and($candidates[0])->raised_by->toBe(['logic#1', 'security#1'])
        ->proof_script_path->toBe('tests/RefundTest.php')->proof_command->toBe('php artisan test --filter=RefundTwiceTest')
        ->file_path->toBe(REVIEWS_G2_FILE)->line_number->toBe(85)->failure_scenario->toBe('Two requests arrive together.');

    $findings = $review->findings()->orderBy('id')->get();
    expect($findings->pluck('body')->all())->toBe(['Inline.', 'Folded.', 'A nit outside the diff.', 'A question.'])
        ->and($findings->pluck('source')->unique()->all())->toBe(['deep'])
        ->and($findings->pluck('placement')->all())->toBe(['inline', 'body', 'nitpick', 'body'])
        ->and($findings->pluck('proof_status')->all())->toBe(['reproduced', 'traced', 'traced', 'unproven'])
        ->and($findings->pluck('is_question')->all())->toBe([false, false, false, true])
        ->and($findings->last()->severity)->toBe('consider')
        ->and($findings->pluck('round')->unique()->all())->toBe([1])
        ->and($findings[0]->pr_review_comment_id)->toBe(PrReviewComment::where('github_comment_id', 5000)->sole()->id)
        ->and($findings[0]->pr_review_candidate_id)->toBe($candidates[0]->id);
});

it('posts a plain inline comment and a verdict summary without labels in the plain style', function () {
    $this->repository->update(['pr_review_comment_style' => 'plain']);

    ($this->publish)(reviewsG2PublisherReview($this->task), reviewsG2PublisherResult([reviewsG2PublisherCandidate(['severity' => 'must_fix'])]));

    [, , , $body, , $comments] = $this->posted[0];
    expect($comments[0]['body'])->toStartWith('**Blocks merge.** A second refund request pays out twice.')
        ->toContain('<details><summary>Reproduced in the sandbox</summary>')->toEndWith('<sub>Correctness · found by logic and security</sub>')->not->toContain('**[')
        ->and($body)->toStartWith('**1 problem blocks this merge.** The details are inline below, and each proven one shows how it was checked.')
        ->toContain('<details><summary>How this check was done</summary>')->toContain('<details><summary>For the reviewer</summary>')->not->toContain('**Deep review.**')
        ->and(PrReviewComment::where('github_comment_id', 5000)->sole()->proof_status)->toBe('reproduced');
});

it('asks an unproven question inline in the plain style, and lists it in the summary', function () {
    $this->repository->update(['pr_review_comment_style' => 'plain']);

    ($this->publish)($review = reviewsG2PublisherReview($this->task), reviewsG2PublisherResult([reviewsG2Question(['evidence' => null, 'severity' => 'must_fix'])]));

    [, , , $body, , $comments] = $this->posted[0];
    $row = PrReviewComment::where('pr_review_id', $review->id)->sole();
    expect($comments)->toHaveCount(1)->and($comments[0]['line'])->toBe(86)
        ->and($comments[0]['body'])->toBe("**Question.** Is the webhook retried?\n\n<sub>Correctness · found by logic and security · the code alone does not answer this</sub>")
        ->and($row)->severity->toBe('consider')->proof_status->toBe('unproven')->category->toBe('Correctness')
        ->and($review->candidates()->sole())->placement->toBe('inline')->pr_review_comment_id->toBe($row->id)
        ->and($body)->toStartWith('**No problems found.** 1 question needs an answer from a person. The details are inline below')
        ->toContain("**Questions**\n\n1. `" . REVIEWS_G2_FILE . ':86` Is the webhook retried?');
});

it('keeps a question outside the diff or on an excluded path in the summary only', function (array $excludes, int $line) {
    $this->repository->update(['pr_review_comment_style' => 'plain', 'pr_review_path_excludes' => $excludes]);

    ($this->publish)($review = reviewsG2PublisherReview($this->task), reviewsG2PublisherResult([reviewsG2Question(['line' => $line])]));

    [, , , $body, , $comments] = $this->posted[0];
    expect($comments)->toBe([])
        ->and($body)->toContain("**Questions**\n\n1. `" . REVIEWS_G2_FILE . ":{$line}` Is the webhook retried?")
        ->toStartWith('**No problems found.** 1 question needs an answer from a person.')->not->toContain('The details are inline below')
        ->and($review->candidates()->sole()->placement)->toBe('question')
        ->and(PrReviewComment::count())->toBe(0);
})->with(['outside the diff' => [[], 400], 'excluded path' => [['app/Billing/**'], 86]]);

it('counts the plain verdict over both checks and confirms a first-review thread in plain words', function () {
    $this->repository->update(['pr_review_comment_style' => 'plain']);
    $replies = [];
    $this->github->shouldReceive('replyToReviewComment')->andReturnUsing(function (...$arguments) use (&$replies) {
        $replies[$arguments[3]] = $arguments[4];

        return ['id' => 777];
    });
    $review = reviewsG2WithFast([['should_fix', 900], ['must_fix', 901], ['consider', null]]);

    ($this->publish)($review, reviewsG2PublisherResult([reviewsG2Refuted(1), reviewsG2Proven(2), reviewsG2PublisherCandidate(['claim' => 'Another.', 'line' => 87])]));

    expect($this->posted[0][3])->toStartWith('**1 problem blocks this merge.** 1 more should be fixed.')
        ->toContain('From the first check: 1 finding confirmed, 1 withdrawn.')
        ->and($review->fresh()->deep_review['tally'])->toBe(['blocking' => 1, 'should_fix' => 1, 'questions' => 0, 'nits' => 1])
        ->and($replies[901])->toStartWith("**Confirmed.** Yak reproduced this in the sandbox.\n\n<details><summary>Reproduced in the sandbox</summary>");
});

/** The first review with two findings and stored graphics, published in plain style; returns the state the graphics job was handed. */
function reviewsG2PublishGraphics(): array
{
    test()->repository->update(['pr_review_comment_style' => 'plain']);
    test()->github->shouldReceive('replyToReviewComment')->andReturn(['id' => 777]);
    $review = reviewsG2WithFast([['should_fix', 900], ['must_fix', 901]]);
    $review->update(['graphics' => ['first' => ['is_final' => false, 'yak_opened' => false, 'details' => ['proof' => null, 'earlier' => '1 finding fixed', 'checked_by' => null]]]]);
    $review = $review->fresh();

    (test()->publish)($review, reviewsG2PublisherResult([
        reviewsG2Refuted(1),
        reviewsG2Proven(2),
        reviewsG2PublisherCandidate(['claim' => 'Another.', 'line' => 87]),
        reviewsG2Unrun(['claim' => 'Traced one.', 'line' => 88, 'outcome' => 'traced']),
        reviewsG2Question(['evidence' => null]),
    ]));

    $job = Queue::pushed(AddReviewGraphicsJob::class, fn (AddReviewGraphicsJob $job): bool => $job->prReviewId === $review->id && $job->which === 'deep')->sole();
    $review->update(['graphics' => [...$review->graphics, 'deep' => $job->state]]);

    return [$review->fresh(), $job->state, ReviewBodyParts::fromArray($job->state['parts'])];
}

it('hands the graphics job the table and state of what the plain verdict counts', function () {
    [$review, $deep, $parts] = reviewsG2PublishGraphics();

    expect($this->posted[0][3])->toBe($parts->text())
        ->and($parts->verdict)->toStartWith('**1 problem blocks this merge.** 2 more should be fixed, and 1 question needs an answer from a person.')
        ->and($parts->table)->toStartWith("| File | Findings |\n| --- | --- |\n| `" . REVIEWS_G2_FILE . '` | [L85]')
        ->and(substr_count($parts->table, '](https://github.com/acme/widgets/pull/42/files#diff-'))->toBe(4)
        ->and($parts->after)->toStartWith('**Questions**')
        ->and($deep)->toMatchArray([
            'github_review_id' => 9001, 'is_final' => true, 'status_line' => '', 'counts' => $review->deep_review['tally'],
            'has_inline_comments' => true, 'commit' => REVIEWS_G2_HEAD, 'yak_opened' => false, 'applied' => null,
            'details' => ['proof' => '1 reproduced by running code, 1 traced', 'earlier' => '1 finding fixed', 'checked_by' => 'logic'],
        ])
        ->and($deep['items'])->toBe([
            ['file' => REVIEWS_G2_FILE, 'line' => 85, 'kind' => 'blocks', 'comment_id' => 901],
            ['file' => REVIEWS_G2_FILE, 'line' => 87, 'kind' => 'should_fix', 'comment_id' => 5000],
            ['file' => REVIEWS_G2_FILE, 'line' => 88, 'kind' => 'should_fix', 'comment_id' => 5001],
            ['file' => REVIEWS_G2_FILE, 'line' => 86, 'kind' => 'question', 'comment_id' => 5002],
        ])
        ->and($review->graphics['first']['is_final'])->toBeFalse();
});

it('hands the graphics job no comment ids of its own when GitHub rejects the line comments', function () {
    reviewsG2RejectLineComments();

    [$review, $deep, $parts] = reviewsG2PublishGraphics();

    expect($this->posted[1][3])->toBe($parts->text())
        ->and($parts->table)->toContain('| `' . REVIEWS_G2_FILE . '` |')
        ->and($parts->after)->toEndWith('GitHub rejected the original comments; posted as a comment only.')
        ->and($deep)->github_review_id->toBe(9002)->has_inline_comments->toBeFalse()
        ->and(array_column($deep['items'], 'comment_id'))->toBe([901, null, null, null])
        ->and(ReviewBodyComposer::compose($review, 'deep'))->toBe($this->posted[1][3]);
});

it('treats the pull request as opened by Yak when the first review stored no answer', function () {
    $this->repository->update(['pr_review_comment_style' => 'plain']);

    ($this->publish)($review = reviewsG2PublisherReview($this->task), reviewsG2PublisherResult([reviewsG2PublisherCandidate()]));

    $state = Queue::pushed(AddReviewGraphicsJob::class)->sole()->state;
    expect($state['yak_opened'])->toBeTrue()->and($state['details']['earlier'])->toBeNull();
});
