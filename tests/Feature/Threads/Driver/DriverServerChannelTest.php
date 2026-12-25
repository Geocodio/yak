<?php

use App\DataTransferObjects\StreamEntry;
use App\Enums\TurnState;
use App\Events\ThreadActivity;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\ThreadDriver;
use Illuminate\Support\Facades\Event;

function exitedEntry(string $channel, array $line = ['type' => 'broker.runner_exited', 'generation' => 1, 'exit_code' => 0], bool $fromBroker = true): StreamEntry
{
    return app(BrokerStreams::class)->pushOut($channel, 1, 1, $line, $fromBroker);
}

it('ignores a line of a server that is not the thread\'s', function () {
    $thread = Thread::factory()->create(['sandbox_host' => 'runner-1']);
    $before = $thread->fresh()->getAttributes();

    app(ThreadDriver::class)->handle(exitedEntry("threads:{$thread->id}"));

    expect($thread->fresh()->getAttributes())->toBe($before);
});

it('ignores a stream line of a server that is not the thread\'s and takes it on the thread\'s own', function () {
    Event::fake([ThreadActivity::class]);
    $thread = Thread::factory()->create(['sandbox_host' => 'runner-1']);
    $thread->forceFill(['runner_generation' => 1, 'applied_generation' => 0, 'last_activity_at' => now()->subHour()])->save();
    $before = $thread->fresh()->last_activity_at;
    $line = ['type' => 'stream_event', 'event' => []];

    app(ThreadDriver::class)->handle(exitedEntry("threads:{$thread->id}", $line, false));

    expect($thread->fresh()->last_activity_at->equalTo($before))->toBeTrue();
    Event::assertNotDispatched(ThreadActivity::class);

    app(ThreadDriver::class)->handle(exitedEntry("threads:{$thread->id}@runner-1", $line, false));

    expect($thread->fresh()->last_activity_at->equalTo($before))->toBeFalse();
    Event::assertDispatched(ThreadActivity::class);
});

it('fails the running turn only for a line of the thread\'s own server', function () {
    $thread = Thread::factory()->create(['sandbox_host' => 'runner-1']);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running]);

    app(ThreadDriver::class)->failTurnOf(exitedEntry("threads:{$thread->id}"));

    expect($run->fresh()->turn_state)->toBe(TurnState::Running);

    app(ThreadDriver::class)->failTurnOf(exitedEntry("threads:{$thread->id}@runner-1"));

    expect($run->fresh()->turn_state)->toBe(TurnState::Failed);
});

it('applies a line of the thread\'s own server', function () {
    $thread = Thread::factory()->create(['sandbox_host' => 'runner-1']);

    app(ThreadDriver::class)->handle(exitedEntry("threads:{$thread->id}@runner-1"));

    expect($thread->fresh()->applied_generation)->toBe(1);
});
