<?php

use App\Events\DesktopNotificationBroadcast;
use App\Jobs\Push\SendApnsAlertJob;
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

it('broadcasts once to a person who only has a Mac, even with two Macs', function () {
    Event::fake([DesktopNotificationBroadcast::class]);
    Device::factory()->mac()->count(2)->create(['user_id' => $this->user->id]);

    expect(sendDesktopPush($this->thread, $this->user))->toBe(1);

    Event::assertDispatchedTimes(DesktopNotificationBroadcast::class, 1);
    Event::assertDispatched(DesktopNotificationBroadcast::class, function (DesktopNotificationBroadcast $event): bool {
        return $event->broadcastAs() === 'desktop.notification'
            && $event->broadcastOn()[0]->name === 'private-desktop.' . $this->user->id
            && $event->broadcastWith()['body'] === 'Turn done'
            && $event->broadcastWith()['kind'] === 'thread'
            && $event->broadcastWith()['needsYouCount'] === 0;
    });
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

it('sends nothing when the toggle is off, the person is viewing, or the device is revoked', function (string $case) {
    Event::fake([DesktopNotificationBroadcast::class]);
    $device = Device::factory()->mac()->create(['user_id' => $this->user->id]);

    match ($case) {
        'toggle' => $this->user->setPushPreferences(['turn_finished' => false]),
        'viewing' => $this->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnTrue(),
        'revoked' => $device->update(['revoked_at' => now()]),
    };

    expect(sendDesktopPush($this->thread, $this->user))->toBe(0);
    Event::assertNotDispatched(DesktopNotificationBroadcast::class);
})->with(['toggle', 'viewing', 'revoked']);

it('sends nothing to a person with only a phone', function () {
    Event::fake([DesktopNotificationBroadcast::class]);
    Device::factory()->phone()->create(['user_id' => $this->user->id]);

    expect(sendDesktopPush($this->thread, $this->user))->toBe(0);
    Event::assertNotDispatched(DesktopNotificationBroadcast::class);
});

it('reaches the Mac and the phone when the person has both', function () {
    Event::fake([DesktopNotificationBroadcast::class]);
    Device::factory()->mac()->create(['user_id' => $this->user->id]);
    fakeApns();
    alertTokenFor($this->user);
    Queue::fake();

    sendDesktopPush($this->thread, $this->user);

    Event::assertDispatchedTimes(DesktopNotificationBroadcast::class, 1);
    Queue::assertPushed(SendApnsAlertJob::class);
});

it('reports a failing broadcast and still counts the person', function () {
    Event::listen(DesktopNotificationBroadcast::class, fn () => throw new RuntimeException('reverb down'));
    Device::factory()->mac()->create(['user_id' => $this->user->id]);
    $reported = [];
    $this->app->make(ExceptionHandler::class)->reportable(function (RuntimeException $exception) use (&$reported) {
        $reported[] = $exception->getMessage();
    });

    expect(sendDesktopPush($this->thread, $this->user))->toBe(1)->and($reported)->toBe(['reverb down']);
});

it('sends an account problem to the Mac with kind account', function () {
    Event::fake([DesktopNotificationBroadcast::class]);
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    Device::factory()->mac()->create(['user_id' => $this->user->id]);

    app(AccountProblemPush::class)->send($account, 'expired');

    Event::assertDispatched(DesktopNotificationBroadcast::class, fn (DesktopNotificationBroadcast $event): bool => $event->broadcastWith()['kind'] === 'account');
});
