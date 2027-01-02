<?php

use App\DataTransferObjects\TaskStop;
use App\Enums\StackMessageKind;
use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Jobs\AfterTurn\FinishResearchTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Mail\ThreadNoticeMail;
use App\Models\Repository;
use App\Models\StackMessage;
use App\Models\StackThreadMessage;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/MessagesStackHelpers.php';

/** An implement sub-thread of a device thread with a running sandbox and no automatic tries left. */
function stackNewsWorker(array $attributes = [], ?Thread $parent = null): Thread
{
    return stackNewsChild($parent ?? Thread::factory()->ownedByDevice()->create(), [
        'name' => 'scout',
        'kind' => ThreadKind::Implement,
        'branch' => 'yak/parent/scout',
        'sandbox_container' => 'yak-thread-child',
        'sandbox_state' => ThreadSandboxState::Running,
        'failure_retries' => 2,
        ...$attributes,
    ]);
}

function stackNewsResult(Thread $child, string $result = 'Built the widget.', TurnState $state = TurnState::Completed)
{
    return stackNewsRun($child, $state, ['last_result_event' => ['result' => $result]]);
}

/** Answers the git commands of a push of the primary repository, and of one extra repository with changes. */
function stackNewsGitPush(bool $succeeds, ?bool $extraSucceeds = null): void
{
    $sandbox = app(SandboxManager::class);
    $end = fn (bool $isPushed, string $head): array => [
        Process::result(exitCode: $isPushed ? 0 : 1, errorOutput: 'rejected'),
        $isPushed ? Process::result("{$head}\n") : Process::result(exitCode: 1),
    ];
    $results = [Process::result("yak/parent/scout\n"), Process::result(" M a.php\n"), Process::result("1\n"), Process::result(), Process::result(), ...$end($succeeds, 'abc123')];

    if ($extraSucceeds !== null) {
        $results = [...$results, Process::result(" M b.php\n"), Process::result("1\n"), Process::result(), Process::result("b.php\n"), Process::result(), ...$end($extraSucceeds, 'def456')];
    }

    foreach ($results as $result) {
        $sandbox->queueExecResult($result);
    }
}

function stackNewsDestroys(): int
{
    return collect(app(SandboxManager::class)->calls)->where('operation', 'destroy')->count();
}

it('queues the result of a pushed sub-thread with its branch, without internal lines, and keeps the sandbox for the finisher', function (): void {
    $child = stackNewsWorker();
    stackNewsGitPush(true);

    app(ChildOutcomeRecorder::class)->recordFinished($child, stackNewsResult($child, "Built the widget.\n\nVisual capture: done (real flow)\nGenerated with Claude Code"));

    expect(StackThreadMessage::query()->sole())
        ->kind->toBe(StackThreadMessageKind::Result)
        ->branch->toBe('yak/parent/scout')
        ->text->toBe('Built the widget.')
        ->queued_at->not->toBeNull()
        ->and($child->fresh()->result_summary)->toBe('Built the widget.')
        ->and($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(stackNewsDestroys())->toBe(0)
        ->and(StackMessage::query()->where('thread_id', $child->parent_thread_id)->sole()->kind)->toBe(StackMessageKind::Result);
});

it('reports a failure and keeps the sandbox when a push fails', function (bool $primary, ?bool $extra): void {
    $child = stackNewsWorker();

    if ($extra !== null) {
        Repository::factory()->create(['slug' => 'acme/lib', 'github_full_name' => 'acme/lib']);
        ThreadRepository::factory()->changes()->create(['thread_id' => $child->id, 'repo' => 'acme/lib', 'branch' => 'yak/parent/scout', 'sandbox_path' => '/workspace/extras/lib']);
    }
    stackNewsGitPush($primary, $extra);

    app(ChildOutcomeRecorder::class)->recordFinished($child, stackNewsResult($child));

    expect(StackThreadMessage::query()->sole())
        ->kind->toBe(StackThreadMessageKind::Failure)
        ->text->toContain('could not be pushed')
        ->and($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(stackNewsDestroys())->toBe(0);
})->with([
    'primary repository' => [false, null],
    'extra repository' => [true, false],
]);

it('pushes a changed extra repository too before it queues the result', function (): void {
    $child = stackNewsWorker();
    ThreadRepository::factory()->changes()->create(['thread_id' => $child->id, 'repo' => 'acme/lib', 'branch' => 'yak/parent/scout', 'sandbox_path' => '/workspace/extras/lib']);
    stackNewsGitPush(true, true);

    app(ChildOutcomeRecorder::class)->recordFinished($child, stackNewsResult($child));

    $commands = collect(app(SandboxManager::class)->calls)->pluck('arguments.command')->filter();
    expect(StackThreadMessage::query()->sole()->kind)->toBe(StackThreadMessageKind::Result)
        ->and($commands->contains(fn (array $command): bool => in_array('/workspace/extras/lib', $command, true)))->toBeTrue();
});

it('removes the sandbox after the turn unless a person or unpushed commits need it', function (array $attributes, ThreadSandboxState $expected, ?string $failure): void {
    $child = stackNewsWorker($attributes);

    app(ChildOutcomeRecorder::class)->removeSandboxAfterTurn($child, stackNewsResult($child), $child->tasks()->first());

    expect($child->fresh()->sandbox_state)->toBe($expected)
        ->and(StackThreadMessage::query()->where('kind', StackThreadMessageKind::Failure)->value('text'))->when($failure === null, fn ($text) => $text->toBeNull(), fn ($text) => $text->toContain($failure));
})->with([
    'finished' => [[], ThreadSandboxState::Destroyed, null],
    'taken over' => [['taken_over_at' => '2026-12-01 10:00:00'], ThreadSandboxState::Running, null],
    'unpushed commits' => [['unpushed_commits_error' => 'The push was refused.'], ThreadSandboxState::Running, 'Only a person can drop it'],
]);

it('lists the mockup files in the result', function (): void {
    $child = stackNewsWorker(['kind' => ThreadKind::Mockup]);
    app(SandboxManager::class)->queueExecResult(Process::result("home.html\nhome.png\n"));
    stackNewsGitPush(true);

    app(ChildOutcomeRecorder::class)->recordFinished($child, stackNewsResult($child, 'Mocked it.'));

    expect(StackThreadMessage::query()->sole()->text)->toBe("Mocked it.\n\nArtifacts: home.html, home.png");
});

it('queues a research report without the container, without secrets and at most 4000 characters long', function (): void {
    $child = stackNewsWorker(['kind' => ThreadKind::Research, 'branch' => null, 'sandbox_container' => null]);

    app(ChildOutcomeRecorder::class)->recordFinished($child, stackNewsResult($child, 'key sk-ant-abcdefgh12345 ' . str_repeat('x', 5000)));

    $summary = $child->fresh()->result_summary;
    expect($summary)->not->toContain('sk-ant-')
        ->and(mb_strlen($summary))->toBe(4000)
        ->and(StackThreadMessage::query()->sole())->text->toBe($summary)->branch->toBeNull()
        ->and(app(SandboxManager::class)->calls)->toBe([]);
});

it('tells the parent at once why a sub-thread failed', function (TurnState $state, ?ThreadBlockReason $reason, ?array $runnerFailure, string $expected): void {
    $child = stackNewsWorker(['blocked_reason' => $reason]);
    $run = stackNewsResult($child, 'Push refused for ' . 'sk-ant-' . str_repeat('a', 12), $state);
    $run->update(['runner_failure' => $runnerFailure]);

    app(ChildOutcomeRecorder::class)->recordFailed($child, $run);

    expect(StackThreadMessage::query()->sole())
        ->kind->toBe(StackThreadMessageKind::Failure)
        ->queued_at->toBeNull()
        ->delivered_at->not->toBeNull()
        ->text->toContain($expected, 'Its branch is yak/parent/scout.')
        ->text->not->toContain('API Error')
        ->and(StackMessage::query()->where('thread_id', $child->parent_thread_id)->sole()->kind)->toBe(StackMessageKind::Failure);
})->with([
    'error result' => [TurnState::Completed, null, null, 'stopped with an error: Push refused for [redacted].'],
    'guard stop' => [TurnState::StoppedByGuard, null, null, 'was stopped by the runaway guard'],
    'usage limit' => [TurnState::Failed, ThreadBlockReason::UsageLimit, null, 'hit its Claude usage limit'],
    'crash' => [TurnState::Failed, null, null, 'failed before finishing; its runner stopped or crashed'],
    'runner gave up' => [TurnState::Failed, null, ['category' => 'claude_unavailable', 'summary' => "Claude's API was overloaded for 35 minutes.", 'detail' => 'API Error: 529 Overloaded'], "failed before finishing: Claude's API was overloaded for 35 minutes. Last progress"],
]);

it('says how often a failed sub-thread was started again', function (int $tries, string $expected): void {
    config(['yak.threads.failure_retries' => $tries]);
    $child = stackNewsWorker(['failure_retries' => $tries]);

    app(ChildOutcomeRecorder::class)->recordFailed($child, stackNewsResult($child, state: TurnState::Failed));

    expect(StackThreadMessage::query()->sole()->text)->toContain($expected);
})->with([
    'once' => [1, 'Yak started it again 1 time, so a person decides what happens next.'],
    'twice' => [2, 'Yak started it again 2 times, so a person decides what happens next.'],
]);

it('records nothing for an interrupted turn, a sub-thread a person took over or a stopped stack', function (): void {
    $recorder = app(ChildOutcomeRecorder::class);
    $child = stackNewsWorker();
    $recorder->recordFailed($child, stackNewsResult($child, state: TurnState::Interrupted));

    $takenOver = stackNewsWorker(['taken_over_at' => now()]);
    $recorder->recordFailed($takenOver, stackNewsResult($takenOver, state: TurnState::Failed));
    $recorder->recordFinished($takenOver, stackNewsResult($takenOver));

    $stopped = stackNewsWorker(parent: Thread::factory()->ownedByDevice()->create(['stack_stopped_at' => now()]));
    $recorder->recordFailed($stopped, stackNewsResult($stopped, state: TurnState::Failed));
    $recorder->recordStartFailed($stopped, 'No server.');

    expect(StackThreadMessage::query()->count())->toBe(0);
});

it('records each end of a turn once from the turn events', function (): void {
    Queue::fake([FinishResearchTurnJob::class, FinishRunYakTurnJob::class]);
    $child = stackNewsWorker(['kind' => ThreadKind::Research, 'branch' => null]);
    $finished = stackNewsResult($child);
    $failed = stackNewsResult($child, state: TurnState::Failed);

    event(new TurnCompleted($finished));
    event(new TurnCompleted($finished));
    event(new TurnFailed($failed));
    event(new TurnFailed($failed));

    expect(StackThreadMessage::query()->orderBy('id')->pluck('kind')->all())->toBe([StackThreadMessageKind::Result, StackThreadMessageKind::Failure]);
});

it('records the outcome on a new try when the recorder threw', function (): void {
    Queue::fake([FinishResearchTurnJob::class, FinishRunYakTurnJob::class]);
    $child = stackNewsWorker(['kind' => ThreadKind::Research, 'branch' => null]);
    $run = stackNewsResult($child);
    $recorder = app(ChildOutcomeRecorder::class);
    $broken = Mockery::mock(ChildOutcomeRecorder::class);
    $broken->shouldReceive('recordFinished')->once()->andThrow(new RuntimeException('boom'));
    app()->instance(ChildOutcomeRecorder::class, $broken);

    expect(fn () => event(new TurnCompleted($run)))->toThrow(RuntimeException::class)
        ->and($run->fresh()->child_outcome_recorded_at)->toBeNull();

    app()->instance(ChildOutcomeRecorder::class, $recorder);
    event(new TurnCompleted($run));

    expect($run->fresh()->child_outcome_recorded_at)->not->toBeNull()
        ->and(StackThreadMessage::query()->count())->toBe(1);
});

it('reports work that stopped after its turn once, and leaves a failed turn to its own report', function (): void {
    $asker = User::factory()->create();
    $child = stackNewsWorker();
    ThreadTurnMessage::factory()->create(['task_run_id' => stackNewsResult($child)->id, 'kind' => TurnMessageKind::Prompt, 'author_user_id' => $asker->id]);
    $this->mock(ThreadPush::class)->shouldReceive('send')->once()
        ->withArgs(fn (PushEvent $event, Thread $root, array $people, string $body): bool => $event === PushEvent::NeedsYou && $people[0]->is($asker) && $body === 'Sub-thread scout failed and needs you.');
    $stop = TaskStop::ciStillFailing(3, ['tests'], "## tests (https://github.com/acme/web/runs/7)\nReportTest failed");

    app(ChildOutcomeRecorder::class)->recordStopped($child, $stop);
    app(ChildOutcomeRecorder::class)->recordStopped($child, $stop);

    expect(StackThreadMessage::query()->sole())
        ->kind->toBe(StackThreadMessageKind::Failure)
        ->text->toBe("Sub-thread scout stopped: Yak's change still fails CI after 3 tries (failing: tests). See https://github.com/acme/web/runs/7. A person decides what happens next.");

    $failed = stackNewsWorker();
    stackNewsResult($failed, state: TurnState::Failed);
    app(ChildOutcomeRecorder::class)->recordStopped($failed, $stop);

    expect(StackThreadMessage::query()->where('from_thread_id', $failed->id)->count())->toBe(0);
});

it('tells the new owner about a failed sub-thread once its asker handed the thread on', function (): void {
    [$asker, $owner] = User::factory()->count(2)->create();
    $child = stackNewsWorker();
    $child->rootThread()->update(['owner_user_id' => $owner->id, 'former_owner_ids' => [$asker->id]]);
    ThreadTurnMessage::factory()->create(['task_run_id' => stackNewsResult($child)->id, 'kind' => TurnMessageKind::Prompt, 'author_user_id' => $asker->id]);
    $this->mock(ThreadPush::class)->shouldReceive('send')->once()->withArgs(fn (PushEvent $event, Thread $root, array $people): bool => array_column($people, 'id') === [$owner->id]);

    app(ChildOutcomeRecorder::class)->recordStopped(Thread::query()->findOrFail($child->id), TaskStop::ciStillFailing(3, ['tests'], 'ReportTest failed'));
});

it('tells the parent that a sub-thread could not start, and that a held one was published', function (): void {
    $child = stackNewsWorker();

    app(ChildOutcomeRecorder::class)->recordStartFailed($child, 'No room for sk-ant-abcdefgh12345');
    app(ChildOutcomeRecorder::class)->recordPublished($child);

    [$failure, $published] = StackThreadMessage::query()->orderBy('id')->get()->all();
    expect($failure->text)->toStartWith('Sub-thread scout could not start: No room for ')
        ->and($failure->text)->not->toContain('sk-ant-')
        ->and($published->text)->toBe('The owner published the work of sub-thread scout. Its branch is on GitHub now.')
        ->and($published->branch)->toBe('yak/parent/scout');
});

it('mails the owner about a usage limit with links to the sub-thread and its main thread', function (): void {
    Mail::fake();
    $root = Thread::factory()->create(['title' => 'Tidy the exports', 'owner_user_id' => User::factory()->create()->id]);
    $child = stackNewsChild($root, ['title' => 'Scout', 'blocked_reason' => ThreadBlockReason::UsageLimit]);

    app(ChildOutcomeRecorder::class)->recordFailed($child, stackNewsRun($child, TurnState::Failed));

    $mail = Mail::sent(ThreadNoticeMail::class)->sole();
    $mail->assertHasSubject('Needs you: Tidy the exports');
    $mail->assertSeeInOrderInHtml(['Scout', route('threads.show', $child), route('threads.show', $root)]);
});

it('keeps the title and the names out of the usage limit mail of a private thread that read sensitive data', function (): void {
    Mail::fake();
    $owner = User::factory()->create();
    $root = readsSensitiveConnection(Thread::factory()->private($owner)->ownedByDevice()->create(['title' => 'Secret migration plan']));
    $child = stackNewsChild($root, ['name' => 'scout', 'title' => 'Scout the tables', 'blocked_reason' => ThreadBlockReason::UsageLimit]);

    app(ChildOutcomeRecorder::class)->recordFailed($child, stackNewsRun($child, TurnState::Failed));

    $mail = Mail::sent(ThreadNoticeMail::class)->sole();
    expect($mail->hasTo($owner->email))->toBeTrue()
        ->and($mail->envelope()->subject)->toBe('A private thread needs you');
    $mail->assertDontSeeInHtml('Secret migration plan');
    $mail->assertDontSeeInHtml('Scout the tables');
    $mail->assertDontSeeInHtml('scout');
});
