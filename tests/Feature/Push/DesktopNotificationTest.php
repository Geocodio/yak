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

function sendToMac(Thread $thread, User $user): int
{
    return app(ThreadPush::class)->send(PushEvent::TurnFinished, $thread, [$user], 'Turn done');
}

beforeEach(function () {
    $this->thread = Thread::factory()->create(['title' => 'Plain team thread']);
    $this->user = User::factory()->create();
});

it('broadcasts the contract payload once to each live Mac of a person', function () {
    Event::fake([DesktopNotificationBroadcast::class]);
    $macs = Device::factory()->mac()->count(2)->create(['user_id' => $this->user->id]);
    Device::factory()->mac()->create(['user_id' => $this->user->id, 'revoked_at' => now()]);
    Device::factory()->mac()->create(['user_id' => User::factory()->create()->id]);

    expect(sendToMac($this->thread, $this->user))->toBe(1);

    $events = Event::dispatched(DesktopNotificationBroadcast::class)->map(fn (array $arguments) => $arguments[0]);
    expect($events->map(fn (DesktopNotificationBroadcast $event): string => $event->broadcastOn()[0]->name)->all())
        ->toEqualCanonicalizing($macs->map(fn (Device $mac): string => "private-desktop.{$mac->id}")->all())
        ->and($events[0]->broadcastAs())->toBe('desktop.notification')
        ->and($events[0]->broadcastWith())->toMatchArray(['body' => 'Turn done', 'kind' => 'thread', 'needsYouCount' => 0]);
    ContractFixture::assertMatches('app', 'desktop-notification', $events[0]->broadcastWith(), ['id', 'tag', 'url']);
});

it('sends nothing to a Mac when the switch is off, the person is viewing, the thread is hidden or the Mac is revoked', function (string $case) {
    Event::fake([DesktopNotificationBroadcast::class]);
    $mac = Device::factory()->mac()->create(['user_id' => $this->user->id]);

    match ($case) {
        'toggle' => $this->user->setPushPreferences(['turn_finished' => false]),
        'viewing' => $this->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnTrue(),
        'hidden' => $this->thread = privateThreadOf(User::factory()->create()),
        'revoked' => $mac->update(['revoked_at' => now()]),
    };

    expect(sendToMac($this->thread, $this->user))->toBe(0);
    Event::assertNotDispatched(DesktopNotificationBroadcast::class);
})->with(['toggle', 'viewing', 'hidden', 'revoked']);

it('shows the title and message of a private thread to the Mac of its owner', function () {
    Event::fake([DesktopNotificationBroadcast::class]);
    Device::factory()->mac()->create(['user_id' => $this->user->id]);

    sendToMac(privateThreadOf($this->user, ['title' => 'Plan the move']), $this->user);

    Event::assertDispatched(DesktopNotificationBroadcast::class, fn (DesktopNotificationBroadcast $event): bool => $event->broadcastWith()['title'] === 'Plan the move' && $event->broadcastWith()['body'] === 'Turn done');
});

it('queues nothing for a person who only has a phone without a token', function () {
    Queue::fake();
    Device::factory()->phone()->create(['user_id' => $this->user->id]);

    expect(sendToMac($this->thread, $this->user))->toBe(0);
    Queue::assertNothingPushed();
});

it('queues the Mac and the phone, reports a broadcast that throws and still tries the next Mac', function () {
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

    expect(sendToMac($this->thread, $this->user))->toBe(1)->and($attempts)->toBe(0);
    Queue::assertPushed(SendDesktopNotificationJob::class, 1);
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
