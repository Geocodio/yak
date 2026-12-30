<?php

use App\Channels\GitHub\GitHubAsPerson;
use App\Jobs\Threads\CheckArmedMergeJob;
use App\Models\ArmedMerge;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\ArmedMergeNotice;
use App\Services\Threads\PullRequests\ArmedMerges;
use App\Services\Threads\PullRequests\PullRequestMerger;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadReviews;
use Carbon\CarbonImmutable;
use Mockery\MockInterface;

/** A check run as GitHubAsPerson reports it. */
function mergeRuleCheck(string $name, string $result = 'passing', bool $isRequired = true): array
{
    return ['name' => $name, 'isFailing' => $result === 'failing', 'isRunning' => $result === 'running', 'isRequired' => $isRequired, 'url' => null];
}

/** The state of a pull request that is clean to merge. */
function mergeRuleState(array $overrides = []): array
{
    return [
        'nodeId' => 'PR_7', 'state' => 'OPEN', 'isDraft' => false, 'headSha' => 'abc123', 'mergeStateStatus' => 'CLEAN', 'reviewDecision' => null,
        'canBypass' => false, 'viewerPermission' => 'WRITE', 'requiredApprovals' => null, 'approvals' => [], 'changesRequestedBy' => [],
        'checks' => [mergeRuleCheck('tests')], 'activity' => [], ...$overrides,
    ];
}

function mergeRuleActivity(string $author, ?CarbonImmutable $at = null, string $kind = 'comment', string $excerpt = 'Wait'): array
{
    return ['kind' => $kind, 'author' => $author, 'at' => ($at ?? CarbonImmutable::now()->addMinute())->toIso8601String(), 'url' => "https://github.com/{$author}", 'excerpt' => $excerpt, 'reviewState' => $kind === 'review' ? 'COMMENTED' : null];
}

/** A person, their thread, a row with pull request #7 and an armed merge of it. Nothing is published. */
function mergeRuleWorld(array $armed = [], array $row = [], array $thread = []): array
{
    $person = User::factory()->create(['name' => 'Mathias']);
    $thread = Thread::factory()->create(['owner_user_id' => $person->id, 'created_by_user_id' => $person->id, ...$thread]);
    $pullRequest = ThreadRepository::factory()->for($thread)->withPullRequest(7)->create(['repo' => 'acme/api', 'pull_request_head_sha' => 'abc123', ...$row]);
    $merge = ArmedMerge::factory()->create([
        'thread_id' => $thread->id, 'thread_repository_id' => $pullRequest->id, 'repo' => 'acme/api', 'pull_request_number' => 7,
        'user_id' => $person->id, 'head_sha' => 'abc123', 'method' => 'squash', ...$armed,
    ]);

    return ['user' => $person, 'thread' => $thread, 'row' => $pullRequest, 'armed' => $merge];
}

/**
 * Where the review of every pull request stands, without the rows of a real review. `$review` null means no review row
 * (status `off`); `$step` is what the review loop would do next.
 */
function mergeRuleReview(?array $review = null, string $step = 'none', ?CarbonImmutable $nextAt = null): MockInterface
{
    $reviews = Mockery::mock(ThreadReviews::class);
    $reviews->shouldReceive('forPullRequestRows')->andReturn($review === null ? [] : [[
        'state' => 'reviewed', 'skip' => null, 'failure' => null, 'reviewedSha' => 'abc123', 'isBehindHead' => false,
        'teammates' => [], 'findings' => ['open' => 0], 'round' => 1, ...$review,
    ]]);
    $loop = Mockery::mock(ReviewLoop::class);
    $loop->shouldReceive('rowOf', 'rowOfNumber')->andReturn(null)->byDefault();
    $loop->shouldReceive('itemsToFix', 'stoppedItems')->andReturn([]);
    $loop->shouldReceive('nextStep')->andReturn(['step' => $step, 'reason' => null, 'at' => $nextAt]);
    app()->instance(ThreadReviews::class, $reviews);
    app()->instance(ReviewLoop::class, $loop);

    return $loop;
}

/** The merger with its real reading of checks; `attempt` answers only when `$result` is given. */
function mergeRuleMerger(?string $result = null, array $fields = []): MockInterface
{
    $merger = Mockery::mock(PullRequestMerger::class)->makePartial();

    if ($result === null) {
        $merger->shouldNotReceive('attempt');
    } else {
        $merger->shouldReceive('attempt')->once()->andReturn(['outcome' => $result, 'branchDeleted' => false, 'headSha' => null, 'reason' => null, 'blockers' => [], ...$fields]);
    }

    return $merger;
}

function mergeRuleNotice(): MockInterface
{
    $notice = Mockery::spy(ArmedMergeNotice::class);
    app()->instance(ArmedMergeNotice::class, $notice);

    return $notice;
}

/** Runs one check of the armed merge. `$state` is GitHub's answer, a Throwable it raises, or false when it must not be asked. */
function mergeRuleRun(ArmedMerge $armed, array|Throwable|false|null $state, ?MockInterface $merger = null): ArmedMerge
{
    $github = Mockery::mock(GitHubAsPerson::class);

    if ($state === false) {
        $github->shouldNotReceive('pullRequest');
    } elseif ($state instanceof Throwable) {
        $github->shouldReceive('pullRequest')->once()->andThrow($state);
    } else {
        $github->shouldReceive('pullRequest')->once()->andReturn($state);
    }

    (new CheckArmedMergeJob($armed->id))->handle($github, $merger ?? mergeRuleMerger(), app(ArmedMerges::class));

    return $armed->refresh();
}
