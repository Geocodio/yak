<?php

use App\DataTransferObjects\ParsedPriorFinding;
use App\Services\PriorFindingsRollup;

/**
 * @param  list<string>  $statuses
 * @return list<ParsedPriorFinding>
 */
function priorFindingsWith(array $statuses): array
{
    return array_map(fn (int $id, string $status): ParsedPriorFinding => new ParsedPriorFinding($id + 1, $status, ''), array_keys($statuses), $statuses);
}

it('writes the rollup line from the statuses', function (array $statuses, int $new, string $expected) {
    expect((new PriorFindingsRollup)->render(priorFindingsWith($statuses), $new))->toBe($expected);
})->with([
    'a mix' => [['fixed', 'fixed', 'fixed', 'still_outstanding', 'untouched', 'untouched'], 0, '**Status of prior findings:** 3 fixed, 1 still outstanding, 2 untouched. See thread replies for detail.'],
    'all fixed, nothing new' => [['fixed', 'fixed'], 0, '**Status of prior findings:** All prior concerns addressed.'],
    'all fixed, new findings' => [['fixed', 'fixed'], 3, '**Status of prior findings:** 2 fixed. See thread replies for detail.'],
    'one withdrawn' => [['fixed', 'withdrawn'], 0, '**Status of prior findings:** 1 fixed, 1 withdrawn. See thread replies for detail.'],
    'no earlier findings' => [[], 0, ''],
]);

it('words the earlier findings for the verdict card from the same counts', function (array $statuses, ?string $expected) {
    expect((new PriorFindingsRollup)->detail(priorFindingsWith($statuses)))->toBe($expected);
})->with([
    [['fixed', 'fixed', 'still_outstanding'], '2 findings fixed, 1 still open'],
    [['untouched', 'withdrawn'], '1 finding untouched, 1 withdrawn'],
    [[], null],
]);
