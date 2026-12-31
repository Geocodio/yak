<?php

use App\Models\Automation;
use App\Models\Setting;
use App\Services\Automations\Guardrails;

require_once __DIR__ . '/Helpers.php';

it('gives the shipped limits until the team saves its own, cut at the ceilings', function (): void {
    runsAreaTogether($this, [
        'gives the shipped defaults and ceilings when nobody saved anything' => function (): void {
            $guardrails = app(Guardrails::class);
            $shipped = [
                'runs_per_day' => 4, 'threads_per_run' => 3, 'open_at_once' => 5, 'merge_rate_closed' => 3, 'merge_rate_window' => 5,
                'same_work_days' => 30, 'failure_pause' => 2, 'attention_days' => 14, 'event_batch' => 'day',
            ];

            expect($guardrails->defaults())->toBe($shipped)
                ->and($guardrails->ceilings())->toBe(['runs_per_day' => 48, 'threads_per_run' => 10, 'open_at_once' => 15])
                ->and($guardrails->for(new Automation))->toBe($shipped);
        },
        'saves the team defaults and ceilings and cuts the defaults at the ceilings' => function (): void {
            $guardrails = app(Guardrails::class);

            $guardrails->saveTeam(['runs_per_day' => 8, 'event_batch' => 'hour', 'threads_per_run' => 2], ['runs_per_day' => 6, 'open_at_once' => 100, 'failure_pause' => 0]);

            $stored = Setting::query()->where('key', 'automation_guardrails')->sole()->value;
            expect($stored['defaults'])->toBe(['runs_per_day' => 6, 'threads_per_run' => 2, 'event_batch' => 'hour'])
                ->and($stored['ceilings'])->toBe(['runs_per_day' => 6, 'open_at_once' => 15, 'failure_pause' => 1])
                ->and($guardrails->ceilings())->toBe(['runs_per_day' => 6, 'threads_per_run' => 10, 'open_at_once' => 15, 'failure_pause' => 1])
                ->and($guardrails->defaults())->toMatchArray(['runs_per_day' => 6, 'threads_per_run' => 2, 'event_batch' => 'hour', 'failure_pause' => 1])
                ->and($guardrails->for(new Automation(['guardrails' => ['runs_per_day' => 10]]))['runs_per_day'])->toBe(6);

            $guardrails->saveTeam(['event_batch' => 'weekly'], []);

            expect($guardrails->defaults()['event_batch'])->toBe('day');
        },
    ]);
});
