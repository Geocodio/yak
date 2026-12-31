<?php

use App\DataTransferObjects\ResolvedAccount;
use App\Enums\ClaudeAccountWork;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use App\Models\User;
use App\Models\UserRepositorySetting;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;

beforeEach(function () {
    config(['yak.default_model' => 'opus']);
    $this->user = User::factory()->create();
    $this->own = fn (array $attributes = []): ClaudeAccount => ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id, ...$attributes]);
    $this->setting = fn (ClaudeAccount $account, array $attributes = []) => UserRepositorySetting::factory()->create(['user_id' => $this->user->id, 'repo' => 'acme/widgets', 'claude_account_id' => $account->id, ...$attributes]);
    $this->route = fn (ClaudeAccount $account, ClaudeAccountWork $work = ClaudeAccountWork::Observations, string $repo = 'acme/widgets') => ClaudeAccountRoute::factory()->create(['repo' => $repo, 'work' => $work, 'claude_account_id' => $account->id]);
});

/** Resolves once row by row and once from preloaded rows, as a page does; both must agree. */
function resolvedBothWays(?User $user, ?int $chosen = null, ?string $model = null, ?string $effort = null): ResolvedAccount
{
    $resolved = (new ClaudeAccountResolver)->forNewThread($user, 'acme/widgets', $chosen, $model, $effort);
    $preloaded = (new ClaudeAccountResolver)->preloaded(collect([$user?->id])->filter(), collect(['acme/widgets']))->forNewThread($user, 'acme/widgets', $chosen, $model, $effort);
    expect([$preloaded->account?->id, $preloaded->model, $preloaded->effort])->toBe([$resolved->account?->id, $resolved->model, $resolved->effort]);

    return $resolved;
}

it('takes the chosen account, then the repository setting, the default, the routed and the shared one', function () {
    ClaudeAccount::factory()->create();
    expect(resolvedBothWays($this->user))->account->toBeNull()->model->toBe('opus');

    $global = ClaudeAccount::factory()->system()->default()->create();
    expect(resolvedBothWays($this->user)->account->id)->toBe($global->id);

    $observations = ClaudeAccount::factory()->system()->create();
    ($this->route)($observations);
    expect(resolvedBothWays($this->user)->account->id)->toBe($observations->id)
        ->and(resolvedBothWays(null)->account->id)->toBe($observations->id);

    $default = ($this->own)(['is_default' => true]);
    expect(resolvedBothWays($this->user)->account->id)->toBe($default->id);

    // A setting of another repository counts for nothing here.
    ($this->setting)(($this->own)(), ['repo' => 'acme/other']);
    expect(resolvedBothWays($this->user)->account->id)->toBe($default->id);

    $setting = ($this->own)();
    ($this->setting)($setting);
    expect(resolvedBothWays($this->user)->account->id)->toBe($setting->id);

    $chosen = ($this->own)();
    expect(resolvedBothWays($this->user, $chosen->id)->account->id)->toBe($chosen->id)
        ->and(resolvedBothWays($this->user, $global->id)->account->id)->toBe($global->id);
});

it('skips an unusable account at every step', function () {
    $global = ClaudeAccount::factory()->system()->default()->create();
    $chosen = ClaudeAccount::factory()->invalid()->create(['owner_user_id' => $this->user->id, 'is_default' => true]);
    ($this->setting)(ClaudeAccount::factory()->expired()->create(['owner_user_id' => $this->user->id]));
    ($this->route)(ClaudeAccount::factory()->system()->invalid()->create());

    expect(resolvedBothWays($this->user, $chosen->id)->account->id)->toBe($global->id);
});

it('never gives a person the account of somebody else, chosen, set or routed', function () {
    $shared = ClaudeAccount::factory()->system()->default()->create();
    $theirs = ClaudeAccount::factory()->create(['default_model' => 'haiku']);
    ($this->setting)($theirs, ['model' => 'fable', 'effort' => 'max']);
    foreach (ClaudeAccountWork::cases() as $work) {
        ($this->route)($theirs, $work);
        ($this->route)($theirs, $work, ClaudeAccountRoute::ALL_REPOSITORIES);
    }

    expect(resolvedBothWays($this->user)->account->id)->toBe($shared->id)
        ->and(resolvedBothWays($this->user, $theirs->id)->account->id)->toBe($shared->id)
        ->and(resolvedBothWays(null)->account->id)->toBe($shared->id);

    $own = ($this->own)(['is_default' => true]);
    expect(resolvedBothWays($this->user, $theirs->id)->account->id)->toBe($own->id);
});

it('orders the model and the effort: chosen, repository setting, account default, config', function (bool $chosenAccount) {
    $account = ($this->own)(['default_model' => 'haiku', 'default_effort' => 'low', 'is_default' => ! $chosenAccount]);
    $id = $chosenAccount ? $account->id : null;

    expect(resolvedBothWays($this->user, $id))->model->toBe('haiku')->effort->toBe('low')
        ->and(resolvedBothWays($this->user, $id, 'sonnet', 'max'))->model->toBe('sonnet')->effort->toBe('max');

    $setting = ($this->setting)($account, ['model' => 'fable', 'effort' => 'medium']);
    expect(resolvedBothWays($this->user, $id))->model->toBe('fable')->effort->toBe('medium')
        ->and(resolvedBothWays($this->user, $id, 'sonnet', 'max'))->model->toBe('sonnet')->effort->toBe('max');

    $account->update(['default_model' => null, 'default_effort' => null]);
    $setting->update(['model' => null, 'effort' => null]);
    expect(resolvedBothWays($this->user, $id))->model->toBe('opus')->effort->toBeNull();
})->with(['chosen account' => true, 'default account' => false]);

it('leaves the model and effort of the repository setting out when another account runs', function () {
    ($this->setting)(($this->own)(), ['model' => 'haiku', 'effort' => 'medium']);
    $chosen = ($this->own)(['default_model' => 'sonnet', 'default_effort' => null]);

    expect(resolvedBothWays($this->user, $chosen->id))->model->toBe('sonnet')->effort->toBeNull();
});

it('routes each kind of work: the repository, then all repositories, then a shared account', function () {
    $routed = fn (ClaudeAccountWork $work): ?int => app(ClaudeAccountResolver::class)->routedAccountFor('acme/widgets', $work)?->id;
    ClaudeAccount::factory()->system()->invalid()->create();
    $working = ClaudeAccount::factory()->system()->create();
    expect($routed(ClaudeAccountWork::Reviews))->toBe($working->id);

    $default = ClaudeAccount::factory()->system()->default()->create();
    expect($routed(ClaudeAccountWork::Reviews))->toBe($default->id);

    $everywhere = ClaudeAccount::factory()->create();
    ($this->route)($everywhere, ClaudeAccountWork::Reviews, ClaudeAccountRoute::ALL_REPOSITORIES);
    expect($routed(ClaudeAccountWork::Reviews))->toBe($everywhere->id)
        ->and($routed(ClaudeAccountWork::Setup))->toBe($default->id);

    $broken = ClaudeAccount::factory()->invalid()->create();
    ($this->route)($broken, ClaudeAccountWork::Reviews);
    expect($routed(ClaudeAccountWork::Reviews))->toBe($broken->id);
});

it('opens the threads of Yak on the routed account, and moves them only to a shared account that stands in', function () {
    $shared = ClaudeAccount::factory()->system()->default()->create();
    $personal = ClaudeAccount::factory()->create(['default_model' => 'haiku', 'default_effort' => 'high']);
    ($this->route)($personal);
    $observed = fn (): ResolvedAccount => app(ClaudeAccountResolver::class)->forObservation('acme/widgets');
    expect($observed())->model->toBe('haiku')->effort->toBe('high')
        ->and($observed()->account->id)->toBe($personal->id);

    $personal->forceFill(['covered_by_account_id' => $shared->id, 'covered_until' => now()->addHour()])->save();
    expect($observed()->account->id)->toBe($shared->id);
});

it('never opens a thread on the account of a person who covers the shared one', function () {
    $shared = ClaudeAccount::factory()->system()->default()->create();
    $cover = ClaudeAccount::factory()->create();
    $shared->forceFill(['covered_by_account_id' => $cover->id, 'covered_until' => now()->addHour()])->save();

    expect($shared->standIn()->id)->toBe($cover->id)
        ->and(app(ClaudeAccountResolver::class)->forObservation('acme/widgets')->account->id)->toBe($shared->id);
});

it('runs a conversation on the picked account, also a broken one, and never on that of somebody else', function () {
    $shared = ClaudeAccount::factory()->system()->default()->create();
    $conversation = function (ClaudeAccount $picked): int {
        $this->user->forceFill(['ask_claude_account_id' => $picked->id])->save();

        return app(ClaudeAccountResolver::class)->forConversation($this->user)->id;
    };

    expect($conversation(ClaudeAccount::factory()->create()))->toBe($shared->id);

    $broken = ClaudeAccount::factory()->invalid()->create(['owner_user_id' => $this->user->id]);
    expect($conversation($broken))->toBe($broken->id);
});
