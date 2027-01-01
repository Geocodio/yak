<?php

use App\Enums\RunnerState;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Models\StepHold;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';

const THREAD_DRIVER_FIXTURE_UUID = 'f429399e-374d-5e1e-a7cc-65fce3bd2a28';

/**
 * A running turn whose prompt uuid is the one the fixtures use, with a sandbox to restart a runner in.
 *
 * @return array{0: Thread, 1: TaskRun}
 */
function threadDriverFixtureTurn(): array
{
    [$thread, $run] = runningTurnFor(['prompt_uuid' => THREAD_DRIVER_FIXTURE_UUID, 'prompt' => 'scrubbed text 1']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => THREAD_DRIVER_FIXTURE_UUID]);
    ThreadTurns::trackUuid($run, THREAD_DRIVER_FIXTURE_UUID);
    $thread->forceFill(['sandbox_container' => 'thread-1', 'sandbox_state' => 'running'])->save();
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));

    return [$thread, $run];
}

/**
 * The recorded lines, without the header and the lines that the recording added itself.
 *
 * @return list<string>
 */
function threadDriverRecordedLines(string $name): array
{
    return array_values(array_filter(
        file(base_path("tests/Fixtures/runner-streams/{$name}.jsonl"), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES),
        fn (string $raw): bool => ! str_contains($raw, '"_driver') && ! str_contains($raw, '"fixture"'),
    ));
}

/** Plays the lines `[$from, $to)` into the driver, each under its place in the recording. */
function threadDriverPlay(Thread $thread, string $name, int $from = 0, ?int $to = null): void
{
    foreach (array_slice(threadDriverRecordedLines($name), $from, $to === null ? null : $to - $from, true) as $index => $raw) {
        $line = json_decode($raw, true);

        app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut("threads:{$thread->id}", (int) ($line['generation'] ?? 1), $index + 1, $line, fromBroker: str_starts_with((string) ($line['type'] ?? ''), 'broker')));
    }
}

it('keeps an interrupted turn interrupted when the aborted result arrives', function (): void {
    Event::fake([TurnCompleted::class, TurnFailed::class]);
    [$thread, $run] = threadDriverFixtureTurn();
    app(ThreadTurns::class)->stop($thread);

    threadDriverPlay($thread, 'interrupt-result-without-result-key');

    expect($run->refresh()->turn_state)->toBe(TurnState::Interrupted);
    Event::assertNotDispatched(TurnCompleted::class);
});

it('recovers a runner that exits mid-turn once, and completes the turn when the new one goes on', function (): void {
    Event::fake([TurnCompleted::class, TurnFailed::class]);
    [$thread, $run] = threadDriverFixtureTurn();
    $streams = app(BrokerStreams::class);
    $channel = "threads:{$thread->id}";
    $streams->register($channel);

    threadDriverPlay($thread, 'runner-exit-mid-turn');

    $starts = array_values(array_filter($streams->commands($channel), fn (array $command): bool => $command['type'] === 'start_runner'));
    $continuation = (string) ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('uuid', '!=', THREAD_DRIVER_FIXTURE_UUID)->value('uuid');

    expect($starts)->toHaveCount(1)
        ->and($starts[0]['start']['resume'])->toBe('a46f8256-9427-5ce0-88ae-4d0cc885f796')
        ->and($run->refresh()->restart_count)->toBe(1)
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::Starting)
        ->and($continuation)->not->toBe('');

    foreach ([
        ['type' => 'runner', 'event' => 'started'],
        ['type' => 'command_lifecycle', 'command_uuid' => $continuation, 'state' => 'started'],
        ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'session_id' => 'a46f8256-9427-5ce0-88ae-4d0cc885f796'],
        ['type' => 'command_lifecycle', 'command_uuid' => $continuation, 'state' => 'completed'],
    ] as $index => $line) {
        $streams->pushOut($channel, 2, 101 + $index, [...$line, 'generation' => 2]);
    }

    Artisan::call('yak:thread-drivers', ['--once' => true]);
    $this->travel(60)->seconds();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed);
    Event::assertDispatchedTimes(TurnCompleted::class, 1);
});

it('does not complete before background work reports done', function (string $fixture): void {
    Event::fake([TurnCompleted::class]);
    [$thread, $run] = threadDriverFixtureTurn();
    $lastResult = array_key_last(array_filter(threadDriverRecordedLines($fixture), fn (string $raw): bool => str_contains($raw, '"type":"result"')));

    threadDriverPlay($thread, $fixture, to: $lastResult);
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Running);
    Event::assertNotDispatched(TurnCompleted::class);

    threadDriverPlay($thread, $fixture, from: $lastResult);
    $this->travel(60)->seconds();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed);
    Event::assertDispatchedTimes(TurnCompleted::class, 1);
})->with(['background-bash-task', 'background-subagent', 'background-bash-wake-result']);

it('adds no log line and no turn end when a recorded stream is delivered twice', function (string $fixture): void {
    Event::fake([TurnCompleted::class, TurnFailed::class]);
    [$thread, $run] = threadDriverFixtureTurn();
    $ends = fn (): int => Event::dispatched(TurnCompleted::class)->count() + Event::dispatched(TurnFailed::class)->count();

    threadDriverPlay($thread, $fixture);
    $this->travel(60)->seconds();
    app(ThreadDriver::class)->tick();
    $logs = TaskLog::query()->count();

    expect($ends())->toBe(1)
        ->and($run->refresh()->turn_state)->toBe($fixture === 'usage-limit' ? TurnState::Failed : TurnState::Completed);

    threadDriverPlay($thread, $fixture);
    app(ThreadDriver::class)->tick();

    expect(TaskLog::query()->count())->toBe($logs)
        ->and($ends())->toBe(1);
})->with(['natural-turn-end', 'usage-limit', 'steer-in-grace-window', 'compaction']);

it('stores the steps a runner holds', function (): void {
    [$thread, $run] = threadDriverFixtureTurn();

    threadDriverPlay($thread, 'held-step');

    $holds = StepHold::query()->orderBy('id')->get();
    expect($holds->pluck('title')->all())->toBe(['Publish the package', 'Bash'])
        ->and($holds->pluck('kind')->map->value->all())->toBe(['held', 'safety_check'])
        ->and($holds->pluck('task_run_id')->unique()->all())->toBe([$run->id]);
});
