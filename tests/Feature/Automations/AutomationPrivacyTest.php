<?php

use App\Enums\AutomationRunState;
use App\Http\Resources\Redesign\ThreadAutomationData;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\UserRepositorySetting;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->admin = User::factory()->admin()->create(['name' => 'Sam Lee']);
    $this->shared = ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $this->personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id, 'is_default' => true]);
    // `$account` is what Jane picked under "Runs on". Without a pick, her own default account is used.
    $this->automation = fn (?int $account, array $more = []): Automation => Automation::factory()->active()->time()->create([
        'name' => 'Weekly numbers', 'prompt' => 'My private prompt', 'created_by_user_id' => $this->jane->id, 'claude_account_id' => $account, ...$more,
    ]);
    $this->rowsOf = function (User $viewer): array {
        $rows = null;
        $this->actingAs($viewer)->get(route('automations.index'))->assertInertia(function (Assert $page) use (&$rows): Assert {
            $rows = $page->toArray()['props']['automations'];

            return $page;
        });

        return $rows;
    };
});

it('shows others only the name and the switch of an automation on a personal account', function (bool $isPicked) {
    $automation = ($this->automation)($isPicked ? $this->personal->id : null);

    expect(($this->rowsOf)($this->admin))->toBe([['id' => $automation->public_id, 'name' => 'Weekly numbers', 'isActive' => true, 'createdBy' => 'Jane Cooper', 'isNameOnly' => true]])
        ->and(($this->rowsOf)($this->priya))->toBe([])
        ->and(($this->rowsOf)($this->jane)[0]['prompt'])->toBe('My private prompt');
})->with(['picked' => true, 'used because it is the default of the person' => false]);

it('lets an admin turn it off and delete it, and nothing else', function (bool $isPicked) {
    $automation = ($this->automation)($isPicked ? $this->personal->id : null);
    AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Quiet]);
    $as = fn (string $method, string $route, array $data = []) => $this->actingAs($this->admin)->json($method, route($route, $automation), $data);

    $as('patch', 'automations.update', ['claudeAccountId' => $this->shared->id])->assertForbidden();
    $as('patch', 'automations.update', ['name' => 'Mine now'])->assertForbidden();
    $as('post', 'automations.run-now')->assertForbidden();
    $as('get', 'automations.runs')->assertForbidden();

    $as('post', 'automations.toggle', ['on' => false])->assertRedirect();
    expect($automation->refresh()->is_active)->toBeFalse();

    $as('post', 'automations.toggle', ['on' => true, 'revision' => $automation->revision()])->assertForbidden();
    expect($automation->refresh())->is_active->toBeFalse()->created_by_user_id->toBe($this->jane->id)->name->toBe('Weekly numbers');

    $as('delete', 'automations.destroy')->assertRedirect();
    expect(Automation::query()->count())->toBe(0);
})->with(['picked' => true, 'used because it is the default of the person' => false]);

it('does not open the details when the personal account is removed', function () {
    $automation = ($this->automation)($this->personal->id);

    $this->actingAs($this->jane)->delete(route('settings.claude-accounts.destroy', $this->personal))->assertRedirect();

    expect($automation->refresh()->claude_account_id)->toBeNull()
        ->and(($this->rowsOf)($this->admin)[0])->not->toHaveKey('prompt')
        ->and(($this->rowsOf)($this->priya))->toBe([]);
});

it('opens the details when the person moves it to a shared account', function () {
    $automation = ($this->automation)($this->personal->id);

    $this->actingAs($this->jane)->patch(route('automations.update', $automation), ['claudeAccountId' => $this->shared->id])->assertRedirect();

    expect(($this->rowsOf)($this->priya)[0]['prompt'])->toBe('My private prompt');
});

it('keeps the same rule on the card in a thread', function () {
    $thread = Thread::factory()->create(['owner_user_id' => $this->jane->id]);
    $automation = ($this->automation)($this->personal->id, ['thread_id' => $thread->id]);

    expect(ThreadAutomationData::for($thread, $this->jane)['what'])->toBe('My private prompt')
        ->and(ThreadAutomationData::for($thread, $this->priya))->toBeNull()
        ->and(ThreadAutomationData::for($thread, $this->admin))->toBe(['id' => $automation->public_id, 'name' => 'Weekly numbers', 'isActive' => true, 'url' => route('automations.index')]);

    $automation->update(['is_active' => false, 'paused_reason' => 'Paused.']);

    expect(ThreadAutomationData::for($thread, $this->admin))->toBeNull()
        ->and(ThreadAutomationData::for($thread, $this->jane)['canTurnOn'])->toBeTrue();
});

it('closes the details at once when the person gets a personal account later', function (Closure $getsPersonalAccount) {
    $this->personal->update(['is_default' => false]);
    $runsOnPersonal = ($this->automation)(null, ['repository' => 'acme/app']);
    $runsOnShared = ($this->automation)($this->shared->id, ['name' => 'Old reports']);
    expect(($this->rowsOf)($this->priya))->toHaveCount(2);

    $getsPersonalAccount($this);

    expect($runsOnPersonal->refresh()->is_private)->toBeTrue()->and($runsOnShared->refresh()->is_private)->toBeFalse()
        ->and(array_column(($this->rowsOf)($this->priya), 'name'))->toBe(['Old reports'])
        ->and(collect(($this->rowsOf)($this->admin))->firstWhere('name', 'Weekly numbers'))->not->toHaveKey('prompt');
})->with([
    'as the default' => [fn (object $test) => $test->personal->markDefaultFor($test->jane)],
    'for the repository' => [fn (object $test) => UserRepositorySetting::query()->updateOrCreate(['user_id' => $test->jane->id, 'repo' => 'acme/app'], ['claude_account_id' => $test->personal->id])],
]);

it('closes the details at once when the shared account goes away under it', function (bool $isPicked, Closure $remove) {
    $repository = Repository::factory()->create(['slug' => 'acme-app']);
    $other = ClaudeAccount::factory()->system()->create();
    UserRepositorySetting::query()->create(['user_id' => $this->jane->id, 'repo' => 'acme-app', 'claude_account_id' => $other->id]);
    $automation = ($this->automation)($isPicked ? $other->id : null, ['repository' => $isPicked ? null : 'acme-app']);
    expect($automation->is_private)->toBeFalse();

    $remove($this, $repository, $other);

    // Without the shared account the automation runs on the default account of Jane.
    expect($automation->refresh()->is_private)->toBeTrue()->and(($this->rowsOf)($this->priya))->toBe([]);
})->with([
    'the choice for the repository' => [false, fn (object $test, Repository $repository) => $test->actingAs($test->jane)->put(route('repos.claude-account.update', $repository), ['claude_account_id' => null])->assertSessionHas('success')],
    'the account of that choice' => [false, fn (object $test, Repository $repository, ClaudeAccount $other) => $test->actingAs($test->admin)->delete(route('settings.claude-accounts.destroy', $other))->assertRedirect()],
    'the account picked for it' => [true, fn (object $test, Repository $repository, ClaudeAccount $other) => $test->actingAs($test->admin)->delete(route('settings.claude-accounts.destroy', $other))->assertRedirect()],
]);
