<?php

use App\Models\Thread;
use App\Models\User;
use App\Services\Push\ThreadPresence;
use Pusher\Pusher;

function presenceWith(mixed $pusher): ThreadPresence
{
    return new class($pusher) extends ThreadPresence
    {
        public function __construct(private readonly mixed $fake) {}

        protected function pusher(): ?Pusher
        {
            return $this->fake;
        }
    };
}

function fakePusher(array|Throwable $response): Pusher
{
    $pusher = Mockery::mock(Pusher::class);
    $call = $pusher->shouldReceive('get');
    $response instanceof Throwable ? $call->andThrow($response) : $call->andReturn($response);

    return $pusher;
}

it('is viewing when the user is on the presence channel', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();

    expect(presenceWith(fakePusher(['users' => [['id' => $user->id]]]))->isViewing($user, $thread))->toBeTrue();
});

it('is not viewing when others only are present', function () {
    $thread = Thread::factory()->create();

    expect(presenceWith(fakePusher(['users' => [['id' => 999999]]]))->isViewing(User::factory()->create(), $thread))->toBeFalse();
});

it('counts an api error as not viewing', function () {
    expect(presenceWith(fakePusher(new RuntimeException('down')))->isViewing(User::factory()->create(), Thread::factory()->create()))->toBeFalse();
});

it('counts a non-pusher broadcaster as not viewing', function () {
    config(['broadcasting.default' => 'log']);

    expect(app(ThreadPresence::class)->isViewing(User::factory()->create(), Thread::factory()->create()))->toBeFalse();
});

it('is not viewing while a member of the channel is flagged away, and is again once back', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();
    $presence = presenceWith(fakePusher(['users' => [['id' => $user->id]]]));

    $presence->setAway($user, $thread, true);
    expect($presence->isViewing($user, $thread))->toBeFalse();

    $presence->setAway($user, $thread, false);
    expect($presence->isViewing($user, $thread))->toBeTrue();
});

it('keeps the away flag of one person and thread to themselves', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();
    $presence = presenceWith(fakePusher(['users' => [['id' => $user->id]]]));

    $presence->setAway(User::factory()->create(), $thread, true);
    $presence->setAway($user, Thread::factory()->create(), true);

    expect($presence->isViewing($user, $thread))->toBeTrue();
});
