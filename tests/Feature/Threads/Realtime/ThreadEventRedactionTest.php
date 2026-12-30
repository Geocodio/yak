<?php

use App\Enums\TurnState;
use App\Events\ThreadActivity;
use App\Events\ThreadEventBroadcast;
use App\Events\TurnFailed;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\YakTask;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadEventWindow;
use Illuminate\Support\Facades\Event;
use Tests\Support\InMemoryThreadEventWindow;

beforeEach(function () {
    $this->window = new InMemoryThreadEventWindow;
    app()->instance(ThreadEventWindow::class, $this->window);
    Event::fake([ThreadEventBroadcast::class]);
});

/** Everything of the thread that a browser can receive or read back. */
function everythingPublished(Thread $thread, ThreadEventWindow $window): string
{
    return json_encode([
        ThreadEvent::query()->where('thread_id', $thread->id)->get()->toArray(),
        $window->since($thread->id, 0, 100),
        Event::dispatched(ThreadEventBroadcast::class)->map(fn (array $arguments): array => $arguments[0]->broadcastWith())->all(),
    ]);
}

function driveLine(Thread $thread, int $sequence, array $line): void
{
    $streams = app(BrokerStreams::class);
    $streams->register('threads:' . $thread->id);
    app(ThreadDriver::class)->handle($streams->pushOut('threads:' . $thread->id, 1, $sequence, $line));
}

it('redacts credentials of runner lines before they are published', function (array $line) {
    $thread = Thread::factory()->create();
    $thread->forceFill(['runner_generation' => 1])->save();

    driveLine($thread, 1, $line);
    $this->travel(60)->milliseconds();
    driveLine($thread, 2, ['type' => 'result', 'subtype' => 'success', 'result' => 'done']);

    $published = everythingPublished($thread, $this->window);

    expect($published)->toContain('[redacted]')
        ->and($published)->not->toContain('sk-ant-')
        ->and($published)->not->toContain('yakph-');
})->with([
    'a tool result' => [['type' => 'user', 'uuid' => 'u1', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 't1', 'content' => 'key sk-ant-api03-abcdefghijklmnop and yakph-a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4']]]]],
    'a streamed delta' => [['type' => 'stream_event', 'api_message_id' => 'm1', 'event' => ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'sk-ant-api03-abcdefghijklmnop yakph-a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4']]]],
]);

it('redacts the stored text of a reply that was cut off', function () {
    $thread = Thread::factory()->create();
    $run = TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Failed]);
    $delta = fn (string $text): array => ['type' => 'stream_event', 'api_message_id' => 'm1', 'event' => ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]]];

    event(new ThreadActivity($thread, 1, 1, $delta('key sk-ant-')));
    event(new ThreadActivity($thread, 1, 2, $delta('api03-abcdefghijklmnop')));
    event(new TurnFailed($run));

    $entry = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'entry')->sole()->payload;

    expect($entry['blocks'][0]['text'])->toBe('key [redacted]');
});
