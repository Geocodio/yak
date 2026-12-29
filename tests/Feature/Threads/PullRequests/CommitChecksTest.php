<?php

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\TaskStop;
use App\Enums\TaskStatus;
use App\Jobs\Threads\CheckCommitChecksStartedJob;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\CiFailureClaim;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Threads\PullRequests\CommitChecks;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'ci_system' => 'github_actions']);
    $this->thread = Thread::factory()->create(['repo' => 'acme/web', 'branch' => 'yak/report']);
    $this->row = ThreadRepository::factory()->for($this->thread)->withPullRequest(4)->create([
        'repo' => 'acme/web', 'branch' => 'yak/report', 'last_pushed_sha' => 'aaa', 'last_commit_sha' => 'aaa', 'pull_request_head_sha' => 'aaa',
        'ci_status' => 'passing', 'ci_checks' => [['name' => 'tests', 'state' => 'passing']], 'ci_started_at' => now()->subHour(), 'ci_finished_at' => now()->subMinutes(50),
    ]);
});

/** @param list<array{status: string, conclusion: ?string}>|Throwable $runs */
function workflowRunsOnGitHub(array|Throwable $runs, string $head = 'bbb', string $output = 'ReportTest failed', array $checks = []): void
{
    $gitHub = Mockery::mock(AppService::class);
    $call = $gitHub->shouldReceive('latestCommitWorkflowRunsForBranch')->with(Mockery::any(), 'acme/web', 'yak/report');
    $runs instanceof Throwable ? $call->andThrow($runs) : $call->andReturn(array_map(fn (array $run): array => ['id' => 1, 'head_sha' => 'bbb', 'run_started_at' => now()->toIso8601String(), ...$run], $runs));
    $gitHub->shouldReceive('getFailedCheckRunOutput')->andReturn($output);
    $gitHub->shouldReceive('getBranchHeadSha')->andReturn($head);
    $gitHub->shouldReceive('getCheckRunSummaries')->andReturn($checks);
    app()->instance(AppService::class, $gitHub);
}

it('makes the checks unknown again when the branch gets another commit, and only then', function () {
    $this->row->recordPush($this->thread, 'aaa');

    expect($this->row->refresh())->ci_status->toBe('passing')->hasGreenChecks()->toBeTrue();

    $this->row->recordPush($this->thread, 'bbb');

    expect($this->row->refresh())->ci_status->toBe('running')->ci_checks->toBeNull()->ci_finished_at->toBeNull()->hasGreenChecks()->toBeFalse();
});

it('keeps the time of the last push of the thread, which a commit of somebody else does not move', function () {
    $this->freezeSecond();
    $savedAt = now();
    $this->row->recordPush($this->thread, 'bbb');
    $this->travel(20)->minutes();
    workflowRunsOnGitHub([], head: 'ccc');

    expect(app(CommitChecks::class)->isAboutBranchHead($this->row, 'ccc'))->toBeTrue()
        ->and($this->row->fresh()->last_pushed_sha)->toBe('ccc')
        ->and($this->thread->fresh()->work_saved_at->equalTo($savedAt))->toBeTrue();

    // The end of the pull request looks at the commit too, and saves nothing of the sandbox.
    app(ThreadPullRequestSync::class)->recordOutcome($this->row->refresh(), merged: false);
    expect($this->thread->fresh()->work_saved_at->equalTo($savedAt))->toBeTrue();
});

it('counts a push of the thread that GitHub told about first from the moment it came', function () {
    $this->freezeSecond();
    $this->row->recordPush($this->thread, 'bbb');
    $this->travel(20)->minutes();
    $cameAt = now();
    workflowRunsOnGitHub([], head: 'ccc');
    app(CommitChecks::class)->isAboutBranchHead($this->row, 'ccc');
    $this->row->recordChecks('passing', 'ccc');
    $this->travel(10)->minutes();

    // The turn ended, and the sandbox has the commit.
    $this->row->recordPush($this->thread, 'ccc');
    expect($this->thread->fresh()->work_saved_at->equalTo($cameAt))->toBeTrue();
});

it('does not carry the choice for the thread of a merged pull request into the next one', function () {
    $this->row->forceFill(['merge_keeps_open' => true, 'pull_request_state' => 'merged', 'pull_request_closed_at' => now()])->save();

    $this->row->recordPush($this->thread, 'bbb');

    expect($this->row->refresh())->pull_request_url->toBeNull()->merge_keeps_open->toBeNull();
});

it('keeps the answer of fast checks that came before the push was recorded', function () {
    $this->row->recordChecks('passing', 'bbb');
    $this->row->recordPush($this->thread, 'bbb');

    expect($this->row->refresh()->ci_status)->toBe('passing');
});

it('takes a commit as green in a repository without checks, and as unknown in one with checks', function () {
    $this->row->forceFill(['ci_status' => null])->save();

    expect($this->row->hasGreenChecks())->toBeFalse();

    Repository::query()->where('slug', 'acme/web')->firstOrFail()->update(['ci_system' => 'none']);
    $this->row->recordPush($this->thread, 'bbb');

    expect($this->row->refresh())->ci_status->toBeNull()->hasGreenChecks()->toBeTrue();
});

it('asks GitHub whether an unknown commit is the one on the branch', function () {
    $gitHub = Mockery::mock(AppService::class);
    $gitHub->shouldReceive('getBranchHeadSha')->with(Mockery::any(), 'acme/web', 'yak/report')->andReturn('ccc');
    app()->instance(AppService::class, $gitHub);
    $checks = app(CommitChecks::class);

    expect($checks->isAboutBranchHead($this->row, 'aaa'))->toBeTrue()
        ->and($checks->isAboutBranchHead($this->row, 'bbb'))->toBeFalse()
        ->and($this->row->refresh()->last_pushed_sha)->toBe('aaa')
        ->and($checks->isAboutBranchHead($this->row, 'ccc'))->toBeTrue()
        ->and($this->row->refresh())->last_pushed_sha->toBe('ccc')->ci_status->toBe('running');
});

it('answers for a commit whose result never came', function (array $runs, string $status) {
    $this->row->recordPush($this->thread, 'bbb');
    workflowRunsOnGitHub($runs);
    $this->travel(31)->minutes();

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($this->row->refresh()->ci_status)->toBe($status);
    Queue::assertPushed(RetryRepositoryCiJob::class, $status === 'failing' ? 1 : 0);
})->with([
    'nothing checks the commit' => [[], 'passing'],
    'green' => [[['status' => 'completed', 'conclusion' => 'success'], ['status' => 'completed', 'conclusion' => 'skipped']], 'passing'],
    'red' => [[['status' => 'completed', 'conclusion' => 'success'], ['status' => 'completed', 'conclusion' => 'failure']], 'failing'],
    'still running' => [[['status' => 'in_progress', 'conclusion' => null]], 'running'],
]);

it('waits for the fix in another thread also when the red result never came', function () {
    $fix = YakTask::factory()->running()->create(['repo' => 'acme/web', 'source' => 'ci-failure', 'thread_id' => Thread::factory()]);
    CiFailureClaim::factory()->create(['repo' => 'acme/web', 'job_name' => 'Security Audit', 'yak_task_id' => $fix->id]);
    $this->row->recordPush($this->thread, 'bbb');
    workflowRunsOnGitHub([['status' => 'completed', 'conclusion' => 'failure']], output: "## Security Audit (https://github.com/acme/web/actions/runs/1/job/2)\n\nFound 1 advisory", checks: [
        ['id' => 2, 'isActionsJob' => true, 'name' => 'Security Audit', 'conclusion' => 'failure', 'durationSeconds' => 9, 'url' => null],
        ['id' => 3, 'isActionsJob' => true, 'name' => 'Lint', 'conclusion' => 'success', 'durationSeconds' => 9, 'url' => null],
    ]);
    config()->set('yak.channels.github.installation_id', 99999);
    $this->travel(31)->minutes();

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($this->row->refresh())->ci_status->toBe('failing')->awaited_fix_task_ids->toBe([$fix->id])
        ->and(array_column($this->row->ci_checks, 'state', 'name'))->toBe(['Security Audit' => 'failing', 'Lint' => 'passing']);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);
});

it('stops waiting for a workflow run that never finishes, counted from the start of the run', function () {
    $this->row->recordPush($this->thread, 'bbb');
    $this->travel(200)->minutes();
    workflowRunsOnGitHub([['status' => 'waiting', 'conclusion' => null, 'run_started_at' => now()->subMinutes(20)->toIso8601String()]]);

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($this->row->refresh()->ci_status)->toBe('running');

    $this->travel(170)->minutes();
    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($this->row->refresh())->ci_status->toBeNull()->hasGreenChecks()->toBeFalse();
});

it('does not read an empty list of runs as passed when the branch head is not the pushed commit', function () {
    $this->row->recordPush($this->thread, 'bbb');
    workflowRunsOnGitHub([], head: 'ccc');
    $this->travel(31)->minutes();

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($this->row->refresh())->ci_status->toBeNull()->hasGreenChecks()->toBeFalse();
    Queue::assertNotPushed(OpenRepositoryPullRequestJob::class);
});

it('waits for the commit that resolves the conflicts, because GitHub checks none before it', function () {
    $this->row->recordPush($this->thread, 'bbb');
    $this->row->forceFill(['pull_request_mergeable_state' => 'dirty'])->save();
    workflowRunsOnGitHub([]);
    $this->travel(31)->minutes();

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($this->row->refresh()->ci_status)->toBe('running');
});

it('tells the main thread once that a Drone commit got no result, and is not green', function () {
    Repository::query()->where('slug', 'acme/web')->firstOrFail()->update(['ci_system' => 'drone']);
    $main = Thread::factory()->create(['repo' => 'acme/web']);
    $this->thread->forceFill(['root_thread_id' => $main->id, 'parent_thread_id' => $main->id, 'opens_pull_request' => true])->save();
    $this->row->recordPush($this->thread, 'bbb');
    $recorder = Mockery::mock(ChildOutcomeRecorder::class);
    $recorder->shouldReceive('recordStopped')->once()->withArgs(fn (Thread $thread, TaskStop $stop): bool => $thread->is($this->thread) && TaskStop::isCiStop($stop->summary, $stop->detail));
    app()->instance(ChildOutcomeRecorder::class, $recorder);
    $this->travel(181)->minutes();

    app(CommitChecks::class)->settleOverdue();
    app(CommitChecks::class)->settleOverdue();

    expect($this->row->refresh())->ci_status->toBeNull()->hasGreenChecks()->toBeFalse();
});

it('keeps waiting when GitHub does not answer, when the commit is new, and when its task waits itself', function () {
    $this->row->recordPush($this->thread, 'bbb');
    workflowRunsOnGitHub([]);

    expect(app(CommitChecks::class)->settleOverdue())->toBe(0);

    $this->travel(31)->minutes();
    $task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'status' => TaskStatus::AwaitingCi]);

    expect(app(CommitChecks::class)->settleOverdue())->toBe(0);

    $task->update(['status' => TaskStatus::Success]);
    workflowRunsOnGitHub(new RuntimeException('GitHub is down'));

    expect(app(CommitChecks::class)->settleOverdue())->toBe(0)->and($this->row->refresh()->ci_status)->toBe('running');
});

it('polls Drone for the commits that no task waits for', function () {
    config(['yak.channels.drone.url' => 'https://drone.example.com', 'yak.channels.drone.token' => 'test-token']);
    Repository::query()->where('slug', 'acme/web')->firstOrFail()->update(['ci_system' => 'drone']);
    $this->row->recordPush($this->thread, 'bbb');
    Http::fake(['drone.example.com/*' => Http::response([['number' => 7, 'status' => 'success', 'started' => now()->timestamp, 'link' => 'https://drone.example.com/acme/web/7', 'after' => 'bbb']])]);

    $this->artisan('yak:poll-drone-ci')->assertSuccessful();

    expect($this->row->refresh()->ci_status)->toBe('passing');
});

it('ignores a Drone build of the commit before and one that names no commit', function (?string $after) {
    config(['yak.channels.drone.url' => 'https://drone.example.com', 'yak.channels.drone.token' => 'test-token']);
    Repository::query()->where('slug', 'acme/web')->firstOrFail()->update(['ci_system' => 'drone']);
    $this->row->recordPush($this->thread, 'bbb');
    $gitHub = Mockery::mock(AppService::class);
    $gitHub->shouldReceive('getBranchHeadSha')->andReturn('bbb');
    app()->instance(AppService::class, $gitHub);
    Http::fake(['drone.example.com/*' => Http::response([['number' => 7, 'status' => 'success', 'started' => now()->timestamp, 'link' => 'https://drone.example.com/acme/web/7', 'after' => $after]])]);

    $this->artisan('yak:poll-drone-ci')->assertSuccessful();

    expect($this->row->refresh()->ci_status)->toBe('running');
})->with(['the commit before' => ['aaa'], 'no commit' => [null]]);

it('takes a Drone build of the pushed commit', function () {
    config(['yak.channels.drone.url' => 'https://drone.example.com', 'yak.channels.drone.token' => 'test-token']);
    Repository::query()->where('slug', 'acme/web')->firstOrFail()->update(['ci_system' => 'drone']);
    $this->row->recordPush($this->thread, 'bbb');
    Http::fake(['drone.example.com/*' => Http::response([['number' => 7, 'status' => 'success', 'started' => now()->timestamp, 'link' => 'https://drone.example.com/acme/web/7', 'after' => 'bbb']])]);

    $this->artisan('yak:poll-drone-ci')->assertSuccessful();

    expect($this->row->refresh())->ci_status->toBe('passing')->last_commit_sha->toBe('bbb');
});

it('leaves a merged pull request when the branch gets another commit', function () {
    $task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'pr_url' => $this->row->pull_request_url, 'pr_number' => 4, 'pr_opened_at' => now()->subHour(), 'pr_merged_at' => now()]);
    $this->row->forceFill(['pull_request_state' => 'merged'])->save();

    $this->row->recordPush($this->thread, 'aaa');

    expect($this->row->refresh()->pull_request_number)->toBe(4);

    $pages = $this->spy(ThreadEventPublisher::class);
    $this->row->recordPush($this->thread, 'bbb');
    $pages->shouldHaveReceived('appendThreadState')->with($this->thread->id, true);

    expect($this->row->refresh())->pull_request_url->toBeNull()->pull_request_state->toBeNull()->last_pushed_sha->toBe('bbb')
        ->and($task->refresh())->pr_url->toBeNull()->pr_merged_at->toBeNull()->pr_opened_at->not->toBeNull();
});

it('keeps the merged pull request when nobody knows its last commit, so the same work never gets a second one', function () {
    $this->row->forceFill(['pull_request_state' => 'merged', 'pull_request_head_sha' => null, 'last_pushed_sha' => null])->save();

    $this->row->recordPush($this->thread, 'bbb');

    expect($this->row->refresh()->pull_request_number)->toBe(4);
});

it('does not lose a commit that was pushed in the moment before Yak heard of the merge', function () {
    $this->row->recordPush($this->thread, 'bbb');

    app(ThreadPullRequestSync::class)->recordOutcome($this->row, merged: true);

    expect($this->row->refresh())->pull_request_number->toBeNull()->last_pushed_sha->toBe('bbb');
    Queue::assertNotPushed(OpenRepositoryPullRequestJob::class);
});

it('knows the suite that just reported from the others in the list of GitHub', function () {
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/web/branches/*' => Http::response(['commit' => ['sha' => 'bbb']]),
        'api.github.com/repos/acme/web/commits/*/check-suites*' => Http::response(['check_suites' => []]),
        'api.github.com/repos/acme/web/actions/runs*' => Http::response(['workflow_runs' => [['id' => 1, 'check_suite_id' => 71, 'head_sha' => 'bbb', 'status' => 'in_progress']]]),
    ]);
    $repository = Repository::query()->where('slug', 'acme/web')->firstOrFail();

    expect(app(CommitChecks::class)->otherWorkflows($repository, 'yak/report', 'bbb', 71))->toBe('passed')
        ->and(app(CommitChecks::class)->otherWorkflows($repository, 'yak/report', 'bbb', 72))->toBe('running');
});

it('waits for the workflows that the list of GitHub leaves out', function () {
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/web/branches/*' => Http::response(['commit' => ['sha' => 'bbb']]),
        'api.github.com/repos/acme/web/actions/runs*' => Http::response(['workflow_runs' => []]),
        'api.github.com/repos/acme/web/commits/bbb/check-suites*' => Http::response(['check_suites' => [
            ['id' => 71, 'app' => ['slug' => 'github-actions'], 'head_branch' => 'yak/report', 'status' => 'completed', 'conclusion' => 'success'],
            ['id' => 72, 'app' => ['slug' => 'github-actions'], 'head_branch' => 'yak/report', 'status' => 'in_progress', 'conclusion' => null],
        ]]),
        'api.github.com/repos/acme/web/commits/bbb/check-runs*' => Http::response(['check_runs' => []]),
    ]);

    expect(app(CommitChecks::class)->otherWorkflows(Repository::query()->where('slug', 'acme/web')->firstOrFail(), 'yak/report', 'bbb', 71))->toBe('running');
});

it('does not take one unlisted workflow as the newer run of another', function () {
    $run = ['workflow_id' => 0, 'head_sha' => 'bbb', 'status' => 'completed', 'run_started_at' => null];
    $this->partialMock(AppService::class)->shouldReceive('latestCommitWorkflowRunsForBranch')->andReturn([
        ['id' => 0, 'check_suite_id' => 72, 'conclusion' => 'cancelled', ...$run],
        ['id' => 9, 'check_suite_id' => 73, 'conclusion' => 'success', ...$run],
    ]);

    expect(app(CommitChecks::class)->otherWorkflows(Repository::query()->where('slug', 'acme/web')->firstOrFail(), 'yak/report', 'bbb', 71))->toBe('failed');
});

it('gives up on a slow GitHub before the job that asks reaches its time limit', function () {
    configureFakeGitHubApp();
    $seconds = [];
    Http::fake(function (Request $request, array $options) use (&$seconds) {
        $seconds[] = $options['timeout'];

        return str_contains($request->url(), 'access_tokens')
            ? Http::response(['token' => 'ghs_fake', 'expires_at' => now()->addHour()->toIso8601String()])
            : Http::response(str_contains($request->url(), '/branches/') ? ['commit' => ['sha' => 'bbb']] : ['workflow_runs' => []]);
    });

    app(CommitChecks::class)->otherWorkflows(Repository::query()->where('slug', 'acme/web')->firstOrFail(), 'yak/report', 'bbb', 71);

    expect($seconds)->toHaveCount(4)
        ->and(array_sum($seconds))->toBeLessThan((new ProcessWebhookJob(AppService::class, 'any'))->timeout);
});

/** @param list<array<string, mixed>> $checkRuns */
function commitOnGitHub(int $workflowRuns = 0, array $checkRuns = [], string $head = 'bbb', string $message = 'Add the report'): void
{
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/web/branches/*' => Http::response(['commit' => ['sha' => $head]]),
        'api.github.com/repos/acme/web/actions/runs*' => Http::response(['total_count' => $workflowRuns]),
        'api.github.com/repos/acme/web/commits/bbb/check-runs*' => Http::response(['check_runs' => $checkRuns]),
        'api.github.com/repos/acme/web/commits/bbb/status*' => Http::response(['total_count' => 0]),
        'api.github.com/repos/acme/web/commits/bbb' => Http::response(['sha' => 'bbb', 'commit' => ['message' => $message]]),
    ]);
}

it('asks a few minutes after every push whether any check started', function () {
    $this->row->recordPush($this->thread, 'bbb');

    Queue::assertPushed(CheckCommitChecksStartedJob::class, fn (CheckCommitChecksStartedJob $job): bool => $job->threadRepositoryId === $this->row->id && $job->commitSha === 'bbb' && $job->delay !== null);
});

it('stops waiting for checks when nothing checks the commit of a later turn', function () {
    $this->row->recordPush($this->thread, 'bbb');
    commitOnGitHub(checkRuns: [['name' => 'Yak review', 'status' => 'in_progress', 'app' => ['id' => 12345, 'slug' => 'yak']]]);

    app()->call([new CheckCommitChecksStartedJob($this->row->id, 'bbb'), 'handle']);

    expect($this->row->refresh())->ci_status->toBe('passing')->last_commit_sha->toBe('bbb');
});

it('keeps waiting for checks that can still answer', function (array $commit, array $row, ?TaskStatus $task) {
    $this->row->recordPush($this->thread, 'bbb');
    $this->row->forceFill($row)->save();
    $task === null || YakTask::factory()->create(['thread_id' => $this->thread->id, 'status' => $task]);
    commitOnGitHub(...$commit);

    app()->call([new CheckCommitChecksStartedJob($this->row->id, 'bbb'), 'handle']);

    expect($this->row->refresh()->ci_status)->toBe('running');
})->with([
    'a workflow runs' => [['workflowRuns' => 1], [], null],
    'another app checks the commit' => [['checkRuns' => [['name' => 'build', 'status' => 'queued']]], [], null],
    'a snapshot of unfinished work skips CI' => [['message' => "WIP: Yak sandbox snapshot [skip ci]\n\nCo-authored-by: Yak <yak@trailer.test>"], [], null],
    'the branch has another commit on GitHub' => [['head' => 'ccc'], [], null],
    'a newer push has its own look' => [[], ['last_pushed_sha' => 'ccc'], null],
    'conflicts hold the checks back' => [[], ['pull_request_mergeable_state' => 'dirty'], null],
    'the task waits itself' => [[], [], TaskStatus::AwaitingCi],
]);

it('leaves the commit to the CI timeout when GitHub does not answer or the repository uses Drone', function (string $ciSystem) {
    Repository::query()->where('slug', 'acme/web')->firstOrFail()->update(['ci_system' => $ciSystem]);
    $this->row->recordPush($this->thread, 'bbb');
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + ['api.github.com/*' => Http::response([], 500)]);

    app()->call([new CheckCommitChecksStartedJob($this->row->id, 'bbb'), 'handle']);

    expect($this->row->refresh()->ci_status)->toBe('running');
})->with(['github_actions', 'drone']);

it('keeps what arrives while GitHub answers', function (array $arrives, string $status) {
    $this->row->recordPush($this->thread, 'bbb');
    $gitHub = Mockery::mock(AppService::class);
    $gitHub->shouldReceive('findBranchHeadSha')->andReturn('bbb');
    $gitHub->shouldReceive('commitSkipsCi')->andReturn(false);
    $gitHub->shouldReceive('commitHasCiActivity')->once()->andReturnUsing(function () use ($arrives): bool {
        ThreadRepository::query()->findOrFail($this->row->id)->forceFill($arrives)->save();

        return false;
    });
    app()->instance(AppService::class, $gitHub);
    config(['yak.channels.github.installation_id' => 99999]);

    app()->call([new CheckCommitChecksStartedJob($this->row->id, 'bbb'), 'handle']);

    expect($this->row->refresh()->ci_status)->toBe($status);
})->with([
    'a failing result' => [['ci_status' => 'failing', 'last_commit_sha' => 'bbb'], 'failing'],
    'another push' => [['last_pushed_sha' => 'ccc'], 'running'],
]);
