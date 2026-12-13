<?php

use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSource;
use App\Enums\TurnState;
use App\Events\ThreadSandboxSlotFreed;
use App\Http\Resources\Redesign\ThreadWaitingData;
use App\Http\Resources\ThreadNoticeData;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadParticipants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

function awakeFor(?User $owner, bool $running = false): Thread
{
    $thread = Thread::factory()->create(['owner_user_id' => $owner?->id, 'sandbox_container' => 'c-' . Str::random(6), 'sandbox_state' => ThreadSandboxState::Running, 'runner_state' => RunnerState::Idle, 'last_activity_at' => now(), 'title' => 'Moves the search']);

    if ($running) {
        TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'started_at' => now()->subSeconds(90)]);
    }

    return $thread;
}

function waitingThread(?User $owner, int $minutesAgo, array $attributes = []): Thread
{
    return Thread::factory()->stopped()->create(['owner_user_id' => $owner?->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()->subMinutes($minutesAgo), 'last_activity_at' => now(), ...$attributes]);
}

beforeEach(function () {
    Sleep::fake();
    config(['yak.threads.awake_cap' => 3, 'yak.threads.person_awake_cap' => 3]);
});

it('the page says the place in line from the first second', function () {
    $viewer = User::factory()->create();
    awakeFor(User::factory()->create(), running: true);
    waitingThread(User::factory()->create(), 10);
    $mine = waitingThread($viewer, 3);

    $data = ThreadWaitingData::for($mine, $viewer);

    expect($data)->toMatchArray(['place' => 2, 'total' => 2, 'canRunNext' => true, 'isNext' => false])
        ->and($data['running'])->toHaveCount(1)
        ->and($data['running'][0]['seconds'])->toBeGreaterThanOrEqual(90)
        ->and(ThreadWaitingData::for(Thread::factory()->create(), $viewer))->toBeNull();
});

it('run next moves the thread to the front and never stops another thread', function () {
    $priya = User::factory()->create();
    $sam = User::factory()->create();
    $busy = awakeFor($sam, running: true);
    $first = waitingThread($sam, 10);
    $mine = waitingThread($priya, 1);
    app(ThreadParticipants::class)->record($mine, $sam);
    app(ThreadParticipants::class)->record($mine, $priya);

    $this->actingAs($priya)->post(route('threads.run-next', $mine))->assertRedirect();

    expect($mine->fresh()->waiting_priority_at)->not->toBeNull()
        ->and(ThreadWaitingData::for($mine->fresh(), $priya)['isNext'])->toBeTrue()
        ->and(ThreadWaitingData::for($first->fresh(), $sam)['place'])->toBe(2)
        ->and($busy->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(DB::table('thread_events')->where('thread_id', $mine->id)->where('type', 'action')->get()->map(fn ($row) => json_decode($row->payload, true)['kind'])->all())->toContain('queue.run_next');
});

it('only a person who can drive may press it', function () {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $mine = waitingThread($owner, 1, ['visibility' => 'private']);

    $this->actingAs($stranger)->post(route('threads.run-next', $mine))->assertNotFound();

    expect($mine->fresh()->waiting_priority_at)->toBeNull();
});

it('two presses do no harm', function () {
    $priya = User::factory()->create();
    $mine = waitingThread($priya, 1);

    $this->actingAs($priya)->post(route('threads.run-next', $mine))->assertRedirect();
    $stamp = $mine->fresh()->waiting_priority_at;
    $this->travel(5)->seconds();
    $this->actingAs($priya)->post(route('threads.run-next', $mine))->assertRedirect()->assertSessionHasNoErrors();

    expect($mine->fresh()->waiting_priority_at->equalTo($stamp))->toBeTrue();

    // A thread that stopped waiting shows its new state instead of an error page.
    $mine->update(['blocked_reason' => null, 'blocked_at' => null, 'waiting_priority_at' => null]);
    $this->actingAs($priya)->post(route('threads.run-next', $mine))->assertRedirect()->assertSessionHasNoErrors();
    expect($mine->fresh()->waiting_priority_at)->toBeNull();
});

it('the free place goes to the waiting person with the fewest awake sandboxes', function () {
    Event::fake([ThreadSandboxSlotFreed::class]);
    $busyPerson = User::factory()->create();
    $freshPerson = User::factory()->create();
    awakeFor($busyPerson);
    awakeFor($busyPerson);
    $olderBusy = waitingThread($busyPerson, 30);
    $fresher = waitingThread($freshPerson, 1);

    test()->artisan('yak:thread-sandboxes')->assertSuccessful();

    Event::assertDispatchedTimes(ThreadSandboxSlotFreed::class, 1);
    Event::assertDispatched(ThreadSandboxSlotFreed::class, fn (ThreadSandboxSlotFreed $event): bool => $event->thread->id === $fresher->id);
    expect($olderBusy->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForSandbox);
});

it('automation runs wait behind people', function () {
    Event::fake([ThreadSandboxSlotFreed::class]);
    awakeFor(null);
    awakeFor(null);
    $automation = waitingThread(null, 60, ['source' => ThreadSource::Automation]);
    $person = waitingThread(User::factory()->create(), 1);

    test()->artisan('yak:thread-sandboxes')->assertSuccessful();

    Event::assertDispatched(ThreadSandboxSlotFreed::class, fn (ThreadSandboxSlotFreed $event): bool => $event->thread->id === $person->id);
    expect($automation->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForSandbox);
});

it('names the configured idle time in the waiting notice', function () {
    config(['yak.threads.eviction_grace_minutes' => 7]);
    $thread = waitingThread(User::factory()->create(), 1);

    $notice = ThreadNoticeData::for($thread, null);

    expect(json_encode($notice))->toContain('after 7 idle minutes')->not->toContain('5 idle minutes');
});
