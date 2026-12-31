<?php

use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\TaskStop;
use App\Enums\NotificationType;
use App\Enums\StopKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\ResearchYakJob;
use App\Jobs\RetryYakJob;
use App\Jobs\RunYakReviewJob;
use App\Jobs\SendNotificationJob;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Tests\Support\FakeAgentRunner;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    Queue::fake();
    fakeAfterTurnCollaborators();
    $this->app->instance(IncusSandboxManager::class, new FakeSandboxManager);
    Process::fake();
    Repository::factory()->create(['slug' => 'fail-repo']);
});

/** @return array<int, SendNotificationJob> */
function errorNotices(): array
{
    return Queue::pushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Error)->values()->all();
}

function runFailingReview(AgentRunResult $result): YakTask
{
    $fake = (new FakeAgentRunner)->queueResult($result);
    app()->instance(AgentRunner::class, $fake);
    Repository::factory()->create(['slug' => 'review-repo', 'pr_review_enabled' => true]);
    $task = YakTask::factory()->pending()->create([
        'repo' => 'review-repo',
        'source' => 'github',
        'mode' => TaskMode::Review,
        'pr_url' => 'https://github.com/acme/review-repo/pull/5',
        'context' => json_encode(['pr_number' => 5, 'head_sha' => 'abc', 'base_sha' => 'def', 'review_scope' => 'full', 'author' => 'jane', 'title' => 'Fix widgets', 'body' => '']),
    ]);

    (new RunYakReviewJob($task))->handle($fake);

    return $task->refresh();
}

it('tells the source when the finisher of a turn fails the task', function () {
    [$task, $run] = endedTurn(false, ['source' => 'linear']);

    runFinisher($run);

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->stop_kind)->toBe(StopKind::YakStopped)
        ->and($task->error_log)->toContain('without sending a result')
        ->and(errorNotices())->toHaveCount(1)
        ->and(errorNotices()[0]->personalize)->toBeFalse()
        ->and(errorNotices()[0]->stop->kind)->toBe(StopKind::YakStopped)
        ->and(errorNotices()[0]->stop->detail)->toContain('without sending a result');
});

it('logs a failed turn as one error that names its reason', function () {
    [, $run] = endedTurn(false, ['source' => 'linear']);
    $handler = new TestHandler(Level::Error);
    Log::channel('yak')->getLogger()->pushHandler($handler);

    runFinisher($run);

    expect($handler->getRecords())->toHaveCount(1)
        ->and($handler->getRecords()[0]->message)->toStartWith('Task failed: ')->toContain('without sending a result');
});

it('tells the source when an exception fails the turn', function () {
    fakeAfterTurnCollaborators()['shell']->failCommand('git push', 'remote rejected');
    [, $run] = endedTurn(taskAttributes: ['source' => 'linear']);

    runFinisher($run);

    expect(errorNotices())->toHaveCount(1)
        ->and(errorNotices()[0]->personalize)->toBeFalse()
        ->and(errorNotices()[0]->stop->detail)->toContain('remote rejected');
});

it('tells the source once when the queue gives up on the finisher', function () {
    [, $run] = endedTurn(taskAttributes: ['source' => 'slack']);

    (new FinishRunYakTurnJob($run->id))->failed(new RuntimeException('timed out'));

    expect(errorNotices())->toHaveCount(1);
});

it('has nobody to tell about a failed system task', function () {
    [$task, $run] = endedTurn(false, ['source' => 'system']);

    runFinisher($run);

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and(errorNotices())->toBe([]);
});

it('does not tell the source again about a task that already ended', function () {
    [$task, $run] = endedTurn(taskAttributes: ['source' => 'linear', 'status' => TaskStatus::Cancelled]);

    runFinisher($run);

    expect($task->refresh()->status)->toBe(TaskStatus::Cancelled);
    Queue::assertNotPushed(SendNotificationJob::class);
});

it('tells the source when a retry or research run fails', function (string $jobClass) {
    $fake = (new FakeAgentRunner)->queueResult(AgentRunResult::failure('Agent blew up', '{}'));
    $this->app->instance(AgentRunner::class, $fake);
    $factory = YakTask::factory();
    $task = $jobClass === RetryYakJob::class
        ? $factory->retrying()->create(['repo' => 'fail-repo', 'source' => 'linear', 'branch_name' => 'yak/x'])
        : $factory->pending()->create(['repo' => 'fail-repo', 'source' => 'linear', 'mode' => 'research']);

    ($jobClass === RetryYakJob::class ? new RetryYakJob($task, 'ci output') : new ResearchYakJob($task))->handle($fake);

    expect($task->stop_kind)->toBe(StopKind::YakStopped)
        ->and(errorNotices())->toHaveCount(1)
        ->and(errorNotices()[0]->personalize)->toBeFalse()
        ->and(errorNotices()[0]->stop->kind)->toBe(StopKind::YakStopped)
        ->and(errorNotices()[0]->stop->summary)->toContain('problem on its side');
})->with([RetryYakJob::class, ResearchYakJob::class]);

it('tells the source once when a review fails', function () {
    $task = runFailingReview(AgentRunResult::failure('Agent blew up', '{}'));

    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toBe('Agent blew up')
        ->and(errorNotices())->toHaveCount(1);
});

it('gives the reset time when a review stops at the Claude usage limit', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00:00', 'UTC'));
    $stop = TaskStop::claudeAccountUnavailable(false, 'The Claude account has reached its usage limit', CarbonImmutable::parse('2026-12-16 12:30:00', 'UTC'));

    $task = runFailingReview(AgentRunResult::classifiedFailure($stop, 'usage_limit'));

    expect(errorNotices())->toHaveCount(1)
        ->and(errorNotices()[0]->stop->summary)->toBe("Yak's Claude account hit its usage limit, so Yak stopped before finishing. The limit resets at 12:30 UTC.")
        ->and(TaskLog::where('yak_task_id', $task->id)->where('message', 'Yak could not finish its check')->value('level'))->toBe('info');
});

it('asks which repository was meant when research has none', function () {
    $fake = new FakeAgentRunner;
    $this->app->instance(AgentRunner::class, $fake);
    $task = YakTask::factory()->pending()->create(['repo' => 'unknown', 'source' => 'linear', 'mode' => 'research']);

    (new ResearchYakJob($task))->handle($fake);

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toContain('Could not determine which repo')
        ->and($task->completed_at)->not->toBeNull()
        ->and($task->stop_kind)->toBe(StopKind::NeedsYou)
        ->and(errorNotices())->toHaveCount(1)
        ->and(errorNotices()[0]->personalize)->toBeFalse()
        ->and(errorNotices()[0]->stop->kind)->toBe(StopKind::NeedsYou)
        ->and(errorNotices()[0]->stop->ask)->toContain('fail-repo');
});
