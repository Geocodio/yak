<?php

use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'deployments_enabled' => true]);
});

it('saves the setting through the repository update route when the install setting is on', function () {
    config(['yak.threads.app_notes' => true]);

    $this->patch(route('repos.update', $this->repository), ['preview_notes_policy_rewrite_enabled' => true])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($this->repository->fresh()->preview_notes_policy_rewrite_enabled)->toBeTrue();

    $this->get(route('repos.settings.show', ['repository' => $this->repository, 'section' => 'previews']))
        ->assertInertia(fn (Assert $page) => $page->where('repository.previewNotesPolicyRewriteEnabled', true));
});

it('hides the toggle when the install setting is off', function () {
    config(['yak.threads.app_notes' => false]);

    $this->patch(route('repos.update', $this->repository), ['preview_notes_policy_rewrite_enabled' => true])->assertRedirect();

    expect($this->repository->fresh()->preview_notes_policy_rewrite_enabled)->toBeFalse();

    $this->get(route('repos.settings.show', ['repository' => $this->repository, 'section' => 'previews']))
        ->assertInertia(fn (Assert $page) => $page->missing('repository.previewNotesPolicyRewriteEnabled'));
});

it('reads the previews section with the same queries', function () {
    $count = function (bool $installSetting): int {
        config(['yak.threads.app_notes' => $installSetting]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('repos.settings.show', ['repository' => $this->repository, 'section' => 'previews']))->assertOk();

        return count(DB::getQueryLog());
    };

    $count(false);

    expect($count(true))->toBe($count(false));
});
