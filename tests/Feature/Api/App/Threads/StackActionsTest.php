<?php

use App\Enums\TurnState;
use App\Jobs\DeliverStackNoteJob;
use App\Jobs\StopStackJob;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Stacks\ChildAwakeLimit;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BusyRow;
use Tests\Support\ContractFixture;
use Tests\Support\StackWorld;

beforeEach(function () {
    $this->travelTo('2026-11-15 12:00:00');
    config(['yak.threads.person_awake_cap' => 4, 'yak.threads.awake_cap' => 4]);
});

function stackActionPath(Thread $thread, string $action = ''): string
{
    return appThreadPath($thread, $action === '' ? '/stack' : "/stack/{$action}");
}

function personStackNotes(): int
{
    return StackThreadMessage::query()->whereNotNull('from_user_id')->count();
}

it('shows a busy stack to its owner and lets a share recipient drive it', function () {
    $world = StackWorld::build();

    $response = $this->getJson(stackActionPath($world->root), phoneHeadersFor($world->owner))->assertOk()
        ->assertJsonPath('children.0.state', 'working')
        ->assertJsonPath('children.1.state', 'failed')
        ->assertJsonPath('children.2.state', 'done')
        ->assertJsonPath('children.0.canOverride', false)
        ->assertJsonPath('children.1.canOverride', true)
        ->assertJsonPath('children.2.canOverride', false)
        ->assertJsonPath('limit', ['current' => 2, 'max' => 4, 'oneMore' => 3, 'awake' => 1, 'waiting' => 0])
        ->assertJsonPath('stoppedAt', null)
        ->assertJsonPath('addChild.allowed', true)
        ->assertJsonPath('usage.turnCount', 7)
        ->assertJsonPath('usage.costUsd', 1.25)
        ->assertJsonPath('usage.activeHours', 1.5)
        ->assertJsonCount(2, 'messages');
    $this->getJson(stackActionPath($world->root), phoneHeadersFor($world->recipient))->assertOk()
        ->assertJsonPath('canDrive', true)
        ->assertJsonPath('addChild.allowed', true);

    ContractFixture::assertMatches('app', 'stack', $response->json(), ['rootId', 'children.*.id', 'messages.*.id']);
});

it('shows the stack from a sub-thread, with the step of the one that works', function () {
    $world = StackWorld::build();
    $headers = phoneHeadersFor($world->owner);

    $response = $this->getJson(stackActionPath($world->failed), $headers)->assertOk()
        ->assertJsonPath('isRoot', false)
        ->assertJsonPath('parent.id', $world->root->public_id)
        ->assertJsonPath('rootId', $world->root->public_id)
        ->assertJsonPath('addChild.allowed', false)
        ->assertJsonPath('addChild.error', 'sub_thread_cannot_spawn');
    $this->getJson(stackActionPath($world->working), $headers)->assertOk()->assertJsonPath('children.0.step', 'Writing the migration');

    ContractFixture::assertMatches('app', 'stack-child', $response->json(), ['rootId', 'parent.id', 'children.*.id', 'messages.*.id']);
});

it('shows a main thread with no sub-threads', function () {
    $owner = User::factory()->create(['name' => 'Test person']);
    $root = privateThreadOf($owner, ['title' => 'Move search to the new index', 'name' => 'move-search', 'repo' => 'example/api']);

    $response = $this->getJson(stackActionPath($root), phoneHeadersFor($owner))->assertOk()
        ->assertJsonPath('children', [])
        ->assertJsonPath('messages', [])
        ->assertJsonPath('usage.turnCount', 0)
        ->assertJsonPath('addChild.allowed', true);

    ContractFixture::assertMatches('app', 'stack-empty', $response->json(), ['rootId']);
});

it('changes the limit of awake sub-threads, up to the real maximum', function () {
    Queue::fake();
    $world = StackWorld::build();
    $recipient = phoneHeadersFor($world->recipient);
    $path = stackActionPath($world->root, 'limit');

    $first = $this->patchJson($path, ['limit' => 3], $recipient)->assertOk();
    $repeat = $this->patchJson($path, ['limit' => 3], $recipient)->assertOk();

    expect($first->json())->toBe(['status' => 'updated', 'limit' => ['current' => 3, 'max' => 4, 'oneMore' => 4, 'awake' => 1, 'waiting' => 0]])
        ->and($repeat->json())->toBe($first->json())
        ->and($world->root->fresh()->child_awake_limit)->toBe(3);
    ContractFixture::assertMatches('app', 'stack-limit-updated', $first->json());

    // 0 stands for as many as fit.
    $this->patchJson($path, ['limit' => 0], $recipient)->assertOk()->assertJsonPath('limit.current', 0);
    expect($world->root->fresh()->child_awake_limit)->toBe(0);

    // The whole host is the maximum while nobody else waits.
    config(['yak.threads.awake_cap' => 8]);
    $this->patchJson($path, ['limit' => 6], $recipient)->assertOk()
        ->assertJsonPath('limit.current', 6)->assertJsonPath('limit.max', 8);
});

it('accepts every number up to the maximum that the app was told, which counts all servers', function () {
    $world = StackWorld::build();
    $this->mock(ChildAwakeLimit::class)->makePartial()->shouldReceive('maximum')->andReturn(9);
    $headers = phoneHeadersFor($world->owner);
    $path = stackActionPath($world->root, 'limit');

    $this->patchJson($path, ['limit' => 9], $headers)->assertOk()->assertJsonPath('limit.current', 9)->assertJsonPath('limit.max', 9);
    $this->patchJson($path, ['limit' => 10], $headers)->assertUnprocessable()
        ->assertJsonPath('details.errors.limit.0', 'Choose between 0 (as many as fit) and 9.');
});

it('refuses a limit out of range', function () {
    $world = StackWorld::build();
    $headers = phoneHeadersFor($world->owner);

    foreach ([['limit' => -1], ['limit' => 5], ['limit' => 'two'], []] as $body) {
        $response = $this->patchJson(stackActionPath($world->root, 'limit'), $body, $headers)->assertUnprocessable()->assertJsonPath('error', 'validation_failed');

        expect($response->json('details.errors.limit'))->not->toBeEmpty();

        if (is_int($body['limit'] ?? null)) {
            expect($response->json('details.errors.limit.0'))->toBe('Choose between 0 (as many as fit) and 4.');
        }
    }

    expect($world->root->fresh()->child_awake_limit)->toBe(2);
});

it('takes over a failed sub-thread', function () {
    $this->mock(ThreadSandbox::class)->shouldReceive('destroy');
    $world = StackWorld::build();
    $headers = phoneHeadersFor($world->recipient);
    $path = stackActionPath($world->failed, 'take-over');

    $first = $this->postJson($path, [], $headers)->assertOk()->assertExactJson(['status' => 'taken_over']);
    $this->postJson($path, [], $headers)->assertOk()->assertExactJson(['status' => 'taken_over']);

    $failed = collect($this->getJson(stackActionPath($world->root), $headers)->json('children'))->firstWhere('name', 'query-adapter');
    expect($failed['takenOver'])->toBeTrue()->and($failed['canOverride'])->toBeFalse();
    ContractFixture::assertMatches('app', 'stack-take-over', $first->json());
});

it('asks the main thread once to split a failed sub-thread', function () {
    Queue::fake();
    $world = StackWorld::build();
    $headers = phoneHeadersFor($world->recipient);
    $path = stackActionPath($world->failed, 'split');

    $first = $this->postJson($path, [], $headers)->assertOk()->assertExactJson(['status' => 'split_requested']);
    $this->postJson($path, [], $headers)->assertOk()->assertExactJson(['status' => 'split_requested']);

    expect(personStackNotes())->toBe(1);
    ContractFixture::assertMatches('app', 'stack-split', $first->json());
});

it('drops a failed sub-thread once', function () {
    Queue::fake();
    $this->mock(ThreadSandbox::class)->shouldReceive('destroy');
    $world = StackWorld::build();
    $headers = phoneHeadersFor($world->recipient);
    $path = stackActionPath($world->failed, 'drop');

    $first = $this->postJson($path, [], $headers)->assertOk()->assertExactJson(['status' => 'dropped']);
    $this->postJson($path, [], $headers)->assertOk()->assertExactJson(['status' => 'dropped']);

    expect($world->failed->fresh()->isOpen())->toBeFalse()
        ->and(personStackNotes())->toBe(1)
        // The first job never ran, so the repeat queues the same note again.
        ->and(Queue::pushed(DeliverStackNoteJob::class)->pluck('messageId')->unique())->toHaveCount(1);
    ContractFixture::assertMatches('app', 'stack-drop', $first->json());
});

it('overrides only a failed sub-thread, never a working one or the main thread', function () {
    $world = StackWorld::build();
    $headers = phoneHeadersFor($world->owner);
    $missing = $this->postJson('/api/app/v1/threads/zzzzzzzz/stack/drop', [], $headers)->assertNotFound()->json();

    foreach (['take-over', 'split', 'drop'] as $action) {
        $this->postJson(stackActionPath($world->working, $action), [], $headers)->assertStatus(409)->assertExactJson([
            'error' => 'child_not_failed',
            'message' => 'Only a sub-thread that failed can be taken over, split or dropped.',
            'details' => ['state' => 'working'],
        ]);
        $this->postJson(stackActionPath($world->root, $action), [], $headers)->assertNotFound()->assertExactJson($missing);
    }

    expect(personStackNotes())->toBe(0)->and($world->working->fresh()->isOpen())->toBeTrue();
});

it('stops the stack from a sub-thread and queues the stop again while a turn runs', function () {
    Queue::fake();
    $world = StackWorld::build();
    $headers = phoneHeadersFor($world->recipient);

    $first = $this->postJson(stackActionPath($world->working, 'stop'), [], $headers)->assertOk()->assertExactJson(['status' => 'stopping']);
    Queue::assertPushed(StopStackJob::class, 1);
    $this->postJson(stackActionPath($world->root, 'stop'), [], $headers)->assertOk()->assertExactJson(['status' => 'stopping']);

    Queue::assertPushed(StopStackJob::class, 2);
    expect($world->root->fresh()->stack_stopped_at)->not->toBeNull();
    ContractFixture::assertMatches('app', 'stack-stop', $first->json());
});

it('shows the stopped stack and queues nothing once nothing runs', function () {
    $world = StackWorld::build();
    $headers = phoneHeadersFor($world->owner);
    $this->postJson(stackActionPath($world->root, 'stop'), [], $headers)->assertOk();
    expect(TaskRun::query()->where('turn_state', TurnState::Running)->exists())->toBeFalse();

    Queue::fake();
    $this->postJson(stackActionPath($world->root, 'stop'), [], $headers)->assertOk()->assertExactJson(['status' => 'stopping']);
    Queue::assertNothingPushed();

    $response = $this->getJson(stackActionPath($world->root), $headers)->assertOk()
        ->assertJsonPath('canStop', false)
        ->assertJsonPath('addChild', ['allowed' => false, 'error' => 'stack_stopped', 'message' => 'This stack was stopped, so it cannot start sub-threads.']);
    expect($response->json('stoppedAt'))->not->toBeNull();
    ContractFixture::assertMatches('app', 'stack-stopped', $response->json(), ['rootId', 'children.*.id', 'messages.*.id']);
});

it('answers busy when the lock wait runs out and changes nothing', function () {
    Queue::fake();
    $this->mock(ThreadSandbox::class)->shouldReceive('destroy');
    $world = StackWorld::build();
    $busy = BusyRow::on(Thread::class, $world->root);
    $headers = phoneHeadersFor($world->owner);

    $this->postJson(stackActionPath($world->root, 'stop'), [], $headers)->assertStatus(503)->assertExactJson([
        'error' => 'unavailable',
        'message' => 'Yak is still handling another request for this thread. Try again in a moment.',
    ]);
    $this->patchJson(stackActionPath($world->root, 'limit'), ['limit' => 3], $headers)->assertStatus(503)->assertJsonPath('error', 'unavailable');
    foreach (['take-over', 'split', 'drop'] as $action) {
        $this->postJson(stackActionPath($world->failed, $action), [], $headers)->assertStatus(503)->assertJsonPath('error', 'unavailable');
    }

    expect($world->root->fresh()->stack_stopped_at)->toBeNull()
        ->and($world->root->fresh()->child_awake_limit)->toBe(2)
        ->and(personStackNotes())->toBe(0);

    $busy->busy = false;
    $this->patchJson(stackActionPath($world->root, 'limit'), ['limit' => 3], $headers)->assertOk();
    $this->postJson(stackActionPath($world->failed, 'split'), [], $headers)->assertOk();
    $this->postJson(stackActionPath($world->root, 'stop'), [], $headers)->assertOk();
});
