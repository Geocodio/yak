<?php

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Http\Resources\Redesign\ThreadAutomationData;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\UserRepositorySetting;
use App\Services\Automations\AutomationRunner;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->admin = User::factory()->admin()->create(['name' => 'Sam Lee']);
    $this->shared = ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $this->personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id, 'is_default' => true]);
    $this->automation = fn (array $more = []): Automation => Automation::factory()->active()->time()->create([
        'name' => 'Weekly numbers', 'prompt' => 'My private prompt', 'created_by_user_id' => $this->jane->id, 'is_private' => true, ...$more,
    ]);
    $this->save = fn (User $person, Automation $automation, array $data) => $this->actingAs($person)->patch(route('automations.update', $automation), $data);
    $this->rowsOf = function (User $viewer): array {
        $rows = null;
        $this->actingAs($viewer)->get(route('automations.index'))->assertInertia(function (Assert $page) use (&$rows): Assert {
            $rows = $page->toArray()['props']['automations'];

            return $page;
        });

        return $rows;
    };
});

it('shows others only the name and the switch of a private automation, on any account', function (bool $isOnShared) {
    $automation = ($this->automation)(['claude_account_id' => $isOnShared ? $this->shared->id : $this->personal->id]);

    expect(($this->rowsOf)($this->admin))->toBe([['id' => $automation->public_id, 'name' => 'Weekly numbers', 'isActive' => true, 'createdBy' => 'Jane Cooper', 'isNameOnly' => true]])
        ->and(($this->rowsOf)($this->priya))->toBe([])
        ->and(($this->rowsOf)($this->jane)[0]['prompt'])->toBe('My private prompt');
})->with(['on a shared account' => true, 'on a personal account' => false]);

it('lets an admin turn it off and delete it, and nothing else', function () {
    $automation = ($this->automation)();
    AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Quiet]);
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
});

it('keeps the same rule on the card in a thread', function () {
    $thread = Thread::factory()->create(['owner_user_id' => $this->jane->id]);
    $automation = ($this->automation)(['thread_id' => $thread->id]);

    expect(ThreadAutomationData::for($thread, $this->jane)['what'])->toBe('My private prompt')
        ->and(ThreadAutomationData::for($thread, $this->priya))->toBeNull()
        ->and(ThreadAutomationData::for($thread, $this->admin))->toBe(['id' => $automation->public_id, 'name' => 'Weekly numbers', 'isActive' => true, 'url' => route('automations.index')]);

    $automation->update(['is_active' => false, 'paused_reason' => 'Paused.']);

    expect(ThreadAutomationData::for($thread, $this->admin))->toBeNull()
        ->and(ThreadAutomationData::for($thread, $this->jane)['canTurnOn'])->toBeTrue();
});

it('opens a private automation to the team only when its person says so, and moves it to a shared account', function () {
    $automation = ($this->automation)(['claude_account_id' => $this->personal->id]);

    ($this->save)($this->jane, $automation, ['claudeAccountId' => $this->shared->id])->assertSessionHasNoErrors();
    expect(($this->rowsOf)($this->priya))->toBe([]);

    $automation->refresh()->update(['claude_account_id' => $this->personal->id]);
    ($this->save)($this->jane, $automation, ['isPrivate' => false])->assertSessionHasNoErrors();

    expect($automation->refresh())->is_private->toBeFalse()->claude_account_id->toBeNull()
        ->and(($this->rowsOf)($this->priya)[0])->toMatchArray(['prompt' => 'My private prompt', 'isPrivate' => false, 'isMine' => false])
        ->and(($this->rowsOf)($this->priya)[0]['runsOn']['account']['name'])->toBe($this->shared->name);
});

it('keeps an automation for the team off the accounts of a person', function (Closure $changesAccounts) {
    $automation = ($this->automation)(['is_private' => false, 'repository' => 'acme/app']);
    Repository::factory()->create(['slug' => 'acme/app']);

    ($this->save)($this->jane, $automation, ['claudeAccountId' => $this->personal->id])->assertSessionHasErrors('claudeAccountId');
    $changesAccounts($this);
    $run = app(AutomationRunner::class)->start($automation->refresh(), AutomationRunReason::Time);

    expect($automation->refresh())->is_private->toBeFalse()->claude_account_id->toBeNull()
        ->and($run->thread)->claude_account_id->toBe($this->shared->id)->isPrivate()->toBeFalse();
})->with([
    'no shared account is the default' => [fn (object $test) => $test->shared->update(['is_default' => false])],
    'her default account' => [fn (object $test) => $test->personal->markDefaultFor($test->jane)],
    'her account for the repository' => [fn (object $test) => UserRepositorySetting::query()->create(['user_id' => $test->jane->id, 'repo' => 'acme/app', 'claude_account_id' => $test->personal->id])],
]);

it('does not run for the team without a shared account', function () {
    $automation = ($this->automation)(['is_private' => false]);
    $this->shared->delete();

    $run = app(AutomationRunner::class)->start($automation->refresh(), AutomationRunReason::Time);
    expect($run->state)->toBe(AutomationRunState::Failed)->and(Thread::query()->withoutGlobalScopes()->count())->toBe(0);

    $automation->forceFill(['is_active' => false])->save();
    $this->actingAs($this->jane)->post(route('automations.toggle', $automation), ['on' => true, 'revision' => $automation->revision()])->assertSessionHasErrors('claude_account_id');
    $this->get(route('automations.index'))->assertInertia(fn (Assert $page) => $page->where('teamAccountIds', ['' => null]));
});

it('lets only the person who set it up take it away from the team', function () {
    $automation = ($this->automation)(['is_private' => false]);

    ($this->save)($this->admin, $automation, ['isPrivate' => true])->assertSessionHasErrors('isPrivate');
    expect($automation->refresh()->is_private)->toBeFalse();

    ($this->save)($this->jane, $automation, ['isPrivate' => true])->assertSessionHasNoErrors();
    expect(($this->rowsOf)($this->priya))->toBe([]);
});

it('tells only its person while it is private', function () {
    $automation = ($this->automation)(['is_private' => false, 'tell_user_ids' => [$this->jane->id, $this->priya->id]]);
    expect($automation->tell_user_ids)->toBe([$this->jane->id, $this->priya->id]);

    ($this->save)($this->jane, $automation, ['isPrivate' => true, 'tellUserIds' => [$this->priya->id]])->assertSessionHasNoErrors();

    expect($automation->refresh()->tell_user_ids)->toBe([$this->jane->id]);
});

it('turns on a proposed draft for whom the card says, in the time zone of the person', function () {
    $thread = Thread::factory()->create(['owner_user_id' => $this->jane->id]);
    $draft = Automation::factory()->create(['thread_id' => $thread->id, 'is_private' => true, 'timezone' => null]);

    $this->actingAs($this->jane)->post(route('automations.toggle', $draft), ['on' => true, 'revision' => $draft->refresh()->revision(), 'isPrivate' => false, 'timezone' => 'America/New_York'])->assertSessionHasNoErrors();

    expect($draft->refresh())->is_active->toBeTrue()->is_private->toBeFalse()->timezone->toBe('America/New_York');
});
