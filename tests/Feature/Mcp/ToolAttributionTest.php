<?php

use App\Enums\ToolSource;
use App\Mcp\ToolAttribution;
use App\Mcp\ToolCaller;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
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

it('stores where a thread call came from', function () {
    ToolAttribution::record(new ToolCaller($this->ana, $this->caller, ToolSource::Thread), $this->target, 'review.requested');

    $payload = attributionActions($this->target)->sole()->payload;
    expect($payload['kind'])->toBe('review.requested')
        ->and($payload['actor']['name'])->toBe('Ana Example')
        ->and($payload['via'])->toBe(['source' => 'thread', 'threadId' => $this->caller->public_id, 'title' => 'fix-login-bug']);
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
