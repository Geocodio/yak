<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskRunOutcome;
use App\Enums\TaskStatus;
use App\Enums\ThreadVisibility;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishRetryTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager as ThreadFakeSandboxManager;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\PullRequests\PullRequestOpening;
use App\Services\Threads\PullRequests\ThreadRepositoryPullRequests;
use App\Services\Threads\UnpushedCommits;
use Illuminate\Bus\Batch;
use Illuminate\Bus\PendingBatch;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\FakeSandboxManager;

beforeEach(function (): void {
    Repository::query()->where('slug', 'acme/web')->exists() || Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
});

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

function extraAheadOfOrigin(?FakeSandboxManager $shell = null): array
{
    config()->set('yak.channels.github.installation_id', 0);
    $shell ??= new FakeSandboxManager;
    $shell->setCommitCount(0);
    fakeAfterTurnCollaborators(shell: $shell);
    [$task, $run, $thread] = endedTurn(kind: TaskRunKind::Initial);
    $web = ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'sandbox_path' => '/home/yak/extras/web', 'branch' => 'yak/x-web']);
    $sandboxes = app(SandboxManager::class);
    $sandboxes->queueExecResult(Process::result());
    $sandboxes->queueExecResult(Process::result('1'));
    $sandboxes->queueExecResult(Process::result());
    $sandboxes->queueExecResult(Process::result('0123456789abcdef0123456789abcdef01234567'));

    return [$task, $run, $web];
}

it('publishes an extra repo when the primary has no new commits', function (string $job, TaskRunKind $kind) {
    Queue::fake();
    [, $run, $web] = extraAheadOfOrigin();
    $run->forceFill(['kind' => $kind])->save();

    runFinisher($run, $job);

    expect($web->refresh()->ci_status)->toBe('running');
})->with([
    'initial' => [FinishRunYakTurnJob::class, TaskRunKind::Initial],
    'follow-up' => [FinishFollowUpTurnJob::class, TaskRunKind::FollowUp],
    'retry' => [FinishRetryTurnJob::class, TaskRunKind::Retry],
]);

it('publishes an extra repo before the dirty primary fails the turn', function () {
    Queue::fake();
    $shell = new class extends FakeSandboxManager
    {
        public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
        {
            parent::run($containerName, $command, $timeout, $asRoot, $input, $output, $env);

            return str_contains($command, 'git status --porcelain') ? Process::result(' M a.php') : parent::run($containerName, $command);
        }
    };
    [, $run, $web] = extraAheadOfOrigin($shell);

    runFinisher($run, FinishRunYakTurnJob::class);

    expect($web->refresh()->ci_status)->toBe('running');
});

/** Answers git in the sandbox by command, because the steps around a publish ask for more than the publish does. */
function sandboxWithCommitsAhead(int $ahead): void
{
    app()->instance(SandboxManager::class, new class($ahead) extends ThreadFakeSandboxManager
    {
        public function __construct(private int $ahead) {}

        public function exec(Thread $thread, array $command, #[SensitiveParameter] ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
        {
            parent::exec($thread, $command, $stdin, $env, $timeout);

            return Process::result(match (true) {
                in_array('rev-list', $command, true) => (string) $this->ahead,
                in_array('rev-parse', $command, true) => '0123456789abcdef0123456789abcdef01234567',
                default => '',
            });
        }
    });
}

it('publishes an extra repo of a follow-up whose task an earlier turn already ended', function () {
    Queue::fake();
    [$task, $run, $web] = extraAheadOfOrigin();
    sandboxWithCommitsAhead(1);
    $run->forceFill(['kind' => TaskRunKind::FollowUp])->save();
    $task->update(['status' => TaskStatus::Success]);

    runFinisher($run, FinishFollowUpTurnJob::class);

    expect($web->refresh())->ci_status->toBe('running')->last_pushed_sha->toBe('0123456789abcdef0123456789abcdef01234567')
        ->and($run->refresh()->outcome)->toBe(TaskRunOutcome::Success);
});

it('leaves the loose files of a turn that failed or asked a question alone', function () {
    Queue::fake();
    [$task] = extraAheadOfOrigin();
    sandboxWithCommitsAhead(1);

    app(UnpushedCommits::class)->push($task->thread);

    $commands = collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->map(fn (array $call): string => implode(' ', $call['arguments']['command']));
    expect($commands->filter(fn (string $command): bool => str_contains($command, ' push ')))->toHaveCount(1)
        ->and($commands->filter(fn (string $command): bool => str_contains($command, 'ls-files') || str_contains($command, ' commit ')))->toBeEmpty();
});

it('never commits the loose files of a research thread', function (?string $error, bool $isPrivate) {
    Queue::fake();
    [$task] = extraAheadOfOrigin();
    sandboxWithCommitsAhead(1);
    $task->update(['mode' => TaskMode::Research]);
    $task->thread->forceFill(['unpushed_commits_error' => $error, ...($isPrivate ? ['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id] : [])])->save();

    app(UnpushedCommits::class)->push($task->thread);

    $commands = collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->map(fn (array $call): string => implode(' ', $call['arguments']['command']));
    expect($commands->filter(fn (string $command): bool => str_contains($command, 'rev-list')))->not->toBeEmpty()
        ->and($commands->filter(fn (string $command): bool => str_contains($command, 'ls-files')))->toBeEmpty();
})->with([
    'after a failed push' => ['Could not push acme/web: nope', false],
    'held for its owner' => [null, true],
]);

/** @return array{0: YakTask, 1: Thread, 2: ThreadRepository} */
function unchangedPrimaryWithPushedExtra(int $primaryFiles = 0): array
{
    [$task, , $web] = extraAheadOfOrigin();
    $thread = $task->thread;
    ThreadRepository::factory()->for($thread)->create(['repo' => $thread->repo, 'role' => RepositoryRole::Primary, 'branch' => 'yak/test-1']);
    ThreadDiff::factory()->for($thread)->create(['files_count' => $primaryFiles]);
    $web->forceFill(['last_pushed_sha' => '0123456789abcdef0123456789abcdef01234567'])->save();

    return [$task, $thread->refresh(), $web];
}

it('opens the pull request of the extra repo when the primary has no changes', function () {
    Queue::fake();
    [, $thread, $web] = unchangedPrimaryWithPushedExtra();

    expect(app(OpenPullRequest::class)->open($thread, User::factory()->create(), true))->toBe('opening')
        ->and(app(PullRequestOpening::class)->flag($thread->id))->toBe('opening');

    Queue::assertNotPushed(CreatePullRequestJob::class);
    Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->map->threadRepositoryId->all() === [$web->id]);
});

it('still opens the pull request of a primary with changes', function () {
    Queue::fake();
    [, $thread] = unchangedPrimaryWithPushedExtra(primaryFiles: 2);

    app(OpenPullRequest::class)->open($thread, User::factory()->create(), true);

    Queue::assertPushed(CreatePullRequestJob::class);
    Bus::assertNothingBatched();
});

it('says so when neither the primary nor an extra repo has something to publish', function () {
    Queue::fake();
    [, $thread, $web] = unchangedPrimaryWithPushedExtra();
    sandboxWithCommitsAhead(0);
    $web->forceFill(['last_pushed_sha' => null])->save();

    expect(fn () => app(OpenPullRequest::class)->open($thread, User::factory()->create(), true))
        ->toThrow(ThreadActionRefused::class, 'This thread has no changes to publish yet.')
        ->and(app(PullRequestOpening::class)->flag($thread->id))->toBeNull();
    Queue::assertNotPushed(CreatePullRequestJob::class);
});

it('opens the pull request of an extra repo on a thread without a branch', function () {
    Queue::fake();
    [$task, $thread, $web] = unchangedPrimaryWithPushedExtra();
    $task->update(['branch_name' => null]);
    $thread->repositories()->where('role', RepositoryRole::Primary)->update(['branch' => null]);
    $thread->update(['branch' => null]);

    expect(app(OpenPullRequest::class)->open($thread->refresh(), User::factory()->create(), true))->toBe('opening');
    Bus::assertBatched(fn (PendingBatch $batch): bool => $batch->jobs->map->threadRepositoryId->all() === [$web->id]);
});

it('keeps the failure of one extra repo on the thread after the others are done', function () {
    [, $thread] = unchangedPrimaryWithPushedExtra();
    app(PullRequestOpening::class)->claim($thread);
    app(ThreadRepositoryPullRequests::class)->openRequested($thread);

    Bus::assertBatched(function (PendingBatch $batch): bool {
        $batch->catchCallbacks()[0](Mockery::mock(Batch::class), new RuntimeException('GitHub PR creation failed: nope'));
        $batch->finallyCallbacks()[0]();

        return $batch->allowsFailures();
    });
    expect(app(PullRequestOpening::class)->stateFor($thread))->state->toBe('failed')->error->toBe('GitHub said: nope');
});

it('ends the opening once every extra repo has its pull request', function () {
    [, $thread, $web] = unchangedPrimaryWithPushedExtra();
    $github = Mockery::mock(GitHubAppService::class)->shouldIgnoreMissing();
    $github->shouldReceive('findOpenPullRequestForBranch')->andReturn(['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9', 'title' => 'Change']);
    app()->instance(GitHubAppService::class, $github);
    Queue::fake()->except(OpenRepositoryPullRequestJob::class);
    Bus::swap(Bus::getFacadeRoot()->dispatcher);
    app(PullRequestOpening::class)->claim($thread);

    app(ThreadRepositoryPullRequests::class)->openRequested($thread);

    expect($web->refresh()->pull_request_number)->toBe(9)->and(app(PullRequestOpening::class)->flag($thread->id))->toBeNull();
});

it('leaves loose files alone when it retries a failed push', function () {
    Queue::fake();
    [$task] = extraAheadOfOrigin();
    sandboxWithCommitsAhead(1);
    $task->thread->forceFill(['unpushed_commits_error' => 'Could not push acme/web: nope', 'unpushed_commits_at' => now()])->save();

    app(UnpushedCommits::class)->push($task->thread);

    $commands = collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->map(fn (array $call): string => implode(' ', $call['arguments']['command']));
    expect($commands->filter(fn (string $command): bool => str_contains($command, ' push ')))->toHaveCount(1)
        ->and($commands->filter(fn (string $command): bool => str_contains($command, 'ls-files')))->toBeEmpty()
        ->and($task->thread->refresh()->unpushed_commits_error)->toBeNull();
});

it('tries a missing pull request again after the next turn, once the pushed commit passed CI', function (?string $status, int $jobs) {
    Queue::fake();
    [$task, , $web] = extraAheadOfOrigin();
    sandboxWithCommitsAhead(1);
    $web->forceFill(['last_pushed_sha' => '0123456789abcdef0123456789abcdef01234567', 'ci_status' => $status])->save();

    app(UnpushedCommits::class)->push($task->thread);

    Queue::assertPushed(OpenRepositoryPullRequestJob::class, $jobs);
})->with([
    'green' => ['passing', 1],
    'red' => ['failing', 0],
    'running' => ['running', 0],
]);

it('gives the opening back when the jobs of the extra repos cannot be queued', function () {
    Queue::fake();
    [, $thread] = unchangedPrimaryWithPushedExtra();
    Bus::shouldReceive('batch')->andThrow(new RuntimeException('Redis is away'));

    expect(fn () => app(OpenPullRequest::class)->open($thread, User::factory()->create(), true))->toThrow(HttpException::class)
        ->and(app(PullRequestOpening::class)->flag($thread->id))->toBeNull();
});

it('leaves a commit that a co-owner was asked about to their answer', function (CoOwnerRequestStatus $status) {
    Queue::fake();
    [$task, , $web] = extraAheadOfOrigin();
    sandboxWithCommitsAhead(1);
    $sha = '0123456789abcdef0123456789abcdef01234567';
    $web->forceFill(['last_pushed_sha' => $sha, 'ci_status' => 'passing'])->save();
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'thread_repository_id' => $web->id, 'judged_commit_sha' => $sha, 'status' => $status]);

    app(UnpushedCommits::class)->push($task->thread);

    Queue::assertNotPushed(OpenRepositoryPullRequestJob::class);
})->with([CoOwnerRequestStatus::Pending, CoOwnerRequestStatus::ChangesRequested, CoOwnerRequestStatus::Rejected]);

it('leaves the pull requests to the click that opens them', function () {
    Queue::fake();
    [$task, , $web] = extraAheadOfOrigin();
    sandboxWithCommitsAhead(1);
    $web->forceFill(['last_pushed_sha' => '0123456789abcdef0123456789abcdef01234567', 'ci_status' => 'passing'])->save();
    app(PullRequestOpening::class)->claim($task->thread);

    app(UnpushedCommits::class)->push($task->thread);

    Queue::assertNotPushed(OpenRepositoryPullRequestJob::class);
});

it('queues each pull request of a click once when CI already passed', function () {
    Queue::fake();
    [, $thread, $web] = unchangedPrimaryWithPushedExtra();
    sandboxWithCommitsAhead(1);
    $web->forceFill(['last_pushed_sha' => '0123456789abcdef0123456789abcdef01234567', 'ci_status' => 'passing'])->save();

    app(OpenPullRequest::class)->open($thread, User::factory()->create(), true);

    Bus::assertBatchCount(1);
    Queue::assertNotPushed(OpenRepositoryPullRequestJob::class);
});

it('opens a released extra repo that passed CI while the pull request of the primary opens', function () {
    Queue::fake();
    [$task, , $web] = extraAheadOfOrigin();
    sandboxWithCommitsAhead(1);
    $web->forceFill(['last_pushed_sha' => '0123456789abcdef0123456789abcdef01234567', 'ci_status' => 'passing'])->save();
    app(PullRequestOpening::class)->claim($task->thread);

    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($task->thread);

    Queue::assertPushed(OpenRepositoryPullRequestJob::class, 1);
});
