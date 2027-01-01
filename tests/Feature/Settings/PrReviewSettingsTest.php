<?php

use App\Models\Repository;
use App\Models\Setting;
use App\Models\User;
use App\Services\DeepReview\DeepReviewSettings;
use Illuminate\Auth\Middleware\Authorize;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->admin = User::factory()->create(['is_admin' => true]);
    $this->member = User::factory()->create(['is_admin' => false]);
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets']);
});

it('resolves a value from the repository first, then the saved global value, then the config', function () {
    $settings = app(DeepReviewSettings::class);

    expect($settings->resolve($this->repository)['large_change_lines'])->toBe((int) config('yak.pr_review.deep.large_change_lines'));

    $settings->storeGlobal(['large_change_lines' => 400]);
    expect($settings->resolve($this->repository->refresh())['large_change_lines'])->toBe(400);

    $settings->storeRepository($this->repository, ['large_change_lines' => 900]);
    expect($settings->resolve($this->repository->refresh())['large_change_lines'])->toBe(900)
        ->and($settings->resolve(null)['large_change_lines'])->toBe(400);
});

it('resolves a specialist value by value, so an override of the model keeps the saved runs', function () {
    $settings = app(DeepReviewSettings::class);
    $settings->storeGlobal(['specialists' => ['tests' => ['runs' => 3]]]);
    $settings->storeRepository($this->repository, ['specialists' => ['tests' => ['model' => 'opus']]]);

    expect($settings->resolve($this->repository->refresh())['specialists']['tests'])->toBe(['model' => 'opus', 'runs' => 3, 'repeat_on_critical' => false, 'enabled' => true]);
});

it('stores nothing for a value equal to its config default', function () {
    $settings = app(DeepReviewSettings::class);
    $defaults = $settings->defaults();

    $settings->storeGlobal($defaults);

    expect(Setting::where('key', DeepReviewSettings::GLOBAL_KEY)->exists())->toBeFalse();

    $settings->storeGlobal(['large_change_lines' => $defaults['large_change_lines'] + 1, 'specialists' => ['logic' => ['runs' => $defaults['specialists']['logic']['runs'], 'enabled' => false]]]);

    expect(Setting::where('key', DeepReviewSettings::GLOBAL_KEY)->sole()->value)->toBe(['large_change_lines' => $defaults['large_change_lines'] + 1, 'specialists' => ['logic' => ['enabled' => false]]]);
});

it('drops what a layer may not hold: an unknown specialist and the account cap of a repository', function () {
    $settings = app(DeepReviewSettings::class);
    $settings->storeRepository($this->repository, ['max_account_usage' => 0.1, 'specialists' => ['astrology' => ['enabled' => true]]]);

    expect($this->repository->refresh()->pr_review_deep_overrides)->toBeNull();
});

it('changes a few values and keeps the others', function () {
    $settings = app(DeepReviewSettings::class);
    $settings->storeGlobal(['large_change_lines' => 400, 'risk_trigger' => false]);

    $settings->change(['large_change_lines' => 800], null);
    $settings->change(['specialists' => ['logic' => ['runs' => 1]]], $this->repository);

    expect($settings->saved())->toBe(['large_change_lines' => 800, 'risk_trigger' => false])
        ->and($this->repository->refresh()->pr_review_deep_overrides)->toBe(['specialists' => ['logic' => ['runs' => 1]]]);
});

it('shows the settings page to an admin only', function () {
    $this->actingAs($this->member)->get(route('settings.pr-review'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('settings.pr-review'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Settings/PrReview')
        ->where('deepReview.global.large_change_lines', (int) config('yak.pr_review.deep.large_change_lines'))
        ->where('deepReview.overrides', [])
        ->has('deepReview.specialists', 8)
        ->has('deepReview.models'));
});

it('saves the global values for an admin and refuses a member', function () {
    $values = ['large_change_lines' => 600, 'max_account_usage' => 0.7, 'risk_trigger' => false, 'specialists' => ['tests' => ['model' => 'opus', 'runs' => 2, 'repeat_on_critical' => true, 'enabled' => false]]];

    $this->actingAs($this->member)->put(route('settings.pr-review.update'), $values)->assertForbidden();
    expect(app(DeepReviewSettings::class)->saved())->toBe([]);

    $this->actingAs($this->admin)->put(route('settings.pr-review.update'), $values)->assertRedirect();

    $resolved = app(DeepReviewSettings::class)->resolve(null);
    expect($resolved['large_change_lines'])->toBe(600)
        ->and($resolved['max_account_usage'])->toBe(0.7)
        ->and($resolved['risk_trigger'])->toBeFalse()
        ->and($resolved['specialists']['tests'])->toBe(['model' => 'opus', 'runs' => 2, 'repeat_on_critical' => true, 'enabled' => false]);
});

it('refuses values out of range or from a model Yak does not know', function (array $values, string $field) {
    $this->actingAs($this->admin)->put(route('settings.pr-review.update'), $values)->assertSessionHasErrors($field);
})->with([
    'threshold below one' => [['large_change_lines' => 0], 'large_change_lines'],
    'cap above one' => [['max_account_usage' => 1.5], 'max_account_usage'],
    'runs above ten' => [['specialists' => ['tests' => ['runs' => 11]]], 'specialists.tests.runs'],
    'unknown model' => [['specialists' => ['tests' => ['model' => 'gpt-9']]], 'specialists.tests.model'],
]);

it('resets the saved values to the defaults', function () {
    app(DeepReviewSettings::class)->storeGlobal(['large_change_lines' => 600]);

    $this->actingAs($this->member)->post(route('settings.pr-review.reset'))->assertForbidden();
    $this->actingAs($this->admin)->post(route('settings.pr-review.reset'))->assertRedirect();

    expect(app(DeepReviewSettings::class)->saved())->toBe([]);
});

it('saves the overrides of a repository for an admin and lets "reset to global" remove one', function () {
    $url = route('repos.review-deep.update', $this->repository);

    $this->actingAs($this->member)->put($url, ['large_change_lines' => 300])->assertForbidden();

    $this->actingAs($this->admin)->put($url, ['large_change_lines' => 300, 'specialists' => ['logic' => ['runs' => 1]]])->assertRedirect();
    expect($this->repository->refresh()->pr_review_deep_overrides)->toBe(['large_change_lines' => 300, 'specialists' => ['logic' => ['runs' => 1]]]);

    $this->actingAs($this->admin)->put($url, ['specialists' => ['logic' => ['runs' => 1]]])->assertRedirect();
    expect($this->repository->refresh()->pr_review_deep_overrides)->toBe(['specialists' => ['logic' => ['runs' => 1]]]);

    // The request checks on its own too, without the check on the route.
    $this->withoutMiddleware(Authorize::class)->actingAs($this->member)->put($url, ['large_change_lines' => 300])->assertForbidden();
});

it('sends the repository review settings page the global values, its overrides and whether the viewer may change them', function () {
    app(DeepReviewSettings::class)->storeGlobal(['large_change_lines' => 600]);
    app(DeepReviewSettings::class)->storeRepository($this->repository, ['large_change_lines' => 300]);

    $this->actingAs($this->member)->get(route('repos.settings.show', ['repository' => $this->repository, 'section' => 'review']))->assertInertia(fn (Assert $page) => $page
        ->where('deepReview.global.large_change_lines', 600)
        ->where('deepReview.overrides', ['large_change_lines' => 300])
        ->where('canManage', false));
    $this->actingAs($this->admin)->get(route('repos.settings.show', ['repository' => $this->repository, 'section' => 'review']))->assertInertia(fn (Assert $page) => $page->where('canManage', true));
});
