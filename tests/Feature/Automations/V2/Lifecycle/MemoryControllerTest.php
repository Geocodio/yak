<?php

use App\Enums\TurnState;
use App\Models\Automation;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationRun;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationMemory;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->automation = Automation::factory()->active()->create(['created_by_user_id' => $this->owner->id, 'repository' => 'acme/app']);
    $this->memory = app(AutomationMemory::class);
    $this->url = fn (string $name, ...$extra) => route("automations.memory.{$name}", [$this->automation, 'acme/app', ...$extra]);
});

it('shows the versions, newest first', function () {
    $this->memory->save($this->automation, 'acme/app', 'one');
    $this->memory->save($this->automation, 'acme/app', 'two', user: $this->owner, baseNumber: 1);
    $first = AutomationMemoryVersion::query()->where('number', 1)->firstOrFail();

    $this->actingAs($this->owner)->getJson(($this->url)('show'))->assertOk()
        ->assertJsonPath('current.by', $this->owner->name)->assertJsonPath('versions.1.by', null)->assertJsonPath('versions.1.id', $first->id)
        ->assertJsonPath('current.number', 2)->assertJsonPath('current.content', 'two')->assertJsonPath('versions.1.content', 'one')
        ->assertJsonPath('limit', 8000)->assertJsonPath('isLocked', false)->assertJsonPath('isFrozen', false);
});

it('shows a team automation to a colleague, hides a private one, and answers 404 for a repository it does not work in', function () {
    $this->actingAs(User::factory()->create())->getJson(($this->url)('show'))->assertSuccessful();
    $private = Automation::factory()->active()->create(['created_by_user_id' => $this->owner->id, 'repository' => 'acme/app', 'is_private' => true]);

    $this->actingAs(User::factory()->create())->getJson(route('automations.memory.show', [$private, 'acme/app']))->assertNotFound();
    $this->actingAs($this->owner)->getJson(route('automations.memory.show', [$this->automation, 'acme/elsewhere']))->assertNotFound();
});

it('saves an edit from the current version', function () {
    $this->actingAs($this->owner)->putJson(($this->url)('update'), ['base_number' => 0, 'content' => 'first'])->assertOk()->assertJsonPath('current.number', 1);
    $this->actingAs($this->owner)->putJson(($this->url)('update'), ['base_number' => 1, 'content' => ''])->assertOk()->assertJsonPath('current.content', '');

    expect(AutomationMemoryVersion::query()->count())->toBe(2)->and(AutomationMemoryVersion::query()->latest('id')->first()->created_by_user_id)->toBe($this->owner->id);
});

it('answers 409 with the current version when the base moved', function () {
    $this->memory->save($this->automation, 'acme/app', 'run wrote this');

    $this->actingAs($this->owner)->putJson(($this->url)('update'), ['base_number' => 0, 'content' => 'mine'])->assertStatus(409)
        ->assertJsonPath('current.number', 1)->assertJsonPath('current.content', 'run wrote this');

    expect(AutomationMemoryVersion::query()->count())->toBe(1);
});

it('refuses more than 8,000 characters', function () {
    $this->actingAs($this->owner)->putJson(($this->url)('update'), ['base_number' => 0, 'content' => str_repeat('é', 8001)])->assertUnprocessable();
    $this->actingAs($this->owner)->putJson(($this->url)('update'), ['base_number' => 0, 'content' => str_repeat('é', 8000)])->assertOk();
});

it('refuses an edit while a turn of its run works', function () {
    $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'state' => 'running', 'repository' => 'acme/app', 'thread_id' => ($thread = Thread::factory()->create())->id]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running]);

    $this->actingAs($this->owner)->putJson(($this->url)('update'), ['base_number' => 0, 'content' => 'x'])->assertStatus(423);
    $this->actingAs($this->owner)->getJson(($this->url)('show'))->assertJsonPath('isLocked', true);

    $run->update(['asked_at' => now()]);

    $this->actingAs($this->owner)->putJson(($this->url)('update'), ['base_number' => 0, 'content' => 'x'])->assertOk();
});

it('restores a version as a new one, and only an owner or admin may change', function () {
    $old = $this->memory->save($this->automation, 'acme/app', 'one');
    $this->memory->save($this->automation, 'acme/app', 'two');

    $this->actingAs(User::factory()->create())->postJson(($this->url)('restore', $old), [])->assertForbidden();
    $this->actingAs(User::factory()->create())->putJson(($this->url)('update'), ['base_number' => 2, 'content' => 'x'])->assertForbidden();

    $this->actingAs($this->owner)->postJson(($this->url)('restore', $old), [])->assertOk()->assertJsonPath('current.number', 3)->assertJsonPath('current.content', 'one');
});

it('does not restore a version of another repository', function () {
    $other = $this->memory->save($this->automation, 'acme/other', 'x');

    $this->actingAs($this->owner)->postJson(($this->url)('restore', $other), [])->assertNotFound();
});
