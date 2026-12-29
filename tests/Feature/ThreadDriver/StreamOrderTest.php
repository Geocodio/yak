<?php

use App\DataTransferObjects\StreamEntry;
use App\Enums\RunnerState;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\ThreadActivity;
use App\Models\ClaudeAccount;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadReopener;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';

/** @param  array<string, mixed>  $attributes */
function threadDriverThread(int $generation = 1, array $attributes = []): Thread
{
    $thread = Thread::factory()->create($attributes);
    $thread->forceFill(['runner_generation' => $generation, 'runner_state' => RunnerState::Busy])->save();

    return $thread;
}

/** @param  array<string, mixed>  $line */
function threadDriverEntry(string|Thread $channel, int $generation, int $sequence, array $line, bool $fromBroker = false): StreamEntry
{
    $channel = $channel instanceof Thread ? "threads:{$channel->id}" : $channel;

    return app(BrokerStreams::class)->pushOut($channel, $generation, $sequence, $line, $fromBroker);
}

/** @return array<string, mixed> */
function threadDriverDelta(string $text = 'Hello'): array
{
    return ['type' => 'stream_event', 'api_message_id' => 'm1', 'event' => ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]]];
}

it('applies a redelivered or older entry only once and ignores channels without a thread', function (): void {
    Event::fake([ThreadActivity::class]);
    $thread = threadDriverThread();
    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    $driver = app(ThreadDriver::class);
    $entry = threadDriverEntry($thread, 1, 5, ['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'Bash', 'input' => ['command' => 'ls']]]]]);

    $driver->handle($entry);
    $logCount = TaskLog::query()->count();
    $driver->handle($entry);
    $driver->handle(threadDriverEntry($thread, 1, 4, ['type' => 'assistant']));
    $driver->handle(threadDriverEntry('threads:999999', 1, 9, ['type' => 'assistant']));
    $driver->handle(threadDriverEntry('runs:1', 1, 9, ['type' => 'assistant']));

    expect($logCount)->toBeGreaterThan(0)
        ->and(TaskLog::query()->count())->toBe($logCount)
        ->and((int) $thread->refresh()->getAttribute('applied_sequence'))->toBe(5);
    Event::assertDispatchedTimes(ThreadActivity::class, 1);
});

it('ignores a line of an older runner generation and takes a newer one as current', function (): void {
    $thread = threadDriverThread(2);
    $driver = app(ThreadDriver::class);

    $driver->handle(threadDriverEntry($thread, 1, 1, ['type' => 'runner.started']));

    expect($thread->refresh()->runner_generation)->toBe(2)
        ->and($thread->runner_state)->toBe(RunnerState::Busy)
        ->and((int) $thread->getAttribute('applied_sequence'))->toBe(1);

    $driver->handle(threadDriverEntry($thread, 3, 1, ['type' => 'runner', 'event' => 'started']));

    expect($thread->refresh()->runner_generation)->toBe(3)
        ->and($thread->runner_state)->toBe(RunnerState::Idle)
        ->and($thread->runner_started_at)->not->toBeNull();
});

it('takes the first line of a restarted broker, whose generation is the time it started', function (): void {
    $thread = threadDriverThread(3);
    $thread->forceFill(['runner_state' => RunnerState::Idle, 'applied_generation' => 3, 'applied_sequence' => 900])->save();
    $startedAt = now()->getTimestamp();

    app(ThreadDriver::class)->handle(threadDriverEntry($thread, $startedAt, now()->getTimestampMs(), ['type' => 'broker.restarted'], fromBroker: true));

    expect($thread->refresh()->runner_state)->toBe(RunnerState::None);

    app(ThreadDriver::class)->handle(threadDriverEntry($thread, $startedAt + 1, now()->getTimestampMs() + 2, ['type' => 'runner.started']));

    expect($thread->refresh()->runner_state)->toBe(RunnerState::Idle)
        ->and($thread->runner_generation)->toBe($startedAt + 1);
});

it('publishes a streamed line once, also after the thread was closed and reopened', function (): void {
    Event::fake([ThreadActivity::class]);
    $driver = app(ThreadDriver::class);
    $streams = app(BrokerStreams::class);

    foreach (['an older generation above 1' => [3, 1], 'the same generation' => [1, 1], 'the same generation and applied number' => [1, 10]] as $case => [$oldGeneration, $newStart]) {
        $thread = threadDriverThread($oldGeneration);
        $thread->forceFill(['applied_generation' => $oldGeneration, 'applied_sequence' => 10])->save();
        $channel = "threads:{$thread->id}";
        $streams->register($channel);
        $published = fn (): int => Event::dispatched(ThreadActivity::class)->count();
        $start = $published();

        foreach ([11, 11, 12, 11] as $sequence) {
            $driver->handle(threadDriverEntry($channel, $oldGeneration, $sequence, threadDriverDelta()));
        }

        expect($published() - $start)->toBe(2, "{$case}: before the close");

        $streams->unregister($channel);
        $streams->delete($channel);
        $thread->forceFill(['runner_state' => RunnerState::None])->save();
        app(ThreadCommands::class)->interrupt($thread);
        $driver->handle(threadDriverEntry($channel, 1, $newStart, ['type' => 'runner.started']));
        $before = $published();

        foreach ([$newStart + 1, $newStart + 2, $newStart + 2] as $sequence) {
            $driver->handle(threadDriverEntry($channel, 1, $sequence, threadDriverDelta()));
        }

        expect($published() - $before)->toBe(2, "{$case}: after the reopen");
    }
});

it('neither locks nor writes for a stream line, apart from one activity write a second', function (): void {
    Event::fake([ThreadActivity::class]);
    [$thread, $run] = runningTurnFor();
    $driver = app(ThreadDriver::class);
    $trackerState = $run->refresh()->tracker_state;
    $driver->handle(threadDriverEntry($thread, 1, 1, threadDriverDelta()));
    $touchedAt = $thread->refresh()->last_activity_at;

    $this->travel(500)->milliseconds();
    DB::enableQueryLog();
    $driver->handle(threadDriverEntry($thread, 1, 2, threadDriverDelta('there')));
    $queries = collect(DB::getQueryLog())->pluck('query')->map(fn (string $query): string => strtolower($query));
    DB::disableQueryLog();

    $this->travel(1600)->milliseconds();
    $driver->handle(threadDriverEntry($thread, 1, 3, threadDriverDelta('!')));

    expect($queries->filter(fn (string $query): bool => str_contains($query, 'for update') || str_starts_with($query, 'update') || str_contains($query, 'task_runs')))->toBeEmpty()
        ->and($touchedAt)->not->toBeNull()
        ->and($thread->refresh()->last_activity_at->greaterThan($touchedAt))->toBeTrue()
        ->and($run->refresh()->tracker_state)->toBe($trackerState);
    Event::assertDispatchedTimes(ThreadActivity::class, 3);
});

it('counts from the start again for a reopened thread and keeps its place when only the runner restarts', function (): void {
    $streams = app(BrokerStreams::class);
    $threads = [];
    foreach (['reopened', 'restarted'] as $case) {
        $thread = Thread::factory()->create(['sandbox_container' => "thread-{$case}", 'sandbox_state' => ThreadSandboxState::Running]);
        $streams->register("threads:{$thread->id}");
        $thread->forceFill(['runner_generation' => 3, 'applied_generation' => 3, 'applied_sequence' => 14372])->save();
        $threads[$case] = $thread;
    }
    $account = ClaudeAccount::factory()->create();

    app(ThreadCommands::class)->startRunner($threads['restarted'], $account, 'session-1', 'Be brief.');

    expect($threads['restarted']->refresh()->runner_generation)->toBe(3)
        ->and((int) $threads['restarted']->getAttribute('applied_sequence'))->toBe(14372);

    $thread = $threads['reopened'];
    app(ThreadCloser::class)->close($thread, 'manual');
    app(ThreadReopener::class)->reopen($thread);
    app(ThreadSandbox::class)->ensureAwake($thread);
    app(ThreadCommands::class)->startRunner($thread, $account, 'session-1', 'Be brief.');
    // The broker forgot the closed channel, so it counts from 1 again.
    app(ThreadDriver::class)->handle(threadDriverEntry($thread, 1, 2, ['type' => 'runner', 'event' => 'started']));

    expect($thread->refresh()->runner_state)->toBe(RunnerState::Idle)
        ->and($thread->runner_generation)->toBe(1)
        ->and((int) $thread->getAttribute('applied_sequence'))->toBe(2);
});

it('takes lines only from the server that the thread runs on', function (): void {
    Event::fake([ThreadActivity::class]);
    $thread = Thread::factory()->create(['sandbox_host' => 'runner-1']);
    $thread->forceFill(['runner_generation' => 1, 'applied_generation' => 0, 'last_activity_at' => now()->subHour()])->save();
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    $driver = app(ThreadDriver::class);
    $exited = ['type' => 'broker.runner_exited', 'generation' => 1, 'exit_code' => 0];
    $before = $thread->fresh()->getAttributes();

    $driver->handle(threadDriverEntry("threads:{$thread->id}", 1, 1, $exited, fromBroker: true));
    $driver->handle(threadDriverEntry("threads:{$thread->id}", 1, 1, threadDriverDelta()));
    $driver->failTurnOf(threadDriverEntry("threads:{$thread->id}", 1, 1, $exited, fromBroker: true));

    expect($thread->fresh()->getAttributes())->toBe($before)
        ->and($run->fresh()->turn_state)->toBe(TurnState::Running);
    Event::assertNotDispatched(ThreadActivity::class);

    $driver->handle(threadDriverEntry("threads:{$thread->id}@runner-1", 1, 1, threadDriverDelta()));

    expect($thread->fresh()->last_activity_at->equalTo(now()))->toBeTrue();
    Event::assertDispatched(ThreadActivity::class);

    $driver->failTurnOf(threadDriverEntry("threads:{$thread->id}@runner-1", 1, 1, $exited, fromBroker: true));

    expect($run->fresh()->turn_state)->toBe(TurnState::Failed);

    $driver->handle(threadDriverEntry("threads:{$thread->id}@runner-1", 1, 2, $exited, fromBroker: true));

    expect($thread->fresh()->applied_generation)->toBe(1)
        ->and((int) $thread->fresh()->getAttribute('applied_sequence'))->toBe(2);
});

it('fails only the turn of the thread whose entry keeps failing', function (): void {
    [$threadOne, $runOne] = runningTurnFor();
    [, $runTwo] = runningTurnFor();

    app(ThreadDriver::class)->failTurnOf(new StreamEntry("threads:{$threadOne->id}", '1-0', 1, 1, ['type' => 'bad']));

    expect($runOne->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($runTwo->refresh()->turn_state)->toBe(TurnState::Running);
});
