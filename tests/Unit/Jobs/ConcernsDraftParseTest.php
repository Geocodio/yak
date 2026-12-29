<?php

use App\Services\ConcernsDraft;

it('rejects a concerns draft that is malformed, loosely typed or of the wrong size', function (string $output): void {
    expect(fn () => ConcernsDraft::parse($output))->toThrow(RuntimeException::class);
})->with([
    'not JSON' => ['not json'],
    'numeric name' => ['{"concerns":[{"name":5,"approval":"when_tested","description":"d"}]}'],
    'list description' => ['{"concerns":[{"name":"a","approval":"when_tested","description":["d"]}]}'],
    'extra key' => ['{"concerns":[{"name":"a","approval":"when_tested","description":"d","paths":[]}]}'],
    'no concerns' => ['{"concerns":[]}'],
    'nine concerns' => [json_encode(['concerns' => array_fill(0, 9, ['name' => 'a', 'approval' => 'when_tested', 'description' => 'd'])])],
]);
