<?php

use App\Enums\AutomationRunState;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\BuiltInAutomations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Access/Scenarios.php';

beforeEach(function () {
    Queue::fake();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->priya = User::factory()->create();
    $this->admin = User::factory()->admin()->create();
    $this->shared = ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $this->personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id, 'is_default' => true]);
    $this->automation = fn (array $more = []): Automation => Automation::factory()->active()->time()->create([
        'name' => 'Weekly numbers', 'prompt' => 'My private prompt', 'created_by_user_id' => $this->jane->id, 'is_private' => true, ...$more,
    ]);
    $this->rowsOf = fn (User $viewer): array => $this->actingAs($viewer)->get(route('automations.index'))->inertiaProps('automations');
});

it('shows and hands a private automation only to the people who may have it', function () {
    accessAreaScenarios([
        ...accessAreaRows('shows an admin only the name and the switch of a private automation, on any account', ['on a shared account' => true, 'on a personal account' => false], function (bool $isOnShared): void {
            $automation = ($this->automation)(['claude_account_id' => $isOnShared ? $this->shared->id : $this->personal->id, 'paused_reason' => 'Analytics needs somebody to sign in again.']);

            expect(($this->rowsOf)($this->admin))->toBe([['id' => $automation->public_id, 'name' => 'Weekly numbers', 'isActive' => true, 'createdBy' => 'Jane Cooper', 'isNameOnly' => true]])
                ->and(($this->rowsOf)($this->priya))->toBe([])
                ->and(($this->rowsOf)($this->jane)[0])->toMatchArray(['prompt' => 'My private prompt', 'canEdit' => true]);
        }),
        'shows an automation for the team to everybody, next to the private ones that are theirs to see' => function (): void {
            ($this->automation)(['name' => 'Private one']);
            ($this->automation)(['name' => 'Shared one', 'is_private' => false]);
            $names = fn (User $viewer): array => collect(($this->rowsOf)($viewer))->pluck('name')->sort()->values()->all();

            expect($names($this->jane))->toBe(['Private one', 'Shared one'])
                ->and($names($this->priya))->toBe(['Shared one'])
                ->and($names($this->admin))->toBe(['Private one', 'Shared one']);
        },
        'lets an admin turn a private automation off and delete it, and nothing else' => function (): void {
            $automation = ($this->automation)();
            $as = fn (string $method, string $route, array $data = []) => $this->actingAs($this->admin)->json($method, route($route, $automation), $data);

            $as('patch', 'automations.update', ['isPrivate' => false])->assertForbidden();
            $as('patch', 'automations.update', ['name' => 'Mine now'])->assertForbidden();
            $as('post', 'automations.run-now')->assertForbidden();
            $as('get', 'automations.runs')->assertForbidden();

            $as('post', 'automations.toggle', ['on' => false])->assertRedirect();
            expect($automation->refresh()->is_active)->toBeFalse();

            $as('post', 'automations.toggle', ['on' => true, 'revision' => $automation->revision()])->assertForbidden();
            expect($automation->refresh())->is_active->toBeFalse()->created_by_user_id->toBe($this->jane->id)->name->toBe('Weekly numbers');

            $as('delete', 'automations.destroy')->assertRedirect();
            expect(Automation::query()->count())->toBe(0);
        },
        'lets only its person and admins change or delete an automation for the team' => function (): void {
            $automation = ($this->automation)(['is_private' => false]);

            $this->actingAs($this->priya)->patch(route('automations.update', $automation), ['name' => 'Mine now'])->assertForbidden();
            $this->actingAs($this->priya)->delete(route('automations.destroy', $automation))->assertForbidden();
            $this->actingAs($this->admin)->patch(route('automations.update', $automation), ['name' => 'Renamed'])->assertRedirect();

            expect($automation->refresh()->name)->toBe('Renamed');
        },
        'shows the headline and the thread of a run only to people who can see the thread' => function (): void {
            $automation = ($this->automation)(['is_private' => false]);
            $thread = Thread::factory()->create(['owner_user_id' => $this->jane->id, 'visibility' => 'private']);
            AutomationRun::factory()->create(['automation_id' => $automation->id, 'thread_id' => $thread->id, 'state' => AutomationRunState::Result, 'headline' => 'Secret numbers']);

            expect(($this->rowsOf)($this->jane)[0]['runs'][0])->toMatchArray(['headline' => 'Secret numbers', 'threadId' => $thread->public_id, 'state' => 'result'])
                ->and(($this->rowsOf)($this->priya)[0]['runs'][0])->toMatchArray(['headline' => null, 'threadId' => null, 'state' => 'result']);
            $this->actingAs($this->priya)->getJson(route('automations.runs', $automation))->assertJsonPath('runs.0.headline', null)->assertJsonPath('runs.0.threadId', null);
        },
        'loads the page with the same number of queries for one automation as for many' => function (): void {
            $connection = Connection::factory()->create(['access' => 'chosen']);
            $connection->users()->attach($this->jane->id);
            $checked = function () use ($connection): void {
                $automation = Automation::factory()->active()->check()->create(['created_by_user_id' => $this->jane->id, 'claude_account_id' => $this->shared->id]);
                $automation->update(['check' => [...$automation->check, 'connectionId' => $connection->id]]);
                AutomationRun::factory()->count(2)->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Quiet, ...$automation->readingColumns(80)]);
            };
            $queries = function (): int {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->actingAs($this->jane)->get(route('automations.index'))->assertOk();

                return count(DB::getQueryLog());
            };
            $checked();
            // The rows of the built-in jobs are made once, on first use; the count is of a page that finds them.
            app(BuiltInAutomations::class)->ensureRows();
            $one = $queries();
            Automation::factory()->count(3)->active()->time()->create(['created_by_user_id' => $this->jane->id, 'claude_account_id' => $this->shared->id]);
            Automation::factory()->count(3)->active()->time()->sequence(['repository' => 'acme/app'], ['repository' => 'acme/docs'], ['repository' => null])->create(['created_by_user_id' => $this->priya->id]);
            $checked();
            $checked();

            expect($queries())->toBe($one);
        },
    ], [$this->jane, $this->priya, $this->admin, $this->shared, $this->personal]);
});
