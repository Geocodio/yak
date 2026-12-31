<?php

use App\Jobs\FlushFollowUpBatchJob;
use App\Jobs\HandlePullRequestSummonJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\Threads\StartRepositoryTurnJob;
use App\Jobs\TriageReviewJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/CommentWebhookHelpers.php';

beforeEach(function (): void {
    useCommentWebhooks();
    Queue::fake()->except(ProcessWebhookJob::class);
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web', 'ci_system' => 'github_actions']);
});

/**
 * Every way a comment or review on a pull request can start work, with the job it starts.
 *
 * @return array{string, array<string, mixed>, class-string}
 */
function commentRoad(string $road): array
{
    $sam = commentAuthor('sam', 4004);

    if (str_contains($road, 'Yak pull request')) {
        YakTask::factory()->success()->create(['pr_url' => 'https://github.com/acme/web/pull/9', 'repo' => 'acme-web', 'branch_name' => 'yak/x']);
    }

    if (str_contains($road, 'thread repository')) {
        $thread = str_contains($road, 'private') ? Thread::factory()->private()->create() : Thread::factory()->create();
        YakTask::factory()->awaitingCi()->create(['thread_id' => $thread->id, 'repo' => 'acme-api']);
        ThreadRepository::factory()->for($thread)->changes()->withPullRequest(9)->create(['repo' => 'acme-web', 'branch' => 'yak/x', 'pull_request_url' => 'https://github.com/acme/web/pull/9']);
    }

    config()->set('yak.followup.github_review_triage_enabled', ! str_starts_with($road, 'line comment'));

    return match ($road) {
        'comment on a Yak pull request' => ['issue_comment', pullRequestCommentEvent('/yak add tests', $sam), FlushFollowUpBatchJob::class],
        'line comment on a Yak pull request' => ['pull_request_review_comment', lineCommentEvent('/yak add tests', user: $sam), FlushFollowUpBatchJob::class],
        'prefixed review on a Yak pull request' => ['pull_request_review', submittedReviewEvent('/yak rename it', $sam), TriageReviewJob::class],
        'plain review on a Yak pull request' => ['pull_request_review', submittedReviewEvent('Please rename it.', $sam), TriageReviewJob::class],
        'comment on a pull request of a person' => ['issue_comment', pullRequestCommentEvent('/yak look at this', $sam), HandlePullRequestSummonJob::class],
        'review on a pull request of a person' => ['pull_request_review', submittedReviewEvent('A few thoughts.', $sam), HandlePullRequestSummonJob::class],
        'comment on a thread repository' => ['issue_comment', pullRequestCommentEvent('/yak rename it', $sam), StartRepositoryTurnJob::class],
        'review on a thread repository' => ['pull_request_review', submittedReviewEvent('/yak rename it', $sam), StartRepositoryTurnJob::class],
        'line comment on a thread repository' => ['pull_request_review_comment', lineCommentEvent('/yak rename it', user: $sam), StartRepositoryTurnJob::class],
        'review on a private thread repository' => ['pull_request_review', submittedReviewEvent('/yak rename it', $sam), HandlePullRequestSummonJob::class],
    };
}

dataset('roads', [
    'comment on a Yak pull request',
    'line comment on a Yak pull request',
    'prefixed review on a Yak pull request',
    'plain review on a Yak pull request',
    'comment on a pull request of a person',
    'review on a pull request of a person',
    'comment on a thread repository',
    'review on a thread repository',
    'line comment on a thread repository',
    'review on a private thread repository',
]);

const STARTING_JOBS = [FlushFollowUpBatchJob::class, TriageReviewJob::class, HandlePullRequestSummonJob::class, StartRepositoryTurnJob::class];

it('starts nothing and writes nothing for a person who may only read', function (string $road) {
    [$event, $payload] = commentRoad($road);
    Http::fake(['api.github.com/repos/acme/web/collaborators/sam/permission' => Http::response(['role_name' => 'read', 'user' => ['id' => 4004]])]);

    postCommentDelivery($event, $payload)->assertOk();

    foreach (STARTING_JOBS as $job) {
        Queue::assertNotPushed($job);
    }
    $this->assertDatabaseCount('follow_up_pending_comments', 0);
    Http::assertSentCount(1);
})->with('roads');

it('starts the work for a person with write access', function (string $road) {
    [$event, $payload, $started] = commentRoad($road);
    Http::fake([
        'api.github.com/repos/acme/web/collaborators/sam/permission' => Http::response(['role_name' => 'write', 'user' => ['id' => 4004]]),
        'api.github.com/repos/acme/web/*/comments/*/reactions' => Http::response(['id' => 1], 201),
    ]);

    postCommentDelivery($event, $payload)->assertOk();

    foreach (STARTING_JOBS as $job) {
        Queue::assertPushed($job, $job === $started ? 1 : 0);
    }
})->with('roads');

it('counts a check result only for the head of the branch on the repository', function (string $sha, int $times, array $answer) {
    $task = YakTask::factory()->awaitingCi()->create(['repo' => 'acme-web', 'branch_name' => 'yak/x']);
    Http::fake([
        'api.github.com/repos/acme/web/branches/*' => Http::response(['commit' => ['sha' => 'real-head']]),
        'api.github.com/repos/acme/web/commits/*/check-suites*' => Http::response(['check_suites' => []]),
        'api.github.com/repos/acme/web/commits/*/check-runs*' => Http::response(['check_runs' => []]),
        'api.github.com/repos/acme/web/actions/runs*' => Http::response(['workflow_runs' => []]),
    ]);

    postCommentDelivery('check_suite', [
        'action' => 'completed',
        'check_suite' => ['head_branch' => 'yak/x', 'head_sha' => $sha, 'conclusion' => 'success', 'pull_requests' => []],
        'repository' => ['full_name' => 'acme/web'],
    ])->assertOk()->assertWebhookJson($answer);

    Queue::assertPushed(ProcessCIResultJob::class, $times);
    Queue::pushed(ProcessCIResultJob::class)->each(fn (ProcessCIResultJob $job) => expect($job->task->is($task))->toBeTrue());
})->with([
    'the head' => ['real-head', 1, ['dispatched' => true]],
    'a fork that reuses the branch name' => ['fork-commit', 0, ['skipped' => 'commit is not the head of the branch on the repository']],
]);
