<?php

use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadStatus;
use App\Exceptions\StackRuleViolation;
use App\Jobs\StartChildThreadJob;
use App\Models\Thread;
use App\Models\User;
use App\Services\Stacks\ChildSpawner;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BusyRow;
use Tests\Support\ContractFixture;
use Tests\Support\StackWorld;

const ADD_KEY = '3f6d2c1a-5b7e-4d89-a1c2-9e8f7a6b5c4d';

beforeEach(function () {
    $this->travelTo('2026-11-15 12:00:00');
    config(['yak.threads.person_awake_cap' => 4]);
    Queue::fake();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function addBody(array $overrides = []): array
{
    return ['name' => 'scout', 'brief' => 'Look around.', 'kind' => 'research', 'send_key' => ADD_KEY, ...$overrides];
}

function addPath(Thread $thread): string
{
    return appThreadPath($thread, '/stack/children');
}

it('adds one sub-thread for a send key, for a share recipient as for the owner', function () {
    $world = StackWorld::build();
    $headers = phoneHeadersFor($world->recipient);
    $body = addBody(['name' => 'Backfill job', 'brief' => 'Backfill the new index in batches of 500.', 'kind' => 'implement', 'model' => 'sonnet']);

    $this->getJson(appThreadPath($world->root, '/stack'), $headers)->assertOk()->assertJsonPath('addChild.allowed', true);
    $first = $this->postJson(addPath($world->root), $body, $headers)->assertCreated()->assertJsonPath('name', 'backfill-job-2');
    $second = $this->postJson(addPath($world->root), $body, $headers)->assertCreated();

    $child = Thread::query()->where('spawn_key', ADD_KEY)->sole();
    expect($second->json())->toBe($first->json())
        ->and($first->json('id'))->toBe($child->public_id)
        ->and($child->parent_thread_id)->toBe($world->root->id)
        ->and(Thread::query()->where('parent_thread_id', $world->root->id)->count())->toBe(4);
    // The first start job is still pending, so the repeat adds no second one.
    Queue::assertPushed(StartChildThreadJob::class, 1);
    ContractFixture::assertMatches('app', 'stack-child-created', $first->json(), ['id']);
});

it('refuses at the cap with the count', function () {
    $owner = User::factory()->create(['name' => 'Test person']);
    $root = privateThreadOf($owner, ['title' => 'Move search to the new index', 'name' => 'move-search', 'repo' => 'example/api']);
    Thread::factory()->child($root)->count(12)->create();

    $response = $this->postJson(addPath($root), addBody(), phoneHeadersFor($owner))->assertStatus(409)->assertExactJson([
        'error' => 'stack_full',
        'message' => 'This thread has started 12 of 12 sub-threads, the most one thread can have.',
        'details' => ['count' => 12, 'max' => 12],
    ]);

    expect(Thread::query()->where('parent_thread_id', $root->id)->count())->toBe(12);
    ContractFixture::assertMatches('app', 'error-stack-full', $response->json());
});

it('refuses each rule with its code, and the stack says the same', function (Closure $prepare, string $error, string $message) {
    $world = StackWorld::build();
    $thread = $prepare($world);
    $headers = phoneHeadersFor($world->owner);
    $before = Thread::query()->count();

    $stack = $this->getJson(appThreadPath($thread, '/stack'), $headers)->assertOk()->json('addChild');
    $response = $this->postJson(addPath($thread), addBody(), $headers)->assertStatus(409)
        ->assertJsonPath('error', $error)
        ->assertJsonPath('message', $message);

    if ($error === 'sub_thread_cannot_spawn') {
        $response->assertJsonPath('details.parentId', $world->root->public_id);
    }

    expect($stack['allowed'])->toBeFalse()
        ->and($stack['error'])->toBe($error)
        ->and($stack['message'])->toBe($message)
        ->and(Thread::query()->count())->toBe($before);
    Queue::assertNothingPushed();
})->with([
    'a sub-thread' => [fn (StackWorld $world): Thread => $world->failed, 'sub_thread_cannot_spawn', 'A sub-thread cannot start sub-threads of its own. Add it to the main thread instead.'],
    'a closed thread' => [function (StackWorld $world): Thread {
        $world->root->forceFill(['status' => ThreadStatus::Closed, 'closed_at' => now(), 'close_reason' => 'merged'])->save();

        return $world->root;
    }, 'thread_closed', 'This thread is closed, so it cannot start sub-threads.'],
    'a thread on a computer' => [function (StackWorld $world): Thread {
        $world->root->forceFill(['owner_side' => ThreadOwnerSide::Device])->save();

        return $world->root;
    }, 'thread_owned_by_device', 'Your computer is working on this thread. Hand it back to Yak before adding a sub-thread.'],
    'a stopped stack' => [function (StackWorld $world): Thread {
        $world->root->forceFill(['stack_stopped_at' => now()])->save();

        return $world->root;
    }, 'stack_stopped', 'This stack was stopped, so it cannot start sub-threads.'],
]);

it('validates each field of a new sub-thread', function () {
    $world = StackWorld::build();
    $headers = phoneHeadersFor($world->owner);
    $withoutKey = addBody();
    unset($withoutKey['send_key']);

    $cases = [
        ['send_key', $withoutKey],
        ['send_key', addBody(['send_key' => 'abc'])],
        ['name', addBody(['name' => '   '])],
        ['name', addBody(['name' => str_repeat('a', 61)])],
        ['brief', addBody(['brief' => ''])],
        ['brief', addBody(['brief' => str_repeat('a', 20001)])],
        ['kind', addBody(['kind' => 'deploy'])],
        ['model', addBody(['model' => str_repeat('a', 101)])],
        ['model', addBody(['model' => 'gpt-9'])],
    ];

    foreach ($cases as [$field, $body]) {
        $this->postJson(addPath($world->root), $body, $headers)->assertUnprocessable()
            ->assertJsonPath('error', 'validation_failed')
            ->assertJsonStructure(['details' => ['errors' => [$field]]]);
    }

    Queue::assertNothingPushed();
});

it('answers 422 when the spawner refuses input the request accepted', function () {
    $world = StackWorld::build();
    $this->mock(ChildSpawner::class)->shouldReceive('spawn')->andThrow(new StackRuleViolation('Unknown model.', personMessage: 'Choose one of the listed models.', field: 'model'));

    $this->postJson(addPath($world->root), addBody(), phoneHeadersFor($world->owner))->assertUnprocessable()
        ->assertJsonPath('error', 'validation_failed')
        ->assertJsonPath('details.errors.model.0', 'Choose one of the listed models.');
});

it('answers busy when the lock wait runs out', function () {
    $world = StackWorld::build();
    $busy = BusyRow::on(Thread::class, $world->root);
    $headers = phoneHeadersFor($world->owner);

    $this->postJson(addPath($world->root), addBody(), $headers)->assertStatus(503)->assertExactJson([
        'error' => 'unavailable',
        'message' => 'Yak is still handling another request for this thread. Try again in a moment.',
    ]);
    expect(Thread::query()->where('spawn_key', ADD_KEY)->exists())->toBeFalse();

    $busy->busy = false;
    $this->postJson(addPath($world->root), addBody(), $headers)->assertCreated();
});
