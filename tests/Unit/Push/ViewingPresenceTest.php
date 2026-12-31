<?php

use App\Models\Thread;
use App\Models\User;
use App\Services\Push\ThreadPresence;
use Pusher\Pusher;

function viewingAnswer(array|Throwable $response): bool
{
    $pusher = Mockery::mock(Pusher::class);
    $call = $pusher->shouldReceive('get')->once()->with('/channels/presence-thread-viewing.abc123/users');
    $response instanceof Throwable ? $call->andThrow($response) : $call->andReturn($response);

    $presence = new class($pusher) extends ThreadPresence
    {
        public function __construct(private readonly Pusher $fake) {}

        protected function pusher(): ?Pusher
        {
            return $this->fake;
        }
    };

    return $presence->isViewing((new User)->forceFill(['id' => 5]), (new Thread)->forceFill(['public_id' => 'abc123']));
}

it('counts a person as viewing only when they are on the viewing channel of the thread', function (array|Throwable $response, bool $viewing): void {
    expect(viewingAnswer($response))->toBe($viewing);
})->with([
    'on the channel' => [['users' => [['id' => 5]]], true],
    'only others' => [['users' => [['id' => 6]]], false],
    'nobody' => [['users' => []], false],
    'the api fails' => [new RuntimeException('down'), false],
]);
