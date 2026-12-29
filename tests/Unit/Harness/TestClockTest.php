<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Sleep;

it('stops the clock of a unit test, and moves it only when the test asks for it or sleeps', function (): void {
    $start = CarbonImmutable::parse(getenv('YAK_TEST_NOW') ?: TEST_NOW);

    expect(now()->equalTo($start))->toBeTrue()
        ->and(CarbonImmutable::now()->equalTo($start))->toBeTrue();

    Sleep::for(90)->seconds();

    expect(now()->equalTo($start->addSeconds(90)))->toBeTrue();

    freezeTestClock($start->addDay());

    expect(now()->equalTo($start->addDay()))->toBeTrue()
        ->and(CarbonImmutable::now()->equalTo($start->addDay()))->toBeTrue();
});
