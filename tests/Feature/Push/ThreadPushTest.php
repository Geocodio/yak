<?php

use App\Models\Thread;
use App\Models\User;
use App\Services\Push\PushEvent;
use App\Services\Push\StackUsagePush;
use App\Services\Push\ThreadPresence;
use App\Services\Push\ThreadPush;
use Tests\Support\FakePushEndpoint;

function sendPush(Thread $thread, array $users, PushEvent $event = PushEvent::TurnFinished): int
{
    return app(ThreadPush::class)->send($event, $thread, $users, 'Turn done');
}

beforeEach(function () {
    $this->push = FakePushEndpoint::install();
    $this->thread = Thread::factory()->create(['title' => 'Plain team thread']);
    $this->user = User::factory()->create();
});

it('pushes to an enabled device with an encrypted body', function () {
    $device = $this->push->subscription($this->user);
    $this->push->respondWith();

    expect(sendPush($this->thread, [$this->user]))->toBe(1);

    $this->push->assertSentTo($device->endpoint);
    $request = $this->push->requests()[0];
    expect($request->getHeaderLine('Content-Encoding'))->toBe('aes128gcm')
        ->and($request->getHeaderLine('Authorization'))->toStartWith('vapid')
        ->and((string) $request->getBody())->not->toContain('Plain team thread');
});

it('skips a person who turned the event off', function () {
    $this->push->subscription($this->user);
    $this->user->setPushPreferences(['turn_finished' => false]);

    expect(sendPush($this->thread, [$this->user]))->toBe(0);
    $this->push->assertNothingSent();
});

it('skips a person viewing the thread', function () {
    $this->push->subscription($this->user);
    $this->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnTrue();

    expect(sendPush($this->thread, [$this->user]))->toBe(0);
    $this->push->assertNothingSent();
});

function bindChannelMember(User $user, string $channel): void
{
    $pusher = Mockery::mock(Pusher\Pusher::class);
    $pusher->shouldReceive('get')->andReturnUsing(
        fn (string $path) => ['users' => str_contains($path, $channel) ? [['id' => $user->id]] : []]
    );
    app()->instance(ThreadPresence::class, new class($pusher) extends ThreadPresence
    {
        public function __construct(private readonly Pusher\Pusher $fake) {}

        protected function pusher(): ?Pusher\Pusher
        {
            return $this->fake;
        }
    });
}

it('skips a person whose page has the thread on screen', function () {
    $this->push->subscription($this->user);
    bindChannelMember($this->user, 'presence-thread-viewing.' . $this->thread->public_id);

    expect(sendPush($this->thread, [$this->user]))->toBe(0);
    $this->push->assertNothingSent();
});

it('notifies a person who is only on the presence channel', function () {
    $device = $this->push->subscription($this->user);
    $this->push->respondWith();
    bindChannelMember($this->user, 'presence-thread-presence.' . $this->thread->public_id);

    expect(sendPush($this->thread, [$this->user]))->toBe(1);
    $this->push->assertSentTo($device->endpoint);
});

it('skips a person with neither a Web Push device nor an alert token', function () {
    expect(sendPush($this->thread, [$this->user]))->toBe(0);
    $this->push->assertNothingSent();
});

it('skips a disabled device', function () {
    $this->push->subscription($this->user, ['is_enabled' => false]);

    expect(sendPush($this->thread, [$this->user]))->toBe(0);
    $this->push->assertNothingSent();
});

it('sends one request per device', function () {
    $this->push->subscription($this->user);
    $this->push->subscription($this->user);
    $this->push->respondWith()->respondWith();

    expect(sendPush($this->thread, [$this->user]))->toBe(1)
        ->and($this->push->requests())->toHaveCount(2);
});

it('does not let one failing device block the next recipient', function () {
    $other = User::factory()->create();
    $this->push->subscription($this->user);
    $good = $this->push->subscription($other);
    $this->push->respondWith(500)->respondWith();

    expect(sendPush($this->thread, [$this->user, $other]))->toBeGreaterThanOrEqual(1);
    $this->push->assertSentTo($good->endpoint);
});

it('stack usage goes to the stack owner and honours the toggle', function () {
    $owner = User::factory()->create();
    $root = Thread::factory()->create(['owner_user_id' => $owner->id]);
    $device = $this->push->subscription($owner);
    $this->push->subscription($this->user);
    $this->push->respondWith();

    expect(app(StackUsagePush::class)->send($root, 'Stack used 80% of its budget.'))->toBe(1);
    $this->push->assertSentTo($device->endpoint);

    $owner->setPushPreferences(['stack_usage' => false]);

    expect(app(StackUsagePush::class)->send($root, 'Stack used 90% of its budget.'))->toBe(0);
});
