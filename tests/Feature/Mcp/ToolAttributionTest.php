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

function attributionActions(Thread $thread)
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->get();
}

beforeEach(function () {
    $this->target = Thread::factory()->create();
    $this->caller = Thread::factory()->create(['title' => 'fix-login-bug']);
    $this->ana = User::factory()->create(['name' => 'Ana Example']);
    app(ThreadParticipants::class)->record($this->target, User::factory()->create());
});

it('stores the calling thread by its internal id and no title', function () {
    ToolAttribution::record(new ToolCaller($this->ana, $this->caller, ToolSource::Thread), $this->target, 'review.requested');

    $payload = attributionActions($this->target)->sole()->payload;
    expect($payload['kind'])->toBe('review.requested')
        ->and($payload['actor']['name'])->toBe('Ana Example')
        ->and($payload['via'])->toBe(['source' => 'thread', 'threadId' => $this->caller->id]);
});

function viaSeenBy(?User $viewer, Thread $target): array
{
    $event = ThreadEvent::query()->where('thread_id', $target->id)->where('type', 'action')->sole();

    return app(ThreadEventFeed::class)->one($target, $event->sequence, $viewer)['data']['via'];
}

it('names the calling thread to a viewer who can see it', function () {
    ToolAttribution::record(new ToolCaller($this->ana, $this->caller, ToolSource::Thread), $this->target, 'review.requested');

    expect(viaSeenBy($this->ana, $this->target))->toBe(['source' => 'thread', 'threadId' => $this->caller->public_id, 'title' => 'fix-login-bug']);
});

it('names no private calling thread to a viewer who cannot see it, even one added to the target later', function () {
    $private = Thread::factory()->private($this->ana)->create(['title' => 'secret-work']);
    ToolAttribution::record(new ToolCaller($this->ana, $private, ToolSource::Thread), $this->target, 'review.requested');
    $later = User::factory()->create();

    expect(viaSeenBy($later, $this->target))->toBe(['source' => 'thread'])
        ->and(viaSeenBy(null, $this->target))->toBe(['source' => 'thread'])
        ->and(viaSeenBy($this->ana, $this->target)['title'])->toBe('secret-work');
});

it('sends no title or id in the broadcast', function () {
    ToolAttribution::record(new ToolCaller($this->ana, $this->caller, ToolSource::Thread), $this->target, 'review.requested');
    $event = ThreadEvent::query()->where('thread_id', $this->target->id)->where('type', 'action')->sole();

    $sent = (new ThreadEventBroadcast($this->target->id, $event->sequence, 'action', $event->payload, now()->toIso8601String()))->broadcastWith();

    expect($sent['data']['via'])->toBe(['source' => 'thread']);
});

it('stores a device call as Claude Code on a computer', function () {
    ToolAttribution::record(new ToolCaller($this->ana, null, ToolSource::Device), $this->target, 'refresh.requested');

    expect(attributionActions($this->target)->sole()->payload['via'])->toBe(['source' => 'device']);
});

it('stores no via when the thread acts on itself', function () {
    ToolAttribution::record(new ToolCaller($this->ana, $this->target, ToolSource::Thread), $this->target, 'turn.stopped');

    expect(attributionActions($this->target)->sole()->payload)->not->toHaveKey('via');
});

it('records nothing without a person', function () {
    ToolAttribution::record(new ToolCaller(null, $this->caller, ToolSource::Thread), $this->target, 'review.requested');

    expect(attributionActions($this->target))->toHaveCount(0);
});

it('falls back to the display name of an untitled calling thread', function () {
    $untitled = Thread::factory()->create(['title' => '']);
    ToolAttribution::record(new ToolCaller($this->ana, $untitled, ToolSource::Thread), $this->target, 'review.requested');

    expect(viaSeenBy($this->ana, $this->target)['title'])->toBe($untitled->name)->not->toBe('');
});

it('records a tool action also while only one person has acted in the target', function () {
    $target = Thread::factory()->create();

    ToolAttribution::record(new ToolCaller($this->ana, $this->caller, ToolSource::Thread), $target, 'review.requested');

    expect(attributionActions($target)->sole()->payload['via'])->toBe(['source' => 'thread', 'threadId' => $this->caller->id]);
});
