<?php

use App\DataTransferObjects\TurnTrackerChange;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Events\TurnStarted;
use App\Http\Resources\ThreadMessagesData;
use App\Models\PendingSteeringMessage;
use App\Models\StepHold;
use App\Models\ThreadEvent;
use App\Models\ThreadSession;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use Illuminate\Support\Facades\Event;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';

function lifecycleLine(string $uuid, string $state): array
{
    return ['type' => 'command_lifecycle', 'command_uuid' => $uuid, 'state' => $state];
}

it('moves message states and starts the turn when the prompt is read', function () {
    Event::fake([TurnStarted::class]);
    [$thread, $run] = runningTurnFor(['turn_state' => TurnState::WaitingForSandbox, 'prompt_uuid' => '00000000-0000-4000-8000-000000000002']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => '00000000-0000-4000-8000-000000000002']);

    pushRunnerLine($thread, 1, lifecycleLine('00000000-0000-4000-8000-000000000002', 'queued'));

    expect(ThreadTurnMessage::query()->where('uuid', '00000000-0000-4000-8000-000000000002')->value('state'))->toBe(TurnMessageState::Queued)
        ->and($run->refresh()->turn_state)->toBe(TurnState::WaitingForSandbox);

    pushRunnerLine($thread, 2, lifecycleLine('00000000-0000-4000-8000-000000000002', 'started'));
    pushRunnerLine($thread, 3, lifecycleLine('00000000-0000-4000-8000-000000000002', 'started'));

    expect(ThreadTurnMessage::query()->where('uuid', '00000000-0000-4000-8000-000000000002')->value('state'))->toBe(TurnMessageState::Started)
        ->and($run->refresh()->turn_state)->toBe(TurnState::Running)
        ->and($run->agent_started_at)->not->toBeNull();
    Event::assertDispatchedTimes(TurnStarted::class, 1);
});

it('marks steers delivered then absorbed', function () {
    [$thread, $run] = runningTurnFor();
    $steer = PendingSteeringMessage::create([
        'root_task_id' => YakTask::factory()->create()->id,
        'text' => 'also the footer',
        'source' => 'web',
        'mode' => 'steer',
        'uuid' => '00000000-0000-4000-8000-000000000003',
    ]);
    ThreadTurnMessage::factory()->steer()->create([
        'task_run_id' => $run->id,
        'uuid' => '00000000-0000-4000-8000-000000000003',
        'pending_steering_message_id' => $steer->id,
    ]);

    pushRunnerLine($thread, 1, lifecycleLine('00000000-0000-4000-8000-000000000003', 'queued'));

    expect($steer->refresh()->delivered_at)->not->toBeNull()
        ->and($steer->absorbed_at)->toBeNull();

    pushRunnerLine($thread, 2, lifecycleLine('00000000-0000-4000-8000-000000000003', 'started'));

    expect($steer->refresh()->absorbed_at)->not->toBeNull();
});

it('places a steer right before the reply to it, also when everything arrives in the same second', function () {
    $this->freezeSecond();
    [$thread, $run] = runningTurnFor(['agent_started_at' => now()]);
    $uuid = '00000000-0000-4000-8000-000000000003';
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'uuid' => $uuid, 'text' => 'also the footer']);
    $reply = fn (string $text): array => ['type' => 'assistant', 'message' => ['id' => $text, 'content' => [['type' => 'text', 'text' => $text]]]];

    pushRunnerLine($thread, 1, $reply('before'));
    pushRunnerLine($thread, 2, lifecycleLine($uuid, 'started'));
    pushRunnerLine($thread, 3, $reply('after'));

    $sequences = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'entry')->orderBy('sequence')->pluck('sequence');
    $place = collect(ThreadMessagesData::for($thread))->firstWhere('uuid', $uuid)['readAfterSequence'];

    expect($sequences)->toHaveCount(2)
        ->and($place)->toBeGreaterThan($sequences[0])->toBeLessThan($sequences[1]);
});

it('adds cost per result and counts assistant turns', function () {
    $opus = fn (float $cost): array => ['claude-opus-5-5' => ['input' => 1, 'output' => 10, 'cache_read' => 0, 'cache_creation' => 0, 'cost_usd' => $cost]];
    bindTrackerChanges([new TurnTrackerChange(costDeltaUsd: 0.5, modelUsage: $opus(0.5)), new TurnTrackerChange(costDeltaUsd: 0.25, modelUsage: $opus(0.25))]);
    [$thread, $run] = runningTurnFor();

    pushRunnerLine($thread, 1, ['type' => 'assistant', 'message' => ['content' => []]]);
    pushRunnerLine($thread, 2, ['type' => 'assistant', 'message' => ['content' => []]]);

    expect((float) $run->refresh()->recorded_cost_usd)->toBe(0.75)
        ->and($run->model_usage)->toBe(['claude-opus-5-5' => ['input' => 2, 'output' => 20, 'cache_read' => 0, 'cache_creation' => 0, 'cost_usd' => 0.75]])
        ->and($run->assistant_turns)->toBe(2)
        ->and($run->turn_state)->toBe(TurnState::Running);
});

it('does not count a sub-agent message as a step of the turn', function () {
    [$thread, $run] = runningTurnFor();

    pushRunnerLine($thread, 1, ['type' => 'assistant', 'message' => ['content' => []]]);
    pushRunnerLine($thread, 2, ['type' => 'assistant', 'parent_tool_use_id' => 'toolu_1', 'message' => ['content' => []]]);
    pushRunnerLine($thread, 3, ['type' => 'assistant', 'parent_tool_use_id' => 'toolu_1', 'message' => ['content' => []]]);

    expect($run->refresh()->assistant_turns)->toBe(1);
});

it('keeps tracker state as json on the run', function () {
    [$thread, $run] = runningTurnFor();

    pushRunnerLine($thread, 1, ['type' => 'assistant', 'message' => ['content' => []]]);

    expect(json_decode((string) $run->refresh()->getAttributes()['tracker_state'], true))->toBeArray()->not->toBeEmpty();
});

it('records the session once', function () {
    [$thread, $run] = runningTurnFor();
    $init = ['type' => 'system', 'subtype' => 'init', 'session_id' => 'session-abc', 'cwd' => '/workspace'];

    pushRunnerLine($thread, 1, $init);
    pushRunnerLine($thread, 2, $init);

    expect(ThreadSession::query()->where('thread_id', $thread->id)->count())->toBe(1)
        ->and(ThreadSession::query()->first()->session_id)->toBe('session-abc')
        ->and($run->refresh()->session_id)->toBe('session-abc');
});

it('marks the held steps an answer is bound to as sent when it completes without a started line', function () {
    [$thread, $run] = runningTurnFor();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id, 'answer' => 'allow_once', 'answered_at' => now(), 'reply_message_uuid' => '00000000-0000-4000-8000-000000000005']);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'uuid' => '00000000-0000-4000-8000-000000000005']);

    pushRunnerLine($thread, 1, lifecycleLine('00000000-0000-4000-8000-000000000005', 'completed'));

    expect($hold->refresh()->reply_sent_at)->not->toBeNull();
});

it('marks the held steps an answer is bound to as sent only when Claude starts it', function () {
    [$thread, $run] = runningTurnFor();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id, 'answer' => 'allow_once', 'answered_at' => now(), 'reply_message_uuid' => '00000000-0000-4000-8000-000000000004']);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'uuid' => '00000000-0000-4000-8000-000000000004']);

    pushRunnerLine($thread, 1, lifecycleLine('00000000-0000-4000-8000-000000000004', 'queued'));
    expect($hold->refresh()->reply_sent_at)->toBeNull();

    pushRunnerLine($thread, 2, lifecycleLine('00000000-0000-4000-8000-000000000004', 'started'));
    expect($hold->refresh()->reply_sent_at)->not->toBeNull();
});
