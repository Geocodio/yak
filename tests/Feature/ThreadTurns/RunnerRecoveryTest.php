<?php

use App\Channels\GitHub\AppService;
use App\Contracts\SandboxShell;
use App\Enums\RunnerState;
use App\Enums\StepHoldAnswer;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSource;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\RestartSandboxAfterOutOfMemoryJob;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadSession;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ThreadConnections;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\RunnerRecovery;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadShell;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnFinisher;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery\MockInterface;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';

/**
 * A thread whose runner is gone in the middle of a turn, with the commands mocked.
 *
 * @param  array<string, mixed>  $runAttributes
 * @return array{0: Thread, 1: TaskRun, 2: MockInterface}
 */
function threadTurnsLostRunner(array $runAttributes = [], TurnMessageState $promptState = TurnMessageState::Started): array
{
    [$thread, $run] = runningTurnFor(['prompt_uuid' => '00000000-0000-4000-8000-000000000002', 'prompt' => 'Do the thing', 'recorded_cost_usd' => 0.5, ...$runAttributes]);
    $thread->forceFill(['runner_state' => RunnerState::None, 'append_system_prompt' => 'Be brief.'])->save();
    ThreadSession::factory()->create(['thread_id' => $thread->id, 'session_id' => 'session-1']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => '00000000-0000-4000-8000-000000000002', 'state' => $promptState]);

    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldReceive('revokePlaceholder')->byDefault();
    app()->instance(ThreadCommands::class, $commands);

    return [$thread, $run, $commands];
}

it('resumes and sends the continuation when the prompt had started', function () {
    [$thread, $run, $commands] = threadTurnsLostRunner();
    $commands->shouldReceive('kill')->once()->ordered();
    $commands->shouldReceive('startRunner')->once()->ordered()->with(Mockery::on(fn ($given) => $given->is($thread)), Mockery::any(), 'session-1', 'Be brief.');
    $commands->shouldReceive('turn')->once()->ordered()->with(Mockery::any(), Mockery::type('string'), RunnerRecovery::CONTINUATION_TEXT);

    app(RunnerRecovery::class)->recover($thread);

    $continuation = ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('uuid', '!=', '00000000-0000-4000-8000-000000000002')->first();

    expect($continuation->kind)->toBe(TurnMessageKind::Prompt)
        ->and($continuation->state)->toBe(TurnMessageState::Sent)
        ->and(ThreadTurnMessage::query()->where('uuid', '00000000-0000-4000-8000-000000000002')->value('state'))->toBe(TurnMessageState::Cancelled)
        ->and((float) $run->refresh()->recorded_cost_usd)->toBe(0.5)
        ->and($run->restart_count)->toBe(1)
        ->and($run->turn_state)->toBe(TurnState::Running);
});

it('re-sends an unstarted prompt with its uuid', function () {
    [$thread, , $commands] = threadTurnsLostRunner(promptState: TurnMessageState::Queued);
    $commands->shouldReceive('kill')->once();
    $commands->shouldReceive('startRunner')->once();
    $commands->shouldReceive('turn')->once()->with(Mockery::any(), '00000000-0000-4000-8000-000000000002', 'Do the thing');

    app(RunnerRecovery::class)->recover($thread);

    expect(ThreadTurnMessage::query()->count())->toBe(1);
});

it('re-sends the files of a prompt that Claude has not read in this session', function (bool $startsOver, TurnMessageState $promptState) {
    Storage::fake('artifacts')->put('attachments/a/shot.png', 'png');
    $shell = Mockery::mock(SandboxShell::class);
    $shell->shouldReceive('run')->andReturn(Mockery::mock(ProcessResult::class, ['failed' => false]));
    $shell->shouldReceive('pushFile')->once();
    app()->bind(ThreadShell::class, fn () => $shell);
    [$thread, $run, $commands] = threadTurnsLostRunner(promptState: $promptState);
    $thread->forceFill(['fresh_session_pending' => $startsOver])->save();
    $file = TaskAttachment::factory()->create(['yak_task_id' => $run->yak_task_id, 'thread_turn_message_id' => ThreadTurnMessage::query()->sole()->id, 'disk_path' => 'attachments/a/shot.png', 'original_name' => 'shot.png']);
    $commands->shouldReceive('kill', 'startRunner');
    $commands->shouldReceive('turn')->once()->withArgs(fn (Thread $given, string $uuid, string $text): bool => str_contains($text, 'Do the thing') && str_contains($text, "/home/yak/attachments/{$file->id}/shot.png"));

    app(RunnerRecovery::class)->recover($thread);
})->with([
    'an unread prompt' => [false, TurnMessageState::Sent],
    'a new session in the middle of the turn' => [true, TurnMessageState::Started],
]);

it('re-sends unstarted steers with original uuids and skips started ones', function () {
    [$thread, $run, $commands] = threadTurnsLostRunner();
    $root = YakTask::factory()->create();
    $priya = User::factory()->create(['name' => 'Priya Nair']);

    foreach (['00000000-0000-4000-8000-000000000007' => TurnMessageState::Sent, '00000000-0000-4000-8000-000000000008' => TurnMessageState::Queued, '00000000-0000-4000-8000-000000000009' => TurnMessageState::Started] as $uuid => $state) {
        $pending = PendingSteeringMessage::create(['root_task_id' => $root->id, 'text' => "text of {$uuid}", 'source' => 'thread', 'mode' => 'steer', 'uuid' => $uuid, 'author_name' => 'Priya Nair', 'author_user_id' => $priya->id]);
        ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'uuid' => $uuid, 'state' => $state, 'pending_steering_message_id' => $pending->id]);
    }

    $commands->shouldReceive('kill')->once();
    $commands->shouldReceive('startRunner')->once();
    $commands->shouldReceive('steer')->once()->with(Mockery::any(), '00000000-0000-4000-8000-000000000007', "[Yak: steer from Priya Nair]\n\ntext of 00000000-0000-4000-8000-000000000007");
    $commands->shouldReceive('steer')->once()->with(Mockery::any(), '00000000-0000-4000-8000-000000000008', "[Yak: steer from Priya Nair]\n\ntext of 00000000-0000-4000-8000-000000000008");
    $commands->shouldReceive('turn')->once();

    app(RunnerRecovery::class)->recover($thread);

    expect(ThreadTurnMessage::query()->where('uuid', '00000000-0000-4000-8000-000000000009')->value('state'))->toBe(TurnMessageState::Cancelled);
});

it('keeps a steer for the next recovery when the server of the sandbox does not answer', function () {
    [$thread, $run, $commands] = threadTurnsLostRunner();
    $thread->forceFill(['sandbox_host' => 'runner-1'])->save();
    $uuid = (string) Str::uuid();
    $pending = PendingSteeringMessage::create(['root_task_id' => YakTask::factory()->create()->id, 'text' => 'Go on.', 'source' => 'thread', 'mode' => 'steer', 'uuid' => $uuid]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'uuid' => $uuid, 'state' => TurnMessageState::Sent, 'pending_steering_message_id' => $pending->id]);
    // The server answers when the recovery starts, and goes silent before the runner is there.
    reachableServer('runner-1');
    $commands->shouldReceive('kill', 'turn');
    $commands->shouldReceive('startRunner')->once()->andReturnUsing(fn () => app('test.reachable-servers')->offsetUnset('broker:host@runner-1'));
    $commands->shouldNotReceive('steer');

    app(RunnerRecovery::class)->recover($thread);

    expect(ThreadTurnMessage::query()->where('uuid', $uuid)->value('state'))->toBe(TurnMessageState::Sent);
});

it('fails the turn past the restart cap', function () {
    Event::fake([TurnFailed::class]);
    config(['yak.threads.runner_restart_cap' => 2]);
    [$thread, $run, $commands] = threadTurnsLostRunner(['restart_count' => 2]);
    $commands->shouldNotReceive('startRunner');
    $events = [];

    app(RunnerRecovery::class)->recover($thread, $events);
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed);
    Event::assertDispatchedTimes(TurnFailed::class, 1);
});

it('waits for the backoff before restarting', function () {
    [$thread, $run, $commands] = threadTurnsLostRunner();
    $commands->shouldReceive('kill', 'startRunner', 'turn')->once();

    app(RunnerRecovery::class)->recover($thread);
    $thread->save();

    $thread->forceFill(['runner_state' => RunnerState::None])->save();
    app(RunnerRecovery::class)->recoverDue();

    expect($run->refresh()->restart_count)->toBe(1);

    $commands->shouldReceive('kill', 'startRunner', 'turn')->once();
    $this->travel(3)->seconds();
    app(RunnerRecovery::class)->recoverDue();

    expect($run->refresh()->restart_count)->toBe(2);
});

it('restarts only for the current generation', function () {
    [$thread, $run, $commands] = threadTurnsLostRunner();
    $thread->forceFill(['runner_generation' => 2, 'runner_state' => RunnerState::Busy])->save();
    $commands->shouldNotReceive('startRunner');

    replayRunnerFixture($thread, 'runner-exit-mid-turn');

    expect($run->refresh()->restart_count)->toBe(0)
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::Busy);
});

it('recovers from a runner-exit fixture of the current generation', function () {
    [$thread, $run, $commands] = threadTurnsLostRunner();
    $commands->shouldReceive('kill')->once();
    $commands->shouldReceive('startRunner')->once();
    $commands->shouldReceive('turn')->once();

    replayRunnerFixture($thread, 'runner-exit-mid-turn');

    expect($run->refresh()->restart_count)->toBe(1);
});

/**
 * Recovers a turn whose prompt had started and returns the continuation uuid.
 */
function threadTurnsRecoverStarted(Thread $thread, TaskRun $run, MockInterface $commands): string
{
    $commands->shouldReceive('kill', 'startRunner', 'turn')->once();
    ThreadTurns::trackUuid($run, '00000000-0000-4000-8000-000000000002');
    $tracker = ThreadTurns::trackerFor($run->refresh());
    $tracker->apply(['type' => 'command_lifecycle', 'command_uuid' => '00000000-0000-4000-8000-000000000002', 'state' => 'started'], CarbonImmutable::now());
    $run->forceFill(['tracker_state' => json_encode($tracker->state())])->save();

    app(RunnerRecovery::class)->recover($thread);
    $thread->save();

    return (string) ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('uuid', '!=', '00000000-0000-4000-8000-000000000002')->value('uuid');
}

it('ends a recovered turn through the grace window', function () {
    Event::fake([TurnCompleted::class]);
    [$thread, $run, $commands] = threadTurnsLostRunner();
    $thread->forceFill(['runner_state' => RunnerState::Busy])->save();
    $continuation = threadTurnsRecoverStarted($thread, $run, $commands);
    $thread->forceFill(['runner_state' => RunnerState::Busy])->save();

    pushRunnerLine($thread, 1, ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'session_id' => 'session-1']);
    pushRunnerLine($thread, 2, ['type' => 'command_lifecycle', 'command_uuid' => $continuation, 'state' => 'completed']);
    $this->travel(31)->seconds();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed);
    Event::assertDispatchedTimes(TurnCompleted::class, 1);
});

it('does not end a recovered turn before the continuation completes', function () {
    [$thread, $run, $commands] = threadTurnsLostRunner();
    threadTurnsRecoverStarted($thread, $run, $commands);
    $thread->forceFill(['runner_state' => RunnerState::Busy])->save();

    pushRunnerLine($thread, 1, ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'session_id' => 'session-1']);
    $this->travel(31)->seconds();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Running);
});

/**
 * The result line Claude Code sends when Yak's auth proxy refuses the runner's placeholder.
 *
 * @return array<string, mixed>
 */
function threadTurnsRefusedLine(): array
{
    return ['type' => 'result', 'subtype' => 'success', 'is_error' => true, 'api_error_status' => 403, 'api_error' => 'request_forbidden', 'result' => 'API Error: 403 unknown placeholder', 'session_id' => 'session-1'];
}

it('restarts the runner with a fresh placeholder when the auth proxy refuses it', function () {
    [$thread, $run, $commands] = threadTurnsLostRunner();
    $commands->shouldReceive('kill')->once()->ordered();
    $commands->shouldReceive('startRunner')->once()->ordered();
    $commands->shouldReceive('turn')->once()->ordered()->with(Mockery::any(), Mockery::type('string'), RunnerRecovery::CONTINUATION_TEXT);
    $commands->shouldNotReceive('interrupt');

    pushRunnerLine($thread, 1, threadTurnsRefusedLine());

    $run->refresh();
    expect($run->turn_state)->toBe(TurnState::Running)
        ->and($run->restart_count)->toBe(1)
        ->and($run->runner_errors[0]['error'])->toBe(RunnerRecovery::REFUSED_CREDENTIALS)
        ->and($thread->refresh()->blocked_reason)->toBeNull()
        ->and($thread->claudeAccount?->refresh()->status->value)->not->toBe('invalid');
});

it('fails the turn in plain words when the fresh placeholder is refused too', function () {
    Event::fake([TurnFailed::class]);
    [$thread, $run, $commands] = threadTurnsLostRunner(['restart_count' => 1, 'runner_errors' => [['at' => now()->toIso8601String(), 'error' => RunnerRecovery::REFUSED_CREDENTIALS]]]);
    $commands->shouldReceive('kill')->once();
    $commands->shouldNotReceive('startRunner');

    pushRunnerLine($thread, 1, threadTurnsRefusedLine());

    $run->refresh();
    expect($run->turn_state)->toBe(TurnState::Failed)
        ->and($run->runner_failure['category'])->toBe('proxy_rejected')
        ->and($run->runner_failure['summary'])->toBe('Claude refused the credentials Yak gave this thread, also after Yak restarted it with fresh ones.');
});

/**
 * A turn that Claude refused once already, after the given earlier turns of the thread.
 *
 * @param  list<array<string, mixed>>  $earlierTurns  oldest first
 * @param  array<string, mixed>  $runAttributes
 * @return array{0: Thread, 1: TaskRun, 2: MockInterface}
 */
function onceRefusedTurnAfter(array $earlierTurns, TurnMessageState $promptState = TurnMessageState::Queued, array $runAttributes = []): array
{
    [$thread, $lost, $commands] = threadTurnsLostRunner(['restart_count' => 1, 'runner_errors' => [['at' => now()->subMinutes(10)->toIso8601String(), 'error' => RunnerRecovery::REFUSED_CREDENTIALS]], ...$runAttributes]);
    ThreadTurnMessage::query()->where('task_run_id', $lost->id)->delete();
    $run = $lost->replicate();
    $lost->delete();

    // The earlier turns need the lower ids, so the running one is stored again after them.
    foreach ($earlierTurns as $attributes) {
        TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $run->yak_task_id, 'claude_account_id' => $run->claude_account_id, 'turn_state' => TurnState::Completed, 'finished_at' => now(), 'assistant_turns' => 3, 'prompt' => 'Add the header', 'last_result_event' => ['result' => 'The header is there.'], ...$attributes]);
    }

    $run->save();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => $run->prompt_uuid, 'state' => $promptState]);

    return [$thread, $run, $commands];
}

it('starts a new session with a copy of the messages when Claude refuses the old one on the account of a switch', function (Closure $earlierTurns) {
    [$thread, $run, $commands] = onceRefusedTurnAfter($earlierTurns());
    $commands->shouldReceive('kill')->once();
    $commands->shouldReceive('startRunner')->once()->withArgs(fn (Thread $started, ClaudeAccount $account, ?string $session): bool => $session === null);
    $sent = null;
    $commands->shouldReceive('turn')->once()->withArgs(function (Thread $started, string $uuid, string $text) use (&$sent): bool {
        $sent = $text;

        return true;
    });

    pushRunnerLine($thread, 1, threadTurnsRefusedLine());

    expect($sent)->toContain('Add the header')->toContain('The header is there.')->toContain('Do the thing')
        ->and($run->refresh()->turn_state)->toBe(TurnState::Running)
        ->and($thread->refresh()->fresh_session_pending)->toBeFalse()
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('payload->kind', 'account.started_over')->sole()->payload['text'])->toBe($run->claudeAccount->teamName());
})->with([
    'worked on another account' => [fn () => [['claude_account_id' => ClaudeAccount::factory()->create()->id]]],
    'an account that was deleted' => [fn () => [['claude_account_id' => null]]],
    'a first turn on the new account that was refused' => [fn () => [['claude_account_id' => ClaudeAccount::factory()->create()->id], ['turn_state' => TurnState::Failed, 'assistant_turns' => 1, 'last_result_event' => threadTurnsRefusedLine()]]],
]);

it('sends the copy as a continuation when Claude had started the refused prompt', function () {
    [$thread, $run, $commands] = onceRefusedTurnAfter([['claude_account_id' => ClaudeAccount::factory()->create()->id]], TurnMessageState::Started);
    $commands->shouldReceive('kill', 'startRunner')->once();
    $commands->shouldReceive('turn')->once()->withArgs(fn (Thread $started, string $uuid, string $text): bool => $uuid !== $run->prompt_uuid && str_contains($text, 'The header is there.') && str_contains($text, 'Do the thing'));

    pushRunnerLine($thread, 1, threadTurnsRefusedLine());

    expect($run->refresh()->turn_state)->toBe(TurnState::Running)
        ->and(ThreadTurnMessage::query()->where('uuid', $run->prompt_uuid)->value('state'))->toBe(TurnMessageState::Cancelled);
});

it('still starts a new session when the server of the sandbox goes silent during the first try', function () {
    [$thread, $run, $commands] = onceRefusedTurnAfter([['claude_account_id' => ClaudeAccount::factory()->create()->id]]);
    $thread->forceFill(['sandbox_host' => 'runner-1'])->save();
    reachableServer('runner-1');
    $sessions = [];
    $commands->shouldReceive('kill', 'turn');
    $commands->shouldReceive('startRunner')->twice()->andReturnUsing(function (Thread $started, ClaudeAccount $account, ?string $session) use (&$sessions): void {
        $sessions[] = $session;

        if (count($sessions) === 1) {
            app('test.reachable-servers')->offsetUnset('broker:host@runner-1');
        }
    });

    app(RunnerRecovery::class)->recoverFromRefusedCredentials($thread);
    $this->travel(1)->minutes();
    reachableServer('runner-1');
    app(RunnerRecovery::class)->recover($thread);

    expect($sessions)->toBe([null, null])
        ->and($thread->fresh_session_pending)->toBeFalse();
});

it('fails on the second refusal when the earlier turns worked on the same account', function () {
    [$thread, $run, $commands] = onceRefusedTurnAfter([['claude_account_id' => ClaudeAccount::factory()->create()->id], []]);
    $commands->shouldReceive('kill')->once();
    $commands->shouldNotReceive('startRunner');

    pushRunnerLine($thread, 1, threadTurnsRefusedLine());

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($thread->refresh()->fresh_session_pending)->toBeFalse();
});

it('leaves the choice of the next session as it was when the restart cap ends the turn instead of starting over', function (bool $isResetPending) {
    config(['yak.threads.runner_restart_cap' => 1]);
    [$thread, $run, $commands] = onceRefusedTurnAfter([['claude_account_id' => ClaudeAccount::factory()->create()->id]]);
    $thread->forceFill(['fresh_session_pending' => $isResetPending])->save();
    $commands->shouldNotReceive('startRunner');
    $commands->shouldIgnoreMissing();

    pushRunnerLine($thread, 1, threadTurnsRefusedLine());

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($thread->refresh()->fresh_session_pending)->toBe($isResetPending)
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('payload->kind', 'account.started_over')->exists())->toBeFalse();
})->with(['no reset' => [false], 'after a reset of the settings' => [true]]);

it('leaves the restart to the backoff when the auth proxy refuses during it', function () {
    [$thread, $run, $commands] = threadTurnsLostRunner(['restart_count' => 1]);
    $thread->forceFill(['runner_state' => RunnerState::Busy, 'runner_restart_at' => now()->addSeconds(2)])->save();
    $commands->shouldNotReceive('startRunner');

    pushRunnerLine($thread, 1, threadTurnsRefusedLine());

    expect($run->refresh()->turn_state)->toBe(TurnState::Running)
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::None);

    $commands->shouldReceive('kill', 'startRunner', 'turn')->once();
    $this->travel(3)->seconds();
    app(RunnerRecovery::class)->recoverDue();

    expect($run->refresh()->restart_count)->toBe(2)
        ->and($run->turn_state)->toBe(TurnState::Running);
});

it('ends the turn without a restart while a step is held or a typed reply to it is still unsent', function (array $hold, bool $isStillOpen) {
    [$thread, $run, $commands] = threadTurnsLostRunner();
    StepHold::factory()->create(['thread_id' => $thread->id, ...$hold]);
    $commands->shouldReceive('kill')->once();
    $commands->shouldNotReceive('startRunner');
    $commands->shouldNotReceive('turn');
    $commands->shouldNotReceive('steer');
    $commands->shouldReceive('releaseSlot', 'syncSession')->zeroOrMoreTimes();

    app(RunnerRecovery::class)->recover($thread);

    expect($run->refresh()->turn_state)->toBe(TurnState::Interrupted)
        // The caller saves this model, so the state on it is the one that counts.
        ->and($thread->runner_state)->toBe(RunnerState::None)
        ->and(StepHold::isOpenIn($thread->id))->toBe($isStillOpen)
        ->and(StepHold::query()->where('thread_id', $thread->id)->whereNull('reply_sent_at')->exists())->toBeTrue();
})->with([
    'held' => [[], true],
    'typed reply not sent' => [fn () => ['answer' => StepHoldAnswer::Replied, 'answered_at' => now(), 'reply_sent_at' => null], false],
]);

it('starts the answer to a held step that a lost runner had not read as the next turn', function () {
    [$thread, $run, $commands] = threadTurnsLostRunner();
    YakTask::query()->whereKey($run->yak_task_id)->update(['thread_id' => $thread->id]);
    $repository = Repository::factory()->create(['slug' => $thread->repo]);
    $dana = User::factory()->create(['name' => 'Dana Lee', 'github_id' => 101]);
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $dana), 'write');
    $answer = PendingSteeringMessage::create(['root_task_id' => $run->yak_task_id, 'text' => 'Go on.', 'source' => 'thread', 'mode' => 'steer', 'uuid' => (string) Str::uuid(), 'author_name' => 'Dana Lee', 'author_user_id' => $dana->id, 'intent' => StepHolds::ANSWER_INTENT]);
    $hold = StepHold::factory()->create(['thread_id' => $thread->id, 'answer' => StepHoldAnswer::AllowOnce, 'answered_by_user_id' => $dana->id, 'answered_at' => now(), 'reply_message_uuid' => $answer->uuid]);
    $answer->update(['answers_hold_ids' => [$hold->id]]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'uuid' => $answer->uuid, 'state' => TurnMessageState::Sent, 'pending_steering_message_id' => $answer->id]);
    $commands->shouldReceive('kill', 'startRunner', 'turn', 'releaseSlot', 'syncSession')->byDefault();
    $events = [];

    app(RunnerRecovery::class)->recover($thread, $events);
    $thread->save();
    app(TurnFinisher::class)->dispatch($events);

    $next = $thread->runs()->latest('id')->first();
    expect($run->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($next->id)->not->toBe($run->id)
        ->and($next->prompt)->toContain('Go on.')
        ->and($hold->refresh()->answer)->toBe(StepHoldAnswer::AllowOnce);
});

it('restarts a runner with its connections after the write access went stale, without asking GitHub under the thread lock', function () {
    Queue::fake([RefreshRemoteReadJob::class]);
    [$thread, , $commands] = threadTurnsLostRunner();
    $repository = Repository::factory()->public()->create(['slug' => $thread->repo]);
    $dana = User::factory()->create(['github_id' => 101]);
    $thread->forceFill(['source' => ThreadSource::Dashboard, 'owner_user_id' => $dana->id])->save();
    DB::table('threads')->where('id', $thread->id)->update(['has_public_repo_limits' => true]);
    $thread->refresh();
    ThreadTurnMessage::query()->update(['source' => 'thread', 'author_user_id' => $dana->id]);
    $github = Mockery::mock(AppService::class);
    $github->shouldNotReceive('loginForUserId', 'collaboratorPermission');
    Connection::factory()->create(['slug' => 'analytics', 'tools' => [['name' => 'read_report', 'description' => 'Reads a report', 'inputSchema' => []]], 'tools_checked_at' => now()]);
    app()->instance(AppService::class, $github);
    $commands->shouldReceive('kill', 'turn')->once();
    $commands->shouldReceive('startRunner')->once()->withArgs(fn (Thread $given): bool => array_column(app(ThreadConnections::class)->startLine($given), 'slug') === ['analytics']);

    app(RunnerRecovery::class)->recover($thread);

    Queue::assertPushed(RefreshRemoteReadJob::class);
});

it('fetches the settings baseline before it restarts a turn that has none', function () {
    [$thread, , $commands] = threadTurnsLostRunner();
    Repository::factory()->create(['slug' => $thread->repo]);
    fakeSettingsBaselineGitHub();
    Http::fake(['api.github.com/repos/*/git/trees/*' => Http::response(['tree' => []])]);
    $thread->forceFill(['settings_baseline' => null, 'settings_baseline_commit' => null])->save();
    $commands->shouldReceive('kill', 'turn')->once();
    $commands->shouldReceive('startRunner')->once()->withArgs(fn (Thread $given): bool => $given->settings_baseline !== null);

    app(RunnerRecovery::class)->recover($thread);
});

it('waits with the restart while GitHub does not give the settings baseline', function () {
    [$thread, $run, $commands] = threadTurnsLostRunner();
    Repository::factory()->create(['slug' => $thread->repo]);
    Http::fake(['*' => Http::response('', 500)]);
    $thread->forceFill(['settings_baseline' => null, 'settings_baseline_commit' => null])->save();
    $commands->shouldNotReceive('startRunner');

    app(RunnerRecovery::class)->recover($thread);

    expect($run->refresh()->restart_count)->toBe(1)
        ->and($run->turn_state)->toBe(TurnState::Running)
        ->and($thread->runner_restart_at)->not->toBeNull();
});

it('neither starts nor counts a runner on a server that does not answer', function () {
    Process::fake();
    config(['yak.threads.runner_restart_cap' => 2]);
    [$thread, $run] = runningTurnFor(['prompt_uuid' => '00000000-0000-4000-8000-000000000002', 'prompt' => 'Do the thing']);
    $thread->forceFill(['runner_state' => RunnerState::None, 'sandbox_container' => 'yak-thread-1', 'sandbox_host' => 'runner-1', 'sandbox_state' => 'running'])->save();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => '00000000-0000-4000-8000-000000000002', 'state' => TurnMessageState::Started]);

    foreach (range(1, 5) as $ignored) {
        app(RunnerRecovery::class)->recover($thread);
        $thread->save();
        $this->travel(6)->seconds();
        app(ThreadDriver::class)->tick();
    }

    Process::assertNothingRan();
    expect((int) $run->refresh()->restart_count)->toBe(0)
        ->and($run->turn_state)->toBe(TurnState::Running)
        ->and($thread->fresh()->runner_restart_at)->not->toBeNull();
});

/**
 * A lost runner whose container stopped as a whole, while the row still says that it runs.
 *
 * @return array{0: Thread, 1: TaskRun, 2: MockInterface}
 */
function threadTurnsStoppedSandbox(TurnMessageState $promptState = TurnMessageState::Started): array
{
    Queue::fake();
    [$thread, $run, $commands] = threadTurnsLostRunner(promptState: $promptState);
    $thread->forceFill(['sandbox_container' => 'yak-thread-1', 'sandbox_state' => ThreadSandboxState::Running, 'runner_restart_at' => now()])->save();
    app(SandboxManager::class)->stop($thread, 1);

    return [$thread, $run, $commands];
}

it('starts a sandbox that stopped in the middle of a turn before it starts the runner', function () {
    [$thread, $run, $commands] = threadTurnsStoppedSandbox();
    $commands->shouldNotReceive('startRunner');

    app(RunnerRecovery::class)->recoverDue();

    Queue::assertPushed(RestartSandboxAfterOutOfMemoryJob::class, fn (RestartSandboxAfterOutOfMemoryJob $job): bool => $job->threadId === $thread->id);
    expect($run->refresh()->restart_count)->toBe(0);

    $commands->shouldReceive('kill', 'startRunner')->once();
    $commands->shouldReceive('turn')->once()->with(Mockery::any(), Mockery::type('string'), Mockery::pattern('/^The sandbox stopped while you were working/'));
    app(RunnerRecovery::class)->finishOutOfMemoryRestart($thread->id);

    expect(app(SandboxManager::class)->state($thread))->toBe(ThreadSandboxState::Running)
        ->and($thread->refresh()->oom_restart)->toBeNull()
        ->and($run->refresh()->restart_count)->toBe(1)
        ->and($run->turn_state)->toBe(TurnState::Running);
});

it('re-sends a prompt that Claude never read after a stopped sandbox started again', function () {
    [$thread, , $commands] = threadTurnsStoppedSandbox(TurnMessageState::Sent);
    $commands->shouldReceive('kill', 'startRunner')->once();
    $commands->shouldReceive('turn')->once()->with(Mockery::any(), '00000000-0000-4000-8000-000000000002', 'Do the thing');

    app(RunnerRecovery::class)->recoverDue();
    app(RunnerRecovery::class)->finishOutOfMemoryRestart($thread->id);

    expect(ThreadTurnMessage::query()->count())->toBe(1);
});

it('tries again when a stopped sandbox does not start, and fails the turn past the cap', function () {
    config(['yak.threads.runner_restart_cap' => 1]);
    [$thread, $run, $commands] = threadTurnsStoppedSandbox();
    $commands->shouldNotReceive('startRunner');

    app(RunnerRecovery::class)->recoverDue();
    // The container is gone, so the fake refuses to start it.
    app(SandboxManager::class)->destroy($thread);
    app(RunnerRecovery::class)->finishOutOfMemoryRestart($thread->id);

    expect($run->refresh()->turn_state)->toBe(TurnState::Running)
        ->and($run->restart_count)->toBe(1)
        ->and($thread->refresh()->oom_restart)->toBeNull();

    $this->travel(3)->seconds();
    app(RunnerRecovery::class)->recoverDue();

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($run->runner_failure['summary'])->toContain(RunnerRecovery::SANDBOX_STOPPED);
});

it('does not tell the new runner to carry on when the repository became public while it started', function (): void {
    [$thread, , $commands] = threadTurnsLostRunner();
    $repository = Repository::factory()->create(['slug' => $thread->repo]);
    $commands->shouldReceive('kill');
    $commands->shouldReceive('startRunner')->once()->andReturnUsing(function () use ($repository): void {
        $repository->forceFill(['github_visibility' => 'public'])->save();
    });
    $commands->shouldNotReceive('turn');

    expect(fn () => app(RunnerRecovery::class)->recover($thread))->toThrow(ThreadActionRefused::class);
});
