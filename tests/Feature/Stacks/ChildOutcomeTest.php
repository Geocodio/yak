<?php

use App\DataTransferObjects\TaskStop;
use App\Enums\StackMessageKind;
use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Jobs\AfterTurn\FinishResearchTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Mail\ThreadNoticeMail;
use App\Models\Repository;
use App\Models\StackMessage;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSessionFileSync;

beforeEach(function () {
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $this->sandbox = app(SandboxManager::class);
    $this->parent = Thread::factory()->ownedByDevice()->create();
});

function outcomeChild($test, array $attributes = []): Thread
{
    $child = Thread::factory()->child($test->parent)->create([
        'kind' => ThreadKind::Implement,
        'branch' => 'yak/parent/scout',
        'sandbox_container' => 'yak-thread-child',
        'sandbox_state' => ThreadSandboxState::Running,
        // The automatic tries are used up, so a failure reaches the parent.
        'failure_retries' => 2,
        ...$attributes,
    ]);
    YakTask::factory()->create(['thread_id' => $child->id]);

    return $child;
}

function outcomeRun(Thread $child, TurnState $state = TurnState::Completed, string $result = 'Built the widget.'): TaskRun
{
    return TaskRun::factory()->create([
        'thread_id' => $child->id,
        'yak_task_id' => $child->tasks()->first()->id,
        'turn_state' => $state,
        'last_result_event' => ['result' => $result],
    ]);
}

function queuePushResults($test, bool $pushSucceeds): void
{
    $test->sandbox->queueExecResult(Process::result("yak/parent/scout\n"));
    $test->sandbox->queueExecResult(Process::result(" M a.php\n"));
    $test->sandbox->queueExecResult(Process::result("1\n"));
    $test->sandbox->queueExecResult(Process::result());
    $test->sandbox->queueExecResult(Process::result());
    $test->sandbox->queueExecResult(Process::result(exitCode: $pushSucceeds ? 0 : 1, errorOutput: 'rejected'));

    if ($pushSucceeds) {
        $test->sandbox->queueExecResult(Process::result("abc123\n"));

        return;
    }

    $test->sandbox->queueExecResult(Process::result(exitCode: 1));
}

it('queues a result with the branch and leaves the sandbox to the finisher', function () {
    $child = outcomeChild($this);
    queuePushResults($this, true);

    app(ChildOutcomeRecorder::class)->recordFinished($child, outcomeRun($child));

    $row = StackThreadMessage::query()->sole();
    expect($row->kind)->toBe(StackThreadMessageKind::Result)
        ->and($row->branch)->toBe('yak/parent/scout')
        ->and($row->text)->toBe('Built the widget.')
        ->and($row->queued_at)->not->toBeNull()
        ->and($child->fresh()->result_summary)->toBe('Built the widget.')
        ->and($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(collect($this->sandbox->calls)->where('operation', 'destroy'))->toBeEmpty()
        ->and(StackMessage::query()->where('thread_id', $this->parent->id)->sole()->kind)->toBe(StackMessageKind::Result);
});

it('keeps the sandbox and reports a failure when the push fails', function () {
    $child = outcomeChild($this);
    queuePushResults($this, false);

    app(ChildOutcomeRecorder::class)->recordFinished($child, outcomeRun($child));

    $row = StackThreadMessage::query()->sole();

    expect($row->kind)->toBe(StackThreadMessageKind::Failure)
        ->and($row->text)->toContain('could not be pushed')
        ->and($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(collect($this->sandbox->calls)->where('operation', 'destroy'))->toBeEmpty();
});

function queueExtraPush($test, bool $pushSucceeds): void
{
    $test->sandbox->queueExecResult(Process::result(" M b.php\n"));
    $test->sandbox->queueExecResult(Process::result("1\n"));
    $test->sandbox->queueExecResult(Process::result());
    $test->sandbox->queueExecResult(Process::result("b.php\n"));
    $test->sandbox->queueExecResult(Process::result());
    $test->sandbox->queueExecResult(Process::result(exitCode: $pushSucceeds ? 0 : 1, errorOutput: 'rejected'));
    $test->sandbox->queueExecResult($pushSucceeds ? Process::result("def456\n") : Process::result(exitCode: 1));
}

it('pushes a dirty changes extra before the finisher removes the child sandbox', function () {
    $child = outcomeChild($this);
    ThreadRepository::factory()->changes()->create(['thread_id' => $child->id, 'repo' => 'acme/lib', 'branch' => 'yak/parent/scout', 'sandbox_path' => '/workspace/extras/lib']);
    queuePushResults($this, true);
    queueExtraPush($this, true);

    app(ChildOutcomeRecorder::class)->recordFinished($child, outcomeRun($child));

    $pushedExtra = collect($this->sandbox->calls)->contains(fn (array $call): bool => in_array('/workspace/extras/lib', $call['arguments']['command'] ?? [], true));

    expect(StackThreadMessage::query()->sole()->kind)->toBe(StackThreadMessageKind::Result)
        ->and($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($pushedExtra)->toBeTrue();
});

it('removes the sandbox of a finished implement child once the finisher asks', function () {
    $child = outcomeChild($this);
    $run = outcomeRun($child);

    app(ChildOutcomeRecorder::class)->removeSandboxAfterTurn($child, $run, $child->tasks()->first());

    expect($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
});

it('a sandbox with commits that were not pushed stays when the finisher fails', function () {
    $child = outcomeChild($this, ['unpushed_commits_error' => 'The push was refused.']);

    app(ChildOutcomeRecorder::class)->removeSandboxAfterTurn($child, outcomeRun($child, TurnState::Failed), $child->tasks()->first());

    expect($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(StackThreadMessage::query()->sole()->kind)->toBe(StackThreadMessageKind::Failure)
        ->and(StackThreadMessage::query()->sole()->text)->toContain('Only a person can drop it');
});

it('leaves the sandbox of a taken-over child to the person', function () {
    $child = outcomeChild($this, ['taken_over_at' => now()]);

    app(ChildOutcomeRecorder::class)->removeSandboxAfterTurn($child, outcomeRun($child), $child->tasks()->first());

    expect($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('keeps the sandbox when the extra push fails', function () {
    Repository::factory()->create(['slug' => 'acme/lib', 'github_full_name' => 'acme/lib']);
    $child = outcomeChild($this);
    ThreadRepository::factory()->changes()->create(['thread_id' => $child->id, 'repo' => 'acme/lib', 'branch' => 'yak/parent/scout', 'sandbox_path' => '/workspace/extras/lib']);
    queuePushResults($this, true);
    queueExtraPush($this, false);

    app(ChildOutcomeRecorder::class)->recordFinished($child, outcomeRun($child));

    expect(StackThreadMessage::query()->sole()->kind)->toBe(StackThreadMessageKind::Failure)
        ->and($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('lists mockup artifacts in the result', function () {
    $child = outcomeChild($this, ['kind' => ThreadKind::Mockup]);
    $this->sandbox->queueExecResult(Process::result("home.html\nhome.png\n"));
    queuePushResults($this, true);

    app(ChildOutcomeRecorder::class)->recordFinished($child, outcomeRun($child, result: 'Mocked it.'));

    expect(StackThreadMessage::query()->sole()->text)->toBe("Mocked it.\n\nArtifacts: home.html, home.png");
});

it('queues a research report without touching the container', function () {
    $child = outcomeChild($this, ['kind' => ThreadKind::Research, 'branch' => null, 'sandbox_container' => null]);

    app(ChildOutcomeRecorder::class)->recordFinished($child, outcomeRun($child, result: 'The cache is keyed by user.'));

    $row = StackThreadMessage::query()->sole();

    expect($row->text)->toBe('The cache is keyed by user.')
        ->and($row->branch)->toBeNull()
        ->and($this->sandbox->calls)->toBe([]);
});

it('redacts secrets and caps the summary', function () {
    $child = outcomeChild($this, ['kind' => ThreadKind::Research, 'branch' => null]);

    app(ChildOutcomeRecorder::class)->recordFinished($child, outcomeRun($child, result: 'key sk-ant-abcdefgh12345 ' . str_repeat('x', 5000)));

    $summary = $child->fresh()->result_summary;

    expect($summary)->not->toContain('sk-ant-')->and(mb_strlen($summary))->toBe(4000);
});

it('queues an immediate failure for a guard stop, a usage limit and a crash', function (TurnState $state, ?ThreadBlockReason $reason, string $expected) {
    $child = outcomeChild($this, ['blocked_reason' => $reason]);

    app(ChildOutcomeRecorder::class)->recordFailed($child, outcomeRun($child, $state));

    $row = StackThreadMessage::query()->sole();

    expect($row->kind)->toBe(StackThreadMessageKind::Failure)
        ->and($row->queued_at)->toBeNull()
        ->and($row->delivered_at)->not->toBeNull()
        ->and($row->text)->toContain($expected)->toContain('yak/parent/scout')
        ->and(StackMessage::query()->where('thread_id', $this->parent->id)->sole()->kind)->toBe(StackMessageKind::Failure);
})->with([
    'guard stop' => [TurnState::StoppedByGuard, null, 'runaway guard'],
    'usage limit' => [TurnState::Failed, ThreadBlockReason::UsageLimit, 'usage limit'],
    'crash' => [TurnState::Failed, null, 'crashed'],
]);

it('ignores a stop-stack interrupt, a taken-over child and a stopped stack', function () {
    $recorder = app(ChildOutcomeRecorder::class);
    $child = outcomeChild($this);
    $recorder->recordFailed($child, outcomeRun($child, TurnState::Interrupted));

    $takenOver = outcomeChild($this, ['taken_over_at' => now()]);
    $recorder->recordFailed($takenOver, outcomeRun($takenOver, TurnState::Failed));
    $recorder->recordFinished($takenOver, outcomeRun($takenOver));

    $this->parent->forceFill(['stack_stopped_at' => now()])->save();
    $stopped = outcomeChild($this);
    $recorder->recordFailed($stopped->fresh(), outcomeRun($stopped, TurnState::Failed));

    expect(StackThreadMessage::query()->count())->toBe(0);
});

it('records outcomes from the turn events', function () {
    Queue::fake([FinishResearchTurnJob::class, FinishRunYakTurnJob::class]);
    $child = outcomeChild($this, ['kind' => ThreadKind::Research, 'branch' => null]);
    $run = outcomeRun($child);

    event(new TurnCompleted($run));
    event(new TurnFailed(outcomeRun($child, TurnState::Failed)));

    expect(StackThreadMessage::query()->pluck('kind')->all())->toBe([StackThreadMessageKind::Result, StackThreadMessageKind::Failure]);
});

it('notifies the owner on usage limit with generic text for a thread that read a sensitive connection', function () {
    Mail::fake();
    $owner = User::factory()->create();
    $root = readsSensitiveConnection(Thread::factory()->private($owner)->ownedByDevice()->create(['title' => 'Secret migration plan']));
    $child = Thread::factory()->child($root)->create(['name' => 'scout', 'blocked_reason' => ThreadBlockReason::UsageLimit]);
    YakTask::factory()->create(['thread_id' => $child->id]);

    app(ChildOutcomeRecorder::class)->recordFailed($child, outcomeRun($child, TurnState::Failed));

    Mail::assertSent(ThreadNoticeMail::class, fn (ThreadNoticeMail $mail): bool => $mail->hasTo($owner->email)
        && ! str_contains($mail->render(), 'Secret migration plan')
        && ! str_contains($mail->render(), 'scout'));
});

it('links the stopped sub-thread and its main thread when a usage limit is hit', function () {
    Mail::fake();
    $owner = User::factory()->create();
    $root = Thread::factory()->create(['title' => 'Tidy the exports', 'owner_user_id' => $owner->id]);
    $child = Thread::factory()->child($root)->create(['title' => 'Scout', 'blocked_reason' => ThreadBlockReason::UsageLimit]);
    YakTask::factory()->create(['thread_id' => $child->id]);

    app(ChildOutcomeRecorder::class)->recordFailed($child, outcomeRun($child, TurnState::Failed));

    $mail = Mail::sent(ThreadNoticeMail::class)->sole();
    $mail->assertHasSubject('Needs you: Tidy the exports');
    $mail->assertSeeInOrderInHtml(['Scout', route('threads.show', $child), route('threads.show', $root)]);
});

it('records an implement child result once when TurnCompleted is dispatched twice', function () {
    $child = outcomeChild($this);
    queuePushResults($this, true);
    $run = outcomeRun($child);

    event(new TurnCompleted($run));
    event(new TurnCompleted($run));

    $operations = collect($this->sandbox->calls)->where('threadId', $child->id)->pluck('operation');

    expect(StackThreadMessage::query()->where('from_thread_id', $child->id)->where('kind', StackThreadMessageKind::Result)->count())->toBe(1)
        ->and($operations->where(fn ($operation) => $operation === 'destroy')->count())->toBe(1);
});

it('records a failed child once when TurnFailed is dispatched twice', function () {
    $child = outcomeChild($this);
    $run = outcomeRun($child, TurnState::Failed);

    event(new TurnFailed($run));
    event(new TurnFailed($run));

    expect(StackThreadMessage::query()->where('from_thread_id', $child->id)->count())->toBe(1);
});

it('reports work that stopped after its turn once, and leaves a failed turn to its own report', function () {
    $child = outcomeChild($this);
    outcomeRun($child);
    $stop = TaskStop::ciStillFailing(3, ['tests'], "## tests (https://github.com/acme/web/runs/7)\nReportTest failed");

    app(ChildOutcomeRecorder::class)->recordStopped($child, $stop);
    app(ChildOutcomeRecorder::class)->recordStopped($child, $stop);

    expect(StackThreadMessage::query()->sole())
        ->kind->toBe(StackThreadMessageKind::Failure)
        ->text->toBe("Sub-thread {$child->name} stopped: Yak's change still fails the automated checks after 3 tries (failing: tests). See https://github.com/acme/web/runs/7. A person decides what happens next.");

    $failed = outcomeChild($this);
    outcomeRun($failed, TurnState::Failed);
    app(ChildOutcomeRecorder::class)->recordStopped($failed, $stop);

    expect(StackThreadMessage::query()->where('from_thread_id', $failed->id)->count())->toBe(0);
});

it('releases the claim when the recorder throws so a redispatch records', function () {
    $child = outcomeChild($this, ['kind' => ThreadKind::Research, 'branch' => null]);
    $run = outcomeRun($child);
    $real = app(ChildOutcomeRecorder::class);
    $attempts = 0;
    $recorder = Mockery::mock(ChildOutcomeRecorder::class);
    $recorder->shouldReceive('recordFinished')->andReturnUsing(function ($child, $run) use ($real, &$attempts) {
        if ($attempts++ === 0) {
            throw new RuntimeException('boom');
        }
        $real->recordFinished($child, $run);
    });
    app()->instance(ChildOutcomeRecorder::class, $recorder);

    expect(fn () => event(new TurnCompleted($run)))->toThrow(RuntimeException::class)
        ->and($run->fresh()->child_outcome_recorded_at)->toBeNull();

    event(new TurnCompleted($run));

    expect($run->fresh()->child_outcome_recorded_at)->not->toBeNull()
        ->and(StackThreadMessage::query()->where('from_thread_id', $child->id)->count())->toBe(1);
});

it('saves the result of a sub-thread without internal lines', function () {
    $child = outcomeChild($this);
    queuePushResults($this, true);

    app(ChildOutcomeRecorder::class)->recordFinished($child, outcomeRun($child, result: "Built the widget.\n\nVisual capture: done (real flow)\nGenerated with Claude Code"));

    expect($child->fresh()->result_summary)->toBe('Built the widget.')
        ->and(StackThreadMessage::query()->sole()->text)->toBe('Built the widget.');
});

it('tells the parent why the runner of a sub-thread gave up', function () {
    $child = outcomeChild($this);
    $run = outcomeRun($child, TurnState::Failed);
    $run->update(['runner_failure' => ['category' => 'claude_unavailable', 'summary' => "Claude's API was overloaded for 35 minutes.", 'detail' => 'API Error: 529 Overloaded']]);
    config(['yak.threads.failure_retries' => 0]);

    app(ChildOutcomeRecorder::class)->recordFailed($child, $run);

    expect(StackThreadMessage::query()->where('from_thread_id', $child->id)->sole()->text)
        ->toContain("failed before finishing: Claude's API was overloaded for 35 minutes. Last progress")
        ->not->toContain('stopped or crashed', 'API Error');
});
