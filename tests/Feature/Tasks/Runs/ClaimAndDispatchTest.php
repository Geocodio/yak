<?php

use App\DataTransferObjects\AgentRunResult;
use App\Enums\TaskStatus;
use App\Jobs\Middleware\ClaimsTaskAtomically;
use App\Jobs\Middleware\EnsureDailyBudget;
use App\Jobs\Middleware\EnsureRepoReady;
use App\Jobs\Middleware\LimitsConcurrentSetups;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Jobs\Middleware\PreventBranchOverlap;
use App\Jobs\ResearchFollowUpJob;
use App\Jobs\ResearchYakJob;
use App\Jobs\RetryYakJob;
use App\Jobs\Reviews\PickReviewCasesJob;
use App\Jobs\Reviews\RecordReviewVideoJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Jobs\RunYakReviewJob;
use App\Jobs\SetupYakJob;
use App\Models\DailyCost;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeAgentRunner;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

test('a second copy of a job loses the claim and stops before the repository and budget checks', function (string $jobClass) {
    config()->set('yak.daily_budget_usd', 10.0);
    DailyCost::factory()->create(['date' => now()->toDateString(), 'total_usd' => 999.0]);
    Repository::factory()->create(['slug' => 'claimed', 'sandbox_snapshot' => null, 'pr_review_enabled' => true]);
    $task = YakTask::factory()->pending()->create(['repo' => 'claimed', 'attempts' => 0]);
    $winner = new $jobClass($task);
    $loser = new $jobClass($task->fresh());

    expect($winner->claimTask())->toBeTrue();

    $isHandled = false;
    $next = function () use (&$isHandled): void {
        $isHandled = true;
    };
    foreach (array_reverse($loser->middleware()) as $middleware) {
        $next = fn (object $job) => $middleware->handle($job, $next);
    }
    $next($loser);

    $task->refresh();
    expect($isHandled)->toBeFalse()
        ->and($loser->taskClaimLost)->toBeTrue()
        ->and($task->status)->toBe(TaskStatus::Running)
        ->and($task->attempts)->toBe(1)
        ->and($task->error_log)->toBeNull()
        ->and($task->completed_at)->toBeNull();
})->with([RunYakJob::class, ResearchYakJob::class, RunYakReviewJob::class, SetupYakJob::class]);

test('a late duplicate writes no second turn', function () {
    Queue::fake();
    $context = pendingRunYak();

    (new RunYakJob($context['task']))->handle();
    $loser = new RunYakJob($context['task']->fresh());
    $loser->handle();

    expect(TaskRun::query()->count())->toBe(1)
        ->and($loser->taskClaimLost)->toBeTrue();
});

test('the agent jobs use their queue and run their guards in order', function () {
    $task = YakTask::factory()->make();
    $classes = fn (object $job): array => array_map(fn (object $middleware): string => $middleware::class, $job->middleware());

    expect(new RunYakJob($task))->queue->toBe('yak-claude')
        ->and(new ResearchYakJob($task))->queue->toBe('yak-claude')
        ->and(new RetryYakJob($task))->queue->toBe('yak-claude')
        ->and(new SetupYakJob($task))->queue->toBe('yak-one-shots')
        ->and($classes(new RunYakJob($task)))->toContain(EnsureRepoReady::class)
        ->and($classes(new ResearchYakJob($task)))->toBe([PausesDuringDrain::class, ClaimsTaskAtomically::class, EnsureRepoReady::class, EnsureDailyBudget::class])
        ->and($classes(new RetryYakJob($task)))->toBe([PreventBranchOverlap::class, PausesDuringDrain::class, EnsureRepoReady::class, EnsureDailyBudget::class])
        ->and($classes(new SetupYakJob($task)))->toBe([PausesDuringDrain::class, LimitsConcurrentSetups::class, ClaimsTaskAtomically::class]);
});

test('the dispatcher queues only claiming jobs and records when and as what', function () {
    config(['queue.default' => 'database']);
    Repository::factory()->create(['slug' => 'dispatched']);
    $task = YakTask::factory()->pending()->create(['repo' => 'dispatched']);

    expect(AgentJobDispatcher::claimableJobClasses())->toBe([
        RunYakJob::class, ResearchYakJob::class, ResearchFollowUpJob::class, RunYakReviewJob::class,
        PickReviewCasesJob::class, RecordReviewVideoJob::class, SetupYakJob::class,
    ])
        ->and(fn () => app(AgentJobDispatcher::class)->dispatch($task, RetryYakJob::class))->toThrow(InvalidArgumentException::class)
        ->and($task->fresh()->dispatched_at)->toBeNull();

    app(AgentJobDispatcher::class)->dispatch($task, RunYakJob::class);

    expect($task->fresh()->dispatched_at?->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($task->fresh()->queue_job_uuid)->not->toBeNull()
        ->and(DB::table('jobs')->where('payload', 'like', '%"uuid":"' . $task->fresh()->queue_job_uuid . '"%')->exists())->toBeTrue();
});

/** Calls the job's own error handler, as a failing run does. */
function tasksG4HandleError(string $jobClass, YakTask $task, string $message): void
{
    $job = new $jobClass($task);
    $method = new ReflectionMethod($job, 'handleError');
    $arguments = $jobClass === SetupYakJob::class
        ? [Repository::where('slug', $task->repo)->first() ?? Repository::factory()->create(['slug' => $task->repo]), $message]
        : [$message];

    $method->invoke($job, ...$arguments);
}

test('an error handler fails a running task and leaves a finished one as it is', function (string $jobClass) {
    Queue::fake();
    $running = YakTask::factory()->running()->create(['error_log' => null]);
    tasksG4HandleError($jobClass, $running, 'Rate limited by API');

    expect($running->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($running->fresh()->error_log)->toBe('Rate limited by API')
        ->and($running->fresh()->completed_at)->not->toBeNull();

    foreach ([TaskStatus::Failed, TaskStatus::Cancelled] as $status) {
        $finished = YakTask::factory()->create(['status' => $status, 'error_log' => 'Interrupted by a deploy']);
        tasksG4HandleError($jobClass, $finished, 'stream ended abnormally');

        expect($finished->fresh()->status)->toBe($status)
            ->and($finished->fresh()->error_log)->toBe('Interrupted by a deploy');
    }
})->with([RunYakJob::class, ResearchYakJob::class, RunYakReviewJob::class, SetupYakJob::class, RetryYakJob::class, RunFollowUpJob::class]);

test('a job that starts late does not touch a finished task', function (string $jobClass, array $repository) {
    Queue::fake();
    if ($repository !== []) {
        Repository::factory()->create($repository);
    }
    $task = YakTask::factory()->failed()->create(['repo' => 'late', 'error_log' => 'Interrupted by a deploy']);

    $job = new $jobClass($task);
    $jobClass === RunYakReviewJob::class ? $job->handle(new FakeAgentRunner) : $job->handle();

    expect($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->fresh()->error_log)->toBe('Interrupted by a deploy');
})->with([
    'the repository is gone' => [RunYakJob::class, []],
    'review was switched off' => [RunYakReviewJob::class, ['slug' => 'late', 'pr_review_enabled' => false]],
    'a follow-up copy' => [RunFollowUpJob::class, ['slug' => 'late']],
]);

test('a failure without result text reports what the CLI printed', function () {
    $result = new AgentRunResult(sessionId: '', resultSummary: '', costUsd: 0.0, numTurns: 0, durationMs: 0, isError: true, rawOutput: '{}', errorSubtype: 'error_during_execution', stderr: "No conversation found with session ID: 98894ba5\n");

    expect($result->failureMessage())->toBe('Agent error during execution after 0 turns (cost $0.00) — No conversation found with session ID: 98894ba5');
});
