<?php

use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadEventPublisher;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->actingAs($this->jane);
    Connection::factory()->create(['name' => 'Acme Tracker', 'is_active' => true]);
});

function limitedPageThread(string $slug, array $attributes = []): Thread
{
    return Thread::factory()->create(['created_by_user_id' => test()->jane->id, 'repo' => $slug, ...$attributes]);
}

it('sends the limits of a thread that works in a public repo', function (): void {
    Repository::factory()->public()->create(['slug' => 'acme/cli']);
    $thread = limitedPageThread('acme/cli');

    $this->get(route('threads.show', $thread))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('publicRepoLimits', ['repo' => 'acme/cli', 'activeConnections' => ['Acme Tracker'], 'hasHiddenConnections' => false, 'connectionsOff' => ['text' => 'Turn started by Yak']]));
});

it('leaves the key out for a thread on a private repo', function (): void {
    Repository::factory()->create(['slug' => 'acme/app']);
    $thread = limitedPageThread('acme/app');

    $this->get(route('threads.show', $thread))->assertInertia(fn (AssertableInertia $page) => $page->missing('publicRepoLimits'));
});

it('gives a sub-thread of a private root its own limits and the root none', function (): void {
    Repository::factory()->create(['slug' => 'acme/app']);
    Repository::factory()->public()->create(['slug' => 'acme/cli']);
    $root = limitedPageThread('acme/app');
    $child = Thread::factory()->child($root)->create(['created_by_user_id' => $this->jane->id, 'repo' => 'acme/cli']);

    expect($child->hasPublicRepoLimits())->toBeTrue();
    $this->get(route('threads.show', $child))->assertInertia(fn (AssertableInertia $page) => $page->where('publicRepoLimits.repo', 'acme/cli'));
    $this->get(route('threads.show', $root))->assertInertia(fn (AssertableInertia $page) => $page->missing('publicRepoLimits'));
});

it('serves the limit card event with the stored events', function (): void {
    Repository::factory()->public()->create(['slug' => 'acme/cli']);
    $thread = limitedPageThread('acme/cli');
    app(ThreadEventPublisher::class)->append($thread->id, 'public_limit', ['source' => 'Tracker', 'needed' => 'ENG-1']);

    $this->getJson(route('threads.events.index', $thread))->assertOk()->assertJsonPath('events.0.type', 'public_limit')->assertJsonPath('events.0.data.source', 'Tracker');
});
