<?php

use App\DataTransferObjects\AgentRunResult;
use App\Enums\NotificationType;
use App\Enums\StopKind;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Jobs\AfterTurn\FinishRetryTurnJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendNotificationJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Push\LiveActivities\LiveActivities;
use App\Services\RepoClarificationResolver;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadFactory;
use App\Support\ChannelCard;
use App\YakPromptBuilder;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Mockery\Exception\BadMethodCallException;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../Support/FinishTurnHelpers.php';

function wrongRepositoryEvent(?string $suggested): array
{
    $details = json_encode(['reason' => 'The billing code lives elsewhere.', 'suggested_repository' => $suggested]);

    return resultEvent("This issue belongs to a different repository.\n\n```wrong_repository\n{$details}\n```");
}

function wrongRepositoryResult(?string $suggested): AgentRunResult
{
    return new AgentRunResult(
        sessionId: 'sess_wrong_repo',
        resultSummary: 'This issue belongs to a different repository.',
        costUsd: 0.12,
        numTurns: 3,
        durationMs: 4000,
        isError: false,
        rawOutput: '{}',
        wrongRepository: true,
        wrongRepositoryReason: 'The billing code lives elsewhere.',
        suggestedRepository: $suggested,
    );
}

/**
 * A sandbox whose working tree is dirty and has no commits, the state that
 * used to fail the run with "Agent finished with uncommitted changes".
 */
function dirtySandbox(): FakeSandboxManager
{
    return new class extends FakeSandboxManager
    {
        public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
        {
            parent::run($containerName, $command, $timeout, $asRoot, $input, $output);

            if (str_contains($command, 'git status --porcelain')) {
                return Process::result(' M app/Example.php');
            }

            if (str_contains($command, 'git rev-list --count')) {
                return Process::result('0');
            }

            return Process::result('');
        }
    };
}

test('a wrong repository verdict asks for a repo instead of failing on a dirty tree', function () {
    Queue::fake();

    $collaborators = fakeAfterTurnCollaborators(shell: dirtySandbox());
    $collaborators['sandbox']->shouldReceive('destroy')->once();
    Exceptions::fake();

    Repository::factory()->create(['slug' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme/billing']);
    Repository::factory()->create(['slug' => 'acme/inactive', 'is_active' => false]);

    [$task, $run, $thread] = endedTurn(
        wrongRepositoryEvent('acme/billing'),
        ['repo' => 'acme/widgets', 'source' => 'linear', 'session_id' => 'old-session', 'branch_name' => 'yak/old-branch'],
        ['slug' => 'acme/widgets'],
    );

    runFinisher($run);
    Exceptions::assertNotReported(BadMethodCallException::class);

    $task->refresh();
    $newThread = Thread::query()->findOrFail($task->thread_id);

    expect($newThread->id)->not->toBe($thread->id)
        ->and($newThread->hasRepository())->toBeFalse()
        ->and($newThread->continued_from_thread_id)->toBe($thread->id)
        ->and($thread->fresh()->isOpen())->toBeFalse()
        ->and($thread->fresh()->close_reason)->toBe('moved');

    expect($task->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->repo)->toBe('unknown')
        ->and($task->session_id)->toBeNull()
        ->and($task->branch_name)->toBeNull()
        ->and($task->error_log)->toBeNull()
        ->and($task->clarification_options)->toBe(['acme/billing', 'acme/api'])
        ->and($task->clarification_expires_at)->toBeNull()
        ->and(RepoClarificationResolver::awaitingRepoChoice($task))->toBeTrue();

    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Clarification
        && str_contains($job->message, 'I looked in acme/widgets')
        && str_contains($job->message, 'The billing code lives elsewhere.')
        && str_contains($job->message, "1. acme/billing\n2. acme/api"));
    Queue::assertNotPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Error);
});

test('an unknown suggested repository is ignored and the others stay alphabetical', function () {
    Queue::fake();

    fakeAfterTurnCollaborators();

    Repository::factory()->create(['slug' => 'acme/zeta']);
    Repository::factory()->create(['slug' => 'acme/api']);

    [$task, $run] = endedTurn(wrongRepositoryEvent('acme/does-not-exist'), ['repo' => 'acme/widgets', 'source' => 'linear'], ['slug' => 'acme/widgets']);

    runFinisher($run);

    expect($task->refresh()->clarification_options)->toBe(['acme/api', 'acme/zeta']);
});

test('a retry that reports the wrong repository asks for a repo and starts over', function () {
    Queue::fake();

    Repository::factory()->create(['slug' => 'acme/widgets', 'path' => '/home/yak/repos/widgets']);
    Repository::factory()->create(['slug' => 'acme/billing']);
    $task = YakTask::factory()->retrying()->create([
        'repo' => 'acme/widgets',
        'source' => 'linear',
        'session_id' => 'old-session',
        'branch_name' => 'yak/old-branch',
    ]);

    finishTaskTurn(FinishRetryTurnJob::class, $task, dirtySandbox(), wrongRepositoryEvent('acme/billing'), TaskRunKind::Retry);

    $task->refresh();

    expect($task->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->repo)->toBe('unknown')
        ->and($task->session_id)->toBeNull()
        ->and($task->branch_name)->toBeNull()
        ->and($task->error_log)->toBeNull()
        ->and($task->clarification_options)->toBe(['acme/billing'])
        ->and(RepoClarificationResolver::awaitingRepoChoice($task))->toBeTrue();

    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Clarification);
    Queue::assertNotPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Error);
});

test('a clarification turn that reports the wrong repository asks for a repo and starts over', function () {
    Queue::fake();

    fakeAfterTurnCollaborators(shell: dirtySandbox());

    Repository::factory()->create(['slug' => 'acme/api']);

    [$task, $run] = endedTurn(
        wrongRepositoryEvent(null),
        ['repo' => 'acme/widgets', 'source' => 'linear', 'session_id' => 'old-session', 'branch_name' => 'yak/old-branch'],
        ['slug' => 'acme/widgets'],
        TaskRunKind::Clarification,
    );

    runFinisher($run);

    $task->refresh();

    expect($task->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->repo)->toBe('unknown')
        ->and($task->session_id)->toBeNull()
        ->and($task->clarification_options)->toBe(['acme/api'])
        ->and(RepoClarificationResolver::awaitingRepoChoice($task))->toBeTrue();

    Queue::assertNotPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Error);
});

test('a task that already has a pull request ignores the wrong repository verdict', function () {
    Queue::fake();

    Repository::factory()->create(['slug' => 'acme/widgets', 'path' => '/home/yak/repos/widgets']);
    Repository::factory()->create(['slug' => 'acme/api']);
    $task = YakTask::factory()->retrying()->create([
        'repo' => 'acme/widgets',
        'source' => 'linear',
        'branch_name' => 'yak/old-branch',
        'pr_url' => 'https://github.com/acme/widgets/pull/3',
    ]);

    finishTaskTurn(FinishRetryTurnJob::class, $task, new FakeSandboxManager, wrongRepositoryEvent('acme/api'), TaskRunKind::Retry);

    expect($task->refresh()->repo)->toBe('acme/widgets')
        ->and(RepoClarificationResolver::awaitingRepoChoice($task))->toBeFalse();
});

test('work from a GitHub issue stays in the repository of the issue', function () {
    Queue::fake();

    Repository::factory()->create(['slug' => 'acme/widgets', 'path' => '/home/yak/repos/widgets']);
    Repository::factory()->create(['slug' => 'acme/api']);
    $task = YakTask::factory()->retrying()->create([
        'repo' => 'acme/widgets',
        'source' => 'github',
        'external_id' => 'acme/widgets#12',
        'external_url' => 'https://github.com/acme/widgets/issues/12',
        'channel_card' => ChannelCard::gitHubIssue(12, 'CSV export stops', 'https://github.com/acme/widgets/issues/12'),
        'branch_name' => 'yak/old-branch',
    ]);

    expect(YakPromptBuilder::retryPrompt($task, 'failure'))->not->toContain('acme/api');

    finishTaskTurn(FinishRetryTurnJob::class, $task, new FakeSandboxManager, wrongRepositoryEvent('acme/api'), TaskRunKind::Retry);

    expect($task->refresh()->repo)->toBe('acme/widgets')
        ->and(RepoClarificationResolver::awaitingRepoChoice($task))->toBeFalse();
});

test('a failing move still settles the live activity and runs the queued message step', function () {
    Queue::fake();
    Exceptions::fake();
    fakeAfterTurnCollaborators(shell: dirtySandbox());
    Repository::factory()->create(['slug' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme/billing']);
    $this->mock(ThreadFactory::class)->shouldReceive('moved')->andThrow(new RuntimeException('cannot move'));
    $this->mock(LiveActivities::class)->shouldReceive('turnSettled')->once();
    $this->mock(QueuedMessageRunner::class)->shouldReceive('afterTurn')->once();

    [, $run] = endedTurn(wrongRepositoryEvent('acme/billing'), ['repo' => 'acme/widgets', 'source' => 'linear'], ['slug' => 'acme/widgets']);

    runFinisher($run);

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'cannot move');
});

test('a turn whose task moved to another thread leaves the task alone', function () {
    Queue::fake();
    fakeAfterTurnCollaborators();
    Repository::factory()->create(['slug' => 'acme/billing']);

    [$task, $run] = endedTurn(wrongRepositoryEvent('acme/billing'), ['repo' => 'acme/widgets', 'source' => 'linear'], ['slug' => 'acme/widgets']);
    $other = Thread::factory()->create(['repo' => 'acme/widgets']);
    YakTask::query()->whereKey($task->id)->update(['thread_id' => $other->id]);

    runFinisher($run);

    expect($task->refresh()->status)->toBe(TaskStatus::Running)
        ->and($task->repo)->toBe('acme/widgets');
});

test('an unresolved repository stops the task and asks which repository to use', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/billing', 'is_active' => true]);
    $task = YakTask::factory()->pending()->create(['repo' => 'unknown', 'source' => 'slack']);

    (new RunYakJob($task))->handle();

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->stop_kind)->toBe(StopKind::NeedsYou)
        ->and($task->error_log)->toContain('Could not determine which repo');

    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Error
        && $job->personalize === false
        && $job->stop?->kind === StopKind::NeedsYou
        && str_contains($job->stop->ask, 'acme/billing'));
});
