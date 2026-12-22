<?php

use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskRunOutcome;
use App\Enums\TaskStatus;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishRetryTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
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
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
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

it('never commits loose files of a research thread', function () {
    [$task, , $web] = extraAheadOfOrigin();
    $task->update(['mode' => TaskMode::Research]);

    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($task->thread);

    expect(collect(app(SandboxManager::class)->calls)->where('operation', 'exec')->map(fn (array $call): string => implode(' ', $call['arguments']['command']))->filter(fn (string $command): bool => str_contains($command, 'ls-files')))->toBeEmpty();
});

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
    Queue::assertPushed(OpenRepositoryPullRequestJob::class, fn (OpenRepositoryPullRequestJob $job): bool => $job->threadRepositoryId === $web->id);
});

it('still opens the pull request of a primary with changes', function () {
    Queue::fake();
    [, $thread] = unchangedPrimaryWithPushedExtra(primaryFiles: 2);

    app(OpenPullRequest::class)->open($thread, User::factory()->create(), true);

    Queue::assertPushed(CreatePullRequestJob::class);
    Queue::assertNotPushed(OpenRepositoryPullRequestJob::class);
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

it('ends the opening when the pull request of the extra repo fails', function () {
    [, $thread, $web] = unchangedPrimaryWithPushedExtra();
    app(PullRequestOpening::class)->claim($thread);

    (new OpenRepositoryPullRequestJob($web->id))->failed(new RuntimeException('GitHub PR creation failed: nope'));

    expect(app(PullRequestOpening::class)->stateFor($thread))->state->toBe('failed')->error->toBe('GitHub said: nope');
});
