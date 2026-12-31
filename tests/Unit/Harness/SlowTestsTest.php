<?php

use PHPUnit\Framework\AssertionFailedError;

it('fails a test only above the limit', function (): void {
    failSlowTest(SLOWEST_TEST_SECONDS);

    expect(fn () => failSlowTest(SLOWEST_TEST_SECONDS + 0.1))->toThrow(AssertionFailedError::class, 'used 6.1 s of processor time');
});

it('counts the work of the programs that a test runs', function (): void {
    $start = processorSeconds();
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('for ($number = 0; $number < 5_000_000; $number++) { $sum = $number % 7; }'));

    expect(processorSeconds() - $start)->toBeGreaterThan(0.02);
});
