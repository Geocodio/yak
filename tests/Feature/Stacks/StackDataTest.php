<?php

use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Http\Resources\StackData;
use App\Models\ClaudeAccount;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Stacks\ChildAwakeLimit;
use App\Services\Stacks\StopStack;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../Support/ViewsStackHelpers.php';

beforeEach(function () {
    config(['yak.threads.person_awake_cap' => 4, 'yak.threads.awake_cap' => 4]);
    $this->owner = User::factory()->create();
    $this->root = Thread::factory()->create(['child_awake_limit' => 2]);
});

it('answers the shape of a stack without sub-threads', function () {
    $data = StackData::for($this->root, $this->owner);

    expect($data['children'])->toBe([])
        ->and($data['messages'])->toBe([])
        ->and($data['usage']['turnCount'])->toBe(0)
        ->and($data['limit']['awake'])->toBe(0)
        ->and($data['limit']['waiting'])->toBe(0)
        ->and($data['addChild'])->toBe(['allowed' => true, 'error' => null, 'message' => null])
        ->and($data['canStop'])->toBeFalse();
});

it('counts awake and waiting sub-threads the way the limit does', function () {
    Thread::factory()->child($this->root)->create(['sandbox_state' => ThreadSandboxState::Running]);
    Thread::factory()->child($this->root)->stopped()->create();
    Thread::factory()->child($this->root)->create(['kind' => ThreadKind::Research, 'sandbox_state' => ThreadSandboxState::Running]);
    Thread::factory()->child($this->root)->create(['queued_for_slot_at' => now()]);
    stackViewRun($this->root);

    expect(StackData::for($this->root, $this->owner)['limit'])->toBe(['current' => 2, 'max' => 4, 'oneMore' => 3, 'awake' => 1, 'waiting' => 1])
        ->and(app(ChildAwakeLimit::class)->hasFreeSlot($this->root))->toBeTrue();
});

it('names the number for one more sub-thread only when a higher one exists', function (int $current, ?int $oneMore) {
    $this->root->update(['child_awake_limit' => $current]);

    expect(StackData::limit($this->root->refresh())['oneMore'])->toBe($oneMore);
})->with(['as many as fit' => [0, null], 'one' => [1, 2], 'the largest number' => [4, null]]);

it('says why a sub-thread cannot get sub-threads of its own', function () {
    $child = Thread::factory()->child($this->root)->create();

    expect(StackData::for($child, $this->owner)['addChild'])->toBe([
        'allowed' => false,
        'error' => 'sub_thread_cannot_spawn',
        'message' => 'A sub-thread cannot start sub-threads of its own. Add it to the main thread instead.',
    ]);
});

it('offers Stop only while something can be stopped', function () {
    $canStop = fn (): bool => StackData::for($this->root->fresh(), $this->owner)['canStop'];
    $queued = Thread::factory()->child($this->root)->create(['queued_for_slot_at' => now()]);
    expect($canStop())->toBeTrue();

    $queued->update(['status' => ThreadStatus::Closed]);
    expect($canStop())->toBeFalse();

    stackViewRun($this->root);
    expect($canStop())->toBeTrue();
});

it('shows when the stack was stopped and keeps Stop only while a turn still runs', function () {
    $this->root->forceFill(['stack_stopped_at' => '2026-11-15 11:50:00'])->save();
    $child = Thread::factory()->child($this->root)->create();
    $run = stackViewRun($child);

    expect(StackData::for($this->root->fresh(), $this->owner)['canStop'])->toBeTrue()
        ->and(app(StopStack::class)->hasActiveTurn($this->root))->toBeTrue();

    $run->update(['turn_state' => TurnState::Interrupted]);
    $data = StackData::for($this->root->fresh(), $this->owner);

    expect($data['stoppedAt'])->toBe('2026-11-15T11:50:00+00:00')
        ->and($data['canStop'])->toBeFalse()
        ->and($data['addChild']['error'])->toBe('stack_stopped')
        ->and(app(StopStack::class)->hasActiveTurn($this->root))->toBeFalse();
});

it('gives a person without access to a private stack no sub-threads and no controls', function () {
    $private = Thread::factory()->private($this->owner)->create();
    Thread::factory()->child($private)->create();
    stackViewRun($private);

    $data = StackData::for($private, User::factory()->create());

    expect($data['children'])->toBe([])
        ->and($data['canDrive'])->toBeFalse()
        ->and($data['canStop'])->toBeFalse()
        ->and($data['addChild']['error'])->toBe('forbidden');
});

it('gives the panel the files of each sub-thread and what the add dialog needs', function () {
    $account = ClaudeAccount::factory()->system()->create(['name' => 'Acme Max']);
    $this->root->update(['claude_account_id' => $account->id]);
    $withDiff = Thread::factory()->child($this->root)->create();
    ThreadDiff::factory()->create(['thread_id' => $withDiff->id, 'files_count' => 3]);
    $withoutDiff = Thread::factory()->child($this->root)->create(['result_summary' => 'Done with ' . 'sk-ant-' . str_repeat('a', 12)]);

    $data = StackData::for($this->root->fresh(), $this->owner);

    expect(array_column($data['children'], 'filesChanged', 'id'))->toBe([$withDiff->public_id => 3, $withoutDiff->public_id => null])
        ->and($data['children'][1]['resultSummary'])->toBe('Done with [redacted]')
        ->and($data['parentAccountName'])->toBe('Acme Max')
        ->and($data['maxChildren'])->toBe((int) config('yak.threads.max_children'))
        ->and($data['limit']['current'])->toBe(2)
        ->and($data['models'][0]['latest']['value'])->toBe(ClaudeModelCatalog::FAMILIES[0])
        ->and(array_keys($data['models'][0]))->toBe(['family', 'latest', 'older'])
        ->and($data['models'][0]['latest'])->toHaveKeys(['value', 'label', 'description']);
});

it('gives the panel of a sub-thread the state of each sibling in the words of the board', function () {
    $child = Thread::factory()->child($this->root)->create();
    $waiting = Thread::factory()->child($this->root)->create(['queued_for_slot_at' => now()]);
    $this->actingAs($this->owner);

    $this->getJson(route('threads.stack.show', $child))
        ->assertJsonPath("boardStates.{$waiting->public_id}", ['state' => 'waiting', 'text' => 'Waits for a free place', 'takenOver' => null])
        ->assertJsonPath("boardStates.{$child->public_id}.state", 'starting');
    $this->getJson(route('threads.stack.show', $this->root))->assertJsonPath('boardStates', null);
});

it('gives a thread page its parent only when it is a sub-thread', function () {
    $this->withoutVite();
    $this->root->update(['title' => 'Root work']);
    $child = Thread::factory()->child($this->root)->create();
    $this->actingAs($this->owner);

    $this->get(route('threads.show', $child))->assertInertia(fn (Assert $page) => $page
        ->where('thread.parentThreadId', $this->root->public_id)
        ->where('stackParent.id', $this->root->public_id)
        ->where('stackParent.title', 'Root work'));
    $this->get(route('threads.show', $this->root))->assertInertia(fn (Assert $page) => $page
        ->where('thread.parentThreadId', null)
        ->where('stackParent', null));
});
