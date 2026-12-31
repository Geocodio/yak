<?php

use App\Enums\PushTokenKind;
use App\Enums\ThreadShareMode;
use App\Enums\TurnState;
use App\Jobs\Push\CheckWidgetReloadsJob;
use App\Jobs\Push\SendWidgetReloadJob;
use App\Models\Device;
use App\Models\DevicePushToken;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Devices\DeviceRevoker;
use App\Services\Push\Widgets\WidgetFingerprint;
use App\Services\Push\Widgets\WidgetReloads;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadSharing;
use App\Services\Threads\TurnFinisher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00', 'UTC'));
    $this->user = User::factory()->create(['name' => 'Test person']);
    $device = Device::factory()->phone()->forUser($this->user)->create(['name' => 'Test phone']);
    $this->token = DevicePushToken::factory()->create(['device_id' => $device->id, 'kind' => PushTokenKind::Widget, 'token' => str_repeat('b2', 32)]);
});

/** Changes what the person's widgets show, then runs a check. */
function changeWidgetsAndCheck(User $user): void
{
    Thread::factory()->create(['created_by_user_id' => $user->id, 'blocked_reason' => 'usage_limit']);
    app(WidgetReloads::class)->check();
}

/** A thread of the person, with the pending check of its creation forgotten and the queue faked. */
function quietThread(User $user): Thread
{
    Queue::fake();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id]);
    Cache::forget('widget-reloads:check');
    Queue::fake();

    return $thread;
}

function reloadJobs(): array
{
    return Queue::pushed(SendWidgetReloadJob::class)->all();
}

it('sends at most once a minute per device and keeps the last change', function () {
    fakeApns();
    Queue::fake();
    app(WidgetReloads::class)->check();
    expect(reloadJobs())->toHaveCount(1); // the first check has no stored state

    $this->travel(10)->seconds();
    changeWidgetsAndCheck($this->user);
    $this->travel(10)->seconds();
    changeWidgetsAndCheck($this->user);

    $jobs = reloadJobs();
    expect($jobs)->toHaveCount(2)
        ->and($jobs[0]->isDelayed)->toBeFalse()
        ->and($jobs[1]->isDelayed)->toBeTrue()
        ->and($jobs[1]->delay->getTimestamp())->toBe(now()->getTimestamp() + 40);

    // second 59: covered by the pending send
    $this->travel(39)->seconds();
    changeWidgetsAndCheck($this->user);
    expect(reloadJobs())->toHaveCount(2);

    // second 60: the delayed send runs and opens a new window
    $this->travel(1)->seconds();
    app()->call([$jobs[1], 'handle']);
    expect(apnsRequests('/3/device/'))->toHaveCount(1);

    // second 65: one more send, delayed to second 120
    $this->travel(5)->seconds();
    changeWidgetsAndCheck($this->user);
    $jobs = reloadJobs();
    expect($jobs)->toHaveCount(3)
        ->and($jobs[2]->isDelayed)->toBeTrue()
        ->and($jobs[2]->delay->getTimestamp())->toBe(now()->getTimestamp() + 55);

    // second 120 runs it; second 121 gets a send delayed to 180
    $this->travel(55)->seconds();
    app()->call([$jobs[2], 'handle']);
    $this->travel(1)->seconds();
    changeWidgetsAndCheck($this->user);
    expect(reloadJobs())->toHaveCount(4)
        ->and(reloadJobs()[3]->delay->getTimestamp())->toBe(now()->getTimestamp() + 59);
});

it('skips a delayed send when a send already went out after it was queued', function () {
    fakeApns();
    Queue::fake();
    app(WidgetReloads::class)->check();
    $this->travel(10)->seconds();
    changeWidgetsAndCheck($this->user);
    $delayed = reloadJobs()[1];

    // The queue backlog holds the delayed job past the window; a change then sends at once.
    $this->travel(90)->seconds();
    changeWidgetsAndCheck($this->user);
    expect(reloadJobs())->toHaveCount(3);

    app()->call([$delayed, 'handle']);

    expect(apnsRequests('/3/device/'))->toBeEmpty();
});

it('sends a reload without thread data, only on a change, and deletes a gone token', function () {
    fakeApns(['api.push.apple.com/*' => Http::sequence()->push([], 200)->push(['reason' => 'Unregistered'], 410)]);
    privateThreadOf($this->user, ['title' => 'Private notes on billing']);

    app(WidgetReloads::class)->check();

    $request = apnsRequests('/3/device/')[0];
    $body = json_decode($request->body(), true);
    expect($request->header('apns-push-type'))->toBe(['widgets'])
        ->and($request->header('apns-topic'))->toBe(['com.example.yak.push-type.widgets'])
        ->and($body)->toBe(['aps' => ['content-changed' => true]])
        ->and($this->token->fresh()->last_sent_at)->not->toBeNull();
    ContractFixture::assertMatches('app', 'push/widget-reload', $body);

    $this->travel(2)->minutes();
    app(WidgetReloads::class)->check();
    expect(apnsRequests('/3/device/'))->toHaveCount(1);

    changeWidgetsAndCheck($this->user);
    expect(DevicePushToken::query()->whereKey($this->token->id)->exists())->toBeFalse();
});

it('sends nothing without a key, to a revoked phone or to a phone without a widget token', function () {
    fakeApns();
    config(['yak.apns.key_path' => null]);
    app(WidgetReloads::class)->check();

    fakeApns();
    app(DeviceRevoker::class)->revoke($this->token->device);
    app(WidgetReloads::class)->check();

    alertTokenFor(User::factory()->create());
    app(WidgetReloads::class)->check();

    expect(apnsRequests('/3/device/'))->toBeEmpty();
});

it('sends no reload to a phone marked revoked, queued or not', function () {
    fakeApns();
    $this->token->device->forceFill(['revoked_at' => now()])->save();

    Queue::fake();
    app(WidgetReloads::class)->check();
    Queue::assertNotPushed(SendWidgetReloadJob::class);
    app()->call([new SendWidgetReloadJob($this->token->id, false), 'handle']);

    expect(apnsRequests('/3/device/'))->toBeEmpty();
});

it('checks only people with a widget token', function () {
    fakeApns();
    $threadQueries = function (Closure $work): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();

        return collect(DB::getQueryLog())->filter(fn ($query) => preg_match('/from ["`]threads["`]/', $query['query']) === 1)->count();
    };
    User::factory()->count(3)->create();

    $ofOnePerson = $threadQueries(fn () => WidgetFingerprint::for($this->user));

    expect($threadQueries(fn () => app(WidgetReloads::class)->check()))->toBe($ofOnePerson);
});

it('queues one check for many changes', function () {
    Queue::fake();
    Cache::forget('widget-reloads:check');

    Thread::factory()->count(3)->create(['created_by_user_id' => $this->user->id]);

    Queue::assertPushed(CheckWidgetReloadsJob::class, 1);
});

it('queues no check without a widget token', function () {
    Queue::fake();
    DevicePushToken::query()->delete();
    Cache::forget('widget-reloads:check');

    Thread::factory()->create(['created_by_user_id' => $this->user->id]);

    Queue::assertNothingPushed();
});

it('checks a status change but not a step save or a save that writes nothing', function () {
    $thread = quietThread($this->user);

    $thread->update(['current_step' => 'Reading files', 'last_activity_at' => now()->addMinute()]);
    Thread::query()->find($thread->id)->save();
    Queue::assertNothingPushed();

    $thread->update(['blocked_reason' => 'usage_limit']);
    Cache::forget('widget-reloads:check');
    $thread->update(['blocked_reason' => null]);
    Queue::assertPushed(CheckWidgetReloadsJob::class, 2);
});

it('queues a check only after a commit and none for a rollback', function () {
    $thread = quietThread($this->user);

    DB::beginTransaction();
    $thread->update(['blocked_reason' => 'usage_limit']);
    DB::rollBack();
    expect(Cache::has('widget-reloads:check'))->toBeFalse();
    Queue::assertNothingPushed();

    DB::beginTransaction();
    $thread->update(['blocked_reason' => 'usage_limit']);
    expect(Cache::has('widget-reloads:check'))->toBeFalse();
    DB::commit();
    Queue::assertPushed(CheckWidgetReloadsJob::class, 1);
});

it('checks when a turn ends, a share recipient is removed or a thread is deleted', function (Closure $arrange) {
    $thread = quietThread($this->user);
    $change = $arrange($thread, $this->user);
    Cache::forget('widget-reloads:check');
    Queue::fake();

    $change();

    Queue::assertPushed(CheckWidgetReloadsJob::class, 1);
})->with([
    'a turn ends' => [function (Thread $thread) {
        $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'started_at' => now()]);

        return function () use ($thread, $run) {
            $events = [];
            app(TurnFinisher::class)->finish($thread, $run, TurnState::Completed, $events);
            $thread->save();
        };
    }],
    'a share recipient is removed' => [function (Thread $thread, User $owner) {
        app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [User::factory()->create()->id]);

        return fn () => app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, []);
    }],
    'a thread is deleted' => [fn (Thread $thread) => fn () => app(ThreadDeleter::class)->delete($thread)],
]);

it('never breaks a model save when the cache fails', function () {
    Exceptions::fake();
    Cache::shouldReceive('has')->andThrow(new RuntimeException('cache down'));

    $thread = Thread::factory()->create(['created_by_user_id' => $this->user->id]);

    expect($thread->exists)->toBeTrue();
    Exceptions::assertReported(RuntimeException::class);
});
