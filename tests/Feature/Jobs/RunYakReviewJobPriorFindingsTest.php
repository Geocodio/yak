<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\ParsedPriorFinding;
use App\DataTransferObjects\ParsedReview;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\RunYakReviewJob;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\ReviewOutputParser;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 12345);
    config()->set('yak.sandbox.workspace_path', '/workspace');
});

function bootIncrementalScenario(callable $configureGithub): array
{
    $repo = Repository::factory()->create([
        'slug' => 'acme/api', 'pr_review_enabled' => true,
        'default_branch' => 'main', 'is_active' => true,
    ]);
    $task = YakTask::factory()->create([
        'mode' => TaskMode::Review, 'repo' => $repo->slug,
        'pr_url' => 'https://github.com/acme/api/pull/60',
        'external_id' => 'https://github.com/acme/api/pull/60',
        'branch_name' => 'feat/x',
        'context' => json_encode([
            'pr_number' => 60, 'head_sha' => 'h', 'base_sha' => 'b',
            'author' => 'm', 'title' => '', 'body' => '',
            'review_scope' => 'incremental', 'incremental_base_sha' => 'old',
        ]),
    ]);
    $priorReview = PrReview::factory()->create([
        'yak_task_id' => $task->id,
        'pr_url' => 'https://github.com/acme/api/pull/60',
        'commit_sha_reviewed' => 'old',
    ]);
    $fixedComment = PrReviewComment::factory()->create([
        'pr_review_id' => $priorReview->id,
        'github_comment_id' => 1001,
        'file_path' => 'app/Foo.php', 'line_number' => 5,
        'severity' => 'must_fix', 'category' => 'Performance',
        'body' => 'broken',
    ]);
    $stillComment = PrReviewComment::factory()->create([
        'pr_review_id' => $priorReview->id,
        'github_comment_id' => 1002,
        'file_path' => 'app/Bar.php', 'line_number' => 9,
        'severity' => 'should_fix', 'category' => 'Simplicity',
        'body' => 'meh',
    ]);
    $untouchedComment = PrReviewComment::factory()->create([
        'pr_review_id' => $priorReview->id,
        'github_comment_id' => 1003,
        'file_path' => 'app/Baz.php', 'line_number' => 1,
        'severity' => 'consider', 'category' => 'Code Style',
        'body' => 'nit',
    ]);

    $sandbox = mock(IncusSandboxManager::class)->shouldIgnoreMissing();
    $sandbox->shouldReceive('create')->andReturn('container');
    $sandbox->shouldReceive('run')->andReturn(Process::result(output: "app/Foo.php\0app/Bar.php\0", exitCode: 0));
    $sandbox->shouldReceive('destroy');
    app()->instance(IncusSandboxManager::class, $sandbox);

    $parser = Mockery::mock(ReviewOutputParser::class);
    $parser->shouldReceive('parse')->andReturn(new ParsedReview(
        summary: 'New revision summary.',
        verdict: 'Approve',
        verdictDetail: 'Prior fixes look good.',
        findings: [],
        priorFindings: [
            new ParsedPriorFinding(1001, 'fixed', 'Fixed in c0ffee1.'),
            new ParsedPriorFinding(1002, 'still_outstanding', 'Still busted on line 9.'),
            new ParsedPriorFinding(1003, 'untouched', ''),
        ],
    ));
    app()->instance(ReviewOutputParser::class, $parser);

    $agent = mock(AgentRunner::class);
    $agent->shouldReceive('run')->andReturn(new AgentRunResult(
        sessionId: 's', resultSummary: 'prose', costUsd: 0,
        numTurns: 1, durationMs: 100, isError: false, rawOutput: '',
    ));
    app()->instance(AgentRunner::class, $agent);

    $github = mock(GitHubAppService::class);
    $github->shouldReceive('getInstallationToken')->andReturn('tok');
    $github->shouldReceive('listPullRequestFilesOrFail')->andReturn([
        ['filename' => 'app/Foo.php', 'patch' => "@@ -5,1 +5,1 @@\n-old\n+new"],
        ['filename' => 'app/Bar.php', 'patch' => "@@ -9,1 +9,1 @@\n-old\n+new"],
    ]);
    $github->shouldReceive('listReviewThreads')->andReturn([
        ['thread_id' => 'A', 'is_resolved' => false, 'comment_database_ids' => [1001]],
        ['thread_id' => 'B', 'is_resolved' => false, 'comment_database_ids' => [1002]],
        ['thread_id' => 'C', 'is_resolved' => false, 'comment_database_ids' => [1003]],
    ]);
    $github->shouldReceive('resolveReviewThreadsOf')->passthru();
    $github->shouldReceive('resolveReviewThread')->andReturn(true)->byDefault();
    $configureGithub($github);
    $github->shouldReceive('createPullRequestReview')->andReturn(['id' => 9, 'comments' => []]);
    app()->instance(GitHubAppService::class, $github);

    return compact('task', 'fixedComment', 'stillComment', 'untouchedComment');
}

it('replies to fixed and still_outstanding threads, skips untouched', function () {
    $repliedTo = [];
    [$task, $fixed, $still, $untouched] = array_values(bootIncrementalScenario(function ($github) use (&$repliedTo) {
        $github->shouldReceive('replyToReviewComment')
            ->andReturnUsing(function ($_id, $_slug, $_pr, $commentId, $body) use (&$repliedTo) {
                $repliedTo[$commentId] = $body;

                return ['id' => 70_000 + $commentId];
            });
    }));

    (new RunYakReviewJob($task))->handle(app(AgentRunner::class));

    expect($repliedTo)->toHaveKey(1001)
        ->and($repliedTo[1001])->toBe('Fixed in c0ffee1.')
        ->and($repliedTo)->toHaveKey(1002)
        ->and($repliedTo)->not->toHaveKey(1003);

    expect($fixed->fresh()->resolution_status)->toBe('fixed')
        ->and($fixed->fresh()->resolution_reply_github_id)->toBe(70_000 + 1001)
        ->and($still->fresh()->resolution_status)->toBe('still_outstanding')
        ->and($untouched->fresh()->resolution_status)->toBe('untouched')
        ->and($untouched->fresh()->resolution_reply_github_id)->toBeNull();
});

it('prepends the rollup line to the new review body', function () {
    $capturedBody = null;
    [$task] = array_values(bootIncrementalScenario(function ($github) use (&$capturedBody) {
        $github->shouldReceive('replyToReviewComment')->andReturn(['id' => 70_000]);
        $github->shouldReceive('createPullRequestReview')
            ->andReturnUsing(function ($_id, $_slug, $_pr, $body) use (&$capturedBody) {
                $capturedBody = $body;

                return ['id' => 9, 'comments' => []];
            });
    }));

    (new RunYakReviewJob($task))->handle(app(AgentRunner::class));

    expect($capturedBody)->toStartWith(
        '**Status of prior findings:** 1 fixed, 1 still outstanding, 1 untouched.',
    );
});

it('skips replying when resolution_reply_github_id is already set (idempotent retry)', function () {
    $callCount = 0;
    [$task] = array_values(bootIncrementalScenario(function ($github) use (&$callCount) {
        $github->shouldReceive('replyToReviewComment')
            ->andReturnUsing(function () use (&$callCount) {
                $callCount++;

                return ['id' => 70_000 + $callCount];
            });
    }));

    PrReviewComment::where('github_comment_id', 1001)->update([
        'resolution_reply_github_id' => 99,
        'resolution_status' => 'fixed',
    ]);

    (new RunYakReviewJob($task))->handle(app(AgentRunner::class));

    // Only the still_outstanding finding (1002) should have triggered a reply
    expect($callCount)->toBe(1);
});

it('falls back to today\'s incremental flow when GraphQL fetch fails', function () {
    $repo = Repository::factory()->create([
        'slug' => 'acme/api', 'pr_review_enabled' => true,
        'default_branch' => 'main', 'is_active' => true,
    ]);
    $task = YakTask::factory()->create([
        'mode' => TaskMode::Review, 'repo' => $repo->slug,
        'pr_url' => 'https://github.com/acme/api/pull/61',
        'external_id' => 'https://github.com/acme/api/pull/61',
        'branch_name' => 'feat/x',
        'context' => json_encode([
            'pr_number' => 61, 'head_sha' => 'h', 'base_sha' => 'b',
            'author' => 'm', 'title' => '', 'body' => '',
            'review_scope' => 'incremental', 'incremental_base_sha' => 'old',
        ]),
    ]);

    $sandbox = mock(IncusSandboxManager::class)->shouldIgnoreMissing();
    $sandbox->shouldReceive('create')->andReturn('container');
    $sandbox->shouldReceive('run')->andReturn(Process::result(output: '', exitCode: 0));
    $sandbox->shouldReceive('destroy');
    app()->instance(IncusSandboxManager::class, $sandbox);

    fakeReviewParser();

    $agent = mock(AgentRunner::class);
    $agent->shouldReceive('run')->andReturn(new AgentRunResult(
        sessionId: 's', resultSummary: 'prose', costUsd: 0,
        numTurns: 1, durationMs: 100, isError: false, rawOutput: '',
    ));
    app()->instance(AgentRunner::class, $agent);

    $github = mock(GitHubAppService::class);
    $github->shouldReceive('getInstallationToken')->andReturn('tok');
    $github->shouldReceive('listPullRequestFilesOrFail')->andReturn([]);
    $github->shouldReceive('listReviewThreads')->andThrow(new RuntimeException('graphql exploded'));
    $github->shouldReceive('createPullRequestReview')->andReturn(['id' => 9, 'comments' => []]);
    $github->shouldNotReceive('replyToReviewComment');
    app()->instance(GitHubAppService::class, $github);

    (new RunYakReviewJob($task))->handle(app(AgentRunner::class));

    expect($task->fresh()->status)->toBe(TaskStatus::Success);
});

it('resolves a thread it confirms fixed without a second reply when an address turn already answered it', function () {
    $repliedTo = [];
    $resolved = [];
    [$task] = array_values(bootIncrementalScenario(function ($github) use (&$repliedTo, &$resolved) {
        $github->shouldReceive('replyToReviewComment')->andReturnUsing(function ($_id, $_slug, $_pr, $commentId, $body) use (&$repliedTo) {
            $repliedTo[$commentId] = $body;

            return ['id' => 70_000 + $commentId];
        });
        $github->shouldReceive('resolveReviewThread')->andReturnUsing(function ($_id, $threadId) use (&$resolved) {
            $resolved[] = $threadId;

            return true;
        });
    }));
    PrReviewComment::where('github_comment_id', 1001)->update(['resolution_status' => 'fixed', 'resolution_reply_github_id' => 99]);

    (new RunYakReviewJob($task))->handle(app(AgentRunner::class));

    expect($repliedTo)->not->toHaveKey(1001)
        ->and($repliedTo)->toHaveKey(1002)
        ->and($resolved)->toBe(['A'])
        ->and(PrReviewComment::where('github_comment_id', 1001)->first()->resolution_reply_github_id)->toBe(99);
});

it('replies again when its verdict differs from an address turn that marked the finding fixed', function () {
    $repliedTo = [];
    $resolved = [];
    [$task] = array_values(bootIncrementalScenario(function ($github) use (&$repliedTo, &$resolved) {
        $github->shouldReceive('replyToReviewComment')->andReturnUsing(function ($_id, $_slug, $_pr, $commentId, $body) use (&$repliedTo) {
            $repliedTo[$commentId] = $body;

            return ['id' => 70_000 + $commentId];
        });
        $github->shouldReceive('resolveReviewThread')->andReturnUsing(function ($_id, $threadId) use (&$resolved) {
            $resolved[] = $threadId;

            return true;
        });
    }));
    PrReviewComment::where('github_comment_id', 1002)->update(['resolution_status' => 'fixed', 'resolution_reply_github_id' => 99]);

    (new RunYakReviewJob($task))->handle(app(AgentRunner::class));

    $row = PrReviewComment::where('github_comment_id', 1002)->first();
    expect($resolved)->not->toContain('B')
        ->and($repliedTo[1002])->toBe('Still busted on line 9.')
        ->and($row->resolution_status)->toBe('still_outstanding')
        ->and($row->resolution_reply_github_id)->toBe(70_000 + 1002);
});

it('resolves the threads of fixed and withdrawn findings after the reply, and leaves outstanding and untouched ones open', function () {
    $events = [];
    [$task] = array_values(bootIncrementalScenario(function ($github) use (&$events) {
        $github->shouldReceive('replyToReviewComment')->andReturnUsing(function ($_id, $_slug, $_pr, $commentId) use (&$events) {
            $events[] = "reply {$commentId}";

            return ['id' => 70_000 + $commentId];
        });
        $github->shouldReceive('resolveReviewThread')->andReturnUsing(function ($_id, $threadId) use (&$events) {
            $events[] = "resolve {$threadId}";

            return false;
        });
    }));
    $parser = Mockery::mock(ReviewOutputParser::class);
    $parser->shouldReceive('parse')->andReturn(new ParsedReview('Summary.', 'Approve', '', [], [
        new ParsedPriorFinding(1001, 'fixed', 'Fixed in c0ffee1.'),
        new ParsedPriorFinding(1002, 'withdrawn', 'I was wrong about this.'),
        new ParsedPriorFinding(1003, 'still_outstanding', 'Still off.'),
    ]));
    app()->instance(ReviewOutputParser::class, $parser);

    (new RunYakReviewJob($task))->handle(app(AgentRunner::class));

    expect($events)->toBe(['reply 1001', 'reply 1002', 'reply 1003', 'resolve A', 'resolve B'])
        ->and($task->fresh()->status)->toBe(TaskStatus::Success);
});

it('leaves an answered fix it did not look at again for a later review to confirm', function () {
    [$task] = array_values(bootIncrementalScenario(fn ($github) => $github->shouldReceive('replyToReviewComment')->andReturn(['id' => 70_000])));
    PrReviewComment::where('github_comment_id', 1003)->update(['resolution_status' => 'fixed', 'resolution_reply_github_id' => 99]);

    (new RunYakReviewJob($task))->handle(app(AgentRunner::class));

    expect(PrReviewComment::where('github_comment_id', 1003)->first())->resolution_status->toBe('fixed')->resolved_in_review_id->toBeNull()
        ->and(PrReviewComment::where('github_comment_id', 1001)->first()->resolved_in_review_id)->not->toBeNull();
});

it('closes a finding an earlier review called open, and stays silent while it is open', function () {
    [$task] = array_values(bootIncrementalScenario(fn ($github) => $github->shouldReceive('replyToReviewComment')->once()->andReturn(['id' => 900])));
    PrReviewComment::query()->whereIn('github_comment_id', [1001, 1002])->update(['resolution_status' => 'still_outstanding', 'resolution_reply_github_id' => 77]);

    (new RunYakReviewJob($task))->handle(app(AgentRunner::class));

    expect(PrReviewComment::where('github_comment_id', 1001)->first())->resolution_status->toBe('fixed')->resolved_in_review_id->not->toBeNull()
        ->and(PrReviewComment::where('github_comment_id', 1002)->first())->resolution_status->toBe('still_outstanding')->resolved_in_review_id->toBeNull();
});

it('settles an earlier finding that has no comment without a reply', function (): void {
    [$task, $fixed] = array_values(bootIncrementalScenario(fn ($github) => $github->shouldNotReceive('replyToReviewComment')));
    $finding = PrReviewFinding::factory()->create(['pr_review_id' => $fixed->pr_review_id, 'pr_review_comment_id' => null, 'pr_url' => $task->pr_url, 'severity' => 'must_fix', 'resolution_status' => null]);
    $elsewhere = PrReviewFinding::factory()->create(['pr_review_comment_id' => null, 'severity' => 'must_fix', 'resolution_status' => null]);
    $parser = Mockery::mock(ReviewOutputParser::class);
    $parser->shouldReceive('parse')->andReturn(new ParsedReview(summary: 'Fine.', verdict: 'Approve', verdictDetail: '', findings: [], priorFindings: [new ParsedPriorFinding(-$finding->id, 'fixed', ''), new ParsedPriorFinding(-$elsewhere->id, 'fixed', '')]));
    app()->instance(ReviewOutputParser::class, $parser);

    (new RunYakReviewJob($task))->handle(app(AgentRunner::class));

    expect($finding->fresh()->resolution_status)->toBe('fixed')
        ->and($elsewhere->fresh()->resolution_status)->toBeNull();
});

it('keeps a "won\'t fix" answer on a finding without a comment until a review says something new', function (string $status, string $expected): void {
    [$task, $fixed] = array_values(bootIncrementalScenario(fn ($github) => $github->shouldNotReceive('replyToReviewComment')));
    $finding = PrReviewFinding::factory()->create(['pr_review_id' => $fixed->pr_review_id, 'pr_review_comment_id' => null, 'pr_url' => $task->pr_url, 'severity' => 'must_fix', 'resolution_status' => 'wont_fix']);
    $parser = Mockery::mock(ReviewOutputParser::class);
    $parser->shouldReceive('parse')->andReturn(new ParsedReview(summary: 'Fine.', verdict: 'Approve', verdictDetail: '', findings: [], priorFindings: [new ParsedPriorFinding(-$finding->id, $status, '')]));
    app()->instance(ReviewOutputParser::class, $parser);

    (new RunYakReviewJob($task))->handle(app(AgentRunner::class));

    expect($finding->fresh()->resolution_status)->toBe($expected);
})->with([['untouched', 'wont_fix'], ['fixed', 'fixed']]);

it('keeps on the last fix why the review did not accept it', function (): void {
    ['task' => $task, 'stillComment' => $still, 'fixedComment' => $fixed] = bootIncrementalScenario(fn ($github) => $github->shouldReceive('replyToReviewComment')->andReturn(['id' => 7]));
    $itemOf = function (PrReviewComment $comment) use ($task): ReviewAddressItem {
        $finding = PrReviewFinding::factory()->create(['pr_review_id' => $comment->pr_review_id, 'pr_review_comment_id' => $comment->id, 'repo' => 'acme/api', 'pr_number' => 60, 'pr_url' => $task->pr_url]);

        return ReviewAddressItem::factory()->create(['repo' => 'acme/api', 'pr_number' => 60, 'pr_url' => $task->pr_url, 'item_key' => "finding:{$finding->id}", 'status' => 'fixed', 'created_at' => $task->created_at->subMinute()]);
    };
    $rejected = $itemOf($still);
    $accepted = $itemOf($fixed);

    (new RunYakReviewJob($task))->handle(app(AgentRunner::class));

    expect($rejected->fresh()->review_answer)->toBe('Still busted on line 9.')
        ->and($accepted->fresh()->review_answer)->toBeNull();
});
