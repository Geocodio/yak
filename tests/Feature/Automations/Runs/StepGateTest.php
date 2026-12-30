<?php

use App\Models\Automation;
use App\Models\Repository;
use App\Services\Automations\AutomationStepGate;
use App\Services\Automations\Steps\CiTimingStep;
use App\Services\Automations\Steps\CodeStep;
use App\Services\Automations\Steps\WorkItem;

it('lets the agent run only when there are no steps or they found work', function (): void {
    Repository::factory()->create(['slug' => 'acme/app']);
    $timing = [['step' => 'ci_timing']];
    $cases = [
        'no steps' => [[], 'acme/nope', 0, true, '', false],
        'unknown repository' => [$timing, 'acme/nope', 0, false, 'Yak does not know the repository acme/nope.', false],
        'unknown step' => [[['step' => 'nope']], 'acme/app', 0, false, 'There is no step named nope.', false],
        'nothing found' => [$timing, 'acme/app', 0, false, 'The steps found nothing to work on.', false],
        'one item' => [$timing, 'acme/app', 1, true, 'The steps found 1 item.', true],
        'two items' => [$timing, 'acme/app', 2, true, 'The steps found 2 items.', true],
    ];

    $results = array_map(function (array $case): array {
        [$steps, $repository, $items] = $case;
        $step = Mockery::mock(CodeStep::class);
        $step->shouldReceive('defaults')->andReturn([]);
        $step->shouldReceive('items')->andReturn(array_fill(0, $items, new WorkItem('job', 'A slow job', null)));
        app()->instance(CiTimingStep::class, $step);
        $result = app(AutomationStepGate::class)->run(new Automation(['steps' => $steps]), $repository, false);

        return [$result->shouldRun, $result->say, $result->payload !== null, $result->hasFailed];
    }, $cases);

    expect($results)->toBe(array_map(fn (array $case): array => [$case[3], $case[4], $case[5], false], $cases));
});
