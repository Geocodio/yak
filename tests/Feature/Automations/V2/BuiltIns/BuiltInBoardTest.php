<?php

use App\Enums\BuiltInAutomation;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\User;
use App\Services\Automations\AutomationVersions;
use App\Services\Automations\BuiltInAutomations;
use Inertia\Testing\AssertableInertia as Assert;

it('opens the board of a built-in automation', function () {
    app(BuiltInAutomations::class)->ensureRows();
    $automation = Automation::query()->where('built_in', BuiltInAutomation::FlakyTests->value)->sole();

    expect($automation->tell_user_ids)->toBe([])->and($automation->allowed_writes)->toBe([]);

    $this->actingAs(User::factory()->admin()->create())->get(route('automations.show', $automation))
        ->assertInertia(fn (Assert $page) => $page->component('Automations/Show')->where('automation.builtIn.key', BuiltInAutomation::FlakyTests->value)->where('automation.builtIn.when', 'Every 2 hours, from the CI logs')->etc());

    $this->actingAs(User::factory()->admin()->create())->get(route('automations.index'))
        ->assertInertia(fn (Assert $page) => $page->where('builtInRows', fn ($rows): bool => collect($rows)->firstWhere('builtIn', 'flaky-test')['triggerText'] === 'Every 2 hours, from the CI logs')->etc());
});

it('stays on when an admin changes its prompt and resets it, as nobody else has to agree for the team', function () {
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    app(BuiltInAutomations::class)->ensureRows();
    $automation = Automation::query()->where('built_in', BuiltInAutomation::FlakyTests->value)->sole();
    $automation->forceFill(['is_active' => true])->save();
    $admin = User::factory()->admin()->create();

    app(AutomationVersions::class)->save($automation, ['prompt' => 'Fix the flaky tests.'], $admin);
    expect($automation->refresh()->is_active)->toBeTrue();

    $this->actingAs($admin)->post(route('automations.reset', $automation))->assertRedirect();

    expect($automation->refresh())->is_active->toBeTrue()->prompt->toBe(BuiltInAutomation::FlakyTests->defaultPrompt());
});

it('turns a built-in off and on from its board without handing it to the admin or giving it a second schedule', function () {
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    app(BuiltInAutomations::class)->ensureRows();
    $automation = Automation::query()->where('built_in', BuiltInAutomation::FlakyTests->value)->sole();
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->post(route('automations.toggle', $automation), ['on' => false])->assertRedirect();
    expect($automation->refresh()->is_active)->toBeFalse();

    $this->actingAs($admin)->post(route('automations.toggle', $automation), ['on' => true])->assertRedirect()->assertSessionHasNoErrors();
    expect($automation->refresh())->is_active->toBeTrue()->created_by_user_id->toBeNull()->next_run_at->toBeNull();

    $this->actingAs(User::factory()->create())->post(route('automations.toggle', $automation), ['on' => false])->assertForbidden();
});
