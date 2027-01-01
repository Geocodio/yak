<?php

use App\Services\Stacks\StackListing;
use App\Services\Threads\IdeaPages;

// Facts: is open, has failed, has result, waits for a spot, is research, has runs, is active, start asked again.
it('maps one set of facts to one state', function (array $facts, string $state) {
    expect(StackListing::resolveState(...$facts))->toBe($state);
})->with([
    'closed wins over all' => [[false, false, false, false, false, true, true], 'closed'],
    'failed' => [[true, true, false, false, false, true, false], 'failed'],
    'first start failed' => [[true, true, false, false, false, false, false], 'failed'],
    'first start asked for again' => [[true, true, false, false, false, false, false, true], 'starting'],
    'first start waits for a spot after a failure' => [[true, true, false, true, false, false, false], 'queued'],
    'done' => [[true, false, true, false, false, true, false], 'done'],
    'waiting for a spot' => [[true, false, false, true, false, false, false], 'queued'],
    'research never waits for a spot' => [[true, false, false, true, true, false, false], 'starting'],
    'no runs and no queue' => [[true, false, false, false, false, false, false], 'starting'],
    'running turn' => [[true, false, false, false, false, true, true], 'working'],
    'running turn after an old result' => [[true, false, true, false, false, true, true], 'working'],
    'running turn after an old failure' => [[true, true, false, false, false, true, true], 'working'],
    'idle between turns' => [[true, false, false, false, false, true, false], 'waiting'],
]);

it('knows the file names that are the request of a build', function (string $name, bool $isRequest) {
    expect(IdeaPages::isRequest($name))->toBe($isRequest);
})->with([
    ['build.md', true],
    ['build-api.md', true],
    ['build-web-2.md', true],
    ['builder.md', false],
    ['build-.md', false],
    ['build.md.html', false],
    ['my-build.md', false],
    ['../build.md', false],
]);
