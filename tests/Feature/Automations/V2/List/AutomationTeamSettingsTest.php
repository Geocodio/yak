<?php

use App\Models\DigestPreference;
use App\Models\Repository;
use App\Models\Setting;
use App\Models\User;
use App\Services\Automations\Guardrails;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->member = User::factory()->create();
});

it('shows an admin the limits, the budgets of the repositories and their digest', function () {
    Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true, 'automation_pr_budget' => 3]);

    $this->actingAs($this->admin)->get(route('settings.automations.show'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Automations')
            ->where('canEditTeam', true)
            ->where('guardrails.defaults', Guardrails::DEFAULTS)
            ->where('guardrails.ceilings', Guardrails::CEILINGS)
            ->where('guardrails.shipped.defaults', Guardrails::DEFAULTS)
            ->where('repositories', [['slug' => 'acme/app', 'prBudget' => 3]])
            ->where('digest', ['isEnabled' => true, 'sendAt' => '08:00', 'channel' => 'yak', 'timezone' => null]));
});

it('shows a member the limits to read and their own digest, and no budgets', function () {
    Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true]);
    DigestPreference::factory()->create(['user_id' => $this->member->id, 'is_enabled' => false, 'send_at' => '17:30', 'channel' => 'email', 'timezone' => 'Europe/Copenhagen']);

    $this->actingAs($this->member)->get(route('settings.automations.show'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('canEditTeam', false)
            ->where('repositories', [])
            ->where('digest', ['isEnabled' => false, 'sendAt' => '17:30', 'channel' => 'email', 'timezone' => 'Europe/Copenhagen']));
});

it('lets an admin save the team defaults and ceilings, cut at the ceilings', function () {
    $this->actingAs($this->admin)->put(route('settings.automations.update'), [
        'defaults' => ['runs_per_day' => 8, 'threads_per_run' => 2, 'event_batch' => 'hour'],
        'ceilings' => ['runs_per_day' => 6],
    ])->assertRedirect()->assertSessionHas('success');

    $guardrails = app(Guardrails::class);

    expect(Setting::query()->where('key', Guardrails::SETTING_KEY)->exists())->toBeTrue()
        ->and($guardrails->ceilings()['runs_per_day'])->toBe(6)
        ->and($guardrails->defaults()['runs_per_day'])->toBe(6)
        ->and($guardrails->defaults()['threads_per_run'])->toBe(2)
        ->and($guardrails->defaults()['event_batch'])->toBe('hour');
});

it('refuses a member', function () {
    $this->actingAs($this->member)->put(route('settings.automations.update'), ['defaults' => ['runs_per_day' => 8], 'ceilings' => []])->assertForbidden();

    expect(Setting::query()->where('key', Guardrails::SETTING_KEY)->exists())->toBeFalse();
});

it('refuses what is not a limit', function (array $body, string $field) {
    $this->actingAs($this->admin)->put(route('settings.automations.update'), $body)->assertSessionHasErrors($field);
})->with([
    'a word for a number' => [['defaults' => ['runs_per_day' => 'many'], 'ceilings' => []], 'defaults.runs_per_day'],
    'zero' => [['defaults' => ['threads_per_run' => 0], 'ceilings' => []], 'defaults.threads_per_run'],
    'a batch that does not exist' => [['defaults' => ['event_batch' => 'weekly'], 'ceilings' => []], 'defaults.event_batch'],
    'a ceiling above what Yak ships' => [['defaults' => [], 'ceilings' => ['runs_per_day' => 500]], 'ceilings.runs_per_day'],
    'no ceilings at all' => [['defaults' => []], 'ceilings'],
]);
