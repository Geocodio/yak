<?php

use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserRepositorySetting;
use App\Support\Docs;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->repository = Repository::factory()->create();
});

it('saves, replaces and clears the setting of the person for one repository', function () {
    $mine = ClaudeAccount::factory()->for($this->user, 'owner')->create(['validated_at' => now()]);
    $shared = ClaudeAccount::factory()->system()->create(['validated_at' => now()]);
    $save = fn (array $form) => $this->put(route('repos.claude-account.update', $this->repository), $form);

    $save(['claude_account_id' => $mine->id, 'model' => 'haiku'])->assertRedirect()->assertSessionHas('success', 'Saved.');
    $save(['claude_account_id' => $shared->id, 'model' => 'opus', 'effort' => 'xhigh'])->assertSessionHasNoErrors();

    expect(UserRepositorySetting::query()->sole()->only(['user_id', 'repo', 'claude_account_id', 'model', 'effort']))
        ->toBe(['user_id' => $this->user->id, 'repo' => $this->repository->slug, 'claude_account_id' => $shared->id, 'model' => 'opus', 'effort' => 'xhigh']);

    $save(['claude_account_id' => null]);
    expect(UserRepositorySetting::query()->count())->toBe(0);
});

it('refuses an account that the person cannot use and unknown model and effort', function () {
    $mine = ClaudeAccount::factory()->for($this->user, 'owner')->create(['validated_at' => now()]);
    $theirs = ClaudeAccount::factory()->create(['validated_at' => now()]);
    $expired = ClaudeAccount::factory()->for($this->user, 'owner')->expired()->create(['validated_at' => now()]);
    $unchecked = ClaudeAccount::factory()->for($this->user, 'owner')->create(['validated_at' => null]);
    $save = fn (array $form) => $this->put(route('repos.claude-account.update', $this->repository), $form);

    foreach ([$theirs, $expired, $unchecked] as $account) {
        $save(['claude_account_id' => $account->id])->assertSessionHasErrors('claude_account_id');
    }

    $save(['claude_account_id' => $mine->id, 'model' => 'gpt'])->assertSessionHasErrors('model');
    $save(['claude_account_id' => $mine->id, 'effort' => 'extreme'])->assertSessionHasErrors('effort');
    expect(UserRepositorySetting::query()->count())->toBe(0);
});

it('shows the accounts section with the own choice, flags a broken account and hides what belongs to others', function () {
    $shared = ClaudeAccount::factory()->system()->default()->create(['name' => 'B shared', 'validated_at' => now()]);
    $broken = ClaudeAccount::factory()->for($this->user, 'owner')->expired()->create(['name' => 'A broken', 'validated_at' => now()]);
    ClaudeAccount::factory()->create(['validated_at' => now()]);
    UserRepositorySetting::query()->create(['user_id' => $this->user->id, 'repo' => $this->repository->slug, 'claude_account_id' => $broken->id, 'model' => 'opus']);
    $section = route('repos.settings.show', ['repository' => $this->repository, 'section' => 'accounts']);

    $this->get($section)->assertInertia(fn (Assert $page) => $page
        ->component('Repositories/Settings/Accounts')
        ->where('claudeAccounts.mySetting', ['accountId' => $broken->id, 'model' => 'opus', 'effort' => null])
        ->has('claudeAccounts.accounts', 2)
        ->where('claudeAccounts.accounts.0.id', $broken->id)
        ->where('claudeAccounts.accounts.0.usable', false)
        ->where('claudeAccounts.accounts.0.status', 'expired')
        ->missing('claudeAccounts.accounts.0.secret')
        ->where('claudeAccounts.accounts.1.id', $shared->id)
        ->where('claudeAccounts.globalSystemAccountId', $shared->id)
        ->where('claudeAccounts.routing.canRouteTeamWork', false)
        ->where('claudeAccounts.routing.repositories.0.cells.reviews', ['accountId' => $shared->id, 'routeId' => null])
        ->where('claudeAccounts.docsUrl', Docs::url('accounts')));

    config(['claude-accounts.admin_user_ids' => [$this->user->id]]);

    UserRepositorySetting::query()->delete();

    $this->get($section)->assertInertia(fn (Assert $page) => $page
        ->where('claudeAccounts.routing.canRouteTeamWork', true)
        ->where('claudeAccounts.mySetting', ['accountId' => null, 'model' => null, 'effort' => null]));
    $this->get(route('repos.create'))->assertInertia(fn (Assert $page) => $page->missing('claudeAccounts'));
});
