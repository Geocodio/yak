<?php

use App\DataTransferObjects\TurnTrackerChange;
use App\Enums\GitHubVisibility;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Enums\UsageWindow;
use App\Events\ThreadActivity;
use App\Events\TurnStarted;
use App\Http\Resources\ThreadMessagesData;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadSession;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';

/** @return array<string, mixed> */
function threadDriverLifecycle(string $uuid, string $state): array
{
    return ['type' => 'command_lifecycle', 'command_uuid' => $uuid, 'state' => $state];
}

/**
 * A running turn on a recorded prompt.
 *
 * @return array{0: Thread, 1: TaskRun}
 */
function threadDriverRecordedTurn(string $prompt = '/compact'): array
{
    $uuid = 'f429399e-374d-5e1e-a7cc-65fce3bd2a28';
    [$thread, $run] = runningTurnFor(['prompt_uuid' => $uuid, 'prompt' => $prompt]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => $uuid]);
    ThreadTurns::trackUuid($run, $uuid);

    return [$thread, $run];
}

it('moves the message states and starts the turn once when the prompt is read', function (): void {
    Event::fake([TurnStarted::class]);
    $uuid = (string) Str::uuid();
    [$thread, $run] = runningTurnFor(['turn_state' => TurnState::WaitingForSandbox, 'prompt_uuid' => $uuid]);
    $message = ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => $uuid]);

    pushRunnerLine($thread, 1, threadDriverLifecycle($uuid, 'queued'));

    expect($message->refresh()->state)->toBe(TurnMessageState::Queued)
        ->and($run->refresh()->turn_state)->toBe(TurnState::WaitingForSandbox);

    pushRunnerLine($thread, 2, threadDriverLifecycle($uuid, 'started'));
    pushRunnerLine($thread, 3, threadDriverLifecycle($uuid, 'started'));

    expect($message->refresh()->state)->toBe(TurnMessageState::Started)
        ->and($run->refresh()->turn_state)->toBe(TurnState::Running)
        ->and($run->agent_started_at)->not->toBeNull();
    Event::assertDispatchedTimes(TurnStarted::class, 1);
});

it('tells a restarted runner to carry on when it already had the prompt, unless the repository became public', function (): void {
    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldReceive('kill');
    $commands->shouldReceive('turn')->once();
    app()->instance(ThreadCommands::class, $commands);

    foreach (['private' => [GitHubVisibility::Private, TurnState::Running], 'public' => [GitHubVisibility::Public, TurnState::Interrupted]] as $case => [$visibility, $expected]) {
        $uuid = (string) Str::uuid();
        [$thread, $run] = runningTurnFor(['prompt_uuid' => $uuid, 'restart_count' => 1]);
        Repository::factory()->create(['slug' => "acme/{$case}", 'github_visibility' => $visibility]);
        $thread->forceFill(['repo' => "acme/{$case}"])->save();
        ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => $uuid]);
        ThreadTurns::trackUuid($run, $uuid);

        pushRunnerLine($thread, 1, threadDriverLifecycle($uuid, 'completed'));

        expect($run->refresh()->turn_state)->toBe($expected, $case)
            ->and(ThreadTurnMessage::query()->where('task_run_id', $run->id)->count())->toBe($case === 'private' ? 2 : 1, $case);
    }
});

it('marks a steer delivered then absorbed, and places it between the replies around it', function (): void {
    [$thread, $run] = runningTurnFor(['agent_started_at' => now()]);
    $uuid = (string) Str::uuid();
    $steer = PendingSteeringMessage::create(['root_task_id' => YakTask::factory()->create()->id, 'text' => 'also the footer', 'source' => 'web', 'mode' => 'steer', 'uuid' => $uuid]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'uuid' => $uuid, 'text' => 'also the footer', 'pending_steering_message_id' => $steer->id]);
    $reply = fn (string $text): array => ['type' => 'assistant', 'message' => ['id' => $text, 'content' => [['type' => 'text', 'text' => $text]]]];

    pushRunnerLine($thread, 1, $reply('before'));
    pushRunnerLine($thread, 2, threadDriverLifecycle($uuid, 'queued'));

    expect($steer->refresh()->delivered_at)->not->toBeNull()
        ->and($steer->absorbed_at)->toBeNull();

    pushRunnerLine($thread, 3, threadDriverLifecycle($uuid, 'started'));
    pushRunnerLine($thread, 4, $reply('after'));

    $sequences = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'entry')->orderBy('sequence')->pluck('sequence');
    $place = collect(ThreadMessagesData::for($thread))->firstWhere('uuid', $uuid)['readAfterSequence'];

    expect($steer->refresh()->absorbed_at)->not->toBeNull()
        ->and($sequences)->toHaveCount(2)
        ->and($place)->toBeGreaterThan($sequences[0])->toBeLessThan($sequences[1]);
});

it('marks the held steps an answer is bound to as sent only once Claude reads it', function (): void {
    [$thread, $run] = runningTurnFor();
    $bound = function (string $uuid) use ($thread, $run): StepHold {
        ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'uuid' => $uuid]);

        return StepHold::factory()->create(['thread_id' => $thread->id, 'answer' => 'allow_once', 'answered_at' => now(), 'reply_message_uuid' => $uuid]);
    };
    $started = $bound($first = (string) Str::uuid());
    $completed = $bound($second = (string) Str::uuid());

    pushRunnerLine($thread, 1, threadDriverLifecycle($first, 'queued'));

    expect($started->refresh()->reply_sent_at)->toBeNull();

    pushRunnerLine($thread, 2, threadDriverLifecycle($first, 'started'));
    pushRunnerLine($thread, 3, threadDriverLifecycle($second, 'completed'));

    expect($started->refresh()->reply_sent_at)->not->toBeNull()
        ->and($completed->refresh()->reply_sent_at)->not->toBeNull();
});

it('adds the cost of each result and counts only the steps of the main agent', function (): void {
    $opus = fn (float $cost): array => ['claude-opus-5-5' => ['input' => 1, 'output' => 10, 'cache_read' => 0, 'cache_creation' => 0, 'cost_usd' => $cost]];
    bindTrackerChanges([new TurnTrackerChange(costDeltaUsd: 0.5, modelUsage: $opus(0.5)), new TurnTrackerChange(costDeltaUsd: 0.25, modelUsage: $opus(0.25)), new TurnTrackerChange]);
    [$thread, $run] = runningTurnFor();

    pushRunnerLine($thread, 1, ['type' => 'assistant', 'message' => ['content' => []]]);
    pushRunnerLine($thread, 2, ['type' => 'assistant', 'message' => ['content' => []]]);
    pushRunnerLine($thread, 3, ['type' => 'assistant', 'parent_tool_use_id' => 'toolu_1', 'message' => ['content' => []]]);

    expect((float) $run->refresh()->recorded_cost_usd)->toBe(0.75)
        ->and($run->model_usage)->toBe(['claude-opus-5-5' => ['input' => 2, 'output' => 20, 'cache_read' => 0, 'cache_creation' => 0, 'cost_usd' => 0.75]])
        ->and($run->assistant_turns)->toBe(2)
        ->and($run->turn_state)->toBe(TurnState::Running);
});

it('records the session once and keeps the tracker state on the run', function (): void {
    [$thread, $run] = runningTurnFor();
    $init = ['type' => 'system', 'subtype' => 'init', 'session_id' => 'session-abc', 'cwd' => '/workspace'];

    pushRunnerLine($thread, 1, $init);
    pushRunnerLine($thread, 2, $init);

    expect(ThreadSession::query()->where('thread_id', $thread->id)->sole()->session_id)->toBe('session-abc')
        ->and($run->refresh()->session_id)->toBe('session-abc')
        ->and(json_decode((string) $run->getAttributes()['tracker_state'], true))->toBeArray()->not->toBeEmpty();
});

it('stores the last result, the context of the latest reply and the tool calls of a recorded turn', function (): void {
    [$thread, $run] = threadDriverRecordedTurn('scrubbed text 1');
    $mainReplies = array_filter(
        array_map(fn (string $raw): ?array => json_decode($raw, true), file(base_path('tests/Fixtures/runner-streams/natural-turn-end.jsonl'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)),
        fn (?array $line): bool => ($line['type'] ?? null) === 'assistant' && ($line['parent_tool_use_id'] ?? null) === null,
    );
    $usage = end($mainReplies)['message']['usage'];

    replayRunnerFixture($thread, 'natural-turn-end');

    $session = ThreadSession::query()->where('thread_id', $thread->id)->sole();

    expect($run->refresh()->last_result_event['type'])->toBe('result')
        ->and($session->context_usage)->toBe(['input' => $usage['input_tokens'], 'cacheRead' => $usage['cache_read_input_tokens'], 'cacheCreation' => $usage['cache_creation_input_tokens']])
        ->and(array_sum($session->context_usage))->toBeGreaterThan(0)
        ->and(TaskLog::query()->count())->toBeGreaterThan(0);

    $fresh = ThreadSession::factory()->create(['thread_id' => $thread->id]);

    expect($thread->activeSession()->is($fresh))->toBeTrue()
        ->and($thread->activeSession()->context_usage)->toBeNull();
});

it('keeps the usage readings of a turn on its account', function (): void {
    // A reading with a reset later than its window is long is not believed, so the clock goes to the recording.
    $this->travelTo(CarbonImmutable::createFromTimestampUTC(1795796400 - 3600));
    $account = ClaudeAccount::factory()->system()->create();
    [$thread, $run] = threadDriverRecordedTurn('scrubbed text 1');
    $run->forceFill(['claude_account_id' => $account->id])->save();

    replayRunnerFixture($thread, 'streamed-subagent');

    expect(ClaudeAccountUsageSample::query()->where('claude_account_id', $account->id)->pluck('window')->all())
        ->toContain(UsageWindow::FiveHour, UsageWindow::SevenDay);
});

it('shows what a compaction left, and reloads the page only when the meter or the threshold changes', function (?array $known, int $bumps): void {
    $threshold = ['threshold' => 167000, 'enabled' => true, 'model' => 'claude-opus-4-5'];
    [$thread] = threadDriverRecordedTurn();
    $session = ThreadSession::factory()->create(['thread_id' => $thread->id, 'session_id' => 'a46f8256-9427-5ce0-88ae-4d0cc885f796', 'context_usage' => ['input' => 10, 'cacheRead' => 49000, 'cacheCreation' => 388], 'auto_compact' => $known]);
    $revision = $thread->refresh()->page_revision;

    replayRunnerFixture($thread, 'compaction');

    $system = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'entry')->orderBy('sequence')->get()
        ->pluck('payload')->filter(fn (array $entry): bool => $entry['role'] === 'system')->values()->all();

    expect($session->refresh()->context_usage)->toBe(['input' => 21543, 'cacheRead' => 0, 'cacheCreation' => 0])
        ->and($session->auto_compact)->toEqual($threshold)
        ->and($thread->refresh()->page_revision)->toBe($revision + $bumps)
        ->and($system)->toEqual([
            ['role' => 'system', 'subtype' => 'compacting'],
            ['role' => 'system', 'subtype' => 'compact_boundary', 'trigger' => 'manual', 'preTokens' => 49398, 'postTokens' => 21543, 'durationMs' => null],
        ]);
})->with([
    // The boundary bumps the revision once. A threshold that is read for the first time bumps it a second time.
    'a known threshold' => [['threshold' => 167000, 'enabled' => true, 'model' => 'claude-opus-4-5'], 1],
    'a first threshold' => [null, 2],
]);

it('never logs or broadcasts a secret, and says when it changed a file that a person reads', function (): void {
    Event::fake([ThreadActivity::class]);
    [$thread, $run] = runningTurnFor();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run->forceFill(['yak_task_id' => $task->id])->save();
    $secrets = 'sk-ant-oat01-SECRET and yakph-ABCDEFGHIJKLMNOPQRSTUVWX';

    pushRunnerLine($thread, 1, ['type' => 'assistant', 'message' => ['content' => [
        ['type' => 'text', 'text' => "token {$secrets}"],
        ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'Bash', 'input' => ['command' => "echo {$secrets}"]],
    ]]]);
    pushRunnerLine($thread, 2, ['type' => 'other', 'content' => "key {$secrets}"]);
    pushRunnerLine($thread, 3, ['type' => 'other', 'content' => 'plain']);

    $lines = Event::dispatched(ThreadActivity::class)->map(fn (array $arguments): array => $arguments[0]->line);
    $broadcast = (string) json_encode($lines->all());

    expect(TaskLog::query()->count())->toBeGreaterThan(0)
        ->and(TaskLog::all()->toJson())->not->toContain('sk-ant-oat01-SECRET')
        ->and(TaskLog::all()->toJson())->not->toContain('yakph-ABCDEFGHIJKLMNOPQRSTUVWX')
        ->and($broadcast)->not->toContain('sk-ant-oat01-SECRET')
        ->and($broadcast)->not->toContain('yakph-ABCDEFGHIJKLMNOPQRSTUVWX')
        ->and($lines[1]['isRedacted'])->toBeTrue()
        ->and($lines[2])->not->toHaveKey('isRedacted');
});

it('announces lines when no turn is active and knows which turn is running or active', function (): void {
    Event::fake([ThreadActivity::class]);
    $thread = Thread::factory()->create();
    $thread->forceFill(['runner_generation' => 1])->save();

    pushRunnerLine($thread, 7, ['type' => 'assistant']);

    Event::assertDispatchedTimes(ThreadActivity::class, 1);
    Event::assertDispatched(ThreadActivity::class, fn (ThreadActivity $event): bool => $event->thread->is($thread) && $event->generation === 1 && $event->sequence === 7 && $event->line === ['type' => 'assistant']);
    expect(ThreadTurns::runningTurn($thread))->toBeNull()
        ->and(ThreadTurns::activeTurn($thread))->toBeNull();

    $pending = TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Pending]);

    expect(ThreadTurns::runningTurn($thread))->toBeNull()
        ->and(ThreadTurns::activeTurn($thread)->id)->toBe($pending->id);

    $running = TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Completed]);

    expect(ThreadTurns::runningTurn($thread)->id)->toBe($running->id)
        ->and(ThreadTurns::activeTurn($thread)->id)->toBe($running->id);
});
