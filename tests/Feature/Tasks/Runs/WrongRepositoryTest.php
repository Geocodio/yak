<?php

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

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

beforeEach(fn () => Queue::fake());

/** @return array<string, mixed> */
function tasksG4WrongRepositoryEvent(?string $suggested): array
{
    $details = json_encode(['reason' => 'The billing code lives elsewhere.', 'suggested_repository' => $suggested]);

    return resultEvent("This issue belongs to a different repository.\n\n```wrong_repository\n{$details}\n```");
}

/** A working tree with changes and no commit, which fails any run that goes on to push. */
function tasksG4DirtySandbox(): FakeSandboxManager
{
    return new class extends FakeSandboxManager
    {
        public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
        {
            return Process::result(match (true) {
                str_contains($command, 'git status --porcelain') => ' M app/Example.php',
                str_contains($command, 'git rev-list --count') => '0',
                default => '',
            });
        }
    };
}

/** @return array<string, string> */
function tasksG4LinearTask(): array
{
    return ['repo' => 'acme/widgets', 'source' => 'linear', 'session_id' => 'old-session', 'branch_name' => 'yak/old-branch'];
}

test('a wrong repository verdict closes the thread and asks for a repository, the suggested one first', function () {
    $collaborators = fakeAfterTurnCollaborators(shell: tasksG4DirtySandbox());
    $collaborators['sandbox']->shouldReceive('destroy')->once();
    Exceptions::fake();
    Repository::factory()->create(['slug' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme/billing']);
    Repository::factory()->inactive()->create(['slug' => 'acme/inactive']);
    [$task, $run, $thread] = endedTurn(tasksG4WrongRepositoryEvent('acme/billing'), tasksG4LinearTask(), ['slug' => 'acme/widgets']);

    runFinisher($run);

    Exceptions::assertNotReported(BadMethodCallException::class);
    $task->refresh();
    $newThread = Thread::query()->findOrFail($task->thread_id);
    expect($newThread->id)->not->toBe($thread->id)
        ->and($newThread->hasRepository())->toBeFalse()
        ->and($newThread->continued_from_thread_id)->toBe($thread->id)
        ->and($thread->fresh()->isOpen())->toBeFalse()
        ->and($thread->fresh()->close_reason)->toBe('moved')
        ->and($task->status)->toBe(TaskStatus::AwaitingClarification)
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

test('a retry and an answered question start over too, and ignore an unknown suggestion', function (TaskRunKind $kind) {
    Repository::factory()->create(['slug' => 'acme/zeta']);
    Repository::factory()->create(['slug' => 'acme/api']);

    if ($kind === TaskRunKind::Retry) {
        Repository::factory()->create(['slug' => 'acme/widgets']);
        $task = YakTask::factory()->retrying()->create(tasksG4LinearTask());
        finishTaskTurn(FinishRetryTurnJob::class, $task, tasksG4DirtySandbox(), tasksG4WrongRepositoryEvent('acme/does-not-exist'), $kind);
    } else {
        fakeAfterTurnCollaborators(shell: tasksG4DirtySandbox());
        [$task, $run] = endedTurn(tasksG4WrongRepositoryEvent('acme/does-not-exist'), tasksG4LinearTask(), ['slug' => 'acme/widgets'], $kind);
        runFinisher($run);
    }

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->repo)->toBe('unknown')
        ->and($task->session_id)->toBeNull()
        ->and($task->branch_name)->toBeNull()
        ->and($task->error_log)->toBeNull()
        ->and($task->clarification_options)->toBe(['acme/api', 'acme/zeta'])
        ->and(RepoClarificationResolver::awaitingRepoChoice($task))->toBeTrue();
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Clarification);
    Queue::assertNotPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Error);
})->with(['retry' => TaskRunKind::Retry, 'clarification' => TaskRunKind::Clarification]);

test('work tied to a pull request or a GitHub issue stays in its repository', function (array $attributes) {
    Repository::factory()->create(['slug' => 'acme/widgets']);
    Repository::factory()->create(['slug' => 'acme/api']);
    $task = YakTask::factory()->retrying()->create(['repo' => 'acme/widgets', 'branch_name' => 'yak/old-branch', ...$attributes]);

    finishTaskTurn(FinishRetryTurnJob::class, $task, new FakeSandboxManager, tasksG4WrongRepositoryEvent('acme/api'), TaskRunKind::Retry);

    expect($task->refresh()->repo)->toBe('acme/widgets')
        ->and(RepoClarificationResolver::awaitingRepoChoice($task))->toBeFalse();
})->with([
    'a pull request' => [['source' => 'linear', 'pr_url' => 'https://github.com/acme/widgets/pull/3']],
    'a GitHub issue' => [fn (): array => [
        'source' => 'github',
        'external_id' => 'acme/widgets#12',
        'external_url' => 'https://github.com/acme/widgets/issues/12',
        'channel_card' => ChannelCard::gitHubIssue(12, 'CSV export stops', 'https://github.com/acme/widgets/issues/12'),
    ]],
]);

test('the retry prompt of a GitHub issue offers no other repository', function () {
    Repository::factory()->create(['slug' => 'acme/api']);
    $task = YakTask::factory()->retrying()->create([
        'repo' => 'acme/widgets', 'source' => 'github', 'external_id' => 'acme/widgets#12',
        'external_url' => 'https://github.com/acme/widgets/issues/12',
        'channel_card' => ChannelCard::gitHubIssue(12, 'CSV export stops', 'https://github.com/acme/widgets/issues/12'),
    ]);

    expect(YakPromptBuilder::retryPrompt($task, 'failure'))->not->toContain('acme/api');
});

test('a move that fails still settles the live activity and runs the queued message', function () {
    Exceptions::fake();
    fakeAfterTurnCollaborators(shell: tasksG4DirtySandbox());
    Repository::factory()->create(['slug' => 'acme/api']);
    $this->mock(ThreadFactory::class)->shouldReceive('moved')->andThrow(new RuntimeException('cannot move'));
    $this->mock(LiveActivities::class)->shouldReceive('turnSettled')->once();
    $this->mock(QueuedMessageRunner::class)->shouldReceive('afterTurn')->once();
    [, $run] = endedTurn(tasksG4WrongRepositoryEvent(null), tasksG4LinearTask(), ['slug' => 'acme/widgets']);

    runFinisher($run);

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'cannot move');
});

test('a turn whose task moved to another thread leaves the task alone', function () {
    fakeAfterTurnCollaborators();
    Repository::factory()->create(['slug' => 'acme/billing']);
    [$task, $run] = endedTurn(tasksG4WrongRepositoryEvent('acme/billing'), tasksG4LinearTask(), ['slug' => 'acme/widgets']);
    YakTask::query()->whereKey($task->id)->update(['thread_id' => Thread::factory()->create(['repo' => 'acme/widgets'])->id]);

    runFinisher($run);

    expect($task->refresh()->status)->toBe(TaskStatus::Running)
        ->and($task->repo)->toBe('acme/widgets');
});

test('an unresolved repository stops the task and asks which one to use', function () {
    Repository::factory()->create(['slug' => 'acme/billing']);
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
