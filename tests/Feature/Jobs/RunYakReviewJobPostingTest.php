<?php

use App\Channels\Linear\IssueFetcher;
use App\Channels\Linear\LinearIssueClient;
use App\Channels\Linear\LinearIssueLookup;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\LinearIssueSnapshot;
use App\DataTransferObjects\TaskStop;
use App\Enums\ConnectionAccess;
use App\Enums\ConnectionKind;
use App\Enums\NotificationType;
use App\Enums\ReviewFailureKind;
use App\Enums\TaskStatus;
use App\Jobs\Reviews\StartReviewCasesJob;
use App\Jobs\SendNotificationJob;
use App\Models\Connection;
use App\Models\LinearOauthConnection;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Services\ReviewFindings\ReviewFindingRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ReviewJobWorld;

it('posts the review with the findings inside the diff as line comments', function () {
    $world = new ReviewJobWorld;
    $world->verdict = 'Approve';
    $world->fileAtHead = implode("\n", [...array_fill(0, 11, 'ctx'), '    public int $count = 0;', 'ctx']) . "\n";
    $world->findings = [ReviewJobWorld::finding(severity: 'consider', category: 'Clean Code', body: "Rename for clarity.\n\n```original\n    public int \$count = 0;\n```\n```suggestion\n    public int \$retryCount = 0;\n```")];
    // The reviewer repeats the suggestion in its prose.
    $world->fast = ReviewJobWorld::result('s-fast', "Rename for clarity.\n\n```suggestion\n    public int \$retryCount = 0;\n```");

    $world->run();

    [$installation, $repository, $number, $body, $event, $comments, $commit] = $world->reviews[0];
    expect([$installation, $repository, $number, $event, $commit])->toBe([12345, 'acme/widgets', 42, 'COMMENT', 'abc123'])
        ->and($comments)->toHaveCount(1)
        ->and($comments[0]['path'])->toBe('app/Foo.php')
        ->and($comments[0]['line'])->toBe(12)
        ->and($comments[0]['body'])->toContain('NITPICK', '```suggestion')->not->toContain('```original')
        ->and($body)->toContain('Check again', route('pr-reviews.for-pr', ['acme/widgets', 42]) . '#run-' . $world->task->public_id)
        ->not->toContain('Nitpicks')->not->toContain('Yak will look again.')->not->toContain('Yak check policy')
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success)
        ->and($world->task->fresh()->result_summary)->toContain('Checked PR #42', '1 findings')
        ->and($world->review()->github_review_id)->toBe(7001)
        ->and(PrReviewComment::sole()->severity)->toBe('consider')
        ->and(PrReviewComment::sole()->is_suggestion)->toBeTrue()
        ->and($world->agent->calls)->toHaveCount(1)
        // The agent leaves three minutes of the job timeout for the cleanup.
        ->and($world->agent->calls[0]->timeoutSeconds)->toBe(3600 - 180);
});

it('anchors a suggestion on the lines of the original block as they are at the head commit', function (int $line, array $file, string $original, string $suggestion, string $patch, ?int $startLine, int $endLine) {
    $world = new ReviewJobWorld;
    $world->fileAtHead = implode("\n", $file) . "\n";
    $body = "Change it.\n\n" . ($original === '' ? '' : "```original\n{$original}\n```\n") . "```suggestion\n{$suggestion}\n```";
    $world->findings = [ReviewJobWorld::finding(line: $line, severity: 'should_fix', body: $body)];
    $world->fast = ReviewJobWorld::result('s-fast', "## Findings\n" . $body);
    $world->files = [['filename' => 'app/Foo.php', 'patch' => $patch]];

    $world->run();

    $comments = $world->reviews[0][5];
    $isSuggestion = $startLine !== null;
    expect($comments)->toHaveCount(1)
        ->and($comments[0]['line'])->toBe($endLine)
        ->and($comments[0]['start_line'] ?? null)->toBe($startLine)
        ->and($comments[0]['start_side'] ?? null)->toBe($isSuggestion ? 'RIGHT' : null)
        ->and(str_contains($comments[0]['body'], '```suggestion'))->toBe($isSuggestion)
        ->and(str_contains($comments[0]['body'], 'Suggested change omitted'))->toBe(! $isSuggestion)
        ->and($comments[0]['body'])->not->toContain('```original')
        ->and(PrReviewComment::sole()->line_number)->toBe($endLine)
        ->and(PrReviewComment::sole()->is_suggestion)->toBe($isSuggestion)
        ->and(implode("\n", $world->commands))->toContain("git show 'abc123:app/Foo.php'");
})->with([
    'the reviewer reports only the last line' => [5, ['ctx1', 'ctx2', 'a', 'b', 'c'], "a\nb\nc", "a\nb\nc\nd", "@@ -1,2 +1,5 @@\n ctx1\n ctx2\n+a\n+b\n+c", 3, 5],
    'the reported line is far away' => [62, array_map(fn (int $n): string => "line {$n}", range(1, 70)), "line 40\nline 41", 'better', "@@ -36,3 +36,28 @@\n x\n x\n x" . str_repeat("\n+y", 25), 40, 41],
    'four lines become one' => [13, [...array_fill(0, 9, 'ctx'), 'one', 'two', 'three', 'four'], "one\ntwo\nthree\nfour", 'all', "@@ -8,6 +8,6 @@\n ctx\n ctx\n+one\n+two\n+three\n+four", 10, 13],
    'an original line is outside the hunk' => [12, array_map(fn (int $n): string => "line {$n}", range(1, 14)), "line 8\nline 9\nline 10", "A\nB\nC", "@@ -10,5 +10,5 @@\n line 10\n line 11\n+line 12\n line 13\n line 14", null, 12],
    'there is no original block' => [12, ['line 1'], '', "A\nB\nC", ReviewJobWorld::PATCH, null, 12],
]);

it('folds a nitpick outside the diff into the body', function () {
    $world = new ReviewJobWorld;
    $world->findings = [ReviewJobWorld::finding(line: 999, severity: 'consider', category: 'Clean Code', body: 'Line is not inside any diff hunk.')];

    $world->run();

    expect($world->reviews[0][5])->toBe([])
        ->and($world->reviews[0][3])->toContain('<details>', 'Nitpicks (1)');
});

it('posts the findings in the body as a comment when GitHub rejects the line comments', function () {
    $world = new ReviewJobWorld;
    $world->rejectLineComments = true;
    $world->findings = [ReviewJobWorld::finding(body: 'Commentable line.')];

    $world->run();

    expect($world->reviews)->toHaveCount(2)
        ->and($world->reviews[0][5])->toHaveCount(1)
        ->and($world->reviews[1][4])->toBe('COMMENT')
        ->and($world->reviews[1][5])->toBe([])
        ->and($world->reviews[1][3])->toContain('## Must Fix', 'Commentable line.')->not->toContain('Yak will look again.')
        ->and($world->review()->github_review_id)->toBe(7002)
        ->and($world->review()->risk_assessment['findings_count'])->toBe(1)
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
});

it('fails instead of posting a weaker review when GitHub does not take the review for another reason', function () {
    $world = new ReviewJobWorld;
    $world->reviewPostFails = new RuntimeException('GitHub did not take the review (status 500)');
    $world->findings = [ReviewJobWorld::finding()];

    $world->run();

    expect($world->reviews)->toHaveCount(1)
        ->and(PrReview::count())->toBe(0)
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Failed);
});

it('picks the cases for the reviewers once the review is there', function (string $suffix, int $times) {
    config(['yak.deployments.hostname_suffix' => $suffix]);
    $world = new ReviewJobWorld;
    Queue::fake([StartReviewCasesJob::class, SendNotificationJob::class]);

    $world->run();

    Queue::assertPushed(StartReviewCasesJob::class, $times);
})->with(['previews are set up' => ['yak.test', 1], 'there is no hostname for previews' => ['yak.example.com', 0]]);

it('fails the task and tells the source when reviews are off for the repository', function () {
    $world = new ReviewJobWorld(['pr_review_enabled' => false]);

    $world->run();

    expect($world->task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($world->agent->calls)->toBe([])
        ->and($world->reviews)->toBe([]);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Error
        && $job->stop?->detail === 'Repository missing or Yak checks not enabled');
});

it('gives the reviewer the Linear ticket only when the pull request names one and Linear is connected', function (string $body, bool $isConnected, bool $isFetched) {
    $world = new ReviewJobWorld(context: ['body' => $body]);
    if ($isConnected) {
        LinearOauthConnection::factory()->create();
    }
    $fetcher = mock(IssueFetcher::class);
    $fetcher->shouldReceive('fetch')->times($isFetched ? 1 : 0)->with('GEO-99')
        ->andReturn(['identifier' => 'GEO-99', 'title' => 'Charges run twice', 'description' => 'Retry safely.', 'url' => 'https://linear.app/acme/issue/GEO-99']);
    app()->instance(IssueFetcher::class, $fetcher);
    // The ticket reaches the reviewer also when its comments cannot be read.
    $this->mock(LinearIssueClient::class)->shouldReceive('lookup')->andReturn(LinearIssueLookup::failed());

    $world->run();

    expect(str_contains($world->agent->calls[0]->prompt, 'Charges run twice'))->toBe($isFetched)
        ->and(PrReview::count())->toBe(1);
})->with([
    'named and connected' => ['Fixes GEO-99', true, true],
    'named, not connected' => ['Fixes GEO-99', false, false],
    'connected, nothing named' => ['no ticket here', true, false],
]);

it('gives the reviewer the comments of the ticket only when everybody may read them in Linear', function (bool $isTeamPrivate, ConnectionAccess $access) {
    $world = new ReviewJobWorld(context: ['body' => 'Fixes ACME-7']);
    LinearOauthConnection::factory()->create();
    Connection::factory()->create(['kind' => ConnectionKind::Linear, 'access' => $access]);
    $this->mock(IssueFetcher::class, function ($fetcher) {
        $fetcher->shouldReceive('fetch')->andReturn(['identifier' => 'ACME-7', 'title' => 'Docs', 'description' => 'Write the guide.', 'url' => 'https://linear.app/acme/issue/ACME-7']);
        $fetcher->shouldReceive('fetchWithComments')->andReturn(['title' => 'Docs', 'description' => '', 'comments' => [['author' => 'Noor Sand', 'createdAt' => '2026-07-01T10:00:00Z', 'body' => 'Leave out the old guide.']]]);
    });
    $this->mock(LinearIssueClient::class)->shouldReceive('lookup')->with('ACME-7')
        ->andReturn(LinearIssueLookup::found(new LinearIssueSnapshot(id: '1', identifier: 'ACME-7', title: 'Docs', url: 'https://linear.app/acme/issue/ACME-7', isTeamPrivate: $isTeamPrivate)));

    $world->run();

    expect($world->agent->calls[0]->prompt)->toContain('Write the guide.')
        ->and(str_contains($world->agent->calls[0]->prompt, 'Leave out the old guide.'))->toBe(! $isTeamPrivate && $access === ConnectionAccess::Everyone);
})->with(['private team' => [true, ConnectionAccess::Everyone], 'public team' => [false, ConnectionAccess::Everyone], 'chosen people' => [false, ConnectionAccess::Chosen]]);

it('does not review again when no commit arrived since the last review', function () {
    $world = new ReviewJobWorld(context: ['review_scope' => 'incremental', 'incremental_base_sha' => 'abc123']);

    $world->run();

    expect($world->task->fresh()->status)->toBe(TaskStatus::Success)
        ->and($world->task->fresh()->result_summary)->toBe('No new commits since the last check')
        ->and($world->sandboxesCreated)->toBe(0)
        ->and($world->agent->calls)->toBe([])
        ->and($world->reviews)->toBe([]);
});

it('stores every finding of the first review whatever its placement, the capped one never posted', function () {
    config()->set('yak.pr_review.max_findings_per_review', 3);
    $world = new ReviewJobWorld;
    $world->findings = [
        ReviewJobWorld::finding(12, 'must_fix', 'Inside the diff.'),
        ReviewJobWorld::finding(999, 'should_fix', 'Outside the diff.', 'Tests'),
        ReviewJobWorld::finding(998, 'consider', 'A nit outside the diff.', 'Clean Code'),
        ReviewJobWorld::finding(12, 'should_fix', 'Cut by the cap.', 'Performance'),
    ];

    $world->run();

    $findings = $world->review()->findings()->orderBy('id')->get();
    $inline = $findings->firstWhere('placement', 'inline');
    expect($findings->pluck('placement')->all())->toBe(['inline', 'body', 'nitpick', 'capped'])
        ->and($findings->pluck('finding_number')->all())->toBe([1, 2, 3, null])
        ->and($findings->pluck('source')->unique()->all())->toBe(['fast'])
        ->and($findings->pluck('round')->unique()->all())->toBe([1])
        ->and($findings->pluck('review_scope')->unique()->all())->toBe(['full'])
        ->and($findings->pluck('pr_url')->unique()->all())->toBe(['https://github.com/acme/widgets/pull/42'])
        ->and($inline->pr_review_comment_id)->toBe(PrReviewComment::sole()->id)
        ->and($inline->only(['severity', 'category', 'body']))->toBe(['severity' => 'must_fix', 'category' => 'Correctness', 'body' => 'Inside the diff.'])
        ->and($findings->whereNotNull('pr_review_comment_id'))->toHaveCount(1)
        ->and($findings->firstWhere('placement', 'capped')->body)->toBe('Cut by the cap.')
        ->and($world->review()->risk_assessment['risk'])->toBe('unknown');
});

it('numbers the round of a later review of the same pull request', function () {
    $world = new ReviewJobWorld;
    $world->findings = [ReviewJobWorld::finding()];
    $world->earlierReview(['dismissed_at' => now()]);

    $world->run();

    expect($world->review()->findings()->sole()->round)->toBe(2);
});

it('keeps the review when its findings cannot be stored', function () {
    $world = new ReviewJobWorld;
    $recorder = mock(ReviewFindingRecorder::class);
    $recorder->shouldReceive('recordFast')->once()->andThrow(new RuntimeException('disk full'));
    app()->instance(ReviewFindingRecorder::class, $recorder);

    $world->run();

    expect($world->task->fresh()->status)->toBe(TaskStatus::Success)
        ->and(PrReview::count())->toBe(1);
});

it('records why a first review failed', function (Closure $arrange, ReviewFailureKind $kind, ?string $resetsAt) {
    $world = new ReviewJobWorld;
    $arrange($world);

    $world->run();

    $task = $world->task->fresh();
    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->failure_kind)->toBe($kind)
        ->and($task->resets_at?->toIso8601String())->toBe($resetsAt)
        ->and($world->reviews)->toBe([]);
    if ($kind === ReviewFailureKind::UsageLimit) {
        expect($task->stop_summary)->toContain('resets at 14:00 UTC');
    }
})->with([
    'the usage limit' => [function (ReviewJobWorld $world): void {
        $world->fast = AgentRunResult::classifiedFailure(TaskStop::claudeAccountUnavailable(false, 'The Claude account has reached its usage limit', CarbonImmutable::parse('2026-12-17 14:00:00', 'UTC')), 'usage_limit');
    }, ReviewFailureKind::UsageLimit, '2026-12-17T14:00:00+00:00'],
    'a timeout' => [function (ReviewJobWorld $world): void {
        $world->fast = AgentRunResult::failure('The agent run timed out after 600 seconds', '{}');
    }, ReviewFailureKind::Timeout, null],
    'an unreadable review' => [function (ReviewJobWorld $world): void {
        $world->parseFails = new RuntimeException('`findings` must be an array.');
    }, ReviewFailureKind::Output, null],
    'no sandbox' => [function (ReviewJobWorld $world): void {
        $world->sandboxFails = new RuntimeException('The sandbox could not be created');
    }, ReviewFailureKind::Sandbox, null],
    'anything else' => [function (ReviewJobWorld $world): void {
        $world->fast = AgentRunResult::failure('boom', '');
    }, ReviewFailureKind::Other, null],
]);
