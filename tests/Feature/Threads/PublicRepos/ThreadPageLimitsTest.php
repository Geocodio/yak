<?php

use App\Enums\ThreadSource;
use App\Enums\TurnState;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadParticipant;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ThreadConnections;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Support\Facades\Queue;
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
        ->where('publicRepoLimits', ['repo' => 'acme/cli', 'activeConnections' => ['Acme Tracker'], 'hasHiddenConnections' => false, 'connectionsOff' => null, 'connectionsSwitch' => null]));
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

it('says nothing about a turn before the first run of a thread, and names an outside start at once', function (): void {
    Repository::factory()->public()->create(['slug' => 'acme/cli']);
    $alert = limitedPageThread('acme/cli', ['source' => ThreadSource::Sentry]);

    $this->get(route('threads.show', limitedPageThread('acme/cli')))->assertInertia(fn (AssertableInertia $page) => $page->where('publicRepoLimits.connectionsOff', null));
    $this->get(route('threads.show', $alert))->assertInertia(fn (AssertableInertia $page) => $page->where('publicRepoLimits.connectionsOff', ['text' => 'Started by a Sentry alert', 'isSentryOn' => false]));
});

it('says that a person has no write access only once GitHub said so', function (): void {
    $repository = Repository::factory()->public()->create(['slug' => 'acme/cli']);
    $this->jane->forceFill(['github_id' => 801])->save();
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $this->jane), 'write');
    $thread = limitedPageThread('acme/cli');
    $sam = User::factory()->create(['name' => 'Sam Rivera', 'github_id' => 802]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Go on', 'source' => 'thread', 'author_user_id' => $sam->id]);
    Queue::fake();

    $this->get(route('threads.show', $thread))->assertInertia(fn (AssertableInertia $page) => $page->where('publicRepoLimits.connectionsOff', null));
    Queue::assertPushed(RefreshRemoteReadJob::class);

    RemoteRead::put(GitHubWriteAccess::readKey($repository, $sam), 'read');
    $this->get(route('threads.show', $thread))->assertInertia(fn (AssertableInertia $page) => $page->where('publicRepoLimits.connectionsOff.text', fn (string $text): bool => str_contains($text, 'without write access')));
});

it('offers the switch to a person with write access, and says who turned connections on and from when', function (): void {
    $repository = Repository::factory()->public()->create(['slug' => 'acme/cli']);
    $this->jane->forceFill(['github_id' => 801])->save();
    $thread = limitedPageThread('acme/cli', ['source' => ThreadSource::Sentry]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed]);
    $message = ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => 'sentry', 'author_user_id' => null]);
    Queue::fake();
    $assertSwitch = fn (array $switch) => $this->get(route('threads.show', $thread))->assertInertia(fn (AssertableInertia $page) => $page->where('publicRepoLimits.connectionsSwitch', $switch));

    $assertSwitch(['turnedOnBy' => null, 'isFromNextTurn' => false, 'canPress' => false]);
    Queue::assertPushed(RefreshRemoteReadJob::class);

    RemoteRead::put(GitHubWriteAccess::readKey($repository, $this->jane), 'write');
    $assertSwitch(['turnedOnBy' => null, 'isFromNextTurn' => false, 'canPress' => true]);

    $thread->update(['connections_turned_on_by_user_id' => $this->jane->id]);
    $assertSwitch(['turnedOnBy' => 'Jane', 'isFromNextTurn' => true, 'canPress' => true]);

    $message->update(['source' => 'thread', 'author_user_id' => $this->jane->id]);
    $assertSwitch(['turnedOnBy' => 'Jane', 'isFromNextTurn' => false, 'canPress' => true]);

    // The runner of a running turn started without the connections, and gets them with the next turn.
    $run->update(['turn_state' => TurnState::Running]);
    $thread->update(['runner_connections_fingerprint' => app(ThreadConnections::class)->fingerprint($thread, [])]);
    $assertSwitch(['turnedOnBy' => 'Jane', 'isFromNextTurn' => true, 'canPress' => true]);

    $thread->update(['runner_connections_fingerprint' => app(ThreadConnections::class)->fingerprint($thread)]);
    $assertSwitch(['turnedOnBy' => 'Jane', 'isFromNextTurn' => false, 'canPress' => true]);
});

it('says that connections are off, with the person, when they were turned on but somebody has no write access', function (): void {
    $repository = Repository::factory()->public()->create(['slug' => 'acme/cli']);
    $this->jane->forceFill(['github_id' => 801])->save();
    $sam = User::factory()->create(['name' => 'Sam Rivera', 'github_id' => 802]);
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $this->jane), 'write');
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $sam), 'read');
    $thread = limitedPageThread('acme/cli', ['source' => ThreadSource::Sentry, 'connections_turned_on_by_user_id' => $this->jane->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => 'thread', 'author_user_id' => $this->jane->id]);
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $sam->id]);
    Queue::fake();

    $this->get(route('threads.show', $thread))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('publicRepoLimits.connectionsOff', ['text' => 'Sam joined without write access', 'isSentryOn' => false])
        ->where('publicRepoLimits.connectionsSwitch', ['turnedOnBy' => 'Jane', 'isFromNextTurn' => false, 'canPress' => true]));
});
