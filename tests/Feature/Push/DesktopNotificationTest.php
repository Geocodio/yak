<?php

use App\Events\DesktopNotificationBroadcast;
use App\Jobs\Push\SendApnsAlertJob;
use App\Jobs\Push\SendDesktopNotificationJob;
use App\Models\ClaudeAccount;
use App\Models\Device;
use App\Models\Thread;
use App\Models\User;
use App\Services\Push\AccountProblemPush;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPresence;
use App\Services\Push\ThreadPush;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

function sendDesktopPush(Thread $thread, User $user): int
{
    return app(ThreadPush::class)->send(PushEvent::TurnFinished, $thread, [$user], 'Turn done');
}

beforeEach(function () {
    $this->thread = Thread::factory()->create(['title' => 'Plain team thread']);
    $this->user = User::factory()->create();
});

it('broadcasts once to each of the Macs of a person', function () {
    Event::fake([DesktopNotificationBroadcast::class]);
    $macs = Device::factory()->mac()->count(2)->create(['user_id' => $this->user->id]);

    expect(sendDesktopPush($this->thread, $this->user))->toBe(1);

    Event::assertDispatchedTimes(DesktopNotificationBroadcast::class, 2);
    foreach ($macs as $mac) {
        Event::assertDispatched(DesktopNotificationBroadcast::class, function (DesktopNotificationBroadcast $event) use ($mac): bool {
            return $event->device->is($mac)
                && $event->broadcastAs() === 'desktop.notification'
                && $event->broadcastOn()[0]->name === 'private-desktop.' . $mac->id
                && $event->broadcastWith()['body'] === 'Turn done'
                && $event->broadcastWith()['kind'] === 'thread'
                && $event->broadcastWith()['needsYouCount'] === 0;
        });
    }
});

it('does not broadcast on the channel of a revoked Mac', function () {
    Event::fake([DesktopNotificationBroadcast::class]);
    $revoked = Device::factory()->mac()->create(['user_id' => $this->user->id, 'revoked_at' => now()]);
    $live = Device::factory()->mac()->create(['user_id' => $this->user->id]);

    sendDesktopPush($this->thread, $this->user);

    Event::assertDispatchedTimes(DesktopNotificationBroadcast::class, 1);
    Event::assertDispatched(DesktopNotificationBroadcast::class, fn (DesktopNotificationBroadcast $event): bool => $event->device->is($live) && ! $event->device->is($revoked));
});

it('queues the work instead of broadcasting inside the request', function () {
    Queue::fake();
    Device::factory()->mac()->create(['user_id' => $this->user->id]);

    sendDesktopPush($this->thread, $this->user);

    Queue::assertPushed(SendDesktopNotificationJob::class, 1);
});

it('matches the contract fixture', function () {
    Event::fake([DesktopNotificationBroadcast::class]);
    Device::factory()->mac()->create(['user_id' => $this->user->id]);
    sendDesktopPush($this->thread, $this->user);

    Event::assertDispatched(DesktopNotificationBroadcast::class, function (DesktopNotificationBroadcast $event): bool {
        ContractFixture::assertMatches('app', 'desktop-notification', $event->broadcastWith(), ['id', 'tag', 'url']);

        return true;
    });
});

it('sends nothing when the toggle is off, the person is viewing, the thread is hidden, or the device is revoked', function (string $case) {
    Event::fake([DesktopNotificationBroadcast::class]);
    $device = Device::factory()->mac()->create(['user_id' => $this->user->id]);

    match ($case) {
        'toggle' => $this->user->setPushPreferences(['turn_finished' => false]),
        'viewing' => $this->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnTrue(),
        'hidden' => $this->thread = privateThreadOf(User::factory()->create()),
        'revoked' => $device->update(['revoked_at' => now()]),
    };

    expect(sendDesktopPush($this->thread, $this->user))->toBe(0);
    Event::assertNotDispatched(DesktopNotificationBroadcast::class);
})->with(['toggle', 'viewing', 'hidden', 'revoked']);

it('shows the title and message of a private thread to a Mac', function () {
    Event::fake([DesktopNotificationBroadcast::class]);
    Device::factory()->mac()->create(['user_id' => $this->user->id]);

    sendDesktopPush(privateThreadOf($this->user, ['title' => 'Plan the move']), $this->user);

    Event::assertDispatched(DesktopNotificationBroadcast::class, fn (DesktopNotificationBroadcast $event): bool => $event->broadcastWith()['title'] === 'Plan the move' && $event->broadcastWith()['body'] !== 'Open Yak to read it.');
});

it('sends nothing to a person with only a phone', function () {
    Queue::fake();
    Device::factory()->phone()->create(['user_id' => $this->user->id]);

    expect(sendDesktopPush($this->thread, $this->user))->toBe(0);
    Queue::assertNothingPushed();
});

it('reaches the Mac and the phone when the person has both', function () {
    Queue::fake();
    fakeApns();
    alertTokenFor($this->user);
    Device::factory()->mac()->create(['user_id' => $this->user->id]);

    sendDesktopPush($this->thread, $this->user);

    Queue::assertPushed(SendDesktopNotificationJob::class, 1);
    Queue::assertPushed(SendApnsAlertJob::class, 1);
});

it('reports a broadcast that throws, still tries the next Mac, and leaves the phone push alone', function () {
    Queue::fake();
    fakeApns();
    alertTokenFor($this->user);
    Device::factory()->mac()->count(2)->create(['user_id' => $this->user->id]);
    $attempts = 0;
    Event::listen(DesktopNotificationBroadcast::class, function () use (&$attempts) {
        $attempts++;

        throw new RuntimeException('reverb down');
    });
    $reported = [];
    $this->app->make(ExceptionHandler::class)->reportable(function (RuntimeException $exception) use (&$reported) {
        $reported[] = $exception->getMessage();
    });

    expect(sendDesktopPush($this->thread, $this->user))->toBe(1);
    Queue::assertPushed(SendApnsAlertJob::class, 1);

    Queue::pushed(SendDesktopNotificationJob::class)->first()->handle();

    expect($attempts)->toBe(2)->and($reported)->toBe(['reverb down', 'reverb down']);
});

it('sends an account problem to the Mac with kind account', function () {
    Event::fake([DesktopNotificationBroadcast::class]);
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    Device::factory()->mac()->create(['user_id' => $this->user->id]);

    app(AccountProblemPush::class)->send($account, 'expired');

    Event::assertDispatched(DesktopNotificationBroadcast::class, fn (DesktopNotificationBroadcast $event): bool => $event->broadcastWith()['kind'] === 'account');
});
