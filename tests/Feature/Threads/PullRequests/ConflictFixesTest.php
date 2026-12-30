<?php

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\ClarificationQuestion;
use App\DataTransferObjects\SandboxWake;
use App\Enums\ConflictFixState;
use App\Enums\QueuePauseReason;
use App\Enums\StepHoldAnswer;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadComposerData;
use App\Http\Resources\ThreadMilestonesData;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\Threads\FixMergeConflictsJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\PullRequests\AskToFix;
use App\Services\Threads\PullRequests\ConflictFixes;
use App\Services\Threads\PullRequests\PullRequestFacts;
use App\Services\Threads\PullRequests\RepositoryTurnPrompts;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\QueuedMessages;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use Illuminate\Bus\UniqueLock;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 0);
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'default_branch' => 'main', 'ci_system' => 'github_actions']);
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->thread = Thread::factory()->create(['repo' => 'acme/web', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id]);
    $this->task = YakTask::factory()->success()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/web', 'pr_url' => null]);
    $this->row = ThreadRepository::factory()->for($this->thread)->withPullRequest(214)->create([
        'repo' => 'acme/web', 'sandbox_path' => '/workspace', 'branch' => 'yak/filters', 'last_pushed_sha' => 'aaaaaaa1', 'pull_request_head_sha' => 'aaaaaaa1', 'ci_status' => 'running',
    ]);
});

function conflictGitHub(?bool $mergeable, string $state, string $head = 'aaaaaaa1', string $base = 'main'): void
{
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('getPullRequest')->andReturn(['mergeable' => $mergeable, 'mergeable_state' => $state, 'head' => ['sha' => $head], 'base' => ['ref' => $base]]);
    $github->shouldReceive('hasRequiredStatusChecks')->andReturn(true);
    $github->shouldReceive('appBotLogin')->andReturn('yak[bot]');
    app()->instance(AppService::class, $github);
}

function refreshConflicted(): void
{
    $facts = Mockery::mock(PullRequestFacts::class, [app(AppService::class)])->makePartial();
    $facts->shouldReceive('refreshReviewDecision');

    (new RefreshPullRequestMergeabilityJob('acme/web', 214))->withFakeQueueInteractions()->handle(app(AppService::class), $facts);
}

function runFixJob(ThreadRepository $row): FixMergeConflictsJob
{
    $job = (new FixMergeConflictsJob($row->id))->withFakeQueueInteractions();
    $job->handle(app(ThreadTurns::class), app(ThreadSandbox::class), app(AppService::class), app(PullRequestFacts::class), app(ConflictFixes::class));

    return $job;
}

/** @return list<array{kind: string, actor: string, text: ?string}> */
function actionLines(Thread $thread): array
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->orderBy('sequence')->get()
        ->map(fn (ThreadEvent $event): array => ['kind' => $event->payload['kind'], 'actor' => $event->payload['actor']['firstName'], 'text' => $event->payload['text']])->all();
}

function fixSandbox(bool $isHeld = false, ?SandboxWake $wake = null): void
{
    $sandbox = test()->mock(ThreadSandbox::class);
    $sandbox->shouldReceive('isHeld')->andReturn($isHeld);
    $sandbox->shouldReceive('ensureAwake')->andReturn($wake ?? SandboxWake::ready());
}

function completedRun(): TaskRun
{
    return TaskRun::factory()->create(['yak_task_id' => test()->task->id, 'thread_id' => test()->thread->id, 'turn_state' => TurnState::Completed, 'finished_at' => now()]);
}

it('queues a fix by itself when GitHub reports conflicts, also for a head that moved on since the last try', function () {
    $this->row->forceFill(['conflict_fix_head_sha' => 'aaaaaaa1'])->save();
    conflictGitHub(false, 'dirty', head: 'bbbbbbb2', base: 'release/2');

    refreshConflicted();

    expect($this->row->refresh())->pull_request_mergeable_state->toBe('dirty')->pull_request_base_branch->toBe('release/2')->conflict_fix_state->toBe(ConflictFixState::Noticed);
    Queue::assertPushed(FixMergeConflictsJob::class, fn (FixMergeConflictsJob $job): bool => $job->threadRepositoryId === $this->row->id);
});

it('leaves the conflicts to a person', function (Closure $change) {
    $change($this);

    app(ConflictFixes::class)->notice($this->row->refresh());

    expect($this->row->refresh()->conflict_fix_state)->not->toBe(ConflictFixState::Noticed);
    Queue::assertNotPushed(FixMergeConflictsJob::class);
})->with([
    'the thread is closed' => [fn ($test) => $test->thread->forceFill(Thread::factory()->closed()->make()->only(['status', 'closed_at', 'close_reason']))->save()],
    'a computer drives the thread' => [fn ($test) => $test->thread->forceFill(['owner_side' => ThreadOwnerSide::Device])->save()],
    'somebody stopped the thread' => [fn ($test) => $test->thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped])->save()],
    'a legacy thread' => [fn ($test) => $test->thread->forceFill(['is_legacy' => true])->save()],
    'a blocked thread' => [fn ($test) => $test->thread->forceFill(['blocked_reason' => ThreadBlockReason::cases()[0]])->save()],
    'a question waits for an answer' => [function ($test): void {
        YakTask::query()->whereKey($test->task->id)->update(['status' => TaskStatus::AwaitingClarification->value]);
        $test->task->refresh()->recordClarificationRound([ClarificationQuestion::fromArray(['id' => 'which', 'header' => 'Which', 'question' => 'Which one?', 'options' => [['label' => 'A', 'description' => ''], ['label' => 'B', 'description' => '']], 'multi_select' => false])], 'I need one decision.');
        $test->thread->forceFill(['open_questions' => null])->save();
    }],
    'an open question' => [fn ($test) => $test->thread->forceFill(['open_questions' => [['question' => 'Which one?']]])->save()],
    'Yak tried this commit already' => [fn ($test) => $test->row->forceFill(['conflict_fix_head_sha' => 'aaaaaaa1'])->save()],
    'no known commit' => [fn ($test) => $test->row->forceFill(['pull_request_head_sha' => null, 'last_pushed_sha' => null])->save()],
    'no branch' => [fn ($test) => $test->row->forceFill(['branch' => null])->save()],
    'a context row' => [fn ($test) => $test->row->forceFill(['role' => 'context'])->save()],
    'the pull request is merged' => [fn ($test) => $test->row->forceFill(['pull_request_state' => 'merged'])->save()],
    'the task works on the pull request of somebody else' => [fn ($test) => $test->task->forceFill(['targets_external_pr' => true])->save()],
    'the fix already runs' => [fn ($test) => $test->row->forceFill(['conflict_fix_state' => ConflictFixState::Fixing, 'conflict_fix_run_id' => TaskRun::factory()->create(['thread_id' => $test->thread->id, 'turn_state' => TurnState::Running])->id])->save()],
]);

it('leaves a line and queues the fix when a person asks, once', function () {
    $this->row->forceFill(['pull_request_mergeable_state' => 'dirty', 'conflict_fix_head_sha' => 'aaaaaaa1'])->save();

    app(AskToFix::class)->request($this->thread, $this->row->id, $this->jane);
    app(AskToFix::class)->request($this->thread, $this->row->id, $this->jane);

    expect($this->row->refresh()->conflict_fix_state)->toBe(ConflictFixState::Asked)
        ->and(actionLines($this->thread))->toBe([['kind' => 'conflicts.fix_requested', 'actor' => 'Jane', 'text' => null]]);
    Queue::assertPushed(FixMergeConflictsJob::class, 1);
});

it('starts a turn that merges the base branch, and says that Yak found the conflicts', function () {
    $this->row->forceFill(['conflict_fix_state' => ConflictFixState::Noticed])->save();
    conflictGitHub(false, 'dirty', base: 'release/2');
    fixSandbox();
    $run = completedRun();
    $this->mock(ThreadTurns::class)->shouldReceive('start')->once()
        ->withArgs(fn ($task, $prompt, $driver, $model, $kind): bool => $kind === TaskRunKind::RepositoryEvent && str_contains($prompt, 'merge origin/release/2') && str_contains($prompt, 'acme/web#214') && RepositoryTurnPrompts::isMergeConflicts($prompt))
        ->andReturn($run);

    runFixJob($this->row);

    expect($this->row->refresh())->conflict_fix_state->toBe(ConflictFixState::Fixing)->conflict_fix_run_id->toBe($run->id)->conflict_fix_head_sha->toBe('aaaaaaa1')
        ->and(actionLines($this->thread))->toBe([['kind' => 'conflicts.found', 'actor' => 'Yak', 'text' => 'release/2']]);
});

it('waits for the turn before it, its push, the answer of GitHub and the sandbox', function (?TurnState $turn, bool $isHeld, ?bool $mergeable, bool $isReady, int $seconds) {
    $this->row->forceFill(['conflict_fix_state' => ConflictFixState::Asked])->save();
    $turn === null ?: TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id, 'turn_state' => $turn]);
    conflictGitHub($mergeable, 'dirty');
    fixSandbox($isHeld, $isReady ? null : SandboxWake::waitingForSlot());

    runFixJob($this->row)->assertReleased($seconds);

    expect($this->row->refresh()->conflict_fix_state)->toBe(ConflictFixState::Asked);
})->with([
    'a turn runs' => [TurnState::Running, false, false, true, 10],
    'the last turn is being pushed' => [null, true, false, true, 10],
    'GitHub is still working it out' => [null, false, null, true, 15],
    'the sandbox is not ready' => [null, false, false, false, 60],
]);

it('waits for a busy thread, and drops the fix that is refused or whose job fails', function () {
    $this->row->forceFill(['conflict_fix_state' => ConflictFixState::Asked])->save();
    conflictGitHub(false, 'dirty');
    fixSandbox();
    $turns = $this->mock(ThreadTurns::class);
    $turns->shouldReceive('start')->once()->andThrow(new ThreadBusy('busy'));
    $turns->shouldReceive('start')->once()->andThrow(ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'No.'));

    runFixJob($this->row)->assertReleased(10);
    expect($this->row->refresh()->conflict_fix_state)->toBe(ConflictFixState::Asked);

    runFixJob($this->row)->assertNotReleased();
    expect($this->row->refresh()->conflict_fix_state)->toBeNull();

    $this->row->forceFill(['conflict_fix_state' => ConflictFixState::Noticed])->save();
    (new FixMergeConflictsJob($this->row->id))->failed(new RuntimeException('boom'));

    expect($this->row->refresh()->conflict_fix_state)->toBeNull();
});

it('starts nothing when the conflicts are gone, and tells only the person who asked', function (ConflictFixState $state, array $lines) {
    $this->row->forceFill(['conflict_fix_state' => $state, 'pull_request_mergeable_state' => 'dirty'])->save();
    conflictGitHub(true, 'clean');
    fixSandbox();
    $this->mock(ThreadTurns::class)->shouldNotReceive('start');

    runFixJob($this->row);

    expect($this->row->refresh())->conflict_fix_state->toBeNull()->pull_request_mergeable_state->toBe('clean')
        ->and(actionLines($this->thread))->toBe($lines);
})->with([
    'asked' => [ConflictFixState::Asked, [['kind' => 'conflicts.none_left', 'actor' => 'Yak', 'text' => 'main']]],
    'noticed' => [ConflictFixState::Noticed, []],
]);

it('shows the push and then its result', function (bool $isResolved, array $labels) {
    $run = TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed, 'finished_at' => now(), 'started_at' => now()->subMinute(), 'commits' => null]);
    app(ThreadEventPublisher::class)->append($this->thread->id, 'turn', ['turnId' => $run->id, 'state' => 'running']);
    $this->row->forceFill(['conflict_fix_state' => ConflictFixState::Fixing, 'conflict_fix_run_id' => $run->id, 'conflict_fix_head_sha' => 'aaaaaaa1', 'pull_request_mergeable_state' => 'dirty'])->save();
    $milestones = fn (): array => array_column(ThreadMilestonesData::for($this->thread->fresh()), 'label');

    expect($milestones())->toBe(['Pushing to #214'])
        ->and(ThreadComposerData::for($this->thread->fresh(), $this->jane)['conflicts'])->toMatchArray(['state' => 'pushing', 'number' => 214, 'canFix' => false]);

    $sandboxes = Mockery::mock(SandboxManager::class);
    $sandboxes->shouldReceive('exec')->once()->withArgs(fn ($thread, array $command): bool => str_contains($command[2], "merge-base --is-ancestor 'origin/main' HEAD"))
        ->andReturn(new FakeProcessResult(exitCode: $isResolved ? 0 : 1));
    app()->instance(SandboxManager::class, $sandboxes);
    $this->row->refresh()->recordPush($this->thread, 'bbbbbbb2');
    app(ConflictFixes::class)->afterTurn($run);

    // GitHub has not judged the new commit yet, so the old conflicts are off the page.
    expect($this->row->refresh())->conflict_fix_state->toBeNull()->pull_request_mergeable_state->toBe('unknown')
        ->conflict_fix_head_sha->toBe($isResolved ? 'aaaaaaa1' : 'bbbbbbb2')
        ->and($milestones())->toBe($labels)
        ->and(ThreadComposerData::for($this->thread->fresh(), $this->jane)['conflicts'])->toBeNull();
    Queue::assertPushed(RefreshPullRequestMergeabilityJob::class);
})->with([
    'resolved' => [true, ['Conflicts resolved', 'Pushed bbbbbbb', 'Checks running']],
    'still there' => [false, ['Pushed bbbbbbb', 'Checks running']],
]);

it('offers the fix again after a turn that pushed nothing or failed', function (TurnState $end) {
    $run = TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id, 'turn_state' => $end, 'finished_at' => now()]);
    $this->row->forceFill(['conflict_fix_state' => ConflictFixState::Fixing, 'conflict_fix_run_id' => $run->id, 'conflict_fix_head_sha' => 'aaaaaaa1', 'pull_request_mergeable_state' => 'dirty'])->save();

    // The after-turn work runs only for a turn that completed.
    $end !== TurnState::Completed ?: app(ConflictFixes::class)->afterTurn($run);

    expect(ThreadComposerData::for($this->thread->fresh(), $this->jane)['conflicts'])->toMatchArray(['state' => 'none', 'base' => 'main', 'canFix' => true]);

    app(AskToFix::class)->request($this->thread, $this->row->id, $this->jane);
    expect($this->row->refresh()->conflict_fix_state)->toBe(ConflictFixState::Asked);
})->with([TurnState::Completed, TurnState::Failed]);

it('ends the turn of a conflict fix soon after its reply', function () {
    config()->set(['yak.threads.turn_grace_seconds' => 30, 'yak.threads.waiting_request_grace_seconds' => 2]);
    $graceOf = fn (string $prompt): int => ThreadTurns::trackerFor(TaskRun::factory()->make(['prompt' => $prompt]))->state()['grace_seconds'];

    expect($graceOf(RepositoryTurnPrompts::mergeConflicts($this->row, 'main')))->toBe(2)->and($graceOf('Rename the menu'))->toBe(30);
});

/** A step is held in the thread, and the fix a person asked for met it. */
function parkFixBehindHeldStep(): void
{
    test()->row->forceFill(['conflict_fix_state' => ConflictFixState::Asked])->save();
    StepHold::factory()->create(['thread_id' => test()->thread->id]);
    $sandbox = test()->mock(ThreadSandbox::class);
    $sandbox->shouldReceive('isHeld')->andReturn(false);
    $sandbox->shouldNotReceive('ensureAwake');
    conflictGitHub(false, 'dirty');
    runFixJob(test()->row)->assertNotReleased();
}

function allowHeldStep(Thread $thread): void
{
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, null, null, '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');
    StepHold::markSentBy('0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');
    app(QueuedMessageRunner::class)->startNext($thread->refresh());
}

it('keeps a fix that a held step blocks, however long it takes, and starts it once after the answer', function () {
    parkFixBehindHeldStep();
    $this->travel(2)->days();
    // GitHub reports the conflicts again meanwhile, which runs the job a second time.
    runFixJob($this->row)->assertNotReleased();

    expect($this->row->refresh()->conflict_fix_state)->toBe(ConflictFixState::Asked)
        ->and(PendingSteeringMessage::queuedRequestsFor($this->thread)->whereNotNull('held_job')->count())->toBe(1);
    Queue::assertNothingPushed();

    // The run that parked the job is still letting go of its unique lock.
    (new UniqueLock(Cache::driver()))->acquire(new FixMergeConflictsJob($this->row->id));
    allowHeldStep($this->thread);
    allowHeldStep($this->thread);
    Queue::assertPushed(FixMergeConflictsJob::class, 1);

    fixSandbox();
    $this->mock(ThreadTurns::class)->shouldReceive('start')->once()->andReturn(completedRun());
    runFixJob($this->row);
    runFixJob($this->row);

    expect($this->row->refresh()->conflict_fix_state)->toBe(ConflictFixState::Fixing);
});

it('drops a parked fix that is no longer needed, when the job goes on or a person removes it', function (Closure $change) {
    parkFixBehindHeldStep();
    $change($this);

    if ($this->row->refresh()->conflict_fix_state !== null) {
        allowHeldStep($this->thread);
        fixSandbox();
        runFixJob($this->row);
    }

    expect($this->row->refresh()->conflict_fix_state)->toBeNull()
        ->and(PendingSteeringMessage::queuedRequestsFor($this->thread)->exists())->toBeFalse()
        ->and(TaskRun::query()->where('thread_id', $this->thread->id)->exists())->toBeFalse();
})->with([
    'the conflicts are gone' => [fn () => conflictGitHub(true, 'clean')],
    'the thread is closed' => [fn ($test) => $test->thread->forceFill(['status' => ThreadStatus::Closed])->save()],
    'removed from the queue' => [fn ($test) => app(QueuedMessages::class)->withdraw($test->thread->messagesRootTask(), PendingSteeringMessage::queuedRequestsFor($test->thread)->sole()->id, $test->jane)],
]);
