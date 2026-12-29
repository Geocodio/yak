<?php

use App\Enums\GitHubVisibility;
use App\Enums\TurnState;
use App\Models\Automation;
use App\Models\AutomationMemoryVersion;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationMemory;
use App\Services\Repositories\RepositoryPeople;
use Tests\Support\OpenRepositoryPeople;

require_once __DIR__ . '/Helpers.php';

beforeEach(function (): void {
    freezeTestClock();
    $this->owner = User::factory()->create();
    $this->automation = Automation::factory()->active()->create(['created_by_user_id' => $this->owner->id, 'repository' => 'acme/app']);
    $this->memory = app(AutomationMemory::class);
    $this->url = fn (string $name, ...$extra) => route("automations.memory.{$name}", [$this->automation, 'acme/app', ...$extra]);
});

it('shows the memory to who may see it', function (): void {
    runsAreaTogether($this, [
        'shows the versions, newest first' => function (): void {
            $this->actingAs($this->owner)->getJson(($this->url)('show'))->assertOk()->assertJsonPath('current', null)->assertJsonPath('versions', []);

            $first = $this->memory->save($this->automation, 'acme/app', 'one');
            $this->memory->save($this->automation, 'acme/app', 'two', user: $this->owner, note: 'Looked', baseNumber: 1);

            $this->getJson(($this->url)('show'))->assertOk()->assertJson([
                'repository' => 'acme/app', 'limit' => 8000, 'isLocked' => false, 'isFrozen' => false,
                'current' => ['number' => 2, 'content' => 'two', 'by' => $this->owner->name, 'userId' => $this->owner->id, 'runId' => null, 'note' => 'Looked', 'createdAt' => now()->toIso8601String()],
                'versions' => [['number' => 2], ['id' => $first->id, 'content' => 'one', 'by' => null, 'userId' => null]],
            ]);
        },
        'says when the memory is on hold' => function (): void {
            $repository = Repository::factory()->create(['slug' => 'acme/app']);
            $this->memory->save($this->automation, 'acme/app', 'one');
            $repository->update(['github_visibility' => GitHubVisibility::Public]);

            $this->actingAs($this->owner)->getJson(($this->url)('show'))->assertJsonPath('isFrozen', true);
        },
        'shows a team automation to a colleague, hides a private one and knows only its repositories' => function (): void {
            $colleague = User::factory()->create();
            $private = Automation::factory()->active()->create(['created_by_user_id' => $this->owner->id, 'repository' => 'acme/app', 'is_private' => true]);
            $this->actingAs($colleague)->getJson(($this->url)('show'))->assertOk();
            $this->getJson(route('automations.memory.show', [$private, 'acme/app']))->assertNotFound();

            $this->automation->update(['repositories' => ['acme/app', 'acme/listed']]);
            $this->memory->save($this->automation, 'acme/former', 'kept');

            $this->actingAs($this->owner)->getJson(route('automations.memory.show', [$this->automation, 'acme/elsewhere']))->assertNotFound();
            $this->getJson(route('automations.memory.show', [$this->automation, 'acme/listed']))->assertOk();
            $this->getJson(route('automations.memory.show', [$this->automation, 'acme/former']))->assertOk();

            $this->app->instance(RepositoryPeople::class, new class extends OpenRepositoryPeople
            {
                public function canSeeSlug(?User $user, string $slug): bool
                {
                    return $slug !== 'acme/listed';
                }
            });
            $this->getJson(route('automations.memory.show', [$this->automation, 'acme/listed']))->assertNotFound();
        },
    ]);
});

it('saves and restores for who may change it, from the current version only', function (): void {
    runsAreaTogether($this, [
        'saves an edit from the current version and answers 409 with the current one when the base moved' => function (): void {
            $this->actingAs($this->owner)->putJson(($this->url)('update'), ['base_number' => 0, 'content' => 'first'])->assertOk()->assertJsonPath('current.number', 1)->assertJsonPath('current.content', 'first');
            $this->putJson(($this->url)('update'), ['base_number' => 0, 'content' => 'mine'])->assertStatus(409)->assertJsonPath('current.number', 1)->assertJsonPath('current.content', 'first');
            $this->putJson(($this->url)('update'), ['base_number' => 1, 'content' => ''])->assertOk()->assertJsonPath('current.content', '');

            expect(AutomationMemoryVersion::query()->pluck('created_by_user_id')->all())->toBe([$this->owner->id, $this->owner->id]);
        },
        'takes 8000 characters and refuses more or an incomplete edit' => function (): void {
            $this->actingAs($this->owner);
            $put = fn (array $body): int => $this->putJson(($this->url)('update'), $body)->status();

            expect([
                'over the limit' => $put(['base_number' => 0, 'content' => str_repeat('é', 8001)]),
                'no base' => $put(['content' => 'x']),
                'negative base' => $put(['base_number' => -1, 'content' => 'x']),
                'no content' => $put(['base_number' => 0]),
                'at the limit' => $put(['base_number' => 0, 'content' => str_repeat('é', 8000)]),
            ])->toBe(['over the limit' => 422, 'no base' => 422, 'negative base' => 422, 'no content' => 422, 'at the limit' => 200]);
        },
        'refuses an edit and a restore while a turn of its run works' => function (): void {
            [$run, , $turn] = runsAreaRun(automation: ['created_by_user_id' => $this->owner->id]);
            $automation = $run->automation;
            $old = $this->memory->save($automation, 'acme/app', 'one');
            $this->memory->save($automation, 'acme/app', 'two');
            $turn->update(['turn_state' => TurnState::Running]);

            $this->actingAs($this->owner)->putJson(route('automations.memory.update', [$automation, 'acme/app']), ['base_number' => 2, 'content' => 'x'])->assertStatus(423);
            $this->postJson(route('automations.memory.restore', [$automation, 'acme/app', $old]))->assertStatus(423);
            $this->getJson(route('automations.memory.show', [$automation, 'acme/app']))->assertJsonPath('isLocked', true);

            expect(AutomationMemoryVersion::query()->count())->toBe(2);

            $run->update(['asked_at' => now()]);

            $this->putJson(route('automations.memory.update', [$automation, 'acme/app']), ['base_number' => 2, 'content' => 'x'])->assertOk();
        },
        'restores a version as a new one, for an owner or an admin only' => function (): void {
            $old = $this->memory->save($this->automation, 'acme/app', 'one');
            $this->memory->save($this->automation, 'acme/app', 'two');

            $this->actingAs(User::factory()->create())->postJson(($this->url)('restore', $old))->assertForbidden();
            $this->putJson(($this->url)('update'), ['base_number' => 2, 'content' => 'x'])->assertForbidden();
            $this->actingAs($this->owner)->postJson(($this->url)('restore', $old))->assertOk()->assertJsonPath('current.number', 3)->assertJsonPath('current.content', 'one');
            $this->actingAs(User::factory()->admin()->create())->putJson(($this->url)('update'), ['base_number' => 3, 'content' => 'x'])->assertOk();
        },
        'does not restore a version of another repository or automation' => function (): void {
            $elsewhere = $this->memory->save($this->automation, 'acme/other', 'x');
            $foreign = $this->memory->save(Automation::factory()->create(), 'acme/app', 'y');

            $this->actingAs($this->owner)->postJson(($this->url)('restore', $elsewhere))->assertNotFound();
            $this->postJson(($this->url)('restore', $foreign))->assertNotFound();
        },
    ]);
});
