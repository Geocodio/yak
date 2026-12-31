<?php

use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Push\PushEvent;
use App\Services\Push\PushPayloadFactory;
use App\Services\Push\StackUsagePush;
use App\Services\Push\ThreadPresence;
use App\Services\Push\ThreadPush;
use Pusher\Pusher;
use Tests\Support\FakePushEndpoint;

function sendTurnPush(Thread $thread, array $users): int
{
    return app(ThreadPush::class)->send(PushEvent::TurnFinished, $thread, $users, 'Turn done');
}

beforeEach(function () {
    $this->push = FakePushEndpoint::install();
    $this->thread = Thread::factory()->create(['title' => 'Plain team thread']);
    $this->user = User::factory()->create();
});

it('sends one encrypted request to each enabled device and counts the person once', function () {
    $first = $this->push->subscription($this->user);
    $second = $this->push->subscription($this->user);
    $this->push->subscription($this->user, ['is_enabled' => false]);
    $this->push->respondWith()->respondWith();

    expect(sendTurnPush($this->thread, [$this->user]))->toBe(1)
        ->and($this->push->requests())->toHaveCount(2);

    $this->push->assertSentTo($first->endpoint);
    $this->push->assertSentTo($second->endpoint);
    $request = $this->push->requests()[0];
    expect($request->getHeaderLine('Content-Encoding'))->toBe('aes128gcm')
        ->and($request->getHeaderLine('Authorization'))->toStartWith('vapid ')
        ->and((string) $request->getBody())->not->toContain('Plain team thread');
});

it('skips a person who turned the event off, views the thread or has no enabled device', function (string $case) {
    if ($case !== 'no device') {
        $this->push->subscription($this->user, ['is_enabled' => $case !== 'disabled device']);
    }

    match ($case) {
        'toggle off' => $this->user->setPushPreferences(['turn_finished' => false]),
        'viewing' => $this->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnTrue(),
        default => null,
    };

    expect(sendTurnPush($this->thread, [$this->user]))->toBe(0);
    $this->push->assertNothingSent();
})->with(['toggle off', 'viewing', 'no device', 'disabled device']);

it('asks the viewing channel and not the presence channel whether the thread is on screen', function (string $channel, int $sent) {
    $this->push->subscription($this->user);
    $this->push->respondWith();
    $pusher = Mockery::mock(Pusher::class);
    $pusher->shouldReceive('get')->andReturnUsing(fn (string $path): array => [
        'users' => str_contains($path, "{$channel}.{$this->thread->public_id}") ? [['id' => $this->user->id]] : [],
    ]);
    app()->instance(ThreadPresence::class, new class($pusher) extends ThreadPresence
    {
        public function __construct(private readonly Pusher $fake) {}

        protected function pusher(): ?Pusher
        {
            return $this->fake;
        }
    });

    expect(sendTurnPush($this->thread, [$this->user]))->toBe($sent)
        ->and($this->push->requests())->toHaveCount($sent);
})->with([['presence-thread-viewing', 0], ['presence-thread-presence', 1]]);

it('counts a broadcaster without presence as not viewing', function () {
    config(['broadcasting.default' => 'log']);

    expect(app(ThreadPresence::class)->isViewing($this->user, $this->thread))->toBeFalse();
});

it('still reaches the next person when a device fails', function () {
    $other = User::factory()->create();
    $this->push->subscription($this->user);
    $good = $this->push->subscription($other);
    $this->push->respondWith(500)->respondWith();

    sendTurnPush($this->thread, [$this->user, $other]);

    $this->push->assertSentTo($good->endpoint);
});

it('pushes a private thread to its owner alone for every event, and asks presence about nobody else', function () {
    $teammate = User::factory()->create();
    $admin = User::factory()->create();
    config(['claude-accounts.admin_user_ids' => [$admin->id]]);
    $thread = Thread::factory()->private($this->user)->create();
    $this->push->subscription($teammate);
    $this->push->subscription($admin);
    $device = $this->push->subscription($this->user);
    $events = PushEvent::cases();
    $this->mock(ThreadPresence::class)->shouldReceive('isViewing')->times(count($events))
        ->withArgs(fn (User $asked): bool => $asked->is($this->user))->andReturnFalse();

    foreach ($events as $event) {
        $this->push->respondWith();
        expect(app(ThreadPush::class)->send($event, $thread, [$teammate, $admin, $this->user], 'Ready'))->toBe(1);
    }

    expect(array_map(fn ($request): string => (string) $request->getUri(), $this->push->requests()))
        ->toBe(array_fill(0, count($events), $device->endpoint));
});

it('pushes nobody who cannot open the repository of the thread on GitHub', function (string $visibility) {
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create(['slug' => 'acme/widgets']);
    $outsider = User::factory()->create();
    $reader = User::factory()->create();
    letOpen($repository, RepositoryPermission::Read, $reader);
    $thread = $visibility === 'private' ? Thread::factory()->private($outsider)->create() : $this->thread;
    $this->push->subscription($outsider);
    $device = $this->push->subscription($reader);
    $this->push->respondWith();

    expect(sendTurnPush($thread, [$outsider, $reader]))->toBe($visibility === 'team' ? 1 : 0)
        ->and(count($this->push->requests()))->toBe($visibility === 'team' ? 1 : 0);
})->with(['team', 'private']);

it('sends stack usage to the stack owner unless they turned it off', function () {
    $root = Thread::factory()->create(['owner_user_id' => $this->user->id]);
    $device = $this->push->subscription($this->user);
    $this->push->subscription(User::factory()->create());
    $this->push->respondWith();

    expect(app(StackUsagePush::class)->send($root, 'Stack used 80% of its budget.'))->toBe(1)
        ->and($this->push->requests())->toHaveCount(1);
    $this->push->assertSentTo($device->endpoint);

    $this->user->setPushPreferences(['stack_usage' => false]);

    expect(app(StackUsagePush::class)->send($root, 'Stack used 90% of its budget.'))->toBe(0);
});

it('puts the title, the body, a relative url and a tag per thread and event in the payload', function () {
    $factory = app(PushPayloadFactory::class);
    $url = "/threads/{$this->thread->public_id}";

    expect($factory->forThread(PushEvent::TurnFinished, $this->thread, 'Turn done'))->toBe([
        'title' => 'Plain team thread', 'body' => 'Turn done', 'url' => $url, 'tag' => "thread-{$this->thread->id}-turn_finished",
        'event' => 'turn_finished', 'kind' => 'thread', 'id' => $this->thread->public_id,
    ])
        ->and($factory->forThread(PushEvent::NeedsYou, $this->thread, 'x', 'stack-1', 'card-question'))
        ->toMatchArray(['tag' => 'stack-1', 'url' => "{$url}#card-question"]);
});

it('leaves out the text of a private thread that read a sensitive connection', function () {
    $thread = readsSensitiveConnection(Thread::factory()->private()->create(['title' => 'Secret migration plan', 'branch' => 'secret-branch']));

    $payload = app(PushPayloadFactory::class)->forThread(PushEvent::NeedsYou, $thread, 'Secret body text');

    expect($payload)->toMatchArray(['title' => 'Private thread', 'body' => 'Open Yak to read it.'])
        ->and(json_encode($payload))->not->toContain('Secret')
        ->not->toContain('secret-branch')
        ->not->toContain('widgets');
});
