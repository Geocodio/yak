<?php

use App\Models\DigestPreference;
use App\Models\Repository;
use App\Models\Setting;
use App\Models\User;
use App\Services\Automations\Guardrails;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->setUpScenario = function (): void {
        $this->admin = User::factory()->admin()->create();
    };
    ($this->setUpScenario)();

    // Each scenario of a test starts from the same empty state, without the cost of another app start.
    $this->nextScenario = function (): void {
        DB::rollBack();
        DB::beginTransaction();
        Cache::flush();
        auth()->forgetGuards();
        session()->flush();
        freezeTestClock();
        ($this->setUpScenario)();
    };
});

it('shows and saves the limits for an admin, and only the own digest to a member', function (): void {
    (function (): void {
        Repository::factory()->create(['slug' => 'acme/app', 'automation_pr_budget' => 3]);
        Repository::factory()->create(['slug' => 'acme/off', 'is_active' => false]);

        $this->actingAs($this->admin)->get(route('settings.automations.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Automations')
                ->where('canEditTeam', true)
                ->where('guardrails.defaults', Guardrails::DEFAULTS)
                ->where('guardrails.ceilings', Guardrails::CEILINGS)
                ->where('guardrails.shipped', ['defaults' => Guardrails::DEFAULTS, 'ceilings' => Guardrails::CEILINGS])
                ->where('repositories', [['slug' => 'acme/app', 'prBudget' => 3]])
                ->where('digest', ['isEnabled' => false, 'sendAt' => '08:00', 'channel' => 'slack', 'timezone' => null]));
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $member = User::factory()->create();
        Repository::factory()->create(['slug' => 'acme/app']);
        DigestPreference::factory()->create(['user_id' => $member->id, 'is_enabled' => false, 'send_at' => '17:30', 'channel' => 'email', 'timezone' => 'Europe/Copenhagen']);

        $this->actingAs($member)->get(route('settings.automations.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canEditTeam', false)
                ->where('repositories', [])
                ->where('digest', ['isEnabled' => false, 'sendAt' => '17:30', 'channel' => 'email', 'timezone' => 'Europe/Copenhagen']));

        $this->put(route('settings.automations.update'), ['defaults' => ['runs_per_day' => 8], 'ceilings' => []])->assertForbidden();

        expect(Setting::query()->where('key', Guardrails::SETTING_KEY)->exists())->toBeFalse();
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $this->actingAs($this->admin)->put(route('settings.automations.update'), [
            'defaults' => ['runs_per_day' => 8, 'threads_per_run' => 2, 'event_batch' => 'hour'],
            'ceilings' => ['runs_per_day' => 6],
        ])->assertRedirect()->assertSessionHas('success', 'Limits saved.');

        $guardrails = app(Guardrails::class);

        expect($guardrails->ceilings()['runs_per_day'])->toBe(6)
            ->and($guardrails->defaults())->toMatchArray(['runs_per_day' => 6, 'threads_per_run' => 2, 'event_batch' => 'hour']);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $this->actingAs($this->admin);
        $cases = [
            'a word for a number' => [['defaults' => ['runs_per_day' => 'many'], 'ceilings' => []], 'defaults.runs_per_day'],
            'zero' => [['defaults' => ['threads_per_run' => 0], 'ceilings' => []], 'defaults.threads_per_run'],
            'a default above 1000' => [['defaults' => ['attention_days' => 1001], 'ceilings' => []], 'defaults.attention_days'],
            'a batch that does not exist' => [['defaults' => ['event_batch' => 'weekly'], 'ceilings' => []], 'defaults.event_batch'],
            'a ceiling above what Yak ships' => [['defaults' => [], 'ceilings' => ['runs_per_day' => 49]], 'ceilings.runs_per_day'],
            'no ceilings at all' => [['defaults' => []], 'ceilings'],
        ];

        foreach ($cases as [$body, $field]) {
            $this->put(route('settings.automations.update'), $body)->assertSessionHasErrors($field);
        }

        expect(Setting::query()->where('key', Guardrails::SETTING_KEY)->exists())->toBeFalse();
    })->call($this);
});
