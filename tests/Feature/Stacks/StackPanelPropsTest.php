<?php

use App\Enums\TurnState;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(fn () => $this->withoutVite());

it('gives a child page its parent for the banner', function () {
    $parent = Thread::factory()->create(['title' => 'Root work', 'name' => 'root-work']);
    $child = Thread::factory()->child($parent)->create();

    $this->actingAs(User::factory()->create())->get("/threads/{$child->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('thread.parentThreadId', $parent->public_id)
        ->where('stackParent.id', $parent->public_id)
        ->where('stackParent.title', 'Root work'));
});

it('gives a root page no parent', function () {
    $root = Thread::factory()->create();

    $this->actingAs(User::factory()->create())->get("/threads/{$root->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('thread.parentThreadId', null)
        ->where('stackParent', null));
});

it('stack show includes limit awake and waiting counts', function () {
    $root = Thread::factory()->create();
    $working = Thread::factory()->child($root)->create();
    $workingTask = YakTask::factory()->create(['thread_id' => $working->id]);
    TaskRun::factory()->create(['thread_id' => $working->id, 'yak_task_id' => $workingTask->id, 'turn_state' => TurnState::Running]);
    Thread::factory()->child($root)->create(['queued_for_slot_at' => now()]);

    $this->actingAs(User::factory()->create())->getJson(route('threads.stack.show', $root))
        ->assertJsonPath('limit.awake', 0)
        ->assertJsonPath('limit.waiting', 1);
});

it('stack show gives a sub-thread the state of its siblings in the words of the board', function () {
    $root = Thread::factory()->create();
    $child = Thread::factory()->child($root)->create();
    $waiting = Thread::factory()->child($root)->create(['queued_for_slot_at' => now()]);
    $this->actingAs(User::factory()->create());

    $this->getJson(route('threads.stack.show', $child))
        ->assertJsonPath("boardStates.{$waiting->public_id}", ['state' => 'waiting', 'text' => 'Waits for a free place', 'takenOver' => null])
        ->assertJsonPath("boardStates.{$child->public_id}.state", 'starting');
    $this->getJson(route('threads.stack.show', $root))->assertJsonPath('boardStates', null);
});

it('stack show reports zero awake and waiting for a stack with no children', function () {
    $root = Thread::factory()->create();

    $this->actingAs(User::factory()->create())->getJson(route('threads.stack.show', $root))
        ->assertJsonPath('limit.awake', 0)
        ->assertJsonPath('limit.waiting', 0)
        ->assertJsonPath('children', []);
});

it('stack show reports the changed file count of a child, or null without a diff', function () {
    $root = Thread::factory()->create();
    $withDiff = Thread::factory()->child($root)->create();
    ThreadDiff::factory()->create(['thread_id' => $withDiff->id, 'files_count' => 3]);
    $withoutDiff = Thread::factory()->child($root)->create();

    $response = $this->actingAs(User::factory()->create())->getJson(route('threads.stack.show', $root));

    expect(collect($response->json('children'))->pluck('filesChanged', 'id')->all())->toBe([$withDiff->public_id => 3, $withoutDiff->public_id => null]);
});

it('stack show gives the add sub-thread dialog its models, parent account and caps', function () {
    $account = ClaudeAccount::factory()->system()->create(['name' => 'Acme Max']);
    $root = Thread::factory()->create(['claude_account_id' => $account->id]);

    $this->actingAs(User::factory()->create())->getJson(route('threads.stack.show', $root))
        ->assertJsonPath('parentAccountName', 'Acme Max')
        ->assertJsonPath('maxChildren', (int) config('yak.threads.max_children'))
        ->assertJsonPath('limit.current', (int) config('yak.threads.child_awake_limit'))
        ->assertJsonPath('models.0.latest.value', ClaudeModelCatalog::FAMILIES[0])
        ->assertJsonStructure(['models' => [['family', 'latest' => ['value', 'label', 'description'], 'older']]]);
});
