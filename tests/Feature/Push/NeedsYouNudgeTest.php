<?php

use App\Enums\ThreadBlockReason;
use App\Events\NeedsYouChangedBroadcast;
use App\Jobs\Push\CheckWidgetReloadsJob;
use App\Models\Device;
use App\Models\PublicTextCheck;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAccessRequest;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadDecision;
use App\Models\ThreadPlan;
use App\Models\ThreadSecretRequest;
use App\Models\User;
use App\Services\Push\Widgets\WidgetReloads;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

function ownThread(User $owner): Thread
{
    return Thread::factory()->create(['owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]);
}

function blockThread(Thread $thread, ?ThreadBlockReason $reason = ThreadBlockReason::RestoreFailed): void
{
    $thread->update(['blocked_reason' => $reason, 'blocked_at' => $reason === null ? null : now()]);
}

function runCheck(): void
{
    app(WidgetReloads::class)->check();
}

beforeEach(function () {
    Cache::flush();
    Event::fake([NeedsYouChangedBroadcast::class]);
    $this->owner = User::factory()->create();
    $this->thread = ownThread($this->owner);
    $this->mac = Device::factory()->mac()->create(['user_id' => $this->owner->id]);
});

it('nudges the owner when a thread starts needing them and again when it stops', function () {
    Queue::fake();
    blockThread($this->thread);
    Queue::assertPushed(CheckWidgetReloadsJob::class, 1);

    runCheck();
    Event::assertDispatchedTimes(NeedsYouChangedBroadcast::class, 1);

    runCheck();
    Event::assertDispatchedTimes(NeedsYouChangedBroadcast::class, 1);

    blockThread($this->thread, null);
    runCheck();
    Event::assertDispatchedTimes(NeedsYouChangedBroadcast::class, 2);
});

it('nudges when one thread stops needing the person and another starts, with the same count', function () {
    Queue::fake();
    $other = ownThread($this->owner);
    blockThread($this->thread);
    runCheck();

    blockThread($this->thread, null);
    blockThread($other);
    runCheck();

    Event::assertDispatchedTimes(NeedsYouChangedBroadcast::class, 2);
});

it('schedules one check for many changes in a row', function () {
    Queue::fake();

    blockThread($this->thread);
    $this->thread->update(['title' => 'Renamed']);
    ownThread($this->owner);

    Queue::assertPushed(CheckWidgetReloadsJob::class, 1);
});

it('schedules nothing for the step attributes or the heartbeat of a running turn', function () {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id]);
    Cache::flush();
    Queue::fake();

    $this->thread->update(['current_step' => 'Reading files']);
    $run->update(['oneshot_heartbeat_at' => now()]);
    $run->update(['runner_errors' => [['at' => now()->toIso8601String(), 'error' => 'x']]]);

    Queue::assertNothingPushed();
});

it('schedules a check for each other input of the needs-you rows', function (Closure $change) {
    Queue::fake();

    $change($this->thread, $this->owner);

    Queue::assertPushed(CheckWidgetReloadsJob::class);
})->with([
    'access request' => [fn (Thread $thread) => ThreadAccessRequest::factory()->create(['thread_id' => $thread->id])],
    'plan' => [fn (Thread $thread) => ThreadPlan::factory()->create(['thread_id' => $thread->id])],
    'connection request' => [fn (Thread $thread) => ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id])],
    'request for a key' => [fn (Thread $thread) => ThreadSecretRequest::factory()->create(['thread_id' => $thread->id, 'user_id' => $thread->created_by_user_id])],
    'decision' => [fn (Thread $thread) => ThreadDecision::factory()->create(['thread_id' => $thread->id])],
    'public text check' => [fn (Thread $thread) => PublicTextCheck::factory()->create(['to_thread_id' => $thread->id])],
    'stack message' => [fn (Thread $thread) => StackThreadMessage::factory()->create(['from_thread_id' => $thread->id])],
]);

it('nudges nobody without a live Mac and schedules nothing', function () {
    Queue::fake();
    Device::query()->delete();

    blockThread($this->thread);
    runCheck();

    Queue::assertNothingPushed();
    Event::assertNotDispatched(NeedsYouChangedBroadcast::class);
});

it('does not nudge a person whose rows did not change', function () {
    $stranger = User::factory()->create();
    Device::factory()->mac()->create(['user_id' => $stranger->id]);
    runCheck();
    Event::assertDispatchedTimes(NeedsYouChangedBroadcast::class, 2);

    Queue::fake();
    blockThread($this->thread);
    runCheck();

    Event::assertDispatchedTimes(NeedsYouChangedBroadcast::class, 3);
    Event::assertDispatched(NeedsYouChangedBroadcast::class, fn (NeedsYouChangedBroadcast $event): bool => $event->device->is($this->mac));
});

it('nudges even when the person turned the push event off', function () {
    $this->owner->setPushPreferences(['needs_you' => false]);
    Queue::fake();

    blockThread($this->thread);
    runCheck();

    Event::assertDispatchedTimes(NeedsYouChangedBroadcast::class, 1);
});

it('nudges each live Mac once and not a revoked one', function () {
    $second = Device::factory()->mac()->create(['user_id' => $this->owner->id]);
    $revoked = Device::factory()->mac()->create(['user_id' => $this->owner->id, 'revoked_at' => now()]);
    Queue::fake();

    blockThread($this->thread);
    runCheck();

    Event::assertDispatchedTimes(NeedsYouChangedBroadcast::class, 2);
    Event::assertDispatched(NeedsYouChangedBroadcast::class, fn (NeedsYouChangedBroadcast $event): bool => $event->device->is($second));
    Event::assertNotDispatched(NeedsYouChangedBroadcast::class, fn (NeedsYouChangedBroadcast $event): bool => $event->device->is($revoked));
});

it('broadcasts on the channel with no data', function () {
    $event = new NeedsYouChangedBroadcast($this->mac);

    expect($event->broadcastAs())->toBe('needs-you.changed')
        ->and($event->broadcastWith())->toBe([])
        ->and($event->broadcastOn()[0]->name)->toBe('private-desktop.' . $this->mac->id);
});
