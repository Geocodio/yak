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
    Queue::fake([ProcessCIResultJob::class, SendNotificationJob::class]);
    Repository::factory()->create(['slug' => 'fu-repo', 'path' => '/home/yak/repos/fu-repo']);
});

function pendingFollowUpTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create([
        'status' => TaskStatus::Pending,
        'repo' => 'fu-repo',
        'session_id' => 'sess_parent',
        'branch_name' => 'yak/CSV-1',
        'pr_url' => 'https://github.com/acme/fu-repo/pull/9',
        'pr_number' => 9,
        'description' => 'Also handle the empty-state',
        ...$attributes,
    ]);
}

test('the finisher force-pushes the existing branch and parks at awaiting_ci', function () {
    $task = pendingFollowUpTask();
    $shell = new FakeSandboxManager;

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, $shell, 'Addressed the feedback');

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($shell->commandsMatching('git push --force-with-lease'))->toHaveCount(1)
        ->and($shell->commandsMatching('git checkout -b'))->toBe([]);
});

test('the finisher stores the change summary and the rewritten description, and replies without waiting for CI', function () {
    $poster = $this->mock(ReviewReplyPoster::class);
    $poster->shouldReceive('post')->once()->withArgs(fn (YakTask $task, string $repo, int $prNumber): bool => $prNumber === 9 && $task->review_replies === [42 => 'Fixed in a1b2c3d.'])->andReturn(1);
    $task = pendingFollowUpTask(['description' => "Review:\n\n- [c:42] app/Foo.php:7 — why a queue here?"]);
    $output = "## What changed in this run\n\n- Added backoff\n\n## Replies\n\n- [c:42] Fixed in a1b2c3d.\n\n## PR description\n\n## Summary\n\nWhole PR, rewritten.";

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, new FakeSandboxManager, $output);

    $task->refresh();
    expect($task->result_summary)->toBe('- Added backoff')
        ->and($task->pr_body_update)->toBe("## Summary\n\nWhole PR, rewritten.")
        ->and($task->status)->toBe(TaskStatus::AwaitingCi)
        ->and($task->review_replies)->toBe([]);
});

test('the finisher stores a null result_summary when the changes section is blank', function () {
    $task = pendingFollowUpTask();

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, new FakeSandboxManager, "## What changed in this run\n\n   \n\n## PR description\n\nUnchanged.");

    expect($task->fresh()->result_summary)->toBeNull();
});

test('the finisher goes straight to the PR step when the repository has no CI', function () {
    Repository::query()->where('slug', 'fu-repo')->update(['ci_system' => 'none']);
    $task = pendingFollowUpTask();

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, new FakeSandboxManager, 'Done');

    Queue::assertPushed(ProcessCIResultJob::class);
    expect($task->fresh()->status)->not->toBe(TaskStatus::AwaitingCi);
});

test('the finisher skips the push and resolves when there are no new commits', function () {
    $task = pendingFollowUpTask();
    $shell = (new FakeSandboxManager)->setCommitCount(0);

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, $shell, 'Nothing to change');

    expect($shell->commandsMatching('git push'))->toBe([]);
    Queue::assertPushed(ProcessCIResultJob::class);
});

test('a follow-up with no new commits opens the pull request for a pushed branch that has none', function () {
    $task = pendingFollowUpTask(['pr_url' => null, 'pr_number' => null]);

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, (new FakeSandboxManager)->setCommitCount(0), 'Open the PR', status: TaskStatus::Pending);

    // A pending task is not actionable for a CI result, so the finisher moves it on before handing over.
    expect($task->fresh()->status)->toBe(TaskStatus::Running);
    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job): bool => $job->passed);
});

test('a follow-up with no new commits on a task awaiting CI hands the branch to PR creation', function () {
    $task = pendingFollowUpTask(['pr_url' => null, 'pr_number' => null]);

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, (new FakeSandboxManager)->setCommitCount(0), 'Open the PR', status: TaskStatus::AwaitingCi);

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job): bool => $job->passed);
});

test('the finisher pushes and awaits CI when the commit count check fails', function () {
    $task = pendingFollowUpTask();
    $shell = (new FakeSandboxManager)->failCommand('rev-list --count');

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, $shell, 'Done');

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($shell->commandsMatching('git push --force-with-lease'))->toHaveCount(1);
});

test('a follow-up run stamps started_at when the worker picks it up', function () {
    $context = pendingRunYak();
    $context['task']->update(['branch_name' => 'yak/CSV-1', 'started_at' => null]);

    (new RunFollowUpJob($context['task']->refresh()))->handle();

    expect($context['task']->fresh()->started_at)->not->toBeNull()
        ->and($context['task']->runs()->sole()->kind)->toBe(TaskRunKind::FollowUp);
});

test('a follow-up that has no branch fails and still stamps started_at', function () {
    $context = pendingRunYak();
    $context['task']->update(['branch_name' => null, 'started_at' => null]);

    (new RunFollowUpJob($context['task']->refresh()))->handle();

    expect($context['task']->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($context['task']->fresh()->started_at)->not->toBeNull();
});

test('a follow-up runs on the yak-claude queue', function () {
    expect((new RunFollowUpJob(YakTask::factory()->make()))->queue)->toBe('yak-claude');
});

test('a follow-up resumed with answers sends only the answers prompt into the existing session', function () {
    $context = pendingRunYak();
    $task = $context['task'];
    $task->update(['branch_name' => 'yak/CSV-1']);
    $task->recordClarificationRound([sampleQuestion('scope')], 'Summary');
    $task->recordClarificationAnswers(['scope' => ['choices' => ['Option A'], 'other' => null]], null, 'Michele');

    (new RunFollowUpJob($task->refresh()))->handle();

    expect($context['sent'][1]['text'])->toContain('A: Option A');
});

test('an answer-only follow-up with commits does not push and resolves like the no-commit path', function () {
    $task = pendingFollowUpTask(['answer_only' => true]);
    $shell = (new FakeSandboxManager)->setCommitCount(2);

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, $shell, "## What changed in this run\n\nThe email goes to the owner.\n\n## PR description\n\n## Summary\n\nRewritten.");

    expect($shell->commandsMatching('git push'))->toBe([])
        ->and($shell->commandsMatching('git reset --hard'))->not->toBe([])
        ->and($task->fresh()->pr_body_update)->toBeNull();
    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job): bool => $job->passed);
});

test('a follow-up push dispatches the steering flush for the chain root when messages are queued', function () {
    Queue::fake([ProcessCIResultJob::class, SendNotificationJob::class, FlushSteeringMessagesJob::class]);
    $task = pendingFollowUpTask();
    PendingSteeringMessage::queueFor($task, 'also do this', 'github_review');

    finishTaskTurn(FinishFollowUpTurnJob::class, $task, new FakeSandboxManager, 'Addressed the feedback');

    Queue::assertPushed(FlushSteeringMessagesJob::class, fn (FlushSteeringMessagesJob $job): bool => $job->rootTaskId === $task->id);
});

test('a follow-up push dispatches no flush when nothing is queued', function () {
    Queue::fake([ProcessCIResultJob::class, SendNotificationJob::class, FlushSteeringMessagesJob::class]);

    finishTaskTurn(FinishFollowUpTurnJob::class, pendingFollowUpTask(), new FakeSandboxManager, 'Addressed the feedback');

    Queue::assertNotPushed(FlushSteeringMessagesJob::class);
});
