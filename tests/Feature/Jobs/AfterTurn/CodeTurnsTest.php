<?php

use App\DataTransferObjects\SandboxWake;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\NotificationType;
use App\Enums\TaskRunKind;
use App\Enums\TaskRunOutcome;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishRetryTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\OpenWithoutPushCiJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\SendNotificationJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\SessionStore\SessionSync;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    Queue::fake();
    $this->collaborators = fakeAfterTurnCollaborators();
    $this->shell = $this->collaborators['shell'];
});

/** @return array<string, mixed> */
function turnsErrorResult(): array
{
    return resultEvent('boom', ['is_error' => true, 'subtype' => 'error_during_execution']);
}

/** @return array<string, mixed> */
function turnsAskingResult(string $summary, string ...$questions): array
{
    $block = json_encode(['questions' => array_map(fn (string $id): array => sampleQuestion($id)->toArray(), $questions)]);

    return resultEvent("{$summary}\n\n```clarification\n{$block}\n```");
}

function turnsAssertNotified(NotificationType $type): void
{
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->type === $type);
}

it('pushes the branch after a turn with commits and only then asks whether the push starts CI', function () {
    $shell = new class extends FakeSandboxManager
    {
        public ?int $askedBeforePush = null;

        public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
        {
            if (str_contains($command, 'git push origin')) {
                $this->askedBeforePush = Queue::pushed(OpenWithoutPushCiJob::class)->count();
            }

            return parent::run($containerName, $command, $timeout, $asRoot, $input, $output);
        }
    };
    fakeAfterTurnCollaborators(shell: $shell);
    [$task, $run, $thread] = endedTurn(resultEvent('Fixed the bug successfully'), ['status' => TaskStatus::Pending]);
    $row = ThreadRepository::factory()->for($thread)->create(['repo' => $task->repo]);

    runFinisher($run);

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::AwaitingCi)
        ->and($task->result_summary)->toBe('Fixed the bug successfully')
        ->and((float) $task->cost_usd)->toBe(0.25)
        ->and($shell->commandsMatching('git push origin yak/test-1'))->toHaveCount(1)
        ->and($shell->askedBeforePush)->toBe(0)
        ->and($row->refresh()->ci_status)->toBe('running');
    Queue::assertPushed(OpenWithoutPushCiJob::class, fn (OpenWithoutPushCiJob $job): bool => $job->task->is($task));
    turnsAssertNotified(NotificationType::Progress);
});

it('goes straight to the pull request step when the repository has no CI', function () {
    [$task, $run, $thread] = endedTurn(repositoryAttributes: ['ci_system' => 'none']);
    $row = ThreadRepository::factory()->for($thread)->create(['repo' => $task->repo]);

    runFinisher($run);

    expect($task->refresh()->status)->toBe(TaskStatus::Running)
        ->and($row->refresh()->ci_status)->toBeNull();
    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job) => $job->passed === true);
    Queue::assertNotPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->type === NotificationType::Progress);
});

it('completes without a push when the agent answered without commits', function () {
    $this->shell->setCommitCount(0);
    [$task, $run] = endedTurn(resultEvent('The middleware is idempotent.'));

    runFinisher($run);

    expect($task->refresh()->status)->toBe(TaskStatus::Success)
        ->and($task->result_summary)->toBe('The middleware is idempotent.')
        ->and($this->shell->commandsMatching('git push'))->toBe([]);
    Queue::assertNotPushed(ProcessCIResultJob::class);
    turnsAssertNotified(NotificationType::Result);
});

it('fails a turn that left uncommitted changes and no commits', function () {
    $shell = new class extends FakeSandboxManager
    {
        public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
        {
            return str_contains($command, 'git status --porcelain') ? Process::result(' M a.php') : parent::run($containerName, $command);
        }
    };
    fakeAfterTurnCollaborators(shell: $shell->setCommitCount(0));
    [$task, $run] = endedTurn();

    runFinisher($run);

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toContain('uncommitted changes');
});

it('fails the task on an error turn, on the same run, and pushes nothing', function (string $finisher, TaskRunKind $kind) {
    [$task, $run] = endedTurn(turnsErrorResult(), kind: $kind, state: TurnState::Failed);

    runFinisher($run, $finisher);

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($this->shell->commandsMatching('git push'))->toBe([])
        ->and(TaskRun::query()->count())->toBe(1)
        ->and($run->fresh()->outcome)->toBe(TaskRunOutcome::Error);
    turnsAssertNotified(NotificationType::Error);
})->with([
    'initial' => [FinishRunYakTurnJob::class, TaskRunKind::Initial],
    'follow-up' => [FinishFollowUpTurnJob::class, TaskRunKind::FollowUp],
    'retry' => [FinishRetryTurnJob::class, TaskRunKind::Retry],
]);

it('fails a turn that ended without a result', function () {
    [$task, $run] = endedTurn(false);

    runFinisher($run);

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toContain('without sending a result');
});

it('leaves a terminal task alone', function () {
    [$task, $run] = endedTurn(taskAttributes: ['status' => TaskStatus::Cancelled]);

    runFinisher($run);

    expect($task->refresh()->status)->toBe(TaskStatus::Cancelled)
        ->and($this->shell->commands)->toBe([]);
});

it('waits for a sandbox slot instead of failing the task', function () {
    $collaborators = fakeAfterTurnCollaborators(SandboxWake::waitingForSlot());
    [$task, $run] = endedTurn();

    runFinisher($run);

    expect($task->refresh()->status)->toBe(TaskStatus::Running)
        ->and($collaborators['shell']->commands)->toBe([]);
    $collaborators['sandbox']->shouldNotHaveReceived('pauseIfIdle');
});

it('parks the task and posts the questions when the agent asks', function () {
    [$task, $run] = endedTurn(turnsAskingResult('Two problems.', 'scope', 'data'));

    runFinisher($run);

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->clarificationRoundCount())->toBe(1)
        ->and($task->clarificationRounds()[0]['summary'])->toBe('Two problems.')
        ->and($this->shell->commandsMatching('git push'))->toBe([]);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->type === NotificationType::Clarification
        && str_contains($job->message, 'I have 2 questions') && $job->personalize === false);
});

it('parks a follow-up that asks and pushes nothing', function () {
    [$task, $run] = endedTurn(turnsAskingResult('Need a call', 'scope'), kind: TaskRunKind::FollowUp);

    runFinisher($run, FinishFollowUpTurnJob::class);

    expect($task->refresh()->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($this->shell->commandsMatching('git push'))->toBe([]);
    Queue::assertNotPushed(ProcessCIResultJob::class);
});

it('ignores questions after the third round and finishes without the question block', function (string $finisher, TaskRunKind $kind) {
    [$task, $run] = endedTurn(turnsAskingResult("## What changed in this run\n\nDid it.", 'again'), kind: $kind);
    foreach (range(1, 3) as $round) {
        $task->recordClarificationRound([sampleQuestion("q{$round}")], 'Summary');
        $task->recordClarificationAnswers(["q{$round}" => ['choices' => ['Option A'], 'other' => null]], null, 'Dana');
        $task->markClarificationAnswersConsumed();
    }

    runFinisher($run, $finisher);

    $task->refresh();
    expect($task->status)->not->toBe(TaskStatus::AwaitingClarification)
        ->and($task->clarificationRoundCount())->toBe(3)
        ->and($task->result_summary)->toContain('Did it.')->not->toContain('```clarification');
    Queue::assertNotPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->type === NotificationType::Clarification);
})->with([
    'initial' => [FinishRunYakTurnJob::class, TaskRunKind::Initial],
    'follow-up' => [FinishFollowUpTurnJob::class, TaskRunKind::FollowUp],
]);

it('consumes the answers the turn was started with', function (string $finisher, TaskRunKind $kind) {
    [$task, $run] = endedTurn(kind: $kind);
    $task->recordClarificationRound([sampleQuestion('scope')], 'Summary');
    $task->recordClarificationAnswers(['scope' => ['choices' => ['Option A'], 'other' => null]], null, 'Dana');

    runFinisher($run, $finisher);

    expect($task->fresh()->clarificationAnswersAwaitingResume())->toBeNull();
})->with([
    'clarification' => [FinishRunYakTurnJob::class, TaskRunKind::Clarification],
    'follow-up' => [FinishFollowUpTurnJob::class, TaskRunKind::FollowUp],
]);

it('force-pushes with a lease after a later turn and waits for CI', function (string $finisher, TaskRunKind $kind) {
    [$task, $run] = endedTurn(resultEvent('Renamed the helper'), kind: $kind);

    runFinisher($run, $finisher);

    expect($task->refresh()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($this->shell->commandsMatching('git push --force-with-lease origin yak/test-1'))->toHaveCount(1);
    if ($kind === TaskRunKind::Retry) {
        expect($task->result_summary)->toBe('Renamed the helper');
    }
    Queue::assertPushed(OpenWithoutPushCiJob::class);
    turnsAssertNotified(NotificationType::Progress);
})->with([
    'follow-up' => [FinishFollowUpTurnJob::class, TaskRunKind::FollowUp],
    'retry' => [FinishRetryTurnJob::class, TaskRunKind::Retry],
]);

it('hands a follow-up without commits to the CI result step without a push', function () {
    $this->shell->setCommitCount(0);
    [, $run] = endedTurn(resultEvent('Nothing to change'), kind: TaskRunKind::FollowUp);

    runFinisher($run, FinishFollowUpTurnJob::class);

    expect($this->shell->commandsMatching('git push'))->toBe([]);
    Queue::assertPushed(ProcessCIResultJob::class);
});

it('answers a retry without commits without a push', function () {
    $this->shell->setCommitCount(0);
    [$task, $run] = endedTurn(resultEvent('A flake, no change needed'), kind: TaskRunKind::Retry);

    runFinisher($run, FinishRetryTurnJob::class);

    expect($task->refresh()->status)->toBe(TaskStatus::Success)
        ->and($this->shell->commandsMatching('git push'))->toBe([]);
    turnsAssertNotified(NotificationType::Result);
});

it('keeps a change held for a co-owner held when a follow-up turn fails', function () {
    [$task, $run] = endedTurn(false, ['status' => TaskStatus::AwaitingCoOwner], kind: TaskRunKind::FollowUp);

    runFinisher($run, FinishFollowUpTurnJob::class);

    expect($task->refresh()->status)->toBe(TaskStatus::AwaitingCoOwner);
});

it('moves a held change to awaiting CI and closes its request when a follow-up pushes commits', function () {
    [$task, $run] = endedTurn(resultEvent('Addressed the comment'), ['status' => TaskStatus::AwaitingCoOwner], kind: TaskRunKind::FollowUp);
    $request = CoOwnerRequest::factory()->create(['task_id' => $task->id, 'repository_id' => Repository::first()->id]);

    runFinisher($run, FinishFollowUpTurnJob::class);

    expect($task->refresh()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($request->fresh()->status)->toBe(CoOwnerRequestStatus::Superseded);
});

it('ends a teleport turn with a synced session and no push or CI wait', function (string $finisher, TaskRunKind $kind) {
    $this->mock(SessionSync::class)->shouldReceive('syncFromSandbox')->once();
    [$task, $run] = endedTurn(resultEvent('Looked at the code'), ['source' => YakTask::SOURCE_TELEPORT, 'pr_url' => null], kind: $kind);

    runFinisher($run, $finisher);

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->completed_at)->not->toBeNull()
        ->and((float) $task->cost_usd)->toBe(0.25)
        ->and($this->shell->commandsMatching('git push'))->toBe([]);
    Queue::assertNotPushed(ProcessCIResultJob::class);
    turnsAssertNotified(NotificationType::Result);
})->with([
    'initial' => [FinishRunYakTurnJob::class, TaskRunKind::Initial],
    'follow-up' => [FinishFollowUpTurnJob::class, TaskRunKind::FollowUp],
    'retry' => [FinishRetryTurnJob::class, TaskRunKind::Retry],
]);

it('pushes a teleport task that already has a pull request like any other', function () {
    $this->mock(SessionSync::class)->shouldNotReceive('syncFromSandbox');
    [$task, $run] = endedTurn(resultEvent('Fixed it'), ['source' => YakTask::SOURCE_TELEPORT, 'pr_url' => 'https://github.com/acme/web/pull/3', 'pr_number' => 3]);

    runFinisher($run);

    expect($task->refresh()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($this->shell->commandsMatching('git push'))->not->toBe([]);
});
