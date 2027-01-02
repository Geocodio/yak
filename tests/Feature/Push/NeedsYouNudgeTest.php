<?php

use App\Enums\ThreadBlockReason;
use App\Events\NeedsYouChangedBroadcast;
use App\Jobs\Push\CheckWidgetReloadsJob;
use App\Models\Device;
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

function nudgeThread(User $owner): Thread
{
    return Thread::factory()->create(['owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]);
}

function nudgeBlock(Thread $thread, ?ThreadBlockReason $reason = ThreadBlockReason::RestoreFailed): void
{
    $thread->update(['blocked_reason' => $reason, 'blocked_at' => $reason === null ? null : now()]);
}

/** Runs the check and returns the ids of every Mac nudged so far. */
function nudgedMacs(): array
{
    app(WidgetReloads::class)->check();

    return Event::dispatched(NeedsYouChangedBroadcast::class)->map(fn (array $arguments): int => $arguments[0]->device->id)->all();
}

beforeEach(function () {
    Cache::flush();
    Event::fake([NeedsYouChangedBroadcast::class]);
    $this->owner = User::factory()->create();
    $this->thread = nudgeThread($this->owner);
    $this->mac = Device::factory()->mac()->create(['user_id' => $this->owner->id]);
    Queue::fake();
});

it('nudges when the rows that need a person change, also when the count stays the same', function () {
    $this->owner->setPushPreferences(['needs_you' => false]);
    $other = nudgeThread($this->owner);
    nudgeBlock($this->thread);
    Queue::assertPushed(CheckWidgetReloadsJob::class, 1);

    expect(nudgedMacs())->toHaveCount(1)
        ->and(nudgedMacs())->toHaveCount(1);

    nudgeBlock($this->thread, null);
    nudgeBlock($other);
    expect(nudgedMacs())->toHaveCount(2);

    nudgeBlock($other, null);
    expect(nudgedMacs())->toHaveCount(3);
});

it('nudges each live Mac of the person whose rows changed and nobody else', function () {
    $second = Device::factory()->mac()->create(['user_id' => $this->owner->id]);
    Device::factory()->mac()->create(['user_id' => $this->owner->id, 'revoked_at' => now()]);
    $stranger = Device::factory()->mac()->create(['user_id' => User::factory()->create()->id]);
    expect(nudgedMacs())->toEqualCanonicalizing([$this->mac->id, $second->id, $stranger->id]);

    nudgeBlock($this->thread);

    expect(array_slice(nudgedMacs(), 3))->toEqualCanonicalizing([$this->mac->id, $second->id]);
});

it('schedules one check for many changes in a row', function () {
    nudgeBlock($this->thread);
    $this->thread->update(['title' => 'Renamed']);
    nudgeThread($this->owner);

    Queue::assertPushed(CheckWidgetReloadsJob::class, 1);
});

it('schedules nothing for the step or the heartbeat of a running turn', function () {
    $run = TaskRun::factory()->create(['thread_id' => $this->thread->id]);
    Cache::flush();
    Queue::fake();

    $this->thread->update(['current_step' => 'Reading files']);
    $run->update(['oneshot_heartbeat_at' => now()]);
    $run->update(['runner_errors' => [['at' => now()->toIso8601String(), 'error' => 'x']]]);

    Queue::assertNothingPushed();
});

it('schedules a check for each other input of the needs-you rows', function (string $model, string $column) {
    $row = $model::factory()->make([$column => $this->thread->id]);
    // The factory saved the row's parents, whose own checks would hide a missing one for the row.
    Cache::flush();
    Queue::fake();

    $row->save();

    Queue::assertPushed(CheckWidgetReloadsJob::class);
})->with([
    'access request' => [ThreadAccessRequest::class, 'thread_id'],
    'plan' => [ThreadPlan::class, 'thread_id'],
    'connection request' => [ThreadConnectionRequest::class, 'thread_id'],
    'request for a key' => [ThreadSecretRequest::class, 'thread_id'],
    'decision' => [ThreadDecision::class, 'thread_id'],
    'stack message' => [StackThreadMessage::class, 'from_thread_id'],
]);

it('nudges nobody without a live Mac and schedules nothing', function () {
    Device::query()->delete();

    nudgeBlock($this->thread);

    expect(nudgedMacs())->toBe([]);
    Queue::assertNothingPushed();
});
