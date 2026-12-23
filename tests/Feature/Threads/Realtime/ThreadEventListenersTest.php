<?php

use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Events\RunnerExited;
use App\Events\ThreadActivity;
use App\Events\ThreadEventBroadcast;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Threads\DeltaBatcher;
use App\Services\Threads\ThreadEventWindow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__ . '/RealtimeRedis.php';

beforeEach(function () {
    config(['yak.threads.realtime_key_prefix' => parallelToken() . ':']);
    useThrowawayRedis();
    Event::fake([ThreadEventBroadcast::class]);
});

afterEach(fn () => stopThrowawayRedis());

/**
 * @return list<array<string, mixed>>
 */
function fixtureLines(string $name): array
{
    $lines = file(base_path("tests/Fixtures/runner-streams/{$name}.jsonl"), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    array_shift($lines);

    return array_map(function (string $line): array {
        $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        unset($decoded['_ms']);

        return $decoded;
    }, $lines);
}

/**
 * @param  array<string, mixed>  $line
 */
function activity(Thread $thread, array $line, int $sequence = 1): void
{
    event(new ThreadActivity($thread, 1, $sequence, $line));
}

function streamDelta(string $text, int $index = 0): array
{
    return ['type' => 'stream_event', 'api_message_id' => 'm1', 'event' => ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'text_delta', 'text' => $text]]];
}

it('replays a fixture into ordered entries and a completed turn event', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed]);

    foreach (fixtureLines('natural-turn-end') as $index => $line) {
        activity($thread, $line, $index + 1);
    }

    event(new TurnCompleted($run));

    $stored = DB::table('thread_events')->where('thread_id', $thread->id)->orderBy('sequence')->get();
    $window = app(ThreadEventWindow::class)->since($thread->id, 0, 100)['events'];

    // The last thread event tells the page that the changes of the turn are saved.
    expect($stored->pluck('type')->all())->toBe(['entry', 'entry', 'entry', 'thread', 'thread', 'thread', 'turn'])
        ->and(json_decode($stored[0]->payload, true)['role'])->toBe('system')
        ->and(json_decode($stored[1]->payload, true)['role'])->toBe('assistant')
        ->and(json_decode($stored[2]->payload, true)['role'])->toBe('result')
        ->and(json_decode($stored[6]->payload, true))->toBe(['turnId' => $run->id, 'state' => 'completed'])
        ->and(array_column($window, 'sequence'))->toBe([1, 2, 3, 4, 5, 6, 7]);
});

it('flushes buffered deltas before a structural event', function () {
    $thread = Thread::factory()->create();

    activity($thread, streamDelta('Hel'));
    activity($thread, streamDelta('lo'));
    activity($thread, ['type' => 'assistant', 'message' => ['id' => 'm1', 'content' => [['type' => 'text', 'text' => 'Hello']]]]);

    $window = app(ThreadEventWindow::class)->since($thread->id, 0, 100)['events'];

    expect(array_column($window, 'type'))->toBe(['delta', 'entry'])
        ->and(array_diff_key($window[0]['data'], ['startedAt' => true]))->toBe(['blockKey' => 'm1:0', 'kind' => 'text', 'text' => 'Hello', 'offset' => 0])
        ->and($window[0]['data']['startedAt'])->toBeString();
});

it('flushes a due batch of another thread on the next line', function () {
    $first = Thread::factory()->create();
    $second = Thread::factory()->create();

    activity($first, streamDelta('a'));
    expect(app(ThreadEventWindow::class)->since($first->id, 0, 10))->toBeNull();

    $this->travel(60)->milliseconds();
    activity($second, streamDelta('b'));

    expect(array_column(app(ThreadEventWindow::class)->since($first->id, 0, 10)['events'], 'type'))->toBe(['delta']);
});

it('resets streaming state on a cut-off synthetic message and drops the abandoned partial', function () {
    $thread = Thread::factory()->create();
    $synthetic = collect(fixtureLines('cutoff-synthetic-user-message'))->first(fn (array $line): bool => ($line['isSynthetic'] ?? false) === true);

    activity($thread, streamDelta('partial'));
    activity($thread, $synthetic);
    activity($thread, $synthetic);

    $window = app(ThreadEventWindow::class)->since($thread->id, 0, 100)['events'];

    expect(array_column($window, 'type'))->toBe(['delta', 'stream.reset'])
        ->and(DB::table('thread_events')->count())->toBe(0);
});

it('marks a prompt entry as a steer when its uuid was sent as one', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'uuid' => '00000000-0000-4000-8000-000000000003']);

    activity($thread, ['type' => 'user', 'uuid' => '00000000-0000-4000-8000-000000000003', 'message' => ['content' => 'Also do X']]);

    expect(json_decode(DB::table('thread_events')->value('payload'), true)['kind'])->toBe('steer');
});

it('publishes a thread event when the runner exits', function () {
    $thread = Thread::factory()->create();

    event(new RunnerExited($thread, 1, 137));

    expect(DB::table('thread_events')->where('thread_id', $thread->id)->pluck('type')->all())->toBe(['thread']);
});

it('drops the window when the runner of a closed thread exits', function () {
    $thread = Thread::factory()->closed()->create();
    expect($thread->status)->toBe(ThreadStatus::Closed);

    event(new RunnerExited($thread, 1, 0));

    expect(app(ThreadEventWindow::class)->since($thread->id, 0, 10))->toBeNull()
        ->and(DB::table('thread_events')->count())->toBe(1);
});

it('sends an empty event payload as a JSON object', function () {
    $broadcast = new ThreadEventBroadcast(1, 1, 'stream.reset', [], '2026-11-15T12:00:00+00:00', 'public');

    expect(json_encode($broadcast->broadcastWith()['data']))->toBe('{}');
});

it('stores the streamed text when a turn ends without a result', function () {
    $thread = Thread::factory()->create();
    $run = TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Failed]);

    activity($thread, ['type' => 'stream_event', 'api_message_id' => 'm1', 'event' => ['type' => 'content_block_start', 'index' => 0]]);
    activity($thread, streamDelta('Half a sent'));
    event(new TurnFailed($run));

    $stored = DB::table('thread_events')->where('thread_id', $thread->id)->whereIn('type', ['entry', 'turn'])->orderBy('sequence')->get();
    $cutOff = json_decode($stored[0]->payload, true);

    expect($stored->pluck('type')->all())->toBe(['entry', 'turn'])
        ->and($cutOff['cutOff'])->toBeTrue()
        ->and($cutOff['blocks'][0]['text'])->toBe('Half a sent')
        ->and(app(DeltaBatcher::class)->hasStateFor($thread->id))->toBeFalse();
});
