<?php

use App\Models\Automation;
use App\Models\Setting;
use App\Services\Automations\AutomationSchedule;
use App\Services\Automations\Guardrails;

it('gives the shipped defaults and ceilings when nobody saved anything', function () {
    $guardrails = app(Guardrails::class);

    expect($guardrails->defaults())->toBe(Guardrails::DEFAULTS)
        ->and($guardrails->ceilings())->toBe(['runs_per_day' => 24, 'threads_per_run' => 10, 'open_at_once' => 15])
        ->and($guardrails->for(Automation::factory()->create()))->toBe(Guardrails::DEFAULTS);
});

it('lets an automation override a default within the ceiling and marks it customized', function () {
    $guardrails = app(Guardrails::class);
    $automation = Automation::factory()->create(['guardrails' => ['runs_per_day' => 99, 'open_at_once' => 8, 'nonsense' => 1]]);

    expect($guardrails->for($automation)['runs_per_day'])->toBe(24)
        ->and($guardrails->for($automation)['open_at_once'])->toBe(8)
        ->and($guardrails->for($automation))->not->toHaveKey('nonsense')
        ->and($guardrails->isCustomized($automation))->toBeTrue()
        ->and($guardrails->isCustomized(Automation::factory()->create()))->toBeFalse()
        ->and($guardrails->isCustomized(Automation::factory()->create(['guardrails' => ['runs_per_day' => 4]])))->toBeFalse();
});

it('saves the team defaults and ceilings and cuts the defaults at the ceilings', function () {
    $guardrails = app(Guardrails::class);

    $guardrails->saveTeam(['runs_per_day' => 8, 'event_batch' => 'hour', 'threads_per_run' => 2], ['runs_per_day' => 6, 'open_at_once' => 100]);

    expect(Setting::query()->where('key', 'automation_guardrails')->exists())->toBeTrue()
        ->and($guardrails->ceilings())->toBe(['runs_per_day' => 6, 'threads_per_run' => 10, 'open_at_once' => 15])
        ->and($guardrails->defaults()['runs_per_day'])->toBe(6)
        ->and($guardrails->defaults()['threads_per_run'])->toBe(2)
        ->and($guardrails->defaults()['event_batch'])->toBe('hour')
        ->and($guardrails->for(Automation::factory()->create(['guardrails' => ['runs_per_day' => 10]]))['runs_per_day'])->toBe(6);
});

it('clamps values and drops what it cannot read', function () {
    expect(app(Guardrails::class)->clamp(['runs_per_day' => '0', 'threads_per_run' => 'many', 'event_batch' => 'weekly', 'attention_days' => '21']))
        ->toBe(['runs_per_day' => 1, 'attention_days' => 21]);
});

it('lets an hourly automation run every hour of the day', function () {
    $automation = Automation::factory()->create(['daily_limit' => AutomationSchedule::dailyLimit(['every' => 'hour'])]);

    expect(app(Guardrails::class)->dailyLimit($automation))->toBe(24);
});
