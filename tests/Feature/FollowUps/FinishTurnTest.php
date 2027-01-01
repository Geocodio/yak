<?php

use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\FlushSteeringMessagesJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\SendNotificationJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\ReviewReplyPoster;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    Queue::fake([ProcessCIResultJob::class, SendNotificationJob::class, FlushSteeringMessagesJob::class]);
    Repository::factory()->create(['slug' => 'fu-repo', 'path' => '/home/yak/repos/fu-repo']);
});

function followupsPendingTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create([
        'status' => TaskStatus::Pending,
        'repo' => 'fu-repo',
        'session_id' => 'sess_parent',
        'branch_name' => 'yak/CSV-1',
        'pr_url' => 'https://github.com/acme/fu-repo/pull/9',
        'pr_number' => 9,
        'description' => "Review:\n\n- [c:42] app/Foo.php:7 — why a queue here?",
        ...$attributes,
    ]);
}

it('force pushes the branch, stores the summary, replies and waits for CI', function () {
    $poster = $this->mock(ReviewReplyPoster::class);
    $poster->shouldReceive('post')->once()->withArgs(fn (YakTask $task, string $repo, int $number): bool => $number === 9 && $task->review_replies === [42 => 'Fixed.'])->andReturn(1);
    $task = followupsPendingTask();
    $shell = new FakeSandboxManager;

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, $shell, "## What changed in this run\n\n- Added backoff\n\n## Replies\n\n- [c:42] Fixed.\n\n## PR description\n\n## Summary\n\nRewritten.");

    expect($task->fresh()->only(['status', 'result_summary', 'pr_body_update', 'review_replies']))->toBe([
        'status' => TaskStatus::AwaitingCi, 'result_summary' => '- Added backoff', 'pr_body_update' => "## Summary\n\nRewritten.", 'review_replies' => [],
    ])
        ->and($shell->commandsMatching('git push --force-with-lease'))->toHaveCount(1)
        ->and($shell->commandsMatching('git checkout -b'))->toBe([]);
    Queue::assertNotPushed(FlushSteeringMessagesJob::class);
});

it('stores no summary for a blank changes section', function () {
    $task = followupsPendingTask();

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, new FakeSandboxManager, "## What changed in this run\n\n   \n\n## PR description\n\nUnchanged.");

    expect($task->fresh()->result_summary)->toBeNull();
});

it('flushes messages queued during the run once it has pushed', function () {
    $task = followupsPendingTask();
    PendingSteeringMessage::queueFor($task, 'also do this', 'github_review');

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, new FakeSandboxManager, 'Done');

    Queue::assertPushed(FlushSteeringMessagesJob::class, fn (FlushSteeringMessagesJob $job): bool => $job->rootTaskId === $task->id);
});

it('goes straight to the pull request step when the repository has no CI', function () {
    Repository::query()->where('slug', 'fu-repo')->update(['ci_system' => 'none']);
    $task = followupsPendingTask();

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, new FakeSandboxManager, 'Done');

    Queue::assertPushed(ProcessCIResultJob::class);
    expect($task->fresh()->status)->not->toBe(TaskStatus::AwaitingCi);
});

it('skips the push without new commits and hands the branch to the pull request step', function (TaskStatus $before, TaskStatus $after) {
    $task = followupsPendingTask(['pr_url' => null, 'pr_number' => null]);
    $shell = (new FakeSandboxManager)->setCommitCount(0);

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, $shell, 'Open the PR', status: $before);

    expect($task->fresh()->status)->toBe($after)
        ->and($shell->commandsMatching('git push'))->toBe([]);
    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job): bool => $job->passed);
})->with([
    'running' => [TaskStatus::Running, TaskStatus::Running],
    'still pending' => [TaskStatus::Pending, TaskStatus::Running],
    'awaiting CI' => [TaskStatus::AwaitingCi, TaskStatus::AwaitingCi],
]);

it('pushes when the commit count cannot be read', function () {
    $task = followupsPendingTask();
    $shell = (new FakeSandboxManager)->failCommand('rev-list --count');

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, $shell, 'Done');

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($shell->commandsMatching('git push --force-with-lease'))->toHaveCount(1);
});

it('discards commits of an answer only run and never pushes them', function () {
    $task = followupsPendingTask(['answer_only' => true]);
    $shell = (new FakeSandboxManager)->setCommitCount(2);

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, $shell, "## What changed in this run\n\nThe owner gets the email.\n\n## PR description\n\n## Summary\n\nRewritten.");

    expect($shell->commandsMatching('git push'))->toBe([])
        ->and($shell->commandsMatching('git reset --hard'))->not->toBe([])
        ->and($task->fresh()->pr_body_update)->toBeNull();
    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job): bool => $job->passed);
});

it('stamps the start time and records a follow-up run on the yak-claude queue', function () {
    $context = pendingRunYak();
    $context['task']->update(['branch_name' => 'yak/CSV-1', 'started_at' => null]);
    $job = new RunFollowUpJob($context['task']->refresh());

    $job->handle();

    expect($job->queue)->toBe('yak-claude')
        ->and($context['task']->fresh()->started_at)->not->toBeNull()
        ->and($context['task']->runs()->sole()->kind)->toBe(TaskRunKind::FollowUp);
});

it('fails a follow-up that has no branch', function () {
    $context = pendingRunYak();
    $context['task']->update(['branch_name' => null, 'started_at' => null]);

    (new RunFollowUpJob($context['task']->refresh()))->handle();

    expect($context['task']->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($context['task']->fresh()->started_at)->not->toBeNull();
});

it('sends the answers into the existing session when resumed with them', function () {
    $context = pendingRunYak();
    $task = $context['task'];
    $task->update(['branch_name' => 'yak/CSV-1']);
    $task->recordClarificationRound([sampleQuestion('scope')], 'Summary');
    $task->recordClarificationAnswers(['scope' => ['choices' => ['Option A'], 'other' => null]], null, 'Dana');

    (new RunFollowUpJob($task->refresh()))->handle();

    expect($context['sent'][1]['text'])->toContain('A: Option A');
});
