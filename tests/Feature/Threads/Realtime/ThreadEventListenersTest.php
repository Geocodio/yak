<?php

use App\Enums\TurnState;
use App\Events\RunnerExited;
use App\Events\ThreadActivity;
use App\Events\ThreadEventBroadcast;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Events\TurnStarted;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Threads\DeltaBatcher;
use App\Services\Threads\ThreadEventWindow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\InMemoryThreadEventWindow;

beforeEach(function () {
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    Event::fake([ThreadEventBroadcast::class]);
});

/** Plays one runner line of the thread to the listeners. */
function playLine(Thread $thread, array $line): void
{
    event(new ThreadActivity($thread, 1, 1, $line));
}

function textDeltaLine(string $text): array
{
    return ['type' => 'stream_event', 'api_message_id' => 'm1', 'event' => ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]]];
}

/** @return list<string> */
function windowTypes(Thread $thread): array
{
    return array_column(app(ThreadEventWindow::class)->since($thread->id, 0, 100)['events'] ?? [], 'type');
}

function turnOf(Thread $thread, TurnState $state): TaskRun
{
    return TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id, 'thread_id' => $thread->id, 'turn_state' => $state]);
}

/** The payloads of the stored events of one type, oldest first. */
function storedPayloads(Thread $thread, string $type): array
{
    return DB::table('thread_events')->where('thread_id', $thread->id)->where('type', $type)->orderBy('sequence')->pluck('payload')
        ->map(fn (string $payload): array => json_decode($payload, true))->all();
}

it('replays a recorded turn into its entries ahead of the completed turn', function () {
    $thread = Thread::factory()->create();
    $run = turnOf($thread, TurnState::Completed);
    $lines = array_slice(file(base_path('tests/Fixtures/runner-streams/natural-turn-end.jsonl'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), 1);

    foreach ($lines as $line) {
        playLine($thread, array_diff_key(json_decode($line, true, 512, JSON_THROW_ON_ERROR), ['_ms' => true]));
    }

    event(new TurnCompleted($run));

    // Other listeners of a completed turn publish events too, in an order that differs between machines.
    $types = DB::table('thread_events')->where('thread_id', $thread->id)->orderBy('sequence')->pluck('type')->all();

    expect(array_column(storedPayloads($thread, 'entry'), 'role'))->toBe(['system', 'assistant', 'result'])
        ->and(array_slice($types, 0, 3))->toBe(['entry', 'entry', 'entry'])
        ->and(storedPayloads($thread, 'turn'))->toBe([['turnId' => $run->id, 'state' => 'completed']]);
});

it('flushes buffered deltas as one event before a structural line', function () {
    $thread = Thread::factory()->create();

    playLine($thread, textDeltaLine('Hel'));
    playLine($thread, textDeltaLine('lo'));
    playLine($thread, ['type' => 'assistant', 'message' => ['id' => 'm1', 'content' => [['type' => 'text', 'text' => 'Hello']]]]);

    $delta = app(ThreadEventWindow::class)->since($thread->id, 0, 100)['events'][0]['data'];

    expect(windowTypes($thread))->toBe(['delta', 'entry'])
        ->and(array_diff_key($delta, ['startedAt' => true]))->toBe(['blockKey' => 'm1:0', 'kind' => 'text', 'text' => 'Hello', 'offset' => 0]);
});

it('flushes a due batch of one thread on the next line of another', function () {
    [$first, $second] = Thread::factory()->count(2)->create();

    playLine($first, textDeltaLine('a'));
    expect(windowTypes($first))->toBe([]);

    $this->travel(60)->milliseconds();
    playLine($second, textDeltaLine('b'));

    expect(windowTypes($first))->toBe(['delta'])
        ->and(windowTypes($second))->toBe([]);
});

it('resets the streamed reply once on a synthetic message and stores nothing of it', function () {
    $thread = Thread::factory()->create();
    $synthetic = ['type' => 'user', 'isSynthetic' => true, 'message' => ['content' => 'resumed']];

    playLine($thread, textDeltaLine('partial'));
    playLine($thread, $synthetic);
    playLine($thread, $synthetic);

    expect(windowTypes($thread))->toBe(['delta', 'stream.reset'])
        ->and(DB::table('thread_events')->count())->toBe(0);
});

it('marks a prompt entry as a steer when its uuid was sent as one', function () {
    $thread = Thread::factory()->create();
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => turnOf($thread, TurnState::Running)->id, 'uuid' => '00000000-0000-4000-8000-000000000003']);

    playLine($thread, ['type' => 'user', 'uuid' => '00000000-0000-4000-8000-000000000003', 'message' => ['content' => 'Also do X']]);
    playLine($thread, ['type' => 'user', 'uuid' => '00000000-0000-4000-8000-000000000004', 'message' => ['content' => 'Start']]);

    expect(array_column(storedPayloads($thread, 'entry'), 'kind'))->toBe(['steer', 'prompt']);
});

it('publishes a started turn and its messages and leaves the stream open', function () {
    $thread = Thread::factory()->create();
    $run = turnOf($thread, TurnState::Running);
    $message = ThreadTurnMessage::factory()->create(['task_run_id' => $run->id]);
    playLine($thread, textDeltaLine('Half'));

    event(new TurnStarted($run));

    expect(storedPayloads($thread, 'turn'))->toBe([['turnId' => $run->id, 'state' => 'running']])
        ->and(storedPayloads($thread, 'message.state'))->toBe([['uuid' => $message->uuid, 'state' => $message->refresh()->state->value]])
        ->and(storedPayloads($thread, 'entry'))->toBe([])
        ->and(app(DeltaBatcher::class)->hasStateFor($thread->id))->toBeTrue();
});

it('stores the streamed text above the turn event when a turn ends without a result', function () {
    $thread = Thread::factory()->create();
    $run = turnOf($thread, TurnState::Failed);
    playLine($thread, ['type' => 'stream_event', 'api_message_id' => 'm1', 'event' => ['type' => 'content_block_start', 'index' => 0]]);
    playLine($thread, textDeltaLine('Half a sent'));

    event(new TurnFailed($run));

    $types = DB::table('thread_events')->where('thread_id', $thread->id)->whereIn('type', ['entry', 'turn'])->orderBy('sequence')->pluck('type')->all();
    $cutOff = storedPayloads($thread, 'entry')[0];

    expect($types)->toBe(['entry', 'turn'])
        ->and($cutOff['cutOff'])->toBeTrue()
        ->and($cutOff['blocks'][0]['text'])->toBe('Half a sent')
        ->and(app(DeltaBatcher::class)->hasStateFor($thread->id))->toBeFalse();
});

it('publishes the thread state when the runner exits and drops the window of a closed thread', function (string $status, bool $keepsWindow) {
    $thread = Thread::factory()->create(['status' => $status]);

    event(new RunnerExited($thread, 1, 137));

    expect(DB::table('thread_events')->where('thread_id', $thread->id)->pluck('type')->all())->toBe(['thread'])
        ->and(app(ThreadEventWindow::class)->since($thread->id, 0, 10) !== null)->toBe($keepsWindow);
})->with([
    'open' => ['open', true],
    'closed' => ['closed', false],
]);
