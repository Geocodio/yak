<?php

use App\Enums\ToolSource;
use App\Events\ThreadEventBroadcast;
use App\Mcp\ToolAttribution;
use App\Mcp\ToolCaller;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Services\Threads\ThreadEventFeed;
use App\Services\Threads\ThreadParticipants;
use Illuminate\Support\Collection;

/** @return Collection<int, ThreadEvent> */
function mcpAttributionActions(Thread $thread): Collection
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->get();
}

/** @return array<string, mixed> */
function mcpAttributionSeenBy(?User $viewer, Thread $target): array
{
    return app(ThreadEventFeed::class)->one($target, mcpAttributionActions($target)->sole()->sequence, $viewer)['data']['via'];
}

/** A thread where a second person has worked. */
function mcpAttributionTarget(): Thread
{
    $target = Thread::factory()->create();
    app(ThreadParticipants::class)->record($target, User::factory()->create());

    return $target;
}

beforeEach(function () {
    $this->caller = Thread::factory()->create(['title' => 'fix-login-bug']);
    $this->ana = User::factory()->create(['name' => 'Ana Example']);
});

it('stores where each call came from, and nothing without a person', function () {
    $record = function (?User $person, ?Thread $from, Thread $target, ToolSource $source = ToolSource::Thread): Collection {
        ToolAttribution::record(new ToolCaller($person, $from, $source), $target, 'review.requested');

        return mcpAttributionActions($target);
    };

    $payload = $record($this->ana, $this->caller, mcpAttributionTarget())->sole()->payload;
    expect($payload['kind'])->toBe('review.requested')
        ->and($payload['actor']['name'])->toBe('Ana Example')
        ->and($payload['via'])->toBe(['source' => 'thread', 'threadId' => $this->caller->id]);

    expect($record($this->ana, null, mcpAttributionTarget(), ToolSource::Device)->sole()->payload['via'])->toBe(['source' => 'device']);

    $itself = mcpAttributionTarget();
    expect($record($this->ana, $itself, $itself)->sole()->payload)->not->toHaveKey('via')
        ->and($record(null, $this->caller, mcpAttributionTarget()))->toHaveCount(0)
        // A target where only one person has acted gets the line too.
        ->and($record($this->ana, $this->caller, Thread::factory()->create())->sole()->payload['via'])->toBe(['source' => 'thread', 'threadId' => $this->caller->id]);
});

it('names the calling thread only to a viewer who can see it, and never in the broadcast', function () {
    $from = function (Thread $calling): Thread {
        $target = mcpAttributionTarget();
        ToolAttribution::record(new ToolCaller($this->ana, $calling, ToolSource::Thread), $target, 'review.requested');

        return $target;
    };

    $target = $from($this->caller);
    $event = mcpAttributionActions($target)->sole();
    $sent = (new ThreadEventBroadcast($target->id, $event->sequence, 'action', $event->payload, now()->toIso8601String()))->broadcastWith();
    expect(mcpAttributionSeenBy($this->ana, $target))->toBe(['source' => 'thread', 'threadId' => $this->caller->public_id, 'title' => 'fix-login-bug'])
        ->and($sent['data']['via'])->toBe(['source' => 'thread']);

    // The later viewer was not part of the target when the line was written.
    $secret = $from(Thread::factory()->private($this->ana)->create(['title' => 'secret-work']));
    expect(mcpAttributionSeenBy(User::factory()->create(), $secret))->toBe(['source' => 'thread'])
        ->and(mcpAttributionSeenBy(null, $secret))->toBe(['source' => 'thread'])
        ->and(mcpAttributionSeenBy($this->ana, $secret)['title'])->toBe('secret-work');

    $untitled = Thread::factory()->create(['title' => '']);
    expect(mcpAttributionSeenBy($this->ana, $from($untitled))['title'])->toBe($untitled->name)->not->toBe('');
});
