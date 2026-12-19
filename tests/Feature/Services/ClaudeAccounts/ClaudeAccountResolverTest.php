<?php

use App\Enums\ClaudeAccountWork;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserRepositorySetting;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->repo = Repository::factory()->create(['slug' => 'acme/widgets']);
    $this->resolver = new ClaudeAccountResolver;
    config(['yak.default_model' => 'opus']);
});

/** A page that resolves many at a time gets the same answer from rows it read once. */
function resolveAccount(?User $user, ?int $chosen = null, ?string $model = null)
{
    $resolved = (new ClaudeAccountResolver)->forNewThread($user, 'acme/widgets', $chosen, $model);
    $preloaded = (new ClaudeAccountResolver)->preloaded(collect([$user?->id])->filter(), collect(['acme/widgets']))->forNewThread($user, 'acme/widgets', $chosen, $model);
    expect([$preloaded->account?->id, $preloaded->model, $preloaded->effort])->toBe([$resolved->account?->id, $resolved->model, $resolved->effort]);

    return $resolved;
}

it('prefers the chosen account', function () {
    $chosen = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->user->id]);
    expect(resolveAccount($this->user, $chosen->id)->account->id)->toBe($chosen->id);
});

it('allows a chosen system account', function () {
    $system = ClaudeAccount::factory()->system()->create();
    expect(resolveAccount($this->user, $system->id)->account->id)->toBe($system->id);
});

it('ignores a chosen account of another person', function () {
    $foreign = ClaudeAccount::factory()->create();
    $own = ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->user->id]);
    expect(resolveAccount($this->user, $foreign->id)->account->id)->toBe($own->id);
});

it('falls through the ladder one rung at a time', function () {
    $global = ClaudeAccount::factory()->system()->default()->create();
    expect(resolveAccount($this->user)->account->id)->toBe($global->id);

    $unattended = ClaudeAccount::factory()->system()->create();
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/widgets', 'work' => ClaudeAccountWork::Observations, 'claude_account_id' => $unattended->id]);
    expect(resolveAccount($this->user)->account->id)->toBe($unattended->id)
        ->and(resolveAccount(null)->account->id)->toBe($unattended->id);

    $default = ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->user->id]);
    expect(resolveAccount($this->user)->account->id)->toBe($default->id);

    $setting = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    UserRepositorySetting::factory()->create(['user_id' => $this->user->id, 'repo' => 'acme/widgets', 'claude_account_id' => $setting->id]);
    expect(resolveAccount($this->user)->account->id)->toBe($setting->id);

    $chosen = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    expect(resolveAccount($this->user, $chosen->id)->account->id)->toBe($chosen->id);
});

it('skips unusable candidates at each rung', function () {
    $global = ClaudeAccount::factory()->system()->default()->create();
    $bad = ClaudeAccount::factory()->invalid()->create(['owner_user_id' => $this->user->id, 'is_default' => true]);
    UserRepositorySetting::factory()->create(['user_id' => $this->user->id, 'repo' => 'acme/widgets', 'claude_account_id' => ClaudeAccount::factory()->expired()->create(['owner_user_id' => $this->user->id])->id]);
    $unattended = ClaudeAccount::factory()->system()->invalid()->create();
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/widgets', 'work' => ClaudeAccountWork::Observations, 'claude_account_id' => $unattended->id]);

    expect(resolveAccount($this->user, $bad->id)->account->id)->toBe($global->id);
});

it('returns a null account with a model when nothing is usable', function () {
    $result = resolveAccount($this->user);
    expect($result->account)->toBeNull()->and($result->model)->toBe('opus');
});

it('orders the model: chosen, repo setting, account default, config', function () {
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id, 'default_model' => 'haiku']);
    $account->markDefaultFor($this->user);
    expect(resolveAccount($this->user)->model)->toBe('haiku')
        ->and(resolveAccount($this->user, null, 'sonnet')->model)->toBe('sonnet');

    UserRepositorySetting::factory()->create(['user_id' => $this->user->id, 'repo' => 'acme/widgets', 'claude_account_id' => $account->id, 'model' => 'opus']);
    expect(resolveAccount($this->user)->model)->toBe('opus')
        ->and(resolveAccount($this->user, null, 'sonnet')->model)->toBe('sonnet');

    $account->update(['default_model' => null]);
    UserRepositorySetting::query()->update(['model' => null]);
    expect(resolveAccount($this->user)->model)->toBe('opus');
});

it('does not apply the repo setting model when another account is used', function () {
    $setting = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    UserRepositorySetting::factory()->create(['user_id' => $this->user->id, 'repo' => 'acme/widgets', 'claude_account_id' => $setting->id, 'model' => 'haiku']);
    $chosen = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id, 'default_model' => 'sonnet']);

    expect(resolveAccount($this->user, $chosen->id)->model)->toBe('sonnet');
});

it('applies the repo setting model whenever the setting account is the account used', function (string $via) {
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id, 'default_model' => 'sonnet']);
    if ($via === 'default') {
        $account->markDefaultFor($this->user);
    }
    UserRepositorySetting::factory()->create(['user_id' => $this->user->id, 'repo' => 'acme/widgets', 'claude_account_id' => $account->id, 'model' => 'haiku']);

    $chosenId = $via === 'chosen' ? $account->id : null;

    expect(resolveAccount($this->user, $chosenId)->model)->toBe('haiku');
})->with(['chosen', 'default']);

it('never gives a person the routed account of somebody else', function () {
    $shared = ClaudeAccount::factory()->system()->default()->create();
    $theirs = ClaudeAccount::factory()->create();
    foreach (ClaudeAccountWork::cases() as $work) {
        ClaudeAccountRoute::factory()->create(['repo' => 'acme/widgets', 'work' => $work, 'claude_account_id' => $theirs->id]);
        ClaudeAccountRoute::factory()->create(['work' => $work, 'claude_account_id' => $theirs->id]);
    }

    expect(resolveAccount($this->user)->account->id)->toBe($shared->id)
        ->and(resolveAccount($this->user, $theirs->id)->account->id)->toBe($shared->id)
        ->and(resolveAccount(null)->account->id)->toBe($shared->id);
});

it('routes each kind of work: the repository, then all repositories, then the shared default', function () {
    $resolver = app(ClaudeAccountResolver::class);
    $shared = ClaudeAccount::factory()->system()->default()->create();
    expect($resolver->routedAccountFor('acme/widgets', ClaudeAccountWork::Reviews)->id)->toBe($shared->id);

    $everywhere = ClaudeAccount::factory()->create();
    ClaudeAccountRoute::factory()->create(['claude_account_id' => $everywhere->id]);
    expect($resolver->routedAccountFor('acme/widgets', ClaudeAccountWork::Reviews)->id)->toBe($everywhere->id)
        ->and($resolver->routedAccountFor('acme/widgets', ClaudeAccountWork::Setup)->id)->toBe($shared->id);

    $broken = ClaudeAccount::factory()->invalid()->create();
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/widgets', 'claude_account_id' => $broken->id]);
    expect($resolver->routedAccountFor('acme/widgets', ClaudeAccountWork::Reviews)->id)->toBe($broken->id);
});

it('runs team work on a shared account that works when none is the default', function () {
    ClaudeAccount::factory()->system()->invalid()->create();
    $working = ClaudeAccount::factory()->system()->create();

    expect(app(ClaudeAccountResolver::class)->routedAccountFor('acme/widgets', ClaudeAccountWork::Reviews)->id)->toBe($working->id);
});

it('opens the threads of Yak on the routed account, and moves them only to a shared account that stands in', function () {
    $shared = ClaudeAccount::factory()->system()->default()->create();
    $personal = ClaudeAccount::factory()->create();
    ClaudeAccountRoute::factory()->create(['repo' => 'acme/widgets', 'work' => ClaudeAccountWork::Observations, 'claude_account_id' => $personal->id]);
    $resolve = fn () => app(ClaudeAccountResolver::class)->forObservation('acme/widgets')->account->id;
    expect($resolve())->toBe($personal->id);

    $personal->forceFill(['covered_by_account_id' => $shared->id, 'covered_until' => now()->addHour()])->save();
    expect($resolve())->toBe($shared->id);
});

it('never opens a thread on the account of a person who covers the shared one', function () {
    $shared = ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $cover = ClaudeAccount::factory()->create();
    $shared->forceFill(['covered_by_account_id' => $cover->id, 'covered_until' => now()->addHour()])->save();

    expect($shared->standIn()->id)->toBe($cover->id)
        ->and(app(ClaudeAccountResolver::class)->forObservation('acme/widgets')->account->id)->toBe($shared->id);
});
