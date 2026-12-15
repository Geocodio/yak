<?php

use App\Http\Resources\ApprovalSettingsPageData;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

function fakeBranchProtection(bool $hasChecks): void
{
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/*/rules/branches/*' => Http::response([]),
        'api.github.com/repos/*/branches/*' => Http::response(['protection' => $hasChecks ? ['enabled' => true, 'required_status_checks' => ['enforcement_level' => 'everyone', 'checks' => [['context' => 'ci']], 'contexts' => ['ci']]] : ['enabled' => false]]),
        'api.github.com/repos/*/pulls*' => Http::response([]),
    ]);
}

function fakeBranchProtectionFailure(): void
{
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + ['api.github.com/*' => Http::response([], 500)]);
}

function settingsShadowReview(Repository $repository, array $assessment, int $daysAgo = 1): PrReview
{
    return PrReview::factory()->create([
        'repo' => $repository->slug,
        'risk_assessment' => $assessment,
        'created_at' => now()->subDays($daysAgo),
    ]);
}

it('shows the approval settings page', function () {
    $repository = Repository::factory()->create();
    fakeYakFiles([]);
    fakeBranchProtection(true);

    $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('repos.approvals.show', $repository))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Repositories/Approvals')
            ->where('approval.level', 1)
            ->where('approval.mode', 'shadow')
            ->where('approval.changedBy', null)
            ->where('approval.changedAt', null)
            ->missing('github')
            ->loadDeferredProps('approvals-github', fn (AssertableInertia $reload) => $reload
                ->where('github.requiredChecks', 'present')
                ->where('github.concernsPullRequest', null)));
});

it('reports unknown required checks when GitHub fails', function () {
    $repository = Repository::factory()->create();
    fakeYakFiles([]);
    fakeBranchProtectionFailure();
    Exceptions::fake();

    $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('repos.approvals.show', $repository))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->loadDeferredProps('approvals-github', fn (AssertableInertia $reload) => $reload
                ->where('github.requiredChecks', 'unknown')));
});

it('lists version 2 concerns', function () {
    $repository = Repository::factory()->create();
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);

    $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('repos.approvals.show', $repository))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('concerns.state', 'ready')
            ->where('concerns.items.0.name', 'Customer charges and Stripe writes'));
});

it('reports a missing concerns file', function () {
    $repository = Repository::factory()->create();
    fakeYakFiles([]);

    $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('repos.approvals.show', $repository))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('concerns.state', 'missing')
            ->where('concerns.items', []));
});

it('saves a level and records who changed it', function () {
    $repository = Repository::factory()->create();
    $user = User::factory()->create(['is_admin' => true]);

    $this->actingAs($user)->put(route('repos.approvals.update', $repository), ['level' => 3, 'mode' => 'shadow'])
        ->assertSessionHasNoErrors();

    $repository->refresh();
    expect($repository->approval_level)->toBe(3)
        ->and($repository->approval_mode)->toBe('shadow')
        ->and($repository->approval_changed_by_user_id)->toBe($user->id)
        ->and(session('success'))->toContain('DEFCON 3 ROUND HOUSE');
});

it('arms when the branch has required checks', function () {
    $repository = Repository::factory()->create();
    fakeBranchProtection(true);

    $this->actingAs(User::factory()->create(['is_admin' => true]))->put(route('repos.approvals.update', $repository), ['level' => 2, 'mode' => 'enforce'])
        ->assertSessionHasNoErrors();

    expect($repository->refresh()->approval_mode)->toBe('enforce')
        ->and(session('success'))->toContain('armed');
});

it('refuses to arm without required checks', function () {
    $repository = Repository::factory()->create();
    fakeBranchProtection(false);

    $this->actingAs(User::factory()->create(['is_admin' => true]))->put(route('repos.approvals.update', $repository), ['level' => 2, 'mode' => 'enforce'])
        ->assertSessionHasErrors('mode');

    expect($repository->refresh()->approval_level)->toBe(1)
        ->and($repository->approval_changed_at)->toBeNull();
});

it('arms without requiring stale approval dismissal', function () {
    $repository = Repository::factory()->create();
    fakeBranchProtection(true);

    $this->actingAs(User::factory()->create(['is_admin' => true]))->put(route('repos.approvals.update', $repository), ['level' => 2, 'mode' => 'enforce'])
        ->assertSessionHasNoErrors();

    expect($repository->refresh()->approval_level)->toBe(2);
});

it('treats a 403 from the branch as unknown, not missing', function () {
    $repository = Repository::factory()->create();
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + ['api.github.com/repos/*/branches/*' => Http::response(['message' => 'Resource not accessible by integration'], 403)]);
    Exceptions::fake();

    expect(ApprovalSettingsPageData::github($repository)['requiredChecks'])->toBe('unknown');
});

it('refuses to arm when GitHub fails', function () {
    $repository = Repository::factory()->create();
    fakeBranchProtectionFailure();
    Exceptions::fake();

    $this->actingAs(User::factory()->create(['is_admin' => true]))->put(route('repos.approvals.update', $repository), ['level' => 2, 'mode' => 'enforce'])
        ->assertSessionHasErrors('mode');

    expect($repository->refresh()->approval_level)->toBe(1);
});

it('stores level 1 as shadow', function () {
    $repository = Repository::factory()->create();
    $repository->setApproval(4, 'enforce', null);

    $this->actingAs(User::factory()->create(['is_admin' => true]))->put(route('repos.approvals.update', $repository), ['level' => 1, 'mode' => 'enforce'])
        ->assertSessionHasNoErrors();

    $repository->refresh();
    expect($repository->approval_level)->toBe(1)->and($repository->approval_mode)->toBe('shadow');
});

it('counts shadow decisions at the live level', function () {
    $repository = Repository::factory()->create();
    $repository->setApproval(2, 'shadow', null);
    fakeYakFiles([]);
    settingsShadowReview($repository, ['mode' => 'shadow', 'level' => 2, 'candidate' => 'APPROVE']);
    settingsShadowReview($repository, ['mode' => 'enforce', 'level' => 2, 'candidate' => 'APPROVE']);
    settingsShadowReview($repository, ['mode' => 'shadow', 'level' => 2, 'candidate' => 'COMMENT', 'reasons' => ['Always needs a human: Customer charges']]);
    settingsShadowReview($repository, ['mode' => 'shadow', 'level' => 2, 'candidate' => 'APPROVE'], 20);
    settingsShadowReview($repository, ['mode' => 'off', 'level' => 2, 'candidate' => 'APPROVE']);
    settingsShadowReview($repository, ['mode' => 'shadow', 'level' => 4, 'candidate' => 'APPROVE']);

    $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('repos.approvals.show', $repository))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('shadow.reviews', 3)
            ->where('shadow.wouldApprove', 2)
            ->where('shadow.heldByConcern', 1)
            ->has('shadow.recent', 2));
});

it('lets an armed repository tighten while GitHub is down', function () {
    $repository = Repository::factory()->create();
    $repository->setApproval(5, 'enforce', null);
    fakeBranchProtectionFailure();
    Exceptions::fake();

    $this->actingAs(User::factory()->create(['is_admin' => true]))->put(route('repos.approvals.update', $repository), ['level' => 2, 'mode' => 'enforce'])
        ->assertSessionHasNoErrors();

    $repository->refresh();
    expect($repository->approval_level)->toBe(2)->and($repository->approval_mode)->toBe('enforce');
});

it('still refuses to arm while GitHub is down', function () {
    $repository = Repository::factory()->create();
    $repository->setApproval(2, 'shadow', null);
    fakeBranchProtectionFailure();
    Exceptions::fake();

    $this->actingAs(User::factory()->create(['is_admin' => true]))->put(route('repos.approvals.update', $repository), ['level' => 2, 'mode' => 'enforce'])
        ->assertSessionHasErrors('mode');

    expect($repository->fresh()->approval_mode)->toBe('shadow');
});

it('shows the command line as the changer when the user was deleted', function () {
    $repository = Repository::factory()->create();
    fakeYakFiles([]);
    $user = User::factory()->create(['is_admin' => true]);
    $repository->setApproval(3, 'shadow', $user);
    $user->delete();

    $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('repos.approvals.show', $repository))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('approval.changedBy', null)
            ->whereNot('approval.changedAt', null));
});

it('rejects guests', function () {
    $repository = Repository::factory()->create();

    $this->put(route('repos.approvals.update', $repository), ['level' => 3, 'mode' => 'shadow'])
        ->assertRedirect(route('login'));
});
