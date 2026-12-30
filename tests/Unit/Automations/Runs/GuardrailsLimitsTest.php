<?php

use App\Models\Automation;
use App\Models\Repository;
use App\Services\Automations\Guardrails;

/** Guardrails of a team that saved nothing, or only the given ceilings. */
function runsAreaGuardrails(array $ceilings = Guardrails::CEILINGS): Guardrails
{
    $guardrails = Mockery::mock(Guardrails::class)->makePartial();
    $guardrails->shouldReceive('ceilings')->andReturn($ceilings);
    $guardrails->shouldReceive('defaults')->andReturn(Guardrails::DEFAULTS);

    return $guardrails;
}

it('keeps known keys, holds each number between 1 and its ceiling and drops what it cannot read', function (array $given, array $kept): void {
    expect(runsAreaGuardrails()->clamp($given))->toBe($kept);
})->with([
    'unreadable values' => [['runs_per_day' => '0', 'threads_per_run' => 'many', 'event_batch' => 'weekly', 'attention_days' => '21'], ['runs_per_day' => 1, 'attention_days' => 21]],
    'ceilings' => [['runs_per_day' => 49, 'threads_per_run' => 10, 'open_at_once' => 16, 'same_work_days' => 900, 'nonsense' => 1], ['runs_per_day' => 48, 'threads_per_run' => 10, 'open_at_once' => 15, 'same_work_days' => 900]],
    'batch' => [['event_batch' => 'each'], ['event_batch' => 'each']],
    'repositories keep two limits' => [['repositories' => ['acme/app' => ['runs_per_day' => 99, 'open_at_once' => 0, 'threads_per_run' => 2], 'acme/web' => ['threads_per_run' => 2], 'acme/bad' => 'x']], ['repositories' => ['acme/app' => ['runs_per_day' => 48, 'open_at_once' => 1]]]],
]);

it('lays the overrides of an automation over the defaults and says when they differ', function (?array $own, array $changed, bool $isCustomized): void {
    $automation = new Automation(['guardrails' => $own]);

    expect(runsAreaGuardrails()->for($automation))->toBe([...Guardrails::DEFAULTS, ...$changed])
        ->and(runsAreaGuardrails()->isCustomized($automation))->toBe($isCustomized);
})->with([
    'none' => [null, [], false],
    'the default itself' => [['runs_per_day' => 4], [], false],
    'over a ceiling' => [['runs_per_day' => 99, 'open_at_once' => 8, 'nonsense' => 1], ['runs_per_day' => 48, 'open_at_once' => 8], true],
    'only one repository differs' => [['repositories' => ['acme/app' => ['runs_per_day' => 2]]], [], true],
]);

it('takes the daily limit of the repository, else of the card, between 1 and the team ceiling', function (?string $repository, int $onCard, int $limit): void {
    $automation = new Automation(['guardrails' => ['repositories' => ['acme/app' => ['runs_per_day' => 7], 'acme/big' => ['runs_per_day' => 90]]]]);
    $automation->daily_limit = $onCard;

    expect(runsAreaGuardrails(['runs_per_day' => 30])->dailyLimit($automation, $repository))->toBe($limit);
})->with([
    'card' => [null, 24, 24],
    'repository' => ['acme/app', 24, 7],
    'repository over the ceiling' => ['acme/big', 24, 30],
    'repository that follows the card' => ['acme/web', 24, 24],
    'card over the ceiling' => [null, 31, 30],
    'card below one' => [null, 0, 1],
]);

it('reads a cap from the repository, then the automation, then what the board shows', function (): void {
    $guardrails = runsAreaGuardrails(['open_at_once' => 15]);
    $app = new Repository(['slug' => 'acme/app']);
    $web = new Repository(['slug' => 'acme/web']);
    $own = new Automation(['guardrails' => ['open_at_once' => 8, 'repositories' => ['acme/app' => ['open_at_once' => 2]]]]);
    $plain = new Automation;

    expect($guardrails->cap($own, 'open_at_once', 9, $app))->toBe(2)
        ->and($guardrails->cap($own, 'open_at_once', 9, $web))->toBe(8)
        ->and($guardrails->cap($plain, 'open_at_once', 9, $app))->toBe(5)
        ->and($guardrails->cap($plain, 'unknown', 9))->toBe(9)
        ->and($guardrails->cap($plain, 'unknown', 0))->toBe(1)
        ->and($guardrails->explicitCap($own, 'open_at_once'))->toBe(8)
        ->and($guardrails->explicitCap(new Automation(['guardrails' => ['open_at_once' => 40]]), 'open_at_once'))->toBe(15)
        ->and($guardrails->explicitCap($plain, 'open_at_once', $app))->toBeNull()
        ->and($guardrails->repositoryValue($own, 'acme/app', 'open_at_once'))->toBe(2)
        ->and($guardrails->repositoryValue($own, 'acme/web', 'open_at_once'))->toBeNull();
});
