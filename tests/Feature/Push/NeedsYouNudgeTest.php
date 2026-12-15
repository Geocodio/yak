<?php

use App\Enums\ThreadBlockReason;
use App\Events\NeedsYouChangedBroadcast;
use App\Jobs\Push\NudgeNeedsYouJob;
use App\Models\Device;
use App\Models\Thread;
use App\Models\User;
use App\Services\Push\Desktop\NeedsYouNudges;
use App\Services\Threads\NeedsYouCount;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Cache::flush();
    Event::fake([NeedsYouChangedBroadcast::class]);
    $this->owner = User::factory()->create();
    $this->thread = Thread::factory()->create(['owner_user_id' => $this->owner->id, 'created_by_user_id' => $this->owner->id]);
    $this->mac = Device::factory()->mac()->create(['user_id' => $this->owner->id]);
});

function runNudgeCheck(): void
{
    app(NeedsYouNudges::class)->run();
}

it('nudges the owner when a thread starts needing them and again when it stops', function () {
    Queue::fake();
    $this->thread->update(['blocked_reason' => ThreadBlockReason::RestoreFailed, 'blocked_at' => now()]);
    Queue::assertPushed(NudgeNeedsYouJob::class, 1);

    expect(NeedsYouCount::for($this->owner))->toBe(1);
    runNudgeCheck();
    Event::assertDispatchedTimes(NeedsYouChangedBroadcast::class, 1);

    runNudgeCheck();
    Event::assertDispatchedTimes(NeedsYouChangedBroadcast::class, 1);

    $this->thread->update(['blocked_reason' => null, 'blocked_at' => null]);
    runNudgeCheck();
    Event::assertDispatchedTimes(NeedsYouChangedBroadcast::class, 2);
});

it('schedules one check for many changes in a row', function () {
    Queue::fake();

    $this->thread->update(['blocked_reason' => ThreadBlockReason::RestoreFailed, 'blocked_at' => now()]);
    $this->thread->update(['title' => 'Renamed']);
    Thread::factory()->create(['owner_user_id' => $this->owner->id]);

    Queue::assertPushed(NudgeNeedsYouJob::class, 1);
});

it('ignores the step attributes a running turn saves', function () {
    Queue::fake();

    $this->thread->update(['current_step' => 'Reading files']);

    Queue::assertNothingPushed();
});

it('schedules nothing and nudges nobody without a Mac', function () {
    Queue::fake();
    Device::query()->delete();

    $this->thread->update(['blocked_reason' => ThreadBlockReason::RestoreFailed, 'blocked_at' => now()]);
    runNudgeCheck();

    Queue::assertNothingPushed();
    Event::assertNotDispatched(NeedsYouChangedBroadcast::class);
});

it('nudges even when the person turned the push event off', function () {
    $this->owner->setPushPreferences(['needs_you' => false]);
    Queue::fake();

    $this->thread->update(['blocked_reason' => ThreadBlockReason::RestoreFailed, 'blocked_at' => now()]);
    runNudgeCheck();

    Event::assertDispatchedTimes(NeedsYouChangedBroadcast::class, 1);
});

it('broadcasts on the channel with no data', function () {
    $event = new NeedsYouChangedBroadcast($this->mac);

    expect($event->broadcastAs())->toBe('needs-you.changed')
        ->and($event->broadcastWith())->toBe([])
        ->and($event->broadcastOn()[0]->name)->toBe('private-desktop.' . $this->mac->id);
});

it('nudges each live Mac once and not a revoked one', function () {
    $second = Device::factory()->mac()->create(['user_id' => $this->owner->id]);
    $revoked = Device::factory()->mac()->create(['user_id' => $this->owner->id, 'revoked_at' => now()]);
    Queue::fake();

    $this->thread->update(['blocked_reason' => ThreadBlockReason::RestoreFailed, 'blocked_at' => now()]);
    runNudgeCheck();

    Event::assertDispatchedTimes(NeedsYouChangedBroadcast::class, 2);
    Event::assertDispatched(NeedsYouChangedBroadcast::class, fn (NeedsYouChangedBroadcast $event): bool => $event->device->is($second));
    Event::assertNotDispatched(NeedsYouChangedBroadcast::class, fn (NeedsYouChangedBroadcast $event): bool => $event->device->is($revoked));
});
